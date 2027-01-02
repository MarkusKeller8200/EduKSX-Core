<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\EmergencyGrants;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\IdentAccounts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rang eines Kontos für Sperren, Entsperren und Zurücksetzen (KONZEPT-ANMELDUNG ZF8, #554): Es zählt nicht mehr, wer mehr
 * Rechte hat, sondern wie geschützt das Konto ist. Das Modul vergleicht damit in {@see ManagedAccounts::compareRights()}:
 *
 *     return AccountRank::of($actor->id, $actor->rights()) <=> AccountRank::of($accountId, $rightsOfLast7Days);
 *
 * Der Core rechnet mit, was er selbst führt: Zuweisungen und Plattformrollen der letzten 7 Tage über alle Organisationen,
 * auch ruhende, gesperrte, beantragte und künftige, dazu offene und eben beendete Rollenanträge. Rechte, die nur das Modul
 * kennt, nennt es als `$rights`. Ein Modul darf höher einstufen, nie tiefer.
 *
 * @experimental
 */
final class AccountRank
{
    /** Kein privilegiertes Recht. */
    public const NORMAL = 1;

    /** Geschützt: privilegiertes, besonders schützenswertes oder erhöht geschütztes Recht oder ein Kontrollrecht. */
    public const PROTECTED = 2;

    /** Verwaltung: Recht der Konto- oder Rechteverwaltung, auch als genehmigende Stelle. */
    public const MANAGEMENT = 3;

    /** Plattformrollen und Notfallkonten. */
    public const PLATFORM = 4;

    /** So lange zählt ein höherer Rang nach. */
    public const DAYS = 7;

    /** Rechte der Rechteverwaltung, die nur zeigen oder kontrollieren; alle anderen `access.*` ändern Rechte. */
    private const CONTROL = [
        AccessAdministration::ROLES_READ, AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::MAPPINGS_READ, AccessAdministration::MATRIX_EXPORT,
        AccessAdministration::INSPECTOR_USE, AccessAdministration::AUDIT_READ, AccessAdministration::AUDIT_EXPORT, AccessAdministration::AUDIT_HOLD,
        AccessAdministration::EMERGENCY_REVIEW,
    ];

    /**
     * Höchster Rang des Kontos in den letzten 7 Tagen. Kommen Rechte aus Ident, die hier niemand kennt, mindestens 3.
     *
     * @param  iterable<string>  $rights  Rechte (Manifest), die das Konto nach dem Modul hat oder in den letzten 7 Tagen hatte
     */
    public static function of(string $accountId, iterable $rights = []): int
    {
        if ($accountId === '' || LocalStanding::isEmergencyAccount($accountId) || self::onPlatform($accountId)) {
            return self::PLATFORM;
        }
        $rank = max(self::ofRights($rights), self::ofRights(Abilities::forRoles(self::requestedRoles($accountId))), self::fromIdent($accountId) ? self::MANAGEMENT : self::NORMAL);
        foreach (self::assignments($accountId) as $held) {
            $rank = max($rank, $held['sensitive'] ? self::PROTECTED : self::NORMAL, self::ofDefinitions($held['abilities']), self::ofRoles($held['roles']));
        }

        return $rank;
    }

    /**
     * Rang aus Rechten des Manifests; ein unbekanntes Recht zählt als geschützt.
     *
     * @param  iterable<string>  $rights
     */
    public static function ofRights(iterable $rights): int
    {
        $manifest = (array) config('eduksx.access', []);
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        $rank = self::NORMAL;
        foreach ($rights as $right) {
            $rank = max($rank, self::ofDefinitions([$right => is_array($defined[$right] ?? null) ? $defined[$right] : ['protection' => 'unknown']]));
        }

        return $rank;
    }

    /**
     * Organisationen, in denen das Konto nach den Zuweisungen des Core in den letzten 7 Tagen Rechte hatte, bekommt oder beantragt hat.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function organizations(string $accountId): array
    {
        return array_values(array_unique(array_column(self::assignments($accountId), 'organization')));
    }

    /**
     * Rechte, die für sich allein Rang 3 ergeben.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function managementRights(): array
    {
        return [...AccountRights::MANAGEMENT, ...AccountRights::RIGHTS, ...array_values(array_diff(AccessAdministration::RIGHTS, self::CONTROL))];
    }

    /** @param  array<string, array<array-key, mixed>>  $abilities  Name → Definition im Manifest */
    private static function ofDefinitions(array $abilities): int
    {
        $manifest = ['abilities' => $abilities];
        $rank = self::NORMAL;
        foreach ($abilities as $name => $definition) {
            $rank = max($rank, match (true) {
                ($definition['context'] ?? null) === 'platform' => self::PLATFORM,
                str_starts_with($name, 'accounts.') => self::MANAGEMENT,
                str_starts_with($name, 'access.') => in_array($name, self::CONTROL, true) ? self::PROTECTED : self::MANAGEMENT,
                ($definition['protection'] ?? $definition['class'] ?? (isset($definition['scope_action']) ? 'normal' : 'system')) !== 'normal', ($definition['approval'] ?? false) === true, ($definition['scope_action'] ?? null) === 'admin',
                AccessManifest::sensitive($manifest, $name), AccessManifest::elevated($manifest, $name) => self::PROTECTED,
                default => self::NORMAL,
            });
        }

        return $rank;
    }

    /** @param  list<string>  $roles  Funktionsrollen: ihre Rechte in der Rechteverwaltung und an Servicekonten */
    private static function ofRoles(array $roles): int
    {
        $rank = self::NORMAL;
        foreach ($roles as $role) {
            $rights = AccessAdministration::rights($role);
            $rank = max($rank, match (true) {
                array_diff($rights, self::CONTROL) !== [], in_array($role, [Assignments::ORG_ADMIN, AccessAdministration::SERVICE_ACCOUNT_MANAGER, AccessAdministration::SERVICE_ACCOUNT_APPROVER], true) => self::MANAGEMENT,
                $rights !== [] => self::PROTECTED,
                default => self::NORMAL,
            });
        }

        return $rank;
    }

    /** @return list<array{organization: string, roles: list<string>, sensitive: bool, abilities: array<string, array<array-key, mixed>>}> */
    private static function assignments(string $accountId): array
    {
        return Assignments::heldSince(LocalStanding::references($accountId), self::since());
    }

    /** Plattformrolle oder Notfallzugriff in den letzten 7 Tagen, auch beantragt, gesperrt oder ruhend. */
    private static function onPlatform(string $accountId): bool
    {
        $since = self::since()->format('Y-m-d H:i:s');
        $of = fn (string $table): Builder => DB::table($table)->whereIn(DB::raw('lower(subject)'), array_map(strtolower(...), LocalStanding::references($accountId)))
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $since));

        return (KnownTables::has(PlatformAssignments::TABLE) && $of(PlatformAssignments::TABLE)->where('state', '<>', PlatformAssignments::REJECTED)->where('valid_until', '>=', $since)->exists())
            || (KnownTables::has(EmergencyGrants::TABLE) && $of(EmergencyGrants::TABLE)->exists());
    }

    /**
     * Rollen aus Anträgen des Moduls ({@see RoleRequests}): offene und solche, die in den letzten 7 Tagen entschieden wurden, samt der bisherigen Rolle.
     *
     * @return list<string>
     */
    private static function requestedRoles(string $accountId): array
    {
        $table = (new RoleRequest)->getTable();
        // ein Modul kann unter diesem Namen eine eigene Tabelle haben, z. B. Glossary für Bewerbungen (#616)
        if (! KnownTables::has($table) || ! Schema::hasColumns($table, ['target_user_id', 'requested_role', 'previous_role', 'status', 'decided_at'])) {
            return [];
        }
        $roles = [];
        $rows = DB::table($table)->whereRaw('lower(cast(target_user_id as text)) = ?', [strtolower($accountId)])   // im Modul auch eine UUID (#696)
            ->where(fn (Builder $q) => $q->where('status', 'pending')->orWhere(fn (Builder $q) => $q->where('status', 'approved')->where('decided_at', '>=', self::since()->format('Y-m-d H:i:s'))))
            ->get(['requested_role', 'previous_role']);
        foreach ($rows as $row) {
            array_push($roles, (string) $row->requested_role, (string) $row->previous_role);
        }

        return $roles;
    }

    /**
     * Hat oder hatte das Konto in den letzten 7 Tagen Rechte aus Ident? Sie stehen im Token der Person, nicht hier; darum
     * gilt ihr Stand als unbekannt (ZF8, MX14 b).
     */
    private static function fromIdent(string $accountId): bool
    {
        $since = self::since()->format('Y-m-d H:i:s');
        $recent = AccessState::connected() || (KnownTables::has('access_states') && DB::table('access_states')->where('source', AccessState::IDENT)->where('synced_at', '>=', $since)->exists());
        if (! $recent) {
            return false;
        }

        $issuer = IdentAccounts::issuer();   // null: Anbieter entfernt oder ungültig; dann zählt jede Verknüpfung, die zu keinem anderen gehört

        return LocalStanding::isLinked($accountId) || IdentAccounts::misconfigured() || IdentAccounts::possible($accountId) !== [] || (KnownTables::has('identity_link_blocks')
            && DB::table('identity_link_blocks')->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->when($issuer !== null, fn (Builder $q) => $q->where('issuer', $issuer))->where('blocked_at', '>=', $since)->exists());
    }

    private static function since(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(self::DAYS);
    }
}
