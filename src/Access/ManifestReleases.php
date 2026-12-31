<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Throwable;

/**
 * Freigegebener Stand des Manifests je Organisation im lokalen Betrieb (docs/KONZEPT-ROLLEN.md «Lebenszyklus eines
 * Moduls»; R28, R29, E39, E46; Etappe 2c, #157). Die Regeln stehen in {@see ManifestRelease}.
 *
 *     ManifestReleases::pending($organizationId);              // Vorschau: Modulrolle → Rechte, die warten
 *     $id = ManifestReleases::release($organizationId, $wer);  // gibt frei oder stellt den Antrag an die zweite Person
 *     ManifestReleases::approve($id, $zweitePerson);
 *     ManifestReleases::effective($organizationId);            // Manifest, wie es für die Organisation gilt
 *
 * Regeln:
 *
 * - Die Zugriffsprüfung arbeitet mit dem freigegebenen Stand: Neue oder geänderte Rechte eines Updates wirken erst
 *   nach der Freigabe, entfernte sind sofort weg (R29). Ohne freigegebenen Stand gibt keine Modulrolle ein Recht.
 * - Den ersten Stand hält die Installation fest (mit dem ersten Organisations-Admin oder mit
 *   `php artisan eduksx:manifest-freigeben`).
 * - Freigeben verlangt `access.mappings.update` für die ganze Organisation (E39). Wartet ein Recht, das nicht von
 *   selbst wirksam werden darf, oder wird «von selbst freigeben» eingeschaltet, bestätigt eine zweite Person mit
 *   `access.approvals.approve` (R15, E46). Die Bestätigung gilt für genau den beantragten Stand (R40).
 * - Hat die Organisation «von selbst freigeben» eingeschaltet, macht {@see sync()} normale Rechte wirksam und löst
 *   {@see ManifestRightsReleased} aus (Meldung); alle anderen warten weiter.
 * - Wechselt ein Recht von `*_protected` zu `*_sensitive` (E77 p), meldet {@see RightsReclassified} die betroffenen Rollen,
 *   bevor das neue Recht wirkt; mit der Freigabe enden die Delegationen dieser Rollen. Zuweisungen bleiben, wie sie sind.
 * - Jeder Schritt steht im Sicherheitsprotokoll, nur mit der ID des Stands. Ohne Protokoll ändert der Baustein
 *   nichts (E33).
 *
 * Nur im lokalen Betrieb mit `eduksx.access_mappings.enabled`; mit Ident ist Ident das Register (E24).
 *
 * @experimental
 */
final class ManifestReleases
{
    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    public const SUPERSEDED = 'superseded';

    /** Art des Ziels in den Einträgen des Sicherheitsprotokolls. */
    public const TARGET = 'manifest_release';

    private const TABLE = 'access_manifest_releases';

    private const SYSTEM = 'system';

    private const NOT_ALLOWED = 'Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).';

    /**
     * Manifest, wie es für die Organisation gilt. Ist die Freigabe je Organisation nicht eingeschaltet, das Manifest
     * unverändert.
     *
     * @return array<array-key, mixed>
     */
    public static function effective(string $organizationId): array
    {
        return RoleMappings::enabled() ? ManifestRelease::filter(self::manifest(), self::released($organizationId)) : self::manifest();
    }

    /**
     * Wirkungsanalyse der Freigabe (R31): Welche Funktionsrollen gewinnen oder verlieren Rechte, wenn der jetzige
     * Stand des Manifests freigegeben wird? Gerechnet mit der veröffentlichten Zuordnung und den eigenen Rollen der
     * Organisation. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.mappings.read`).
     *
     * @return array<string, array{gained: list<string>, lost: list<string>}>
     */
    public static function impact(string $organizationId): array
    {
        if (! RoleMappings::enabled()) {
            return [];
        }
        $manifest = self::manifest();
        $custom = RoleMappings::current($organizationId);
        $own = CustomRoles::parents($organizationId);
        $before = self::applied($manifest, self::released($organizationId), $custom, $own);
        $after = self::applied($manifest, ManifestRelease::snapshot($manifest), $custom, $own);
        $roles = [];
        foreach ([...RoleCatalog::assignable(), ...array_keys($own)] as $role) {
            $had = RoleMapping::abilities($before, is_array($before['function_roles']) ? $before['function_roles'] : [], $role);
            $has = RoleMapping::abilities($after, is_array($after['function_roles']) ? $after['function_roles'] : [], $role);
            $gained = array_values(array_diff($has, $had));
            $lost = array_values(array_diff($had, $has));
            if ($gained !== [] || $lost !== []) {
                $roles[$role] = ['gained' => $gained, 'lost' => $lost];
            }
        }

        return $roles;
    }

