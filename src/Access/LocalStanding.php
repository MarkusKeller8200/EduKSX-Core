<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\ModeAccounts;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * Welche Konten nutzen lokale Zuweisungen, wenn das Modul an Ident angeschlossen ist (Architektur KONZEPT-ROLLEN §8h
 * MX5, MX7, MX8, MX10; docs/KONZEPT-ROLLEN.md E108; #442)? Lokale Rollen folgen der lokalen Anmeldung: Sie wirken nur
 * für Konten, die sich im geltenden Anmeldemodus lokal anmelden dürfen und nicht mit Ident verknüpft sind. Die Regeln
 * gelten auch dort, wo die Person gerade nicht handelt (MX14). Ohne Ident ändert sich nichts.
 *
 * @experimental
 */
final class LocalStanding
{
    /** So viele Tage gelten im Übergang die übrigen lokalen Zuweisungen weiter (MX7, MX9). */
    public const TRANSITION_DAYS = 30;

    /** Darf dieses Konto überhaupt lokale Zuweisungen nutzen? */
    public static function allows(string $account): bool
    {
        if (! AccessState::connected() || self::isEmergency($account)) {
            return true;
        }
        if (self::isLinked($account)) {
            return false;   // nur Grundrechte, gleich über welchen lokalen Weg angemeldet (MX5)
        }
        $mode = AuthMode::current();
        if ($mode === 'local') {
            return true;
        }
        $accounts = Federation::accounts();
        $user = self::account($account);

        return $mode === 'mixed' && $accounts instanceof ModeAccounts && $user !== null && ($accounts->isExternal($user) || AuthMode::returned($account));
    }

    /**
     * Darf das Konto diese Plattformrolle lokal nutzen? Fachliche Plattformrollen (FP1, FP2) nach {@see allows()}; alle
     * übrigen nur im Modus `local` und höchstens {@see TRANSITION_DAYS} Tage nach dem Anschluss an Ident, danach kommen
     * sie nur aus Ident. Ein Notfallkonto behält seine Rolle.
     */
    public static function allowsPlatformRole(string $account, string $role): bool
    {
        if (! AccessState::connected() || self::isEmergency($account)) {
            return true;
        }
        if (! self::allows($account)) {
            return false;
        }

        return in_array($role, PlatformAssignments::lightRoles(), true)
            || (AuthMode::current() === 'local' && self::inTransition(IdentTransitions::startedAt(AccessState::PLATFORM)));
    }

    /**
     * Wirken lokale Zuweisungen in dieser Organisation? In einer, die Ident führt, entstehen keine neuen; bestehende mit
     * besonderem Schutz (`$sharp`) wirken ab sofort nicht mehr, die übrigen höchstens {@see TRANSITION_DAYS} Tage und
     * nur, solange der Stand von Ident nicht veraltet ist (MX9).
     */
    public static function allowsOrganization(string $organizationId, bool $sharp): bool
    {
        if (! AccessState::connected() || ! IdentTransitions::concerns($organizationId)) {
            return true;
        }
        $started = IdentTransitions::ledSince($organizationId);

        return $started !== null && ! $sharp && self::inTransition($started) && ! AccessState::isStale(IdentTransitions::identOrganization($organizationId), AccessState::IDENT);
    }

    /**
     * Notfallkonto neben Ident (MX10)? Es wirkt nur mit seiner Plattformrolle, nie in einer Organisation; es vergibt,
     * bestätigt und überprüft nichts, und nur der lokale Stand sperrt es.
     */
    public static function isEmergency(string $account): bool
    {
        return AccessState::beside() && self::isEmergencyAccount($account);
    }

    /** Meldet das Modul das Konto als Notfallkonto, gleich ob Ident angeschlossen ist? */
    public static function isEmergencyAccount(string $account): bool
    {
        $accounts = Federation::accounts();
        $user = $accounts instanceof ModeAccounts ? self::account($account) : null;

        return $user !== null && $accounts->isEmergency($user);
    }

    /**
     * Keine neuen lokalen Zuweisungen, solange nach dem Zurückspielen einer Sicherung der Pflichtlauf offen ist (MX6).
     * Ausgenommen sind nur die Befehle auf dem Server.
     *
     * @throws AssignmentRefused
     */
    public static function assertNotPaused(): void
    {
        if (RestRegister::paused()) {
            throw new AssignmentRefused(['Nach dem Zurückspielen einer Sicherung lassen sich Zuweisungen erst nach dem Abgleich mit EduKSX-Ident wieder vergeben (MX6).'], StepReason::Paused);
        }
    }

    /** Trägt das Konto eine Kennung von Ident? Verknüpfungen mit Entra ID oder Google zählen nicht. */
    public static function isLinked(string $account): bool
    {
        return IdentAccounts::isLinked($account);
    }

    /**
     * Gilt das Konto für eine Prüfung ohne seine Sitzung als privilegiert (MX14 b)? Ein verknüpftes immer, weil das Modul
     * seine Rechte aus Ident nicht kennt; für Module, die beim Sperren oder Ändern fremder Konten strenger prüfen.
     */
    public static function countsAsPrivileged(string $account): bool
    {
        $accounts = Federation::accounts();
        $user = self::account($account);

        return (AccessState::connected() && self::isLinked($account)) || ($user !== null && $accounts !== null && $accounts->isPrivileged($user));
    }

    /**
     * Hat das Konto an lokalen Plattformrollen ausschliesslich fachliche (MX8)? Offene Anträge zählen mit. Für die
     * lokale Anmeldung Externer ({@see AuthMode::allowsLocal()}).
     */
    public static function onlyFunctionalRoles(string $account): bool
    {
        if (! AccessState::beside() || self::isLinked($account) || ! KnownTables::has(PlatformAssignments::TABLE)) {
            return false;
        }
        $roles = DB::table(PlatformAssignments::TABLE)->where('subject', $account)->whereNull(PlatformAssignments::TABLE.'.dormant_at')
            ->whereIn('state', [PlatformAssignments::REQUESTED, PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED])
            ->where('valid_until', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))->pluck('role')->all();

        return array_diff(array_map(strval(...), $roles), PlatformAssignments::lightRoles()) === [];
    }

    /**
     * Ist das ein externes Konto mit einer lokalen Rolle im Modus `mixed` (MX8)? Dafür gelten der zweite Faktor bei jeder
     * lokalen Anmeldung ({@see AuthMode::requiresSecondFactor()}) und höchstens 30 Minuten ohne Aktivität.
     */
    public static function externalWithRole(string $account): bool
    {
        if (! AccessState::enabled() || ! AccessState::beside() || AuthMode::current() !== 'mixed' || ! self::allows($account)) {
            return false;
        }
        foreach (['access_assignments', PlatformAssignments::TABLE] as $table) {
            if (KnownTables::has($table) && DB::table($table)->where('subject', $account)->where('state', Assignments::ACTIVE)->whereNull($table.'.dormant_at')->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kennungen, unter denen dieselbe Person im Sperrstand stehen kann: die angegebene, das Konto im Modul und alle
     * Kennungen aus Ident (MX13).
     *
     * @return non-empty-list<string>
     */
    public static function references(string $id): array
    {
        // hängt an der Verknüpfung, nicht am Anschluss: Sperren unter der Kennung aus Ident gelten auch danach
        $known = IdentAccounts::of($id);

        return array_values(array_unique([$id, $known['account'], ...$known['subjects'], ...IdentAccounts::possible($id)]));
    }

    private static function inTransition(?CarbonImmutable $started): bool
    {
        return $started !== null && CarbonImmutable::now('UTC')->lessThan($started->addDays(self::TRANSITION_DAYS));   // ohne Beginn: nein
    }

    private static function account(string $account): ?Authenticatable
    {
        return $account === '' ? null : Federation::accounts()?->find($account);
    }
}
