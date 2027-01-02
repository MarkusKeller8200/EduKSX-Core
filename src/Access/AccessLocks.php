<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rollen und Konten im lokalen Betrieb sofort sperren und kontrolliert entsperren (docs/KONZEPT-ROLLEN.md
 * «Lebenszyklus einer Rolle», R37; Etappe 2b, #156). Einzelne Zuweisungen sperrt {@see Assignments}.
 *
 *     AccessLocks::suspendRole($organizationId, 'pedagogy.teacher', $wer);   // auch alle Rollen darunter
 *     AccessLocks::resumeRole($organizationId, 'pedagogy.teacher', $zweitePerson);
 *     AccessLocks::suspendAccount($organizationId, $konto, $wer);            // nichts gilt mehr für das Konto
 *     AccessLocks::resumeAccount($organizationId, $konto, $zweitePerson);
 *
 * Regeln:
 *
 * - Die Sperre steht sofort im lokalen Sperrstand ({@see AccessState}) und wirkt auf laufende Sitzungen. Zuweisungen
 *   bleiben unverändert gespeichert; mit dem Entsperren gelten sie wieder. Ausnahme: Eine Zusatzrolle ({@see SupplementaryRoles})
 *   endet, sobald ihre Grundzuweisung nicht mehr gilt (E133).
 * - Eine gesperrte Rolle sperrt auch die Rollen darunter. Zuweisungen an unabhängige Rollen bleiben wirksam.
 * - `org_admin` und die Einträge darüber lassen sich nicht als Rolle sperren (F26): Sonst sperrt sich die
 *   Organisation aus. Einzelne Zuweisungen und Konten von Organisations-Admins lassen sich sperren (E69).
 * - Rolle sperren und entsperren verlangt `access.roles.suspend`, Konto sperren und entsperren
 *   `access.assignments.suspend` (F27), je für die ganze Organisation ({@see GrantAuthority}).
 * - Entsperren darf nie, wer selbst davon profitiert: beim Konto die Person selbst, bei der Rolle wer eine Zuweisung
 *   an diese Rolle oder eine Rolle darunter hat (R32, R37). Hat die Organisation keinen wirksamen Organisations-Admin mehr,
 *   entsperrt das Schulpräsidium das Konto eines Organisations-Admins (E72).
 * - Trifft die Kontosperre den letzten wirksamen Organisations-Admin, wird das gemeldet
 *   ({@see LastOrgAdminSuspended}, E69).
 * - Jeder Schritt steht im Sicherheitsprotokoll: Schritt und Rolle bzw. Konto. Ohne eingerichtetes Protokoll
 *   ändert der Baustein nichts (E33).
 * - Rechte der Rechteverwaltung aus einer Delegation zählen nicht ({@see GrantAuthority}).
 *
 * Nur im lokalen Betrieb; mit Ident führt Ident die Sperren. Eigene Rollen einer Organisation ({@see CustomRoles}) lassen sich
 * ebenso sperren und folgen der Sperre ihrer Elternkette.
 *
 * @experimental
 */
final class AccessLocks
{
    /**
     * Rolle sofort sperren: Zuweisungen an sie und an die Rollen darunter gelten nicht mehr.
     *
     * @throws AccessLockRefused
     */
    public static function suspendRole(string $organizationId, string $role, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        if (in_array($role, [Assignments::ORG_ADMIN, ...RoleCatalog::ancestors(Assignments::ORG_ADMIN)], true)) {
            throw new AccessLockRefused(['Diese Rolle lässt sich nicht als Ganzes sperren: Die Organisation hätte keinen Organisations-Admin mehr. Bitte einzelne Zuweisungen oder Konten sperren.']);
        }
        DB::transaction(function () use ($organizationId, $role, $by): void {
            // zuerst das Recht: Ohne Befugnis erfährt niemand, welche eigenen Rollen die Organisation führt
            self::authorize($organizationId, $by, AccessAdministration::ROLES_SUSPEND);
            if ((! RoleCatalog::has($role) && ! CustomRoles::has($organizationId, $role)) || $role === RoleCatalog::ROOT) {
                throw new AccessLockRefused(['Diese Rolle gibt es weder im Katalog noch als eigene Rolle der Organisation.']);
            }
            if (AccessState::isBlocked($organizationId, AccessState::ROLE, $role, AccessState::LOCAL)) {
                throw new AccessLockRefused(['Die Rolle ist bereits gesperrt.']);
            }
            AccessState::record($organizationId, AccessState::ROLE, 'locked', $role);
            self::log('access.role.suspended', $organizationId, ['role' => $role], $by);
            Assignments::endUnsupported($organizationId, null, $by);
        });
    }

    /**
     * Sperre einer Rolle aufheben. Rollen darunter, die eigens gesperrt sind, bleiben gesperrt.
     *
     * @throws AccessLockRefused
     */
    public static function resumeRole(string $organizationId, string $role, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $role, $by): void {
            // zuerst das Recht: Ohne Befugnis erfährt niemand, ob eine Rolle gesperrt ist
            self::authorize($organizationId, $by, AccessAdministration::ROLES_SUSPEND);
            if (! AccessState::isBlocked($organizationId, AccessState::ROLE, $role, AccessState::LOCAL)) {
                throw new AccessLockRefused(['Die Rolle ist nicht gesperrt.']);
            }
            foreach (Assignments::rolesOf($organizationId, $by) as $own) {
                if (in_array($role, CustomRoles::sources($organizationId, $own), true)) {
                    throw new AccessLockRefused(['Wer selbst eine Zuweisung an diese Rolle oder eine Rolle darunter hat, hebt die Sperre nicht auf (R32, R37).']);
                }
            }
            AccessState::record($organizationId, AccessState::ROLE, 'unlocked', $role);
            self::log('access.role.resumed', $organizationId, ['role' => $role], $by);
        });
    }

    /**
     * Wirkungsanzeige vor dem Aufheben einer Rollensperre (R37, «Lebenszyklus einer Rolle»): Rollen darunter, die
     * mit der Sperre wieder gelten, Rollen darunter, die eigens gesperrt bleiben, und die Anzahl offener Zuweisungen,
     * die wieder wirksam werden können. Verlangt dasselbe Recht wie das Aufheben und steht im Protokoll.
     *
     * @return array{roles: list<string>, still_locked: list<string>, assignments: int}
     *
     * @throws AccessLockRefused
     */
    public static function resumeImpact(string $organizationId, string $role, string $by): array
    {
        $organizationId = self::prepare($organizationId, $by);
        self::authorize($organizationId, $by, AccessAdministration::ROLES_SUSPEND);
        if (! AccessState::isBlocked($organizationId, AccessState::ROLE, $role, AccessState::LOCAL)) {
            throw new AccessLockRefused(['Die Rolle ist nicht gesperrt.']);
        }
        $below = CustomRole::descendants($role, CustomRoles::parents($organizationId));
        foreach (array_keys(RoleCatalog::parents()) as $key) {
            if (in_array($role, RoleCatalog::ancestors($key), true)) {
                $below[] = $key;
            }
        }
        sort($below);
        $impact = ['roles' => [], 'still_locked' => [], 'assignments' => 0];
        foreach (array_slice(CustomRoles::sources($organizationId, $role), 1) as $above) {
            if (AccessState::isBlocked($organizationId, AccessState::ROLE, $above, AccessState::LOCAL)) {
                // eine Rolle darüber bleibt gesperrt: Das Aufheben ändert an der Wirkung nichts
                return [...$impact, 'still_locked' => [$role, ...$below]];
            }
        }
        $impact['assignments'] = Assignments::openFor($organizationId, $role);
        foreach ($below as $key) {
            // gilt wieder, wenn zwischen ihr und der Rolle keine weitere Sperre liegt
            $locked = false;
            foreach (CustomRoles::sources($organizationId, $key) as $source) {
                if ($source === $role) {
                    break;
                }
                $locked = $locked || AccessState::isBlocked($organizationId, AccessState::ROLE, $source, AccessState::LOCAL);
            }
            if ($locked) {
                $impact['still_locked'][] = $key;
            } else {
                $impact['roles'][] = $key;
                $impact['assignments'] += Assignments::openFor($organizationId, $key);
            }
        }
        self::log('access.role.resume_previewed', $organizationId, ['role' => $role], $by);

        return $impact;
    }

    /**
     * Konto in dieser Organisation sofort sperren: Keine seiner Zuweisungen gilt mehr, und es kann nichts vergeben.
     *
     * @throws AccessLockRefused
     */
    public static function suspendAccount(string $organizationId, string $subject, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by, $subject);
        $last = DB::transaction(function () use ($organizationId, $subject, $by): ?string {
            self::authorize($organizationId, $by, AccessAdministration::ASSIGNMENTS_SUSPEND);
            if (AccessState::isLockedHere($organizationId, AccessState::ACCOUNT, $subject)) {
                throw new AccessLockRefused(['Das Konto ist bereits gesperrt.']);
            }
            $last = null;
            foreach (Assignments::effective($organizationId, $subject) as $id => $assignment) {
                if ($assignment->functionRole === Assignments::ORG_ADMIN && Assignments::others($organizationId, $id, [Assignments::ORG_ADMIN]) === 0) {
                    $last = $id;
                }
            }
            AccessState::record($organizationId, AccessState::ACCOUNT, 'locked', $subject);
            self::log('access.account.suspended', $organizationId, ['account' => $subject], $by);
            Assignments::endUnsupported($organizationId, $subject, $by);
            if ($last !== null) {
                self::log('access.assignment.last_admin_suspended', $organizationId, ['assignment_id' => $last], null);
            }

            return $last;
        });
        if ($last !== null) {
            LastOrgAdminSuspended::dispatch($organizationId, $last);
        }
    }

    /**
     * Sperre eines Kontos aufheben: nie durch die Person selbst und nur mit `access.assignments.suspend`. Den einzigen
     * Organisations-Admin entsperrt das Schulpräsidium auf seiner Seite (E72, {@see resumeAdminAsAuthority()}); als letzter
     * Weg bleibt der Befehl `eduksx:admin-entsperren`.
     *
     * @throws AccessLockRefused
     */
    public static function resumeAccount(string $organizationId, string $subject, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by, $subject);
        if ($by === $subject) {
            throw new AccessLockRefused(['Die eigene Sperre hebt niemand selbst auf (R32, R37).']);
        }
        DB::transaction(function () use ($organizationId, $subject, $by): void {
            // zuerst das Recht: Ohne Befugnis erfährt niemand, ob ein Konto gesperrt ist
            self::authorize($organizationId, $by, AccessAdministration::ASSIGNMENTS_SUSPEND);
            if (! AccessState::isLockedHere($organizationId, AccessState::ACCOUNT, $subject, true)) {
                throw new AccessLockRefused([AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $subject)
                    ? 'EduKSX-Ident sperrt das Konto; nur dort lässt sich die Sperre aufheben (MX13).' : 'Das Konto ist nicht gesperrt.']);
            }
            if (IdentTransitions::awaitsReconciliation($organizationId)) {
                throw new AccessLockRefused(['Die Schule hat ihre Konten noch nicht mit der Personalliste abgeglichen. Bis dahin bleibt jedes Konto gesperrt (AU4).']);
            }
            AccessState::record($organizationId, AccessState::ACCOUNT, 'unlocked', $subject);
            self::log('access.account.resumed', $organizationId, ['account' => $subject], $by);
        });
    }

    /**
     * Den Organisations-Admin als Schulpräsidium entsperren (E72, F71 a, F130; #422), für das Formular mit neutraler Antwort:
     * nur wenn die Organisation keinen wirksamen Organisations-Admin mehr hat und das Konto hier gesperrt ist. Anders als
     * {@see resumeAccount()} zählt ein eigenes Recht zum Entsperren nicht: Andere Konten öffnet dieser Weg nie.
     *
     * @internal für die Seite «Schulpräsidium»; den frischen zweiten Faktor prüft sie
     *
     * @return bool false: nicht zulässig oder nichts zu entsperren; wer fragt, erfährt den Unterschied nicht
     */
    public static function resumeAdminAsAuthority(string $organizationId, string $subject, string $by): bool
    {
        $organizationId = self::prepare($organizationId, $by, $subject);

        return $by !== $subject && DB::transaction(function () use ($organizationId, $subject, $by): bool {
            if (! self::presidentFor($organizationId, $subject, $by) || ! AccessState::isLockedHere($organizationId, AccessState::ACCOUNT, $subject, true)) {
                return false;
            }
            AccessState::record($organizationId, AccessState::ACCOUNT, 'unlocked', $subject);
            self::log('access.account.resumed', $organizationId, ['account' => $subject, 'authority' => true], $by);

            return true;
        });
    }

    /** Hat die Kennung eines Kontos die richtige Form? Sagt nichts darüber, ob es das Konto gibt. */
    public static function validAccount(string $account): bool
    {
        return $account !== '' && $account !== 'system' && strlen($account) <= 255 && preg_match('/[@\s]/', $account) !== 1
            && (! Str::isUuid($account) || $account === strtolower($account));
    }

    /**
     * Modul für diese Organisation deaktivieren (R28): Ab sofort verweigert die Zugriffsprüfung jeden Zugriff der
     * Organisation auf das Modul, auch mit einem schon ausgestellten Claim. Zuweisungen, Zuordnung und eigene Rollen
     * bleiben unverändert; die Rechteverwaltung selbst bleibt erreichbar, damit sich die Sperre aufheben lässt.
     *
     * @throws AccessLockRefused
     */
    public static function suspendModule(string $organizationId, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $by): void {
            self::authorize($organizationId, $by, AccessAdministration::ROLES_SUSPEND);
            if (AccessState::isBlocked($organizationId, AccessState::MODULE, Module::key(), AccessState::LOCAL)) {
                throw new AccessLockRefused(['Das Modul ist für diese Organisation bereits deaktiviert.']);
            }
            AccessState::record($organizationId, AccessState::MODULE, 'locked', Module::key());
            self::log('access.module.suspended', $organizationId, ['module' => Module::key()], $by);
        });
    }

    /**
     * Modul für diese Organisation wieder aktivieren: Es gilt wieder, was Zuweisungen, Zuordnung und freigegebener
     * Stand des Manifests jetzt hergeben; in der Zwischenzeit gesetzte Sperren und Entzüge bleiben (R39).
     *
     * @throws AccessLockRefused
     */
    public static function resumeModule(string $organizationId, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $by): void {
            self::authorize($organizationId, $by, AccessAdministration::ROLES_SUSPEND);
            if (! AccessState::isBlocked($organizationId, AccessState::MODULE, Module::key(), AccessState::LOCAL)) {
                throw new AccessLockRefused(['Das Modul ist für diese Organisation nicht deaktiviert.']);
            }
            AccessState::record($organizationId, AccessState::MODULE, 'unlocked', Module::key());
            self::log('access.module.resumed', $organizationId, ['module' => Module::key()], $by);
        });
    }

    /** Ist das Modul für diese Organisation deaktiviert? */
    public static function moduleBlocked(string $organizationId): bool
    {
        return AccessState::isBlocked(strtolower($organizationId), AccessState::MODULE, Module::key());
    }

    /** Ist genau diese Rolle in dieser Organisation gesperrt (nicht nur eine Rolle darüber)? */
    public static function lockedItself(string $organizationId, string $role): bool
    {
        return AccessState::isBlocked(strtolower($organizationId), AccessState::ROLE, $role, AccessState::LOCAL);
    }

    /** Ist die Rolle selbst oder eine Rolle darüber in dieser Organisation gesperrt? */
    public static function roleBlocked(string $organizationId, string $role): bool
    {
        foreach (CustomRoles::sources($organizationId, $role) as $key) {
            if (AccessState::isBlocked($organizationId, AccessState::ROLE, $key, AccessState::LOCAL)) {
                return true;
            }
        }

        return false;
    }

    /** @throws AccessLockRefused */
    private static function prepare(string $organizationId, string $by, ?string $subject = null): string
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Sperren: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; sonst führt Ident die Sperren.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Sperren: Das Sicherheitsprotokoll ist nicht eingerichtet (php artisan vendor:publish --tag=eduksx-security-migrations); ohne Protokoll ändert der Baustein nichts (E33).');
        }
        foreach ($subject === null ? [$by] : [$by, $subject] as $account) {
            if (! self::validAccount($account)) {
                throw new AccessLockRefused(['Ein Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
            }
        }
        if (! Str::isUuid($organizationId)) {
            throw new AccessLockRefused(['Die Organisation fehlt.']);
        }

        return strtolower($organizationId);
    }

    /**
     * Hat das handelnde Konto das Recht für die ganze Organisation (R26)?
     *
     * @throws AccessLockRefused
     */
    private static function authorize(string $organizationId, string $by, string $right): void
    {
        if (GrantAuthority::problems($right, Assignments::own($organizationId, $by), self::whole($organizationId, $by), Module::key()) !== []) {
            throw new AccessLockRefused(['Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).']);
        }
    }

    /** Das Schulpräsidium entsperrt das Konto eines Organisations-Admins, wenn die Organisation sonst keinen wirksamen hat (E72); nie aus einer Delegation. */
    private static function presidentFor(string $organizationId, string $subject, string $by): bool
    {
        if (! in_array(Assignments::ORG_ADMIN, Assignments::rolesOf($organizationId, $subject), true)
            || Assignments::others($organizationId, '', [Assignments::ORG_ADMIN]) > 0) {
            return false;
        }
        foreach (Assignments::own($organizationId, $by) as $own) {
            if ($own->functionRole === Assignments::PRESIDENT && $own->delegatedFrom === null && GrantAuthority::covers($own, self::whole($organizationId, $by), Module::key())) {
                return true;
            }
        }

        return false;
    }

    /** Gedachtes Ziel «ganze Organisation»: Nur Zuweisungen ohne engeren Geltungsbereich decken es ab. */
    private static function whole(string $organizationId, string $subject): Assignment
    {
        return new Assignment(Assignment::PERSON, $subject, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
    }

    /** @param  array<string, string|bool>  $details */
    private static function log(string $action, string $organizationId, array $details, ?string $by): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        if ($by === null) {
            SecurityLog::record($action, $organizationId, $details, null, Actor::system());

            return;
        }
        SecurityLog::record($action, $organizationId, [...$details, ...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null,
            new Actor('user', Str::isUuid($by) ? $by : null));
    }
}
