<?php

namespace EduKSX\Core\Security;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Aufbewahrung im Sicherheitsprotokoll (#188, K4, K5, K8; DB-Standard A7a und B9, Rollenkonzept E40).
 *
 * - Jede Aktion gehört über ihren Anfang zu einer Kategorie; ohne Treffer gilt `security` mit der Grundfrist.
 * - Fristen sind Vorgaben ab Werk und keine Rechtsauskunft; die Organisation stellt sie unter
 *   `eduksx.security_log.retention` ein, eigene Aktionen ordnet das Modul unter `eduksx.security_log.categories` zu.
 * - In den Kategorien `roles`, `approvals` und `holds` läuft die Frist ab dem Ende desselben Ziels: ab dem Eintrag, der
 *   es festhält (`eduksx.security_log.end_actions`), oder ab {@see end()}, wo das Ende keinen eigenen Eintrag hat
 *   (abgelöste Zuordnung, abgelöster Stand des Manifests, Antrag zu einem Halt). Fehlt es noch, bleibt der Eintrag,
 *   höchstens `max_days`.
 * - Einträge zu einem Halt (`holds`) bleiben bis zu dessen Ende und danach die Grundfrist (DB-Standard A7a Regel 8, DB-E25).
 * - Solange ein Konto nach dem Lösen seiner Verknüpfung gesperrt ist, bleiben die Einträge dazu ({@see keepWhile()}, VK4 h, #519).
 * - Abgelaufene Einträge werden zur leeren Hülle, Hüllen am Anfang der Kette werden entfernt. Einträge unter einem
 *   Halt ({@see SecurityHolds}) bleiben.
 * - Jeder Lauf mit Wirkung schreibt einen Eintrag `security_log.pruned`: Anzahl je Kategorie, ohne IDs.
 *
 * @internal
 */
final class SecurityRetention
{
    /** Kategorie → Frist in Tagen (E40: 12 Monate bzw. 5 Jahre). */
    public const DAYS = ['security' => 365, 'roles' => 1825, 'approvals' => 1825, 'sensitive' => 1825, 'emergency' => 1825, 'holds' => 365];

    /** Kategorien, deren Frist ab dem Ende des Ziels läuft. */
    public const FROM_END = ['roles', 'approvals', 'holds'];

    /** Anfang der Aktion → Kategorie; der längste Treffer gilt. */
    public const PREFIXES = [
        'access.assignment.' => 'roles',
        'access.platform.' => 'roles',
        'access.proposal.' => 'roles',
        'access.role.' => 'roles',
        'access.mapping.' => 'roles',
        'access.manifest.' => 'roles',
        'access.module.' => 'roles',
        'access.account.' => 'roles',
        'roles.' => 'roles',
        'access.delegation.' => 'approvals',
        'access.matrix.exported' => 'sensitive',
        'access.audit.exported' => 'sensitive',
        'access.audit.disclosed' => 'sensitive',
        'access.audit.disclosure_' => 'sensitive',   // Auskunft zu zweit (Architektur RO16 PP6, Auflage G4)
        'access.decision.exported' => 'sensitive',
        'access.decision.sensitive' => 'sensitive',
        'disclosure.' => 'sensitive',
        'personal_data.' => 'sensitive',   // Auskunft «alle Daten einer Person» samt Freigabe und Entscheid (#658, #681)
        'access.emergency_' => 'emergency',
        'security_log.hold_' => 'holds',
        'access.audit.hold_' => 'holds',
        'access.command.' => 'sensitive',      // heikle Befehle auf dem Server (Architektur §8o SB5, #555): 5 Jahre wie die Schritte der Rechteverwaltung
        'access.across_' => 'sensitive',       // Abfrage über alle Organisationen (DB-Standard B1 Regel 2, #566)
        'access.cutover.' => 'sensitive',      // Bestätigung und Freigabe vor dem Wechsel zu Ident (Architektur §8p PE8, #563): 5 Jahre wie der Befehl
        'accounts.command.' => 'security',
        'breakglass.command.' => 'security',
        'access.processing.' => 'sensitive',   // eingeschränkte Bearbeitung (E84 g)
        'accounts.request_approved' => 'roles',   // Freigabe und Ablehnung wie Rollenentscheide 5 Jahre (RG10)
        'accounts.request_rejected' => 'roles',
        'breakglass.' => 'security',           // Notfallkonten (NK6, #352): Anmeldeereignisse, ihre feste Rolle steht unter access.platform.
        'passkey.' => 'security',              // Passkeys einrichten und entfernen (#351, R12): 1 Jahr wie die Anmeldung
    ];

    /**
     * Gestufte Fristen (#338, Rollenkonzept E84 g): Bei diesen Anfängen bleiben abgewiesene Versuche (`denied`) nur
     * so lange wie Sicherheitsereignisse (12 Monate), die Schritte selbst nach ihrer Kategorie; technisch gescheiterte
     * Schritte (`failed`) behalten die Frist des Schritts.
     */
    public const SHORT_WHEN_REFUSED = ['access.processing.', 'access.command.', 'access.cutover.'];

    /** Aktionen, die immer als Sicherheitsereignis gelten (12 Monate): Erinnerungen und Übersichten (#338). */
    public const SHORT_ACTIONS = ['access.processing.review_due', 'access.processing.review_escalated', 'access.processing.authority_viewed'];

    /** Einträge, die das Ende ihres Ziels festhalten. */
    public const END_ACTIONS = [
        'access.assignment.revoked', 'access.assignment.rejected', 'access.assignment.expired', 'access.assignment.request_expired', 'access.delegation.ended', 'access.supplement.ended',
        'access.assignment.reinstated', 'access.assignment.dormancy_ended', 'access.platform.reinstated', 'access.platform.dormancy_ended',
        'access.platform.revoked', 'access.platform.rejected', 'access.platform.expired', 'access.platform.request_expired', 'access.platform.emergency_removed',
        'access.proposal.confirmed', 'access.proposal.rejected', 'access.proposal.expired',
        'access.mapping.rejected', 'access.manifest.rejected', 'access.role.archived', 'security_log.hold_released',
        'accounts.request_approved', 'accounts.request_rejected',
    ];

    /** Obergrenze ohne Ende-Eintrag: 10 Jahre; zugleich die längste einstellbare Frist. */
    public const MAX_DAYS = 3650;

    public const ENDS = 'security_target_ends';

    /** Inhalt eines Eintrags; in einer Hülle sind alle diese Spalten leer. */
    public const CONTENT = ['event_id', 'occurred_at', 'organization_id', 'action', 'actor_type', 'actor_id', 'actor_ref', 'reason', 'details', 'request_id'];

    /** Inhalt seit Hash-Version 2. */
    public const CONTENT_V2 = ['target_type', 'target_id', 'target_ref', 'result'];

    /** Leerbare Angabe (A7a Regel 10, Migration 2026_12_19_000100): wird mit der Hülle mitgeleert. */
    public const CONTENT_ERASABLE = ['erasable_value', 'erasable_salt'];

    /** Salz der Referenzen (E104, Migration 2026_12_21_000200): wird mit der Hülle mitgeleert. */
    public const CONTENT_SALTS = ['actor_salt', 'target_salt'];

    /** @var array<string, array{while: Closure(string, array<string, mixed>): bool, max: int}> */
    private static array $keeping = [];

    /**
     * Einträge einer Aktion behalten, solange ihr Grund besteht (#519), höchstens `$maxDays` ab dem Ereignis und nie länger als
     * `max_days`. `$while` erhält die Kennung des Ziels und die Angaben des Eintrags; null entfernt die Regel. Die Obergrenze gilt
     * auch, wo die Organisation eine längere Grundfrist einstellt (#557). Ein Halt geht vor. Gilt nicht für einen Lauf mit fester
     * Frist.
     *
     * @param  (Closure(string, array<string, mixed>): bool)|null  $while
     */
    public static function keepWhile(string $action, ?Closure $while, int $maxDays = self::MAX_DAYS): void
    {
        if ($while === null) {
            unset(self::$keeping[$action]);

            return;
        }
        self::$keeping[$action] = ['while' => $while, 'max' => max(1, min($maxDays, self::MAX_DAYS))];
    }

    private static function kept(object $row): bool
    {
        $while = self::$keeping[(string) ($row->action ?? '')]['while'] ?? null;
        $target = $row->target_id ?? null;
        if ($while === null || ! is_string($target)) {
            return false;
        }
        $details = json_decode((string) ($row->details ?? ''), true);

        return $while($target, is_array($details) ? $details : []);
    }

    /** Kategorie eines Eintrags; mit `$result` gelten die gestuften Fristen ({@see SHORT_WHEN_REFUSED}). */
    public static function category(string $action, ?string $result = null): string
    {
        if (in_array($action, self::SHORT_ACTIONS, true)) {
            return 'security';
        }
        if ($result === 'denied') {
            foreach (self::SHORT_WHEN_REFUSED as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return 'security';
                }
            }
        }
        $found = 'security';
        $length = 0;
        foreach (self::prefixes() as $prefix => $category) {
            if (strlen($prefix) > $length && str_starts_with($action, $prefix)) {
                $found = $category;
                $length = strlen($prefix);
            }
        }

        return $found;
    }

    /**
     * Anfang der Aktion → Kategorie, mit den Zuordnungen des Moduls; ungültige Einträge entfallen.
     *
     * @return array<string, string>
     */
    public static function prefixes(): array
    {
        $extra = config('eduksx.security_log.categories', []);
        $prefixes = [];
        foreach ([...self::PREFIXES, ...(is_array($extra) ? $extra : [])] as $prefix => $category) {
            if (is_string($prefix) && $prefix !== '' && is_string($category) && isset(self::DAYS[$category])) {
                $prefixes[$prefix] = $category;
            }
        }

        return $prefixes;
    }

    public static function days(string $category): int
    {
        $days = config('eduksx.security_log.retention.'.$category);
        if (is_int($days) && $days >= 1) {
            return min($days, self::MAX_DAYS);
        }
        if ($category === 'security') {
            $base = config('eduksx.security_log.retention_days', 365);

            return is_int($base) && $base >= 1 ? min($base, self::MAX_DAYS) : 365;
        }

        return self::DAYS[$category] ?? self::DAYS['security'];
    }

    /** Spalten für die Löschmarke vorhanden (Migration 2026_12_18_000800)? */
    public static function installed(): bool
    {
        return Schema::hasColumn(SecurityLog::table(), 'erased_at');
    }

    /**
     * Löschlauf. Mit `$days` gilt diese eine Frist ab Ereignis für alle Kategorien.
     *
     * @return int Anzahl der geleerten Einträge
     */
    public static function run(?int $days = null): int
    {
        $table = SecurityLog::table();
        $now = CarbonImmutable::now('UTC');
        $shortest = $days ?? min(array_map(self::days(...), array_keys(self::DAYS)));
        $max = config('eduksx.security_log.max_days', self::MAX_DAYS);
        $max = is_int($max) && $max >= 1 ? min($max, self::MAX_DAYS) : self::MAX_DAYS;
        $ends = self::endActions();
        $withTarget = Schema::hasColumn($table, 'hash_version');
        $held = SecurityHolds::installed();
        /** @var array<string, int> $erased */
        $erased = [];
        /** @var array<string, ?string> $ended */
        $ended = [];

        DB::table($table)->whereNull('erased_at')->where('occurred_at', '<', $now->subDays($shortest)->toDateTimeString())
            ->when($held, fn ($q) => $q->whereNotIn('id', fn ($sub) => $sub->select('security_event_id')->from(SecurityHolds::ENTRIES)))
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $now, $days, $max, $ends, $withTarget, &$erased, &$ended): void {
                $due = [];
                foreach ($rows as $row) {
                    $category = self::category((string) $row->action, isset($row->result) ? (string) $row->result : null);
                    $occurred = CarbonImmutable::parse(substr((string) $row->occurred_at, 0, 19), 'UTC');
                    $deadline = $occurred->addDays($days ?? self::days($category));
                    if ($days === null && $withTarget && in_array($category, self::FROM_END, true) && $row->target_id !== null && $row->target_type !== null
                        && ! in_array($row->result, ['denied', 'failed'], true)) {   // abgewiesene Versuche: ab Ereignis
                        $key = $row->target_type.'|'.$row->target_id;
                        if (! array_key_exists($key, $ended)) {
                            // das festgehaltene Ende gilt auch, wenn der Ende-Eintrag selbst schon geleert ist
                            $end = Schema::hasTable(self::ENDS)
                                ? DB::table(self::ENDS)->where('target_type', $row->target_type)->where('target_id', $row->target_id)->value('ended_at')
                                : null;
                            $end ??= DB::table($table)->where('target_type', $row->target_type)->where('target_id', $row->target_id)
                                ->whereIn('action', $ends)->max('occurred_at');
                            $ended[$key] = is_string($end) ? $end : null;
                        }
                        $deadline = $ended[$key] !== null
                            ? CarbonImmutable::parse(substr($ended[$key], 0, 19), 'UTC')->addDays(self::days($category))
                            : $occurred->addDays(max($max, self::days($category)));
                    }
                    $limit = $occurred->addDays(min($max, self::$keeping[(string) $row->action]['max'] ?? $max));
                    if ($days === null && isset(self::$keeping[(string) $row->action]) && $limit < $deadline) {
                        $deadline = $limit;   // Obergrenze der Aktion, auch bei längerer Grundfrist
                    }
                    if ($deadline < $now && $days === null && $limit >= $now && self::kept($row)) {
                        continue;
                    }
                    if ($deadline < $now) {
                        $due[] = (int) $row->id;
                        $erased[$category] = ($erased[$category] ?? 0) + 1;
                    }
                }
                self::erase($due, $now);
            });

        $removed = self::trim();
        if ($held) {
            // aufgehobene Halte bleiben ein Jahr als Nachweis
            DB::table(SecurityHolds::TABLE)->whereNotNull('released_at')->where('released_at', '<', $now->subYear()->toDateTimeString())->delete();
        }
        if (Schema::hasTable(self::ENDS)) {
            DB::table(self::ENDS)->where('ended_at', '<', $now->subDays(2 * self::MAX_DAYS)->toDateTimeString())->delete();
        }
        if ($erased !== [] || $removed > 0) {
            ksort($erased);
            SecurityLog::step('security_log.pruned', null, 'ok', null, ['erased' => $erased, 'removed' => $removed], null, Actor::system());
        }

        return array_sum($erased);
    }

    /**
     * Einträge zur leeren Hülle machen: Hash, Verweis auf den Vorgänger und Hash-Version bleiben.
     *
     * @param  array<int>  $ids
     */
    public static function erase(array $ids, ?CarbonImmutable $now = null): int
    {
        if ($ids === []) {
            return 0;
        }
        $table = SecurityLog::table();
        $columns = [...self::CONTENT, ...(Schema::hasColumn($table, 'hash_version') ? self::CONTENT_V2 : []), ...(Schema::hasColumn($table, 'erasable_value') ? self::CONTENT_ERASABLE : []),
            ...array_filter(self::CONTENT_SALTS, fn (string $c): bool => Schema::hasColumn($table, $c))];
        $hull = array_fill_keys($columns, null);
        $hull['erased_at'] = ($now ?? CarbonImmutable::now('UTC'))->toDateTimeString();
        $count = 0;
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $count += DB::table($table)->whereIn('id', $chunk)->whereNull('erased_at')->update($hull);
        }

        return $count;
    }

    /** Hüllen am Anfang der Kette entfernen; die Kette beginnt danach beim ältesten Eintrag mit Inhalt. */
    public static function trim(): int
    {
        $table = SecurityLog::table();
        $first = DB::table($table)->whereNull('erased_at')->min('id');
        if ($first === null) {
            // nur Hüllen: die letzte bleibt, damit der nächste Eintrag an die Kette anschliesst
            $first = DB::table($table)->max('id');
        }

        return $first === null ? 0 : DB::table($table)->whereNotNull('erased_at')->where('id', '<', $first)->delete();
    }

    /**
     * Ende eines Ziels festhalten, sobald ein Ende-Eintrag geschrieben wird.
     *
     * @param  array{type: string, id: string}  $target
     */
    public static function ended(string $action, array $target, string $occurredAt, ?string $result = null): void
    {
        // ein abgewiesener oder gescheiterter Schritt beendet nichts
        if (in_array($action, self::endActions(), true) && ($result === null || $result === 'ok')) {
            self::end($target, $occurredAt);
        }
    }

    /**
     * Ende eines Ziels festhalten, das keinen eigenen Ende-Eintrag hat (z. B. eine abgelöste Version).
     *
     * @param  array{type: string, id: string}  $target
     */
    public static function end(array $target, ?string $occurredAt = null): void
    {
        if ($target['type'] === '' || $target['id'] === '' || ! Schema::hasTable(self::ENDS)) {
            return;
        }
        $occurredAt ??= CarbonImmutable::now('UTC')->toDateTimeString();
        $key = ['target_type' => $target['type'], 'target_id' => strtolower($target['id'])];
        if (DB::table(self::ENDS)->where($key)->update(['ended_at' => $occurredAt, 'updated_at' => $occurredAt]) === 0) {
            DB::table(self::ENDS)->insertOrIgnore([...$key, 'id' => (string) Str::uuid7(), 'ended_at' => $occurredAt, 'created_at' => $occurredAt, 'updated_at' => $occurredAt]);
        }
    }

    /** @return list<string> */
    private static function endActions(): array
    {
        $extra = config('eduksx.security_log.end_actions', []);

        return array_values(array_unique([...self::END_ACTIONS, ...array_filter(is_array($extra) ? $extra : [], is_string(...))]));
    }
}
