<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Anpassbare Zuordnung je Organisation speichern, freigeben und veröffentlichen (docs/KONZEPT-ROLLEN.md
 * «Veröffentlichung von Berechtigungskonfigurationen»; R15, R31, R39, R40; Etappe 2c, #157). Die Regeln selbst
 * stehen in {@see RoleMapping}.
 *
 *     $id = RoleMappings::draft($organizationId, ['pedagogy.teacher' => ['reader']], $wer);
 *     $wirkung = RoleMappings::validate($id, $wer);         // Wirkungsanalyse; sagt, ob eine zweite Person nötig ist
 *     RoleMappings::submit($id, $wer);                      // nur wenn nötig
 *     RoleMappings::approve($id, $zweitePerson);
 *     RoleMappings::publish($id, $wer);                     // ab jetzt gilt die Zuordnung
 *
 *     RoleMappings::current($organizationId);               // veröffentlichte Anpassung, sonst []
 *
 * Regeln:
 *
 * - Nur die veröffentlichte Version gibt Rechte; je Organisation gibt es höchstens eine. Die bisherige wird mit der
 *   Veröffentlichung abgelöst, beides in einem Schritt (R39).
 * - Entwerfen, validieren, einreichen und veröffentlichen verlangt `access.mappings.update`, genehmigen und
 *   ablehnen `access.approvals.approve`, je für die ganze Organisation ({@see GrantAuthority}).
 * - Eine zweite Person bestätigt, sobald eine Rolle ein geschütztes Recht gewinnt ({@see RoleMapping::impact()})
 *   oder die entwerfende Person selbst eine Rolle hat, die Rechte gewinnt (R15). Sie ist nie die entwerfende Person.
 * - Die Freigabe gilt für genau diesen Inhalt, diese Basisversion und dieses Manifest (R40): Ändert sich der
 *   Entwurf, fällt sie weg; ist inzwischen eine andere Version veröffentlicht oder das Manifest ein anderes, wird
 *   nicht veröffentlicht, sondern neu validiert.
 * - Sperren und Entzüge stehen im Sperrstand und gelten unabhängig von der Zuordnung: Auch das Zurückgehen auf
 *   einen älteren Inhalt hebt keine Sperre auf (R39).
 * - Jeder Schritt steht im Sicherheitsprotokoll, nur mit der ID und der Nummer der Version. Ohne eingerichtetes
 *   Protokoll ändert der Baustein nichts (E33).
 *
 * Nur im lokalen Betrieb und nur, wenn `eduksx.access_mappings.enabled` gesetzt ist; mit Ident führt Ident die
 * Zuordnungen (E24).
 *
 * @experimental
 */
final class RoleMappings
{
    /** Art des Ziels in den Einträgen des Sicherheitsprotokolls. */
    public const TARGET = 'access_mapping';

    public const DRAFT = 'draft';

    public const VALIDATED = 'validated';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const SUPERSEDED = 'superseded';

    private const TABLE = 'access_mappings';

    private const NOT_ALLOWED = 'Für diesen Schritt fehlt das Recht oder die Befugnis für die ganze Organisation (R26).';

    /** Ist die anpassbare Zuordnung eingeschaltet (lokaler Betrieb, Tabelle veröffentlicht)? */
    public static function enabled(): bool
    {
        return AccessState::enabled() && AccessState::local() && config('eduksx.access_mappings.enabled') === true;
    }

    /**
     * Entwurf auf der Basis der veröffentlichten Version anlegen.
     *
     * @param  array<array-key, mixed>  $custom  Anpassung ({@see RoleMapping})
     *
     * @throws MappingRefused
     */
    public static function draft(string $organizationId, array $custom, string $by): string
    {
        $organizationId = self::prepare($organizationId, $by);

        return DB::transaction(function () use ($organizationId, $custom, $by): string {
            AccessState::hold($organizationId);
            // zuerst das Recht: Ohne Befugnis erfährt niemand, welche eigenen Rollen die Organisation führt
            self::authorize($organizationId, $by, AccessAdministration::MAPPINGS_UPDATE);
            self::assertValid($organizationId, $custom);
            $now = self::now();
            $id = (string) Str::uuid7();
            $version = (int) DB::table(self::TABLE)->where('organization_id', $organizationId)->max('version') + 1;
            DB::table(self::TABLE)->insert([
                'id' => $id, 'organization_id' => $organizationId, 'version' => $version, 'base_version' => self::version($organizationId),
                'content' => json_encode((object) $custom, JSON_THROW_ON_ERROR), 'fingerprint' => RoleMapping::fingerprint($custom),
                'state' => self::DRAFT, 'needs_approval' => true,
                'created_at' => $now, 'created_by_id' => $by, 'updated_at' => $now, 'updated_by_id' => $by,
            ]);
            self::log('access.mapping.drafted', $organizationId, $id, $version, $by);

            return $id;
        });
    }

    /**
     * Inhalt eines noch nicht veröffentlichten Entwurfs ändern: nur durch die Person, die ihn angelegt hat. Eine
     * Validierung und eine Freigabe fallen damit weg (R40).
     *
     * @param  array<array-key, mixed>  $custom
     *
     * @throws MappingRefused
     */
    public static function change(string $id, array $custom, string $by): void
    {
        self::step($id, $by, AccessAdministration::MAPPINGS_UPDATE, [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED],
            function (stdClass $row) use ($custom, $by): array {
                self::assertValid((string) $row->organization_id, $custom);
                if ($row->created_by_id !== $by) {
                    throw new MappingRefused(['Einen Entwurf ändert nur, wer ihn angelegt hat; andere legen einen eigenen an.']);
                }

                return [
                    'content' => json_encode((object) $custom, JSON_THROW_ON_ERROR), 'fingerprint' => RoleMapping::fingerprint($custom),
                    'state' => self::DRAFT, 'needs_approval' => true, 'manifest' => null, 'approved_by_id' => null, 'approved_at' => null,
                ];
            }, 'access.mapping.changed');
    }

    /**
     * Entwurf gegen das Manifest und die veröffentlichte Version prüfen und die Wirkung berechnen (R31). Danach ist er
     * validiert; eine frühere Freigabe gilt nicht mehr.
     *
     * @return array{roles: array<string, array{gained: list<string>, lost: list<string>}>, widening: bool, approval: bool}
     *
     * @throws MappingRefused
     */
    public static function validate(string $id, string $by): array
    {
        $impact = ['roles' => [], 'widening' => false, 'approval' => false];
        self::step($id, $by, AccessAdministration::MAPPINGS_UPDATE, [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED],
            function (stdClass $row) use (&$impact): array {
                $organizationId = (string) $row->organization_id;
                if ((int) $row->base_version !== self::version($organizationId)) {
                    throw new MappingRefused(['Inzwischen ist eine andere Version veröffentlicht. Bitte einen neuen Entwurf auf dieser Basis anlegen (R40).']);
                }
                $custom = self::content($row);
                self::assertValid($organizationId, $custom);
                $impact = RoleMapping::impact(self::base($organizationId), self::current($organizationId), $custom);
                $own = array_intersect(Assignments::rolesOf($organizationId, (string) $row->created_by_id), array_keys(array_filter(
                    $impact['roles'], fn (array $change): bool => $change['gained'] !== [],
                )));
                $impact['approval'] = $impact['approval'] || $own !== [];   // niemand gibt einer eigenen Rolle allein neue Rechte (R15)

                return [
                    'state' => self::VALIDATED, 'needs_approval' => $impact['approval'], 'manifest' => self::binding($organizationId),
                    'approved_by_id' => null, 'approved_at' => null,
                ];
            }, 'access.mapping.validated');

        return $impact;
    }

    /**
     * Validierten Entwurf zur Freigabe einreichen.
     *
     * @throws MappingRefused
     */
    public static function submit(string $id, string $by): void
    {
        self::step($id, $by, AccessAdministration::MAPPINGS_UPDATE, [self::VALIDATED], fn (): array => ['state' => self::SUBMITTED], 'access.mapping.submitted');
    }

    /**
     * Eingereichten Entwurf genehmigen: eine zweite Person mit `access.approvals.approve`, nie die entwerfende.
     *
     * @throws MappingRefused
     */
    public static function approve(string $id, string $approver): void
    {
        self::step($id, $approver, AccessAdministration::APPROVALS_APPROVE, [self::SUBMITTED], function (stdClass $row) use ($approver): array {
            if ($row->created_by_id === $approver) {
                throw new MappingRefused(['Den eigenen Entwurf genehmigt niemand selbst (R15, R32).']);
            }
            $organizationId = (string) $row->organization_id;
            $impact = RoleMapping::impact(self::base($organizationId), self::current($organizationId), self::content($row));
            foreach (Assignments::rolesOf($organizationId, $approver) as $own) {
                if (($impact['roles'][$own]['gained'] ?? []) !== []) {
                    throw new MappingRefused(['Wer selbst eine Rolle hat, die mit dieser Änderung Rechte gewinnt, genehmigt sie nicht (R15, R32).']);
                }
            }

            return ['state' => self::APPROVED, 'approved_by_id' => $approver, 'approved_at' => self::now()];
        }, 'access.mapping.approved');
    }

    /**
     * Eingereichten Entwurf ablehnen.
     *
     * @throws MappingRefused
     */
    public static function reject(string $id, string $approver): void
    {
        self::step($id, $approver, AccessAdministration::APPROVALS_APPROVE, [self::SUBMITTED], fn (): array => ['state' => self::REJECTED], 'access.mapping.rejected');
    }

    /**
     * Version veröffentlichen: Sie löst die bisherige ab und gilt ab sofort (R39). Verlangt die Freigabe, wenn die
     * Wirkungsanalyse eine verlangt, und dass Basisversion und Manifest noch dieselben sind (R40).
     *
     * @throws MappingRefused
     */
    public static function publish(string $id, string $by): void
    {
        self::step($id, $by, AccessAdministration::MAPPINGS_UPDATE, [self::VALIDATED, self::APPROVED], function (stdClass $row) use ($by): array {
            $organizationId = (string) $row->organization_id;
            if ($row->state === self::VALIDATED && (bool) $row->needs_approval) {
                throw new MappingRefused(['Diese Änderung braucht die Freigabe einer zweiten Person (R15).']);
            }
            if ((int) $row->base_version !== self::version($organizationId) || $row->manifest !== self::binding($organizationId)
                || self::problems($organizationId, self::content($row)) !== []) {
                throw new MappingRefused(['Basisversion, Manifest oder die eigenen Rollen haben sich geändert. Bitte neu validieren und, wo nötig, neu freigeben (R40).']);
            }
            $now = self::now();
            foreach (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::PUBLISHED)->pluck('id')->all() as $old) {
                SecurityRetention::end(['type' => self::TARGET, 'id' => (string) $old], $now->toDateTimeString());   // abgelöst: Die Frist läuft
            }
            // offene Versionen auf der bisherigen Basis lassen sich nicht mehr veröffentlichen (R40): Auch sie enden
            $stale = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('id', '<>', $row->id)
                ->whereIn('state', [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED])->pluck('id')->all();
            foreach ($stale as $old) {
                SecurityRetention::end(['type' => self::TARGET, 'id' => (string) $old], $now->toDateTimeString());
            }
            DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::PUBLISHED)
                ->update(['state' => self::SUPERSEDED, ...self::supersededAt(self::TABLE, $now), 'updated_at' => $now, 'updated_by_id' => $by]);

            return ['state' => self::PUBLISHED, 'published_at' => $now];
        }, 'access.mapping.published');
    }

    /**
     * Veröffentlichte Anpassung der Organisation; leer, solange nichts veröffentlicht ist (dann gilt die Vorlage).
     *
     * @return array<string, list<string>>
     */
    public static function current(string $organizationId): array
    {
        $row = DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::PUBLISHED)->first();

        return $row !== null ? self::content($row) : [];
    }

    /**
     * Manifeste mit den Zuordnungen, die seit `$since` galten und inzwischen abgelöst sind: jede seither abgelöste
     * Version und, wenn die erste Version erst seither veröffentlicht wurde, die Vorlage. Damit erkennt eine Sperrfrist
     * auch einen Entzug über die Zuordnung statt über die Zuweisung (F87 b, #330). Leer, solange die anpassbare
     * Zuordnung nicht eingeschaltet ist.
     *
     * @param  string  $since  Beginn des Zeitraums (UTC, `Y-m-d H:i:s`)
     * @return list<array<array-key, mixed>>
     */
    public static function formerManifests(string $organizationId, string $since): array
    {
        if (! self::enabled() || ! Str::isUuid($organizationId)) {
            return [];
        }
        $organizationId = strtolower($organizationId);
        $base = self::base($organizationId);
        $out = [];
        foreach (self::formerContents($organizationId, $since) as $content) {
            $out[] = [...$base, 'function_roles' => RoleMapping::effective($base, $content)];
        }

        return $out;
    }

    /**
     * Inhalte der Zuordnung, die seit `$since` galten und inzwischen abgelöst sind ({@see formerManifests()}); die
     * Vorlage als leerer Inhalt. Liest die Tabelle auch, wenn die anpassbare Zuordnung inzwischen ausgeschaltet ist.
     *
     * @return list<array<string, list<string>>>
     *
     * @internal Sperrfrist des Schulpräsidiums (E84 h, #340)
     */
    public static function formerContents(string $organizationId, string $since): array
    {
        if (! Str::isUuid($organizationId) || ! Schema::hasTable(self::TABLE)) {
            return [];
        }
        $organizationId = strtolower($organizationId);
        $out = [];
        $rows = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', self::SUPERSEDED)
            ->where(self::supersededSince(self::TABLE), '>=', $since)->orderBy('version')->get();
        foreach ($rows as $row) {
            $out[] = self::content($row);
        }
        $published = DB::table(self::TABLE)->where('organization_id', $organizationId)->whereIn('state', [self::PUBLISHED, self::SUPERSEDED]);
        if ((clone $published)->where('published_at', '>=', $since)->exists() && ! (clone $published)->where('published_at', '<', $since)->exists()) {
            $out[] = [];   // bis zur ersten Version galt die Vorlage
        }

        return $out;
    }

    /** @var array<string, bool> */
    private static array $supersededColumns = [];

    /**
     * Zeitpunkt der Ablösung für Abfragen (F100 d): `superseded_at`, für Zeilen ohne diesen Wert (Migration noch nicht
     * übernommen, alter Code beim Deploy) `updated_at`, nie früher als die Ablösung und damit strenger.
     *
     * @internal
     */
    public static function supersededSince(string $table): Expression|string
    {
        return self::hasSupersededAt($table) ? DB::raw('coalesce(superseded_at, updated_at)') : 'updated_at';
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public static function supersededAt(string $table, mixed $now): array
    {
        return self::hasSupersededAt($table) ? ['superseded_at' => $now] : [];
    }

    private static function hasSupersededAt(string $table): bool
    {
        // je Prozess gemerkt; fehlt die Spalte, gilt `updated_at` (strenger), bis der Prozess neu startet
        return self::$supersededColumns[$table] ??= Schema::hasColumn($table, 'superseded_at');
    }

    /** Nummer der veröffentlichten Version; 0, solange die Vorlage gilt. */
    public static function version(string $organizationId): int
    {
        return (int) DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('state', self::PUBLISHED)->value('version');
    }

    /**
     * Manifest des Moduls mit der Zuordnung, die für diese Organisation gilt: die Vorlage, überschrieben durch die
     * veröffentlichte Anpassung. Ist die anpassbare Zuordnung nicht eingeschaltet, das Manifest unverändert.
     *
     * @return array<array-key, mixed>
     */
    public static function manifest(string $organizationId): array
    {
        $manifest = self::base($organizationId);
        if (self::enabled()) {
            $manifest['function_roles'] = RoleMapping::effective($manifest, self::current($organizationId));
        }

        return $manifest;
    }

    /**
     * Eine Version ansehen, ohne sie zu ändern: Zustand, Inhalt und Wirkung gegenüber der veröffentlichten Zuordnung
     * (R31), für die Rechteverwaltung ({@see AccessAdmin}). Verlangt `access.mappings.read` für die ganze Organisation.
     *
     * @return array{id: string, version: int, state: string, needs_approval: bool, own: bool, outdated: bool, content: array<string, list<string>>, roles: array<string, array{gained: list<string>, lost: list<string>}>}
     *
     * @throws MappingRefused
     */
    public static function preview(string $organizationId, string $id, string $by): array
    {
        $organizationId = self::prepare($organizationId, $by);
        self::authorize($organizationId, $by, AccessAdministration::MAPPINGS_READ);
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('organization_id', $organizationId)->where('id', strtolower($id))->first() : null;
        if ($row === null) {
            throw new MappingRefused([self::NOT_ALLOWED]);
        }
        $content = self::content($row);
        $open = in_array($row->state, [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED], true);

        return [
            'id' => (string) $row->id, 'version' => (int) $row->version, 'state' => (string) $row->state,
            'needs_approval' => (bool) $row->needs_approval, 'own' => $row->created_by_id === $by,
            'outdated' => $open && (int) $row->base_version !== self::version($organizationId),
            'content' => $content,
            'roles' => $open ? RoleMapping::impact(self::base($organizationId), self::current($organizationId), $content)['roles'] : [],
        ];
    }

    /**
     * Versionen, die noch nicht veröffentlicht, abgelehnt oder abgelöst sind, neueste zuerst. Verlangt
     * `access.mappings.read` für die ganze Organisation.
     *
     * @return list<array{id: string, version: int, state: string}>
     *
     * @throws MappingRefused
     */
    public static function open(string $organizationId, string $by): array
    {
        $organizationId = self::prepare($organizationId, $by);
        self::authorize($organizationId, $by, AccessAdministration::MAPPINGS_READ);
        $open = [];
        $rows = DB::table(self::TABLE)->where('organization_id', $organizationId)
            ->whereIn('state', [self::DRAFT, self::VALIDATED, self::SUBMITTED, self::APPROVED])->orderByDesc('version')->get(['id', 'version', 'state']);
        foreach ($rows as $row) {
            $open[] = ['id' => (string) $row->id, 'version' => (int) $row->version, 'state' => (string) $row->state];
        }

        return $open;
    }

    /** Zustand einer Version oder null, wenn es sie in dieser Organisation nicht gibt. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.mappings.read`). */
    public static function state(string $organizationId, string $id): ?string
    {
        $state = Str::isUuid($id) && Str::isUuid($organizationId)
            ? DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('id', strtolower($id))->value('state') : null;

        return is_string($state) ? $state : null;
    }

    /**
     * Ein Schritt an einer Version: sperren, Recht prüfen, Zustand prüfen, ändern, protokollieren.
     *
     * @param  list<string>  $from  Zustände, aus denen der Schritt zulässig ist
     * @param  callable(stdClass): array<string, mixed>  $change
     *
     * @throws MappingRefused
     */
    private static function step(string $id, string $by, string $right, array $from, callable $change, string $action): void
    {
        self::assertWritable();
        self::assertAccount($by);
        DB::transaction(function () use ($id, $by, $right, $from, $change, $action): void {
            $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first() : null;
            if ($row === null) {
                throw new MappingRefused([self::NOT_ALLOWED]);   // dieselbe Meldung, ob es die Version gibt oder nicht
            }
            $organizationId = (string) $row->organization_id;
            AccessState::hold($organizationId);
            self::authorize($organizationId, $by, $right);
            $row = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            if ($row === null || ! in_array($row->state, $from, true)) {
                throw new MappingRefused(['Dieser Schritt ist im jetzigen Zustand der Version nicht möglich.']);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                ...$change($row), 'updated_at' => self::now(), 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log($action, $organizationId, (string) $row->id, (int) $row->version, $by);
        });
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
        if ($by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new MappingRefused(['Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
    }

    /**
     * @param  array<array-key, mixed>  $custom
     *
     * @throws MappingRefused
     */
    private static function assertValid(string $organizationId, array $custom): void
    {
        $problems = self::problems($organizationId, $custom);
        if ($problems !== []) {
            throw new MappingRefused($problems);
        }
    }

    /**
     * Ist die Anpassung zulässig? Geprüft gegen das ganze Manifest des Moduls, nicht nur gegen den freigegebenen
     * Stand: Eine Modulrolle mit einem Recht der Schutzklasse `system` vergibt die Schule auch dann nicht, wenn
     * dieses Recht noch auf die Freigabe wartet.
     *
     * @param  array<array-key, mixed>  $custom
     * @return list<string>
     */
    private static function problems(string $organizationId, array $custom): array
    {
        $manifest = self::template();
        $manifest[CustomRole::MANIFEST_KEY] = CustomRoles::parents($organizationId);

        return RoleMapping::problems($manifest, $custom);
    }

    /**
     * Veröffentlichte Zuordnungen, die einer Rolle das Recht für die eingeschränkte Bearbeitung geben, obwohl sie es nie
     * erhält ({@see RoleMapping::restrictors()}), melden: je Version einmal im Sicherheitsprotokoll und mit
     * {@see MappingRuleViolated}. Geändert wird nichts; die Schule veröffentlicht eine neue Zuordnung (F126).
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @return int Anzahl neuer Meldungen
     */
    public static function reportViolations(): int
    {
        self::assertWritable();
        if (! Schema::hasColumn(SecurityLog::table(), 'hash_version')) {
            return 0;   // ohne die Spalten des Ziels liesse sich nicht feststellen, was schon gemeldet ist
        }
        $action = 'access.mapping.restriction_forbidden';
        $count = 0;
        foreach (DB::table(self::TABLE)->where('state', self::PUBLISHED)->orderBy('id')->get() as $row) {
            $id = (string) $row->id;
            $organizationId = (string) $row->organization_id;
            $manifest = [...self::template(), CustomRole::MANIFEST_KEY => CustomRoles::parents($organizationId)];
            if (RoleMapping::restrictors($manifest, self::content($row)) === []
                || DB::table(SecurityLog::table())->where('action', $action)->where('target_type', self::TARGET)->where('target_id', $id)->exists()) {
                continue;
            }
            SecurityLog::step($action, ['type' => self::TARGET, 'id' => $id], null, $organizationId,
                ['mapping_id' => $id, 'version' => (int) $row->version], null, Actor::system());
            MappingRuleViolated::dispatch($organizationId, $id);
            $count++;
        }

        return $count;
    }

    /** @throws MappingRefused */
    private static function authorize(string $organizationId, string $by, string $right): void
    {
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        if (GrantAuthority::problems($right, Assignments::own($organizationId, $by), $whole, Module::key()) !== []) {
            throw new MappingRefused([self::NOT_ALLOWED]);
        }
    }

    /** @return array<string, list<string>> */
    private static function content(stdClass $row): array
    {
        $decoded = is_string($row->content) ? json_decode($row->content, true) : [];
        $content = [];
        foreach (is_array($decoded) ? $decoded : [] as $role => $moduleRoles) {
            $list = [];
            foreach (is_array($moduleRoles) ? $moduleRoles : [] as $moduleRole) {
                if (is_string($moduleRole)) {
                    $list[] = $moduleRole;
                }
            }
            $content[(string) $role] = $list;
        }

        return $content;
    }

    /**
     * Manifest, wie es für die Organisation gilt ({@see ManifestReleases::effective()}: freigegebene Rechte,
     * freigegebene Vorlage, R11, R29), ergänzt um ihre eigenen Rollen ({@see CustomRole::MANIFEST_KEY}).
     *
     * @return array<array-key, mixed>
     */
    private static function base(string $organizationId): array
    {
        $manifest = self::released($organizationId);
        if (self::enabled()) {
            $manifest[CustomRole::MANIFEST_KEY] = CustomRoles::parents($organizationId);
            $manifest[CustomRole::CUT_KEY] = ManifestReleases::heldParents($organizationId);
        }

        return $manifest;
    }

    /**
     * Woran eine Validierung und eine Freigabe gebunden sind (R40): das Manifest des Moduls und der Stand, der für
     * die Organisation gilt (freigegebene Rechte, Vorlage und Elternrollen, eigene Rollen). Ändert sich eines davon, wird neu validiert.
     */
    private static function binding(string $organizationId): string
    {
        return hash('sha256', AccessManifest::fingerprint(self::template()).AccessManifest::fingerprint(self::base($organizationId)));
    }

    /** @return array<array-key, mixed> */
    private static function released(string $organizationId): array
    {
        return self::enabled() ? ManifestReleases::effective($organizationId) : self::template();
    }

    /**
     * Manifest des Moduls mit der Vorlage der Zuordnung.
     *
     * @return array<array-key, mixed>
     */
    private static function template(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }

    private static function assertWritable(): void
    {
        if (! self::enabled()) {
            throw new LogicException('Zuordnung: nur im lokalen Betrieb mit `eduksx.access_mappings.enabled`; mit Ident führt Ident die Zuordnungen.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Zuordnung: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll ändert der Baustein nichts (E33).');
        }
    }

    private static function log(string $action, string $organizationId, string $id, int $version, string $by): void
    {
        // die Version ist zugleich das Ziel: Daran hängt die Frist ab ihrem Ende (abgelehnt oder abgelöst; F77 b, #287)
        SecurityLog::step($action, ['type' => self::TARGET, 'id' => $id], null, $organizationId,
            ['mapping_id' => $id, 'version' => $version, ...(Str::isUuid($by) ? [] : ['by' => $by])], null, new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
