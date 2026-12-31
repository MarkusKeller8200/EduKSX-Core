<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Geordneter Rückweg einer Organisation von Ident auf die lokale Anmeldung (Architektur KONZEPT-ANMELDUNG AU4, §2 Schritt 5,
 * Auflagen 97 bis 100; #632). Kein Mittel gegen einen kurzen Ausfall. Ausgeführt von zwei Personen des Betriebs mit
 * `eduksx:ident-rueckweg`, auf schriftlichen Entscheid der Schulleitung:
 *
 * 1. {@see execute()}: Zuordnung der Organisation aufheben (MX9), jedes ihrer Konten sperren, Modus auf `mixed` bzw. `local`.
 * 2. {@see reconcile()}: Die Schule hat ihre Konten mit der Personalliste abgeglichen.
 * 3. Danach je Konto, im Modul: Identität prüfen (ZF11), auf Passwort umstellen (löst die Verknüpfung, VK14 a), entsperren
 *    ({@see AccountManagement::unlock()}). Es entsteht kein zweites Konto.
 *
 * Ruhende Rollen wirken danach nicht von selbst (MX6): Die erste Person der Rechteverwaltung setzt `eduksx:erster-admin`, jede
 * weitere Rolle vergibt eine andere Person neu. Kommt Ident zurück, gilt nur die Zuordnung von Hand ({@see IdentTransitions::lead()}).
 *
 * @internal
 */
final class IdentReturn
{
    /** So viele Arbeitstage muss Ident ausgefallen sein (AU4). */
    public const WORKING_DAYS = 5;

    public const OUTAGE = 'outage';

    public const DISCONTINUED = 'discontinued';

    /**
     * Kann dieses Modul den Rückweg gehen? Sonst bleibt ihm `eduksx:anmeldemodus local`, zu zweit: Ohne beides käme es nach einem
     * dauerhaften Ausfall gar nicht zurück.
     */
    public static function available(): bool
    {
        return app()->bound(ManagedAccounts::class) && Federation::accounts() instanceof ModeAccounts && AccessState::enabled() && AccessState::local()
            && IdentTransitions::knowsReturn() && config('eduksx.ident_reconciliation.per_account', false) !== true;
    }

    /**
     * Was dem Rückweg noch fehlt.
     *
     * @param  string  $reference  Entscheid der Schulleitung
     * @param  string  $finding  schriftliche Feststellung des Betriebs
     * @param  string|null  $since  Beginn des Ausfalls (JJJJ-MM-TT); null, wenn Ident endgültig eingestellt wird
     * @return list<string>
     */
    public static function problems(string $organizationId, string $reference, string $finding, ?string $since): array
    {
        $problems = [];
        if (! Str::isUuid($organizationId) || strtolower($organizationId) === AccessState::PLATFORM) {
            return ['Bitte die ID der Organisation angeben.'];
        }
        if (! IdentTransitions::knowsReturn()) {
            return ['Die Spalten für den Rückweg fehlen (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, dann migrate).'];
        }
        $module = IdentTransitions::moduleOrganization($organizationId);
        if ($module !== null) {
            return ["Das ist die ID der Organisation in EduKSX-Ident. Bitte ihre ID in diesem Modul angeben: {$module}"];
        }
        if (! app()->bound(ManagedAccounts::class) || ! Federation::accounts() instanceof ModeAccounts) {
            $problems[] = 'Das Modul führt seine Konten nicht über die Benutzerverwaltung des Core (ManagedAccounts, ModeAccounts). Ohne sie liessen sich die Konten nicht sperren.';
        }
        if (! AccessState::enabled() || ! AccessState::local()) {
            $problems[] = 'Lokale Zuweisungen sind nicht eingeschaltet. Ohne sie könnte die Schule nach dem Rückweg keine Rollen vergeben.';
        }
        if (config('eduksx.ident_reconciliation.per_account', false) === true) {
            $problems[] = 'Das Modul führt Konten ohne Organisation (eduksx.ident_reconciliation.per_account). Welche Konten zu dieser Organisation gehören, weiss es nicht, und es könnte sie nicht sperren.';
        }
        if (IdentTransitions::returned($organizationId) && ! IdentTransitions::awaitsReconciliation($organizationId)) {   // vor dem Abgleich wiederholbar: nach dem Zurückspielen einer Sicherung
            $problems[] = 'Diese Organisation meldet sich schon wieder lokal an.';
        } elseif (! IdentTransitions::concerns($organizationId) && IdentTransitions::startedAt($organizationId) === null) {
            $problems[] = 'EduKSX-Ident führt diese Organisation nicht.';
        }
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, $finding) !== 1 || $finding === $reference) {
            $problems[] = '--feststellung: Geschäftsnummer der schriftlichen Feststellung des Betriebs, eine andere als der Entscheid der Schulleitung (--auftrag). '.PlatformAssignments::REFERENCE_HINT;
        }
        if ($since !== null && ! self::lasting($since)) {
            $problems[] = '--ausfall-seit: Datum als JJJJ-MM-TT, mindestens '.self::WORKING_DAYS.' Arbeitstage zurück. Vorher ist ein Ausfall nicht dauerhaft (AU4). Feiertage zählt der Betrieb selbst nicht mit.';
        }
        if (self::target($organizationId) === 'mixed' && ! in_array(AuthMode::current(), ['local', 'mixed'], true) && ! (bool) config('eduksx.federation.mixed_allowed', false)) {
            $problems[] = 'EduKSX-Ident führt weitere Organisationen. Dafür braucht es den Modus mixed (eduksx.federation.mixed_allowed).';
        }

        return $problems;
    }

    /**
     * @return array{mode: string, locked: int, already: int, elsewhere: int}
     *
     * @throws AssignmentRefused
     */
    public static function execute(string $organizationId, string $reference, string $finding, ?string $since): array
    {
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $reference, $finding, $since): array {
            AccessState::hold($organizationId);   // eine Vergabe zur selben Zeit kommt vorher oder nachher
            $problems = self::problems($organizationId, $reference, $finding, $since);
            if ($problems !== []) {
                throw new AssignmentRefused($problems);
            }
            $target = self::target($organizationId);
            IdentTransitions::giveBack($organizationId);
            $count = app(AccountManagement::class)->lockReturned($organizationId, $reference);
            if (array_sum($count) === 0) {
                throw new AssignmentRefused(['Das Modul nennt für diese Organisation kein Konto. Es wäre nichts gesperrt; bitte die ID prüfen.']);
            }
            try {
                $mode = AuthMode::returnTo($target);
            } catch (AuthModeRefused $e) {
                throw new AssignmentRefused(['Moduswechsel abgewiesen: '.$e->reason]);
            }
            self::log('access.organization.returned', $organizationId, ['reference' => $reference, 'finding' => $finding, 'cause' => $since === null ? self::DISCONTINUED : self::OUTAGE,
                'mode' => $mode] + ($since !== null ? ['since' => $since] : []) + $count);

            return ['mode' => $mode] + $count;
        });
    }

    /**
     * Abschluss des Abgleichs, schriftlich bestätigt von der Schule. Entsperrt niemanden.
     *
     * @throws AssignmentRefused
     */
    public static function reconcile(string $organizationId, string $reference): void
    {
        DB::transaction(function () use ($organizationId, $reference): void {
            if (! IdentTransitions::reconciled($organizationId)) {
                throw new AssignmentRefused(['Für diese Organisation ist kein Abgleich offen.']);
            }
            self::log('access.organization.reconciled', strtolower($organizationId), ['reference' => $reference]);
        });
    }

    /**
     * Gehört das Konto zu einer zurückgekehrten Organisation? {@see AuthMode::RETURN_OPEN}, solange ihre Konten nicht abgeglichen
     * sind, bei Rechten in weiteren Organisationen {@see AuthMode::RETURN_PARTLY}, danach {@see AuthMode::RETURN_DONE}; sonst null.
     */
    public static function standing(string $accountId): ?string
    {
        $returns = IdentTransitions::returns();
        if ($returns === [] || ! app()->bound(ManagedAccounts::class)) {
            return null;
        }
        $accounts = app(ManagedAccounts::class);
        foreach ($returns as $organizationId => $reconciled) {
            $organizationId = (string) $organizationId;
            $account = $accounts->account($accountId, $organizationId);
            if ($account !== null && $account->organizationId !== null && strtolower($account->organizationId) === $organizationId && strtolower($account->id) === strtolower($accountId)) {
                return $reconciled ? AuthMode::RETURN_DONE : (AccountManagement::elsewhere($account) ? AuthMode::RETURN_PARTLY : AuthMode::RETURN_OPEN);
            }
        }

        return null;
    }

    private static function target(string $organizationId): string
    {
        return array_diff(IdentTransitions::led(), IdentTransitions::sameOrganization($organizationId)) === [] ? 'local' : 'mixed';
    }

    /** Liegen zwischen dem Beginn und heute mindestens fünf Arbeitstage (Montag bis Freitag)? */
    private static function lasting(string $since): bool
    {
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $since, 'Europe/Zurich') : null;

        return $start instanceof CarbonImmutable && $start->format('Y-m-d') === $since
            && $start->addWeekdays(self::WORKING_DAYS)->lessThanOrEqualTo(CarbonImmutable::now('Europe/Zurich')->startOfDay());
    }

    /** @param  array<string, int|string>  $details */
    private static function log(string $action, string $organizationId, array $details): void
    {
        SecurityLog::step($action, ['type' => 'organization', 'id' => $organizationId], 'ok', $organizationId, $details, 'command', new Actor('console'));
    }
}
