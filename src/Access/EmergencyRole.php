<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\Days;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Feste Plattformrolle der Notfallkonten (Architektur KONZEPT-ROLLEN §8h MX10; docs/KONZEPT-ROLLEN.md F108 p; #442).
 *
 * - `eduksx.access_platform.emergency_role` nennt eine Plattformrolle des Manifests, die nur technische Rechte hat
 *   ({@see problems()}): genug, um den Anbieter zu prüfen und den Anmeldemodus zurückzustellen, nie Fachdaten, Vergabe,
 *   Kontrolle, Notfallzugriff oder Datensicherung.
 * - Nur `eduksx:notfallkonto-rolle` setzt und entfernt sie. Sie läuft nicht ab und niemand überprüft sie in der
 *   Oberfläche; `eduksx:zugriffsstand --status` zeigt Anzahl und Alter.
 * - Sie wirkt nur, solange das Modul das Konto als Notfallkonto meldet. Neben Ident ist sie die einzige Rolle, die für
 *   ein Notfallkonto wirkt.
 *
 * @experimental
 */
final class EmergencyRole
{
    /** Stufe der Zuweisung in `access_platform_assignments`. */
    public const TIER = 'emergency';

    /** Es gibt genau zwei Notfallkonten (KONZEPT-ANMELDUNG NK1). */
    public const MAX_ACCOUNTS = 2;

    /** Die Zuweisung ist fest: Ende weit in der Zukunft statt ohne Ende, weil jede Plattformrolle eines braucht. */
    private const UNTIL = '2999-12-31 00:00:00';

    /** Rechte mit diesem Anfang gehören nie in die Rolle, auch wenn das Manifest sie als technisch führt. */
    private const EXCLUDED = ['access.', 'audit.', 'backups.', 'security.'];

    /** Genannte Rolle, wenn sie zulässig ist; sonst null. */
    public static function role(): ?string
    {
        $role = config('eduksx.access_platform.emergency_role');

        return is_string($role) && self::problems() === [] ? $role : null;
    }

    /**
     * Warum ist die Rolle in der Konfiguration nicht zulässig? Leer, wenn sie es ist oder keine genannt ist.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $role = config('eduksx.access_platform.emergency_role');
        if ($role === null || $role === '') {
            return [];
        }
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        if (! is_string($role) || ! in_array($role, PlatformAssignments::roles(), true)) {
            return ['Die Rolle der Notfallkonten ist keine Plattformrolle des Manifests.'];
        }
        if ($role === PlatformAudit::ROLE || $role === PlatformAssignments::operatorRole() || in_array($role, PlatformAssignments::lightRoles(), true)
            || in_array($role, EmergencyGrants::startRoles(), true)) {
            return ['Die Rolle der Notfallkonten braucht eine eigene Plattformrolle: nicht die Betriebsrolle, keine fachliche, keine der Kontrolle und keine mit Notfallzugriff.'];
        }
        $problems = [];
        foreach ((array) ($manifest['roles'][$role] ?? []) as $ability) {
            $definition = is_string($ability) ? ($manifest['abilities'][$ability] ?? null) : null;
            $excluded = ! is_array($definition) || ($definition['category'] ?? null) !== 'technical' || ($definition['sensitive'] ?? true) !== false
                || ($definition[AccessManifest::ELEVATED] ?? false) !== false || ($definition['approval'] ?? true) !== false || Str::startsWith((string) $ability, self::EXCLUDED);
            if ($excluded) {
                $problems[] = 'Das Recht «'.(is_string($ability) ? $ability : '?').'» gehört nicht in die Rolle der Notfallkonten: nur technische Rechte ohne Fachdaten, Vergabe, Kontrolle und Datensicherung (MX10).';
            }
        }

        return $problems;
    }

    /**
     * Rolle setzen, auf schriftlichen Auftrag.
     *
     * @return string ID der Zuweisung
     *
     * @throws AssignmentRefused
     */
    public static function set(string $account, string $reference): string
    {
        self::assertReady();
        $role = self::role();
        $problems = [...self::problems(), ...self::referenceProblems($reference)];
        if ($role === null && $problems === []) {
            $problems[] = 'Es ist keine Rolle der Notfallkonten eingetragen (eduksx.access_platform.emergency_role).';
        }
        if (! LocalStanding::isEmergencyAccount($account)) {
            $problems[] = 'Das Konto ist kein Notfallkonto des Moduls.';
        } elseif (LocalStanding::isLinked($account)) {
            $problems[] = 'Ein Notfallkonto ist nie mit einem Anbieter verknüpft. Bitte zuerst klären (MX10).';
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        return DB::transaction(function () use ($account, $role, $reference): string {
            AccessState::hold(AccessState::PLATFORM);
            $open = self::rows()->lockForUpdate()->get();
            if ($open->contains(fn (stdClass $row): bool => $row->subject === $account)) {
                throw new AssignmentRefused(['Dieses Notfallkonto hat die Rolle bereits.']);
            }
            if ($open->count() >= self::MAX_ACCOUNTS) {
                throw new AssignmentRefused(['Zwei Notfallkonten haben die Rolle bereits; mehr gibt es nicht (NK1). Bitte zuerst eine entfernen.']);
            }
            $id = (string) Str::uuid7();
            $now = self::now();
            DB::table(PlatformAssignments::TABLE)->insert([
                'id' => $id, 'actor' => Assignment::PERSON, 'subject' => $account, 'role' => $role, 'valid_from' => $now, 'valid_until' => self::UNTIL,
                'state' => PlatformAssignments::ACTIVE, 'reference' => trim($reference), 'requested_by_id' => 'system', 'tier' => self::TIER,
                'created_at' => $now, 'created_by_id' => 'system', 'updated_at' => $now, 'updated_by_id' => 'system',
            ]);
            self::log('access.platform.emergency_set', $id, $reference);

            return $id;
        });
    }

    /**
     * Rolle entfernen, auf schriftlichen Auftrag; auch von einem Konto, das kein Notfallkonto mehr ist.
     *
     * @throws AssignmentRefused
     */
    public static function remove(string $account, string $reference): string
    {
        self::assertReady();
        $problems = self::referenceProblems($reference);
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        return DB::transaction(function () use ($account, $reference): string {
            AccessState::hold(AccessState::PLATFORM);
            $row = self::rows()->where('subject', $account)->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                throw new AssignmentRefused(['Dieses Konto hat keine Rolle der Notfallkonten.']);
            }
            $id = (string) $row->id;
            $now = self::now();
            AccessState::record(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'revoked', $id);
            DB::table(PlatformAssignments::TABLE)->where('id', $id)->update(['state' => PlatformAssignments::REVOKED, 'ended_by_id' => 'system', 'ended_at' => $now, 'updated_at' => $now, 'updated_by_id' => 'system']);
            try {
                RestRegister::record(RestRegister::REVOKED, $id);   // die Rolle läuft nie ab: keine Sicherung darf sie zurückbringen
            } catch (ErasureRegisterUnavailable $e) {
                // entziehen geht immer; ohne Eintrag nach dem nächsten Zurückspielen von Hand prüfen
                Log::warning('eduksx.rest_register.not_written', ['kind' => RestRegister::REVOKED, 'error' => $e->getMessage()]);
            }
            self::log('access.platform.emergency_removed', $id, $reference);

            return $id;
        });
    }

    /**
     * Führt der Core hier die feste Rolle? Nur mit eingetragener, zulässiger Rolle und wo lokale Plattformrollen gelten.
     *
     * @internal für {@see EmergencyAccountSetup}
     */
    public static function applies(): bool
    {
        return self::role() !== null && AccessState::enabled() && AccessState::local() && AccessState::platformNeeded();
    }

    /**
     * Rolle entziehen, wenn dieses Konto eine hat.
     *
     * @throws AssignmentRefused
     *
     * @internal für {@see EmergencyAccountSetup}
     */
    public static function withdraw(string $account, string $reference): void
    {
        if (Schema::hasTable(PlatformAssignments::TABLE) && Schema::hasColumn(PlatformAssignments::TABLE, 'tier') && self::rows()->where('subject', $account)->exists()) {
            if (! AccessState::local()) {
                throw new AssignmentRefused(['Lokale Plattformrollen gelten hier nicht; die Rolle des Notfallkontos lässt sich darum jetzt nicht entziehen. Sperren geht trotzdem.']);
            }
            self::remove($account, $reference);
        }
    }

    /**
     * Gesetzte Rollen für die Zustandsanzeige: ohne Konto, mit Beginn und ob sie wirken.
     *
     * @return list<array{since: string, effective: bool}>
     */
    public static function status(): array
    {
        if (! Schema::hasTable(PlatformAssignments::TABLE) || ! Schema::hasColumn(PlatformAssignments::TABLE, 'tier')) {
            return [];
        }

        return array_values(self::rows()->orderBy('id')->get()->map(fn (stdClass $row): array => [
            'since' => (string) Days::of(CarbonImmutable::parse((string) $row->valid_from, 'UTC')), 'effective' => $row->state === PlatformAssignments::ACTIVE && $row->dormant_at === null && self::works($row)
                && ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL),
        ])->all());
    }

    /**
     * Wirkt diese Zeile der Stufe {@see TIER}? Nur mit der heute eingetragenen Rolle und nur für ein Notfallkonto.
     *
     * @internal
     */
    public static function works(stdClass $row): bool
    {
        return $row->actor === Assignment::PERSON && $row->role === self::role() && LocalStanding::isEmergencyAccount((string) $row->subject);
    }

    /**
     * Alle festen Rollen beenden, wenn das Ruheregister nicht ganz lesbar ist: Es ist nicht mehr bekannt, welche davon
     * entzogen waren.
     *
     * @return list<string> IDs der beendeten Zuweisungen
     *
     * @internal für {@see RestRegister}
     */
    public static function endAll(): array
    {
        $ids = array_values(array_map(strval(...), self::rows()->pluck('id')->all()));
        foreach ($ids as $id) {
            self::fromRegister($id);
        }

        return $ids;
    }

    /**
     * Nach dem Zurückspielen: entfernte Rolle wieder entziehen.
     *
     * @internal für {@see RestRegister}
     */
    public static function fromRegister(string $id): void
    {
        $now = self::now();
        self::rows()->where('id', $id)->update(['state' => PlatformAssignments::REVOKED, 'ended_by_id' => 'system', 'ended_at' => $now, 'updated_at' => $now, 'updated_by_id' => 'system']);
    }

    private static function rows(): Builder
    {
        return DB::table(PlatformAssignments::TABLE)->where('tier', self::TIER)->whereIn('state', [PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED]);
    }

    /** @return list<string> */
    private static function referenceProblems(string $reference): array
    {
        return preg_match(PlatformAssignments::REFERENCE_PATTERN, trim($reference)) === 1 ? [] : [PlatformAssignments::REFERENCE_HINT];
    }

    private static function assertReady(): void
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! AccessState::platformNeeded()) {
            throw new LogicException('Notfallkonten: nur, wo lokale Zuweisungen gelten, und mit einem Manifest im Modus platform oder hybrid.');
        }
        if (! SecurityLog::installed() || ! Schema::hasTable(PlatformAssignments::TABLE) || ! Schema::hasColumn(PlatformAssignments::TABLE, 'dormant_at')) {
            throw new LogicException('Notfallkonten: Tabelle der Plattformrollen oder Sicherheitsprotokoll fehlen; bitte die Migrationen ausführen.');
        }
        if (Federation::accounts() === null) {
            throw new LogicException('Notfallkonten: Das Modul meldet keine Notfallkonten (ModeAccounts).');
        }
    }

    private static function log(string $action, string $id, string $reference): void
    {
        SecurityLog::step($action, ['type' => PlatformAssignments::TARGET, 'id' => $id], 'ok', null, ['assignment_id' => $id, ...AccessSession::logSource()], trim($reference), new Actor('console'));
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }
}
