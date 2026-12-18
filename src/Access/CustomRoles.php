<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Eigene Rollen einer Schule anlegen, umbenennen und archivieren (docs/KONZEPT-ROLLEN.md «Anpassung durch die
 * Schule»; R4, R20, R24; Etappe 2c, #157). Die Regeln selbst stehen in {@see CustomRole}.
 *
 *     CustomRoles::create($organizationId, 'org.pedagogy.cycle3_head', 'pedagogy.teacher', 'Stufenleitung Zyklus 3', $wer);
 *     CustomRoles::rename($organizationId, 'org.pedagogy.cycle3_head', 'Leitung Zyklus 3', $wer);
 *     CustomRoles::impact($organizationId, 'org.pedagogy.cycle3_head');   // was hängt an der Rolle?
 *     CustomRoles::archive($organizationId, 'org.pedagogy.cycle3_head', $wer);
 *
 * Regeln:
 *
 * - Anlegen verlangt `access.roles.create`, umbenennen `access.roles.update`, archivieren `access.roles.archive`,
 *   je für die ganze Organisation ({@see GrantAuthority}).
 * - Eine eigene Rolle gibt für sich keine Rechte. Sie erbt die vererbbaren Rechte ihrer Elternkette; eigene
 *   Modulrollen erhält sie nur über eine veröffentlichte Zuordnung ({@see RoleMappings}) mit deren Freigaben.
 * - Rechte der Rechteverwaltung erbt sie nie (F18).
 * - Archiviert wird nur, was nichts mehr trägt: keine offene Zuweisung, keine abgeleitete Rolle, kein Eintrag in
 *   der veröffentlichten Zuordnung (R24). Ein Schlüssel wird danach nie neu vergeben.
 * - Die Elternrolle ändert sich nicht mehr; wer eine andere Ableitung braucht, legt eine neue Rolle an.
 * - Jeder Schritt steht im Sicherheitsprotokoll, nur mit dem Schlüssel der Rolle. Ohne eingerichtetes Protokoll
 *   ändert der Baustein nichts (E33).
 *
 * Nur im lokalen Betrieb und nur, wenn `eduksx.access_mappings.enabled` gesetzt ist; mit Ident führt Ident die
 * eigenen Rollen (E24).
 *
 * @experimental
 */
final class CustomRoles
{
    private const TABLE = 'access_custom_roles';

    private const NOT_ALLOWED = 'Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).';

    /** Führt der Core die eigenen Rollen selbst (lokaler Betrieb, eingeschaltet)? */
    public static function enabled(): bool
    {
        return RoleMappings::enabled();
    }

    /**
     * Eigene Rolle anlegen. Sie gilt sofort, gibt aber erst über ihre Elternkette und eine Zuordnung Rechte.
     *
     * @throws CustomRoleRefused
     */
    public static function create(string $organizationId, string $key, string $parent, string $name, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $key, $parent, $name, $by): void {
            AccessState::hold($organizationId);
            self::authorize($organizationId, $by, AccessAdministration::ROLES_CREATE);
            if (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('key', $key)->exists()) {
                throw new CustomRoleRefused(['Diesen Schlüssel gibt es bereits; auch der Schlüssel einer archivierten Rolle wird nicht neu vergeben.']);
            }
            $problems = CustomRole::problems($key, $parent, $name, self::parents($organizationId));
            if ($problems !== []) {
                throw new CustomRoleRefused($problems);
            }
            if (AccessLocks::roleBlocked($organizationId, $parent)) {
                throw new CustomRoleRefused(['Die Elternrolle ist gesperrt (R37).']);
            }
            $now = self::now();
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'key' => $key, 'parent' => $parent, 'name' => $name,
                'created_at' => $now, 'created_by_id' => $by, 'updated_at' => $now, 'updated_by_id' => $by,
            ]);
            self::log('access.role.created', $organizationId, ['role' => $key, 'parent' => $parent], $by);
        });
    }

    /**
     * Anzeigenamen ändern. Der Schlüssel und die Elternrolle bleiben.
     *
     * @throws CustomRoleRefused
     */
    public static function rename(string $organizationId, string $key, string $name, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $key, $name, $by): void {
            AccessState::hold($organizationId);
            self::authorize($organizationId, $by, AccessAdministration::ROLES_UPDATE);
            $row = self::active($organizationId, $key);
            if (CustomRole::problems($key, (string) $row->parent, $name, self::parents($organizationId)) !== []) {
                throw new CustomRoleRefused(['Der Anzeigename fehlt, ist länger als 100 Zeichen oder enthält unzulässige Zeichen.']);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'name' => $name, 'updated_at' => self::now(), 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log('access.role.renamed', $organizationId, ['role' => $key], $by);
        });
    }

    /**
     * Rolle archivieren: nur, wenn nichts mehr an ihr hängt ({@see impact()}).
     *
     * @throws CustomRoleRefused
     */
    public static function archive(string $organizationId, string $key, string $by): void
    {
        $organizationId = self::prepare($organizationId, $by);
        DB::transaction(function () use ($organizationId, $key, $by): void {
            AccessState::hold($organizationId);
            self::authorize($organizationId, $by, AccessAdministration::ROLES_ARCHIVE);
            $row = self::active($organizationId, $key);
            $impact = self::impact($organizationId, $key);
            if ($impact['roles'] !== [] || $impact['assignments'] > 0 || $impact['mapped']) {
                throw new CustomRoleRefused(['An der Rolle hängen noch abgeleitete Rollen, offene Zuweisungen oder ein Eintrag in der veröffentlichten Zuordnung; zuerst diese ablösen (R24).']);
            }
            $now = self::now();
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'archived_at' => $now, 'archived_by_id' => $by, 'updated_at' => $now, 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log('access.role.archived', $organizationId, ['role' => $key], $by);
        });
    }

    /**
     * Wirkungsanzeige vor dem Archivieren (R24): abgeleitete Rollen, Anzahl offener Zuweisungen (beantragt, aktiv
     * oder gesperrt) und ob die veröffentlichte Zuordnung die Rolle nennt. Ohne Rechteprüfung: Wer fragen darf,
     * prüft das Modul (`access.roles.read`).
     *
     * @return array{roles: list<string>, assignments: int, mapped: bool}
     */
    public static function impact(string $organizationId, string $key): array
    {
        $organizationId = strtolower($organizationId);

        return [
            'roles' => CustomRole::descendants($key, self::parents($organizationId)),
            'assignments' => Assignments::openFor($organizationId, $key),
            'mapped' => array_key_exists($key, RoleMappings::current($organizationId)),
        ];
    }

    /**
     * Eigene, nicht archivierte Rollen der Organisation: Schlüssel → Elternrolle. Leer, wenn der Core sie nicht führt.
     *
     * @return array<string, string>
     */
    public static function parents(string $organizationId): array
    {
        if (! self::enabled()) {
            return [];
        }
        $parents = [];
        foreach (DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->whereNull('archived_at')->orderBy('key')->get(['key', 'parent']) as $row) {
            $parents[(string) $row->key] = (string) $row->parent;
        }

        return $parents;
    }

    /** Führt die Organisation diese eigene Rolle, nicht archiviert? */
    public static function has(string $organizationId, string $key): bool
    {
        return array_key_exists($key, self::parents($organizationId));
    }

    /**
     * Die Rolle und ihre Elternkette in dieser Organisation ({@see CustomRole::sources()}); für Grundrollen ohne Abfrage.
     *
     * @return list<string>
     */
    public static function sources(string $organizationId, string $role): array
    {
        return CustomRole::sources($role, RoleCatalog::isCustomKey($role) ? self::parents($organizationId) : []);
    }

    /**
     * Alle eigenen Rollen der Organisation, auch archivierte, für die Rechteverwaltung des Moduls. Ohne
     * Rechteprüfung: Wer fragen darf, prüft das Modul (`access.roles.read`).
     *
     * @return list<array{key: string, parent: string, name: string, archived: bool}>
     */
    public static function all(string $organizationId): array
    {
        if (! self::enabled()) {
            return [];
        }
        $roles = [];
        foreach (DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->orderBy('key')->get() as $row) {
            $roles[] = ['key' => (string) $row->key, 'parent' => (string) $row->parent, 'name' => (string) $row->name, 'archived' => $row->archived_at !== null];
        }

        return $roles;
    }

    /** @throws CustomRoleRefused */
    private static function active(string $organizationId, string $key): stdClass
    {
        $row = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('key', $key)->whereNull('archived_at')->lockForUpdate()->first();
        if ($row === null) {
            throw new CustomRoleRefused(['Diese eigene Rolle gibt es nicht oder sie ist archiviert.']);
        }

        return $row;
    }

    /** @throws CustomRoleRefused */
    private static function prepare(string $organizationId, string $by): string
    {
        if (! self::enabled()) {
            throw new LogicException('Eigene Rollen: nur im lokalen Betrieb mit `eduksx.access_mappings.enabled`; mit Ident führt Ident die eigenen Rollen.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Eigene Rollen: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll ändert der Baustein nichts (E33).');
        }
        if ($by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new CustomRoleRefused(['Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        if (! Str::isUuid($organizationId)) {
            throw new CustomRoleRefused(['Die Organisation fehlt.']);
        }

        return strtolower($organizationId);
    }

    /** @throws CustomRoleRefused */
    private static function authorize(string $organizationId, string $by, string $right): void
    {
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        if (GrantAuthority::problems($right, Assignments::effective($organizationId, $by), $whole, Module::key()) !== []) {
            throw new CustomRoleRefused([self::NOT_ALLOWED]);
        }
    }

    /** @param  array<string, string>  $details */
    private static function log(string $action, string $organizationId, array $details, string $by): void
    {
        SecurityLog::record($action, $organizationId, [...$details, ...(Str::isUuid($by) ? [] : ['by' => $by])], null,
            new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