    /**
     * Manifest, wie es mit diesem Stand, dieser Anpassung und diesen eigenen Rollen gälte.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $released
     * @param  array<string, list<string>>  $custom
     * @param  array<string, string>  $own
     * @return array<array-key, mixed>
     */
    private static function applied(array $manifest, array $released, array $custom, array $own): array
    {
        $effective = ManifestRelease::filter($manifest, $released);
        $effective['function_roles'] = RoleMapping::effective($effective, $custom);
        $effective[CustomRole::MANIFEST_KEY] = $own;
        $effective[CustomRole::CUT_KEY] = ManifestRelease::heldParents($released);

        return $effective;
    }

    /**
     * Grundrollen, über die hinaus für die Organisation noch nichts geerbt wird ({@see ManifestRelease::heldParents()}).
     *
     * @return list<string>
     */
    public static function heldParents(string $organizationId): array
    {
        return RoleMappings::enabled() ? ManifestRelease::heldParents(self::released($organizationId)) : [];
    }

    /**
     * Vorschau: Rechte, die für die Organisation auf eine Freigabe warten.
     *
     * @return array<string, list<string>> Modulrolle → Rechte
     */
    public static function pending(string $organizationId): array
    {
        return ManifestRelease::pending(self::manifest(), self::released($organizationId));
    }

