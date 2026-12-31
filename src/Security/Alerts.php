<?php

namespace EduKSX\Core\Security;

use Closure;
use EduKSX\Core\Data\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Auffällige Zugriffe und Angriffe melden (#298, #385; docs/KONZEPT-ROLLEN.md F141 g): vier Muster, jedes je Konto höchstens einmal je
 * Stunde. Die Meldung geht an eine Funktionsadresse und nennt Muster, Modul, Zeitfenster und Schwelle; nie Name, Konto, IP-Adresse,
 * Datensatz, Feld oder Suchbegriff. Konto und Anzahl stehen nur im Sicherheitsprotokoll (`alert.*`, 12 Monate).
 *
 * | Muster | Schwelle ab Werk (`eduksx.alerts`) | Geht an |
 * | --- | --- | --- |
 * | `sign_in_failures` | 15 Minuten: 10 je Konto, 30 je Adresse, 100 im Modul | Betrieb |
 * | `protected_records` | 60 Minuten je Konto: 200 Datensätze mit erhöhtem Schutz, 50 besonders schützenswerte | Schule |
 * | `denials` | 60 Minuten je Konto: 20 gleiche Ablehnungen oder 10 verschiedene Datensätze | Schule, bei der Plattform Betrieb |
 * | `elevated_rights` | jede neue Zuweisung mit erhöhten Rechten | Schule, bei der Plattform Betrieb |
 *
 * Zweck ist allein, Missbrauch und Angriffe zu erkennen: keine Auswertung von Leistung, Verhalten oder Arbeitszeit, keine Rangliste,
 * keine Übersicht je Person. Ab Werk aus; der Betrieb schaltet mit `EDUKSX_ALERTS` ein, nachdem die Schule informiert ist
 * (docs/MUSTERINFORMATION-PROTOKOLLIERUNG.md). Ein Fehler beim Zählen oder Melden hält nie einen Zugriff oder eine Anmeldung auf.
 *
 *     Alerts::schoolUsing(fn (string $organizationId): ?string => School::find($organizationId)?->security_contact);   // im ServiceProvider
 *
 * @experimental
 */
final class Alerts
{
    public const SIGN_IN_FAILURES = 'sign_in_failures';

    public const PROTECTED_RECORDS = 'protected_records';

    public const DENIALS = 'denials';

    public const ELEVATED_RIGHTS = 'elevated_rights';

    public const PATTERNS = [self::SIGN_IN_FAILURES, self::PROTECTED_RECORDS, self::DENIALS, self::ELEVATED_RIGHTS];

    /** Schwellen ab Werk; vorläufig, bis die Fachperson Datenschutz sie beurteilt hat (EduKSX-Architektur #22). */
    public const DEFAULTS = [
        self::SIGN_IN_FAILURES => ['minutes' => 15, 'account' => 10, 'address' => 30, 'module' => 100],
        self::PROTECTED_RECORDS => ['minutes' => 60, 'elevated' => 200, 'sensitive' => 50],
        self::DENIALS => ['minutes' => 60, 'same' => 20, 'records' => 10],
        self::ELEVATED_RIGHTS => ['minutes' => 60, 'each' => 1],
    ];

    private const HOUR = 3600;

    /** @var (Closure(string): (string|list<string>|null))|null */
    private static ?Closure $school = null;

    public static function enabled(): bool
    {
        return config('eduksx.alerts.enabled') === true;
    }

    /**
     * Funktionsadresse der Schule. Ohne Angabe bleibt es beim Eintrag im Sicherheitsprotokoll der Schule. Keine persönliche Adresse
     * eintragen: Die Meldung könnte sonst an die Person gehen, um deren Konto es geht.
     *
     * @param  (Closure(string): (string|list<string>|null))|null  $contacts  erhält die ID der Organisation
     */
    public static function schoolUsing(?Closure $contacts): void
    {
        self::$school = $contacts;
    }

    /** Bestimmt das Modul eine Adresse je Schule? */
    public static function schoolConfigured(): bool
    {
        return self::$school !== null;
    }

    /** @return list<string> Funktionsadressen des Betriebs (`EDUKSX_ALERT_CONTACTS`, mit Komma getrennt) */
    public static function operatorContacts(): array
    {
        $raw = config('eduksx.alerts.contacts');

        return self::addresses(explode(',', is_string($raw) ? $raw : ''));
    }

    /** Schwelle eines Musters; 0 schaltet diese eine Schwelle aus, eine unlesbare Angabe gilt nicht. */
    public static function threshold(string $pattern, string $name): int
    {
        $default = self::DEFAULTS[$pattern][$name] ?? 0;
        $value = config("eduksx.alerts.{$pattern}.{$name}", $default);
        $value = is_int($value) && $value >= 0 ? $value : $default;

        return $name === 'minutes' ? max(5, min(1440, $value)) : $value;
    }

    /**
     * Fehlanmeldung zählen (Muster 1). `$account` ist die Eingabe der Anmeldemaske; sie wird nur als HMAC gezählt und nie
     * protokolliert. `$accountId` nur, wenn das Konto besteht.
     *
     * @internal Module rufen `Auth\LoginThrottle::hit()` auf
     */
    public static function signInFailed(string $account, ?string $address, ?string $accountId = null): void
    {
        self::guarded(function () use ($account, $address, $accountId): void {
            foreach (['account' => 'login:'.$account, 'address' => $address === null ? null : 'address:'.$address, 'module' => 'module'] as $scope => $owner) {
                if ($owner !== null) {
                    self::count(self::SIGN_IN_FAILURES, $scope, $owner, null, null, $scope === 'account' ? $accountId : null);
                }
            }
        });
    }

    /**
     * Zählen und bei erreichter Schwelle melden.
     *
     * @internal
     *
     * @param  list<string>|null  $distinct  verschiedene Werte (Datensätze); null zählt jeden Aufruf
     * @param  string  $detail  unterscheidet Zähler desselben Musters, z. B. Recht und Grund einer Ablehnung
     */
    public static function count(string $pattern, string $scope, string $owner, ?array $distinct, ?string $organizationId, ?string $accountId, string $detail = '', string $kind = 'account'): void
    {
        if (! self::enabled() || ($threshold = self::threshold($pattern, $scope)) === 0) {
            return;
        }
        self::guarded(function () use ($pattern, $scope, $owner, $distinct, $organizationId, $accountId, $detail, $kind, $threshold): void {
            $minutes = self::threshold($pattern, 'minutes');
            $count = AlertCounter::add($owner, "{$pattern}.{$scope}.{$organizationId}.{$detail}", $minutes, $distinct, max(1000, $threshold));
            if ($count >= $threshold) {
                self::report($pattern, $scope, $owner, $count, $organizationId, $accountId, $kind);
            }
        });
    }

    /**
     * Meldung auslösen, je Muster und Konto höchstens einmal je Stunde: ein Eintrag im Sicherheitsprotokoll und eine Mail je
     * Funktionsadresse, nach dem Ende einer offenen Transaktion.
     *
     * @internal
     */
    public static function report(string $pattern, string $scope, string $owner, int $count, ?string $organizationId, ?string $accountId, string $kind = 'account'): void
    {
        if (! self::enabled() || self::threshold($pattern, $scope) === 0) {
            return;
        }
        DB::afterCommit(fn () => self::guarded(function () use ($pattern, $scope, $owner, $count, $organizationId, $accountId, $kind): void {
            // Konto, Adresse und Modul sind verschiedene Zähler und haben je ihre Stunde; bei der Organisation zählt die Schule mit
            if (! AlertCounter::once($owner, "{$pattern}.{$organizationId}", self::HOUR)) {
                return;
            }
            $minutes = self::threshold($pattern, 'minutes');
            $threshold = self::threshold($pattern, $scope);
            $contacts = $organizationId === null ? self::operatorContacts() : self::schoolContacts($organizationId);
            // eigens abgesichert: Scheitert der Eintrag, geht die Mail trotzdem
            self::guarded(fn () => ! SecurityLog::installed() ? null : SecurityLog::step('alert.'.$pattern, $accountId === null ? null : ['type' => $kind, 'id' => $accountId], null, $organizationId,
                ['scope' => $scope, 'count' => $count, 'threshold' => $threshold, ...($pattern === self::ELEVATED_RIGHTS ? [] : ['minutes' => $minutes]), 'recipients' => count($contacts)], null, Actor::system()));
            foreach ($contacts as $address) {
                try {
                    Mail::to($address)->queue(new AlertMail($pattern, $scope, $minutes, $threshold, now()->toIso8601String(), $organizationId));
                } catch (Throwable $e) {
                    self::noticeFailed($pattern, $organizationId, $e);
                }
            }
        }));
    }

    /** Zustellung gescheitert: Eintrag ohne Adresse und ohne Fehlertext. @internal */
    public static function noticeFailed(string $pattern, ?string $organizationId, Throwable $e): void
    {
        self::guarded(function () use ($pattern, $organizationId, $e): void {
            Log::warning('eduksx.alerts.notice_failed', ['pattern' => $pattern, 'exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
            if (SecurityLog::installed()) {
                SecurityLog::step('alert.notice_failed', null, 'failed', $organizationId, ['pattern' => $pattern], null, Actor::system());
            }
        });
    }

    /** @return list<string> */
    private static function schoolContacts(string $organizationId): array
    {
        try {
            return self::addresses((array) (self::$school === null ? null : (self::$school)($organizationId)));
        } catch (Throwable $e) {
            Log::warning('eduksx.alerts.school_contact_failed', ['exception' => $e::class]);   // der Eintrag im Protokoll entsteht trotzdem

            return [];
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function addresses(array $values): array
    {
        $addresses = array_map(fn (mixed $value): string => is_string($value) ? Str::lower(trim($value)) : '', $values);

        return array_values(array_unique(array_filter($addresses, fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /**
     * Zählen und Melden halten nie einen Zugriff oder eine Anmeldung auf.
     *
     * @internal
     *
     * @param  Closure(): mixed  $step
     */
    public static function guarded(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            rescue(fn () => Log::warning('eduksx.alerts.failed', ['exception' => $e::class]), report: false);
        }
    }
}