    /**
     * Wechsel der Einstufung, der auf die Freigabe wartet (E77 p, #297): weggefallenes und neues Recht mit den betroffenen
     * Modulrollen und Funktionsrollen. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.mappings.read`).
     *
     * @return list<array{from: string, to: string, module_roles: list<string>, function_roles: list<string>}>
     */
    public static function reclassified(string $organizationId): array
    {
        return RoleMappings::enabled() ? self::changes($organizationId, self::released($organizationId), ManifestRelease::snapshot(self::manifest())) : [];
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<array{from: string, to: string, module_roles: list<string>, function_roles: list<string>}>
     */
    private static function changes(string $organizationId, array $before, array $after): array
    {
        return array_map(fn (array $change): array => [...$change, 'function_roles' => self::affected($organizationId, $before, $after, $change['from'], $change['module_roles'])],
            ManifestRelease::reclassified($before, $after));
    }

    /**
     * Funktionsrollen, die das weggefallene Recht über diese Modulrollen hatten: nach der Zuordnung, wie sie vor dem Update
     * galt, und nach den Vermerken im Stand. `*_protected` ist nie vererbbar (E77 e): Es zählt nur die eigene Modulrolle.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @param  list<string>  $moduleRoles
     * @return list<string>
     */
    private static function affected(string $organizationId, array $before, array $after, string $right, array $moduleRoles): array
    {
        $template = [];
        $pairs = $before[ManifestRelease::TEMPLATE] ?? $after[ManifestRelease::TEMPLATE] ?? [];
        foreach (is_array($pairs) ? array_keys($pairs) : [] as $pair) {
            [$functionRole, $moduleRole] = explode('/', (string) $pair, 2) + [1 => ''];
            $template[$functionRole][] = $moduleRole;
        }
        $roles = [];
        foreach (RoleMapping::effective(['function_roles' => $template], RoleMappings::current($organizationId)) as $functionRole => $own) {
            if (array_intersect($own, $moduleRoles) !== []) {
                $roles[] = (string) $functionRole;
            }
        }
        $noted = is_array($before[ManifestRelease::DROPPED] ?? null) ? $before[ManifestRelease::DROPPED] : [];
        foreach ($moduleRoles as $moduleRole) {
            $roles = [...$roles, ...array_filter(explode(',', (string) ($noted[$moduleRole.'/'.$right] ?? '')), fn (string $role): bool => $role !== '')];
        }
        $roles = array_values(array_unique($roles));
        sort($roles);

        return $roles;
    }

    /**
     * Neuer Stand mit dem Vermerk der weggefallenen Rechte `*_protected`, deren Nachfolger noch nicht dabei ist (E77 p): So
     * fällt der Wechsel auch auf, wenn das neue Recht erst mit einem späteren Update kommt.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array<array-key, mixed>
     */
    private static function carry(string $organizationId, array $before, array $after): array
    {
        $done = array_column(ManifestRelease::reclassified($before, $after), 'from');
        $noted = [];
        foreach (ManifestRelease::dropped($before, $after) as $right => $moduleRoles) {
            foreach (in_array($right, $done, true) ? [] : $moduleRoles as $moduleRole) {
                $noted[$moduleRole.'/'.$right] = implode(',', self::affected($organizationId, $before, $after, $right, [$moduleRole]));
            }
        }

        return $noted === [] ? $after : [...$after, ManifestRelease::DROPPED => $noted];
    }

    /**
     * Wechsel der Einstufung melden, bevor er wirkt: einmal je freigegebenen Stand und Inhalt. Als gemeldet gilt er erst,
     * wenn das Ereignis ohne Fehler durchlief; sonst versucht es der tägliche Lauf wieder, und {@see approve()} wartet.
     */
    private static function announce(string $organizationId): void
    {
        $organizationId = strtolower($organizationId);
        $changes = self::reclassified($organizationId);
        if ($changes === [] || self::announced($organizationId, $changes)) {
            return;
        }
        try {
            RightsReclassified::dispatch($organizationId, $changes);
        } catch (Throwable $e) {
            report($e);

            return;
        }
        $id = self::activeId($organizationId);
        SecurityLog::step('access.manifest.reclassified', ['type' => self::TARGET, 'id' => $id], null, $organizationId,
            ['release_id' => $id, 'rights' => array_column($changes, 'from'), 'content' => self::contentOf($changes)], null, Actor::system());
    }

    /** @param  list<array{from: string, to: string, module_roles: list<string>, function_roles: list<string>}>  $changes */
    private static function announced(string $organizationId, array $changes): bool
    {
        foreach (DB::table(SecurityLog::table())->where('action', 'access.manifest.reclassified')->where('target_id', self::activeId($organizationId))->pluck('details') as $details) {
            $known = is_string($details) ? json_decode($details, true) : null;
            if (is_array($known) && ($known['content'] ?? null) === self::contentOf($changes)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{from: string, to: string, module_roles: list<string>, function_roles: list<string>}>  $changes */
    private static function contentOf(array $changes): string
    {
        return hash('sha256', json_encode($changes, JSON_THROW_ON_ERROR));
    }

    private static function activeId(string $organizationId): string
    {
        return (string) DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::ACTIVE)->value('id');
    }

    /** Hat die Organisation einen freigegebenen Stand? */
    public static function installed(string $organizationId): bool
    {
        return DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::ACTIVE)->exists();
    }

    /** Macht die Organisation normale Rechte von selbst wirksam (E39)? */
    public static function autoRelease(string $organizationId): bool
    {
        return (bool) DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::ACTIVE)->value('auto_release');
    }

    /**
     * Ersten Stand einer Organisation festhalten (Installation, R28): das Manifest, wie es jetzt ist. Nur solange die
     * Organisation keinen aktiven Stand hat. Schritt des Systems, mit Auftragsreferenz im Protokoll.
     *
     * @throws MappingRefused
     */
    public static function baseline(string $organizationId, ?string $reference = null): string
    {
        self::assertWritable();
        $reference = $reference !== null ? trim($reference) : null;
        if (! Str::isUuid($organizationId) || ($reference !== null && preg_match(RoleRequest::REFERENCE_PATTERN, $reference) !== 1)) {
            throw new MappingRefused(['Organisation oder Auftragsreferenz sind ungültig (nur Geschäfts- oder Beschlussnummer, keine Namen).']);
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $reference): string {
            AccessState::hold($organizationId);
            if (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::ACTIVE)->exists()) {
                throw new MappingRefused(['Die Organisation hat schon einen freigegebenen Stand; weitere Rechte gibt die Schule selbst frei.']);
            }
            $id = self::insert($organizationId, ManifestRelease::snapshot(self::manifest()), false, self::ACTIVE, self::SYSTEM, $reference);
            SecurityLog::step('access.manifest.installed', ['type' => self::TARGET, 'id' => $id], null, $organizationId, ['release_id' => $id], $reference, Actor::system());

            return $id;
        });
    }

    /**
     * Wartende Rechte freigeben und, wenn gewünscht, «von selbst freigeben» umstellen. Wirkt sofort, wenn keine
     * zweite Person nötig ist; sonst entsteht ein Antrag für {@see approve()}.
     *
     * @param  bool|null  $autoRelease  null = Einstellung bleibt
     * @return string ID des Stands
     *
     * @throws MappingRefused
     */
    public static function release(string $organizationId, string $by, ?bool $autoRelease = null): string
    {
        $organizationId = self::prepare($organizationId, $by);

        $id = DB::transaction(function () use ($organizationId, $by, $autoRelease): string {
            AccessState::hold($organizationId);
            self::authorize($organizationId, $by, AccessAdministration::MAPPINGS_UPDATE);
            $active = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::ACTIVE)->lockForUpdate()->first();
            if ($active === null) {
                throw new MappingRefused(['Die Organisation hat noch keinen freigegebenen Stand; den ersten hält die Installation fest.']);
            }
            $manifest = self::manifest();
            $next = self::carry($organizationId, self::decode($active), ManifestRelease::snapshot($manifest));
            $auto = $autoRelease ?? (bool) $active->auto_release;
            $second = $auto && ! (bool) $active->auto_release;   // einschalten nur mit zweiter Person (E46)
            $pending = ManifestRelease::pending($manifest, self::decode($active));
            // Stand aus der Zeit vor Vorlage und Katalog (F54): festhalten ist eine Freigabe mit zweiter Person
            $older = ! ManifestRelease::complete(self::decode($active));
            $second = $second || $older;
            if ($pending === [] && ! $older && $auto === (bool) $active->auto_release) {
                throw new MappingRefused(['Es wartet nichts auf eine Freigabe.']);
            }
            foreach ($pending as $abilities) {
                foreach ($abilities as $ability) {
                    $second = $second || ! ManifestRelease::autoEligible($manifest, $ability);
                }
            }
            self::endTargets($organizationId, self::REQUESTED);
            DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::REQUESTED)
                ->update(['state' => self::REJECTED, 'updated_at' => self::now(), 'updated_by_id' => $by]);   // ein neuer Antrag ersetzt den offenen
            if ($second) {
                $id = self::insert($organizationId, $next, $auto, self::REQUESTED, $by, null);
                self::log('access.manifest.requested', $organizationId, $id, $by);

                return $id;
            }
            self::supersede($organizationId, $by);
            $id = self::insert($organizationId, $next, $auto, self::ACTIVE, $by, null);
            self::log('access.manifest.released', $organizationId, $id, $by);

            return $id;
        });
        self::announce($organizationId);   // das neue Recht wirkt erst mit der zweiten Person

        return $id;
    }

    /**
     * Beantragten Stand bestätigen: eine zweite Person mit `access.approvals.approve`, nie die antragstellende.
     * Wirksam wird genau der beantragte Stand; was seither dazukam, wartet weiter.
     *
     * @throws MappingRefused
     */
    public static function approve(string $id, string $approver): void
    {
        self::decide($id, $approver, function (stdClass $row) use ($approver): array {
            $organizationId = (string) $row->organization_id;
            $changes = self::changes($organizationId, self::released($organizationId), self::decode($row));
            if ($changes !== [] && ! self::announced($organizationId, $changes)) {
                throw new MappingRefused(['Der Wechsel der Einstufung ist der Organisation noch nicht gemeldet oder hat sich seither geändert. Bitte die Freigabe neu beantragen.']);
            }
            foreach ($changes as $change) {
                Assignments::endDelegationsOf($organizationId, $change['function_roles'], $approver);   // E77 p
            }
            self::supersede($organizationId, $approver);

            return ['state' => self::ACTIVE];
        }, 'access.manifest.approved');
    }

    /**
     * Beantragten Stand ablehnen.
     *
     * @throws MappingRefused
     */
    public static function reject(string $id, string $approver): void
    {
        self::decide($id, $approver, fn (): array => ['state' => self::REJECTED], 'access.manifest.rejected');
    }

    /**
     * Für alle Organisationen, die «von selbst freigeben» eingeschaltet haben: normale wartende Rechte wirksam machen
     * und melden (E39). Meldet zudem allen Organisationen einen Wechsel der Einstufung (E77 p). Nach einem Update aufrufen; läuft auch täglich mit `eduksx:zuweisungen-pruefen`.
     *
     * @return int Anzahl Organisationen mit neu wirksamen Rechten
     */
    public static function sync(): int
    {
        self::assertWritable();
        $manifest = self::manifest();
        foreach (DB::table(self::TABLE)->where('state', self::ACTIVE)->orderBy('organization_id')->pluck('organization_id') as $organizationId) {
            self::announce((string) $organizationId);
        }
        $count = 0;
        foreach (DB::table(self::TABLE)->where('state', self::ACTIVE)->where('auto_release', true)->orderBy('organization_id')->pluck('organization_id') as $organizationId) {
            $organizationId = (string) $organizationId;
            $released = DB::transaction(function () use ($organizationId, $manifest): array {
                AccessState::hold($organizationId);
                $active = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::ACTIVE)->lockForUpdate()->first();
                if ($active === null || ! (bool) $active->auto_release) {
                    return [];
                }
                $before = self::decode($active);
                $next = ManifestRelease::withAutoReleased($manifest, $before);
                $next = self::carry($organizationId, $before, $next);
                $waiting = ManifestRelease::pending($manifest, $next);
                $gained = [];
                foreach (ManifestRelease::pending($manifest, $before) as $role => $abilities) {
                    $now = array_values(array_diff($abilities, $waiting[$role] ?? []));
                    if ($now !== []) {
                        $gained[$role] = $now;
                    }
                }
                if ($gained === []) {
                    return [];
                }
                self::supersede($organizationId, self::SYSTEM);
                $id = self::insert($organizationId, $next, true, self::ACTIVE, self::SYSTEM, null);
                SecurityLog::step('access.manifest.auto_released', ['type' => self::TARGET, 'id' => $id], null, $organizationId, ['release_id' => $id], null, Actor::system());

                return $gained;
            });
            if ($released !== []) {
                ManifestRightsReleased::dispatch($organizationId, $released);
                $count++;
            }
        }

        return $count;
    }

    /** Zustand eines Stands dieser Organisation oder null. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.mappings.read`). */
    public static function state(string $organizationId, string $id): ?string
    {
        $state = Str::isUuid($id) && Str::isUuid($organizationId)
            ? DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('id', strtolower($id))->value('state') : null;

        return is_string($state) ? $state : null;
    }

    /**
     * @param  callable(stdClass): array<string, mixed>  $change
     *
     * @throws MappingRefused
     */
    private static function decide(string $id, string $approver, callable $change, string $action): void
    {
        self::assertWritable();
        self::assertAccount($approver);
        DB::transaction(function () use ($id, $approver, $change, $action): void {
            $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first() : null;
            if ($row === null) {
                throw new MappingRefused([self::NOT_ALLOWED]);   // dieselbe Meldung, ob es den Stand gibt oder nicht
            }
            $organizationId = (string) $row->organization_id;
            AccessState::hold($organizationId);
            self::authorize($organizationId, $approver, AccessAdministration::APPROVALS_APPROVE);
            $row = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            if ($row === null || $row->state !== self::REQUESTED) {
                throw new MappingRefused(['Dieser Stand ist nicht mehr offen.']);
            }
            if ($row->requested_by_id === $approver) {
                throw new MappingRefused(['Den eigenen Antrag bestätigt niemand selbst (R15, R32).']);
            }
            $now = self::now();
            $update = $change($row);
            DB::table(self::TABLE)->where('id', $row->id)->update([
                ...$update, 'decided_by_id' => $approver, 'decided_at' => $now, 'updated_at' => $now, 'updated_by_id' => $approver,
                'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log($action, $organizationId, (string) $row->id, $approver);
        });
    }

    /**
     * Freigegebener Stand der Organisation; leer, solange keiner aktiv ist.
     *
     * @return array<array-key, mixed>
     */
    private static function released(string $organizationId): array
    {
        $row = DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::ACTIVE)->first();

        return $row !== null ? self::decode($row) : [];
    }

    /** @return array<array-key, mixed> */
    private static function decode(stdClass $row): array
    {
        $snapshot = is_string($row->snapshot) ? json_decode($row->snapshot, true) : [];

        return is_array($snapshot) ? $snapshot : [];
    }

    /** Ende der Stände in diesem Zustand festhalten: Ab jetzt läuft die Frist ihrer Protokolleinträge (F77 b). */
    private static function endTargets(string $organizationId, string $state): void
    {
        foreach (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', $state)->pluck('id')->all() as $id) {
            SecurityRetention::end(['type' => self::TARGET, 'id' => (string) $id]);
        }
    }

    private static function supersede(string $organizationId, string $by): void
    {
        self::endTargets($organizationId, self::ACTIVE);
        DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::ACTIVE)
            ->update(['state' => self::SUPERSEDED, ...RoleMappings::supersededAt(self::TABLE, self::now()), 'updated_at' => self::now(), 'updated_by_id' => $by]);
    }

    /**
     * Stände, die seit `$since` abgelöst wurden (F100 a, #340): je der Schnappschuss. Liest die Tabelle auch, wenn die
     * anpassbare Zuordnung inzwischen ausgeschaltet ist.
     *
     * @return list<array<array-key, mixed>>
     *
     * @internal Sperrfrist des Schulpräsidiums (E84 h)
     */
    public static function formerSnapshots(string $organizationId, string $since): array
    {
        if (! Str::isUuid($organizationId) || ! Schema::hasTable(self::TABLE)) {
            return [];
        }
        $rows = DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::SUPERSEDED)
            ->where(RoleMappings::supersededSince(self::TABLE), '>=', $since)->orderBy('created_at')->get();

        return array_values(array_map(fn (stdClass $row): array => self::decode($row), $rows->all()));
    }

    /**
     * Aktiver Stand der Organisation, auch wenn die anpassbare Zuordnung ausgeschaltet ist; leer ohne Stand.
     *
     * @return array<array-key, mixed>
     *
     * @internal Sperrfrist des Schulpräsidiums (E84 h, #340)
     */
    public static function activeSnapshot(string $organizationId): array
    {
        return Str::isUuid($organizationId) && Schema::hasTable(self::TABLE) ? self::released($organizationId) : [];
    }

    /** @param  array<array-key, mixed>  $snapshot */
    private static function insert(string $organizationId, array $snapshot, bool $auto, string $state, string $by, ?string $reference): string
    {
        $now = self::now();
        $id = (string) Str::uuid7();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'organization_id' => $organizationId, 'snapshot' => json_encode((object) $snapshot, JSON_THROW_ON_ERROR),
            'auto_release' => $auto, 'state' => $state, 'requested_by_id' => $by, 'reference' => $reference,
            'created_at' => $now, 'created_by_id' => $by, 'updated_at' => $now, 'updated_by_id' => $by,
        ]);

        return $id;
    }

    /** @throws MappingRefused */
    private static function prepare(string $organizationId, string $by): string
    {
        self::assertWritable();
        self::assertAccount($by);
        if (! Str::isUuid($organizationId)) {
            throw new MappingRefused(['Die Organisation fehlt.']);
        }

        return strtolower($organizationId);
    }

    /** @throws MappingRefused */
    private static function assertAccount(string $by): void
    {
        if ($by === '' || $by === self::SYSTEM || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new MappingRefused(['Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
    }

    /** @throws MappingRefused */
    private static function authorize(string $organizationId, string $by, string $right): void
    {
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        if (GrantAuthority::problems($right, Assignments::own($organizationId, $by), $whole, Module::key()) !== []) {
            throw new MappingRefused([self::NOT_ALLOWED]);
        }
    }

    /** @return array<array-key, mixed> */
    private static function manifest(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }

    private static function assertWritable(): void
    {
        if (! RoleMappings::enabled()) {
            throw new LogicException('Manifest: nur im lokalen Betrieb mit `eduksx.access_mappings.enabled`; mit Ident ist Ident das Register.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Manifest: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll ändert der Baustein nichts (E33).');
        }
    }

    private static function log(string $action, string $organizationId, string $id, string $by): void
    {
        // der Stand ist zugleich das Ziel: Daran hängt die Frist ab seinem Ende (abgelehnt oder abgelöst; F77 b, #287)
        SecurityLog::step($action, ['type' => self::TARGET, 'id' => $id], null, $organizationId,
            ['release_id' => $id, ...(Str::isUuid($by) ? [] : ['by' => $by])], null, new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
