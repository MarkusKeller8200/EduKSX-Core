<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

/**
 * Kontoreferenzen der Rechteverwaltung beim Vergessen eines Kontos (docs/KONZEPT-ROLLEN.md E104, F104; F39, F57;
 * EduKSX-Architektur RO22 a, DB-Standard A7a Regeln 2 und 10; Core #397).
 *
 * In den Tabellen der Rechteverwaltung (Zuweisungen, Zuordnungen, Freigaben, eigene Rollen, Plattformrollen,
 * Vorschläge, Notfallzugriffe, Anträge) ersetzt {@see forget()} die Kennung des Kontos überall durch eine
 * Ersatzreferenz `forgotten:<32 Hex>`. Sie ist zufällig, je Lauf neu und nirgends gespeichert: Aus Kennung,
 * E-Mail-Adresse oder `subject` lässt sie sich nicht nachrechnen. Innerhalb eines Laufs ist sie für alle Spalten
 * dieselbe; deshalb gelten die Prüfregeln «zweite Person ist eine andere» weiter (wer vorher verschieden war, bleibt
 * verschieden, die eigene Zuweisung bleibt die eigene). Die Fristen nach E40 laufen unverändert weiter.
 *
 * Dasselbe gilt für Archivangebote und Verbindungen für den E-Mail-Versand (#398, F104 c). In den Einstellungen ist die
 * Spalte vom Typ UUID; dort bleibt sie leer. Servicekonten führt `Service\ServiceResponsibles::forget()`.
 *
 * Was noch läuft, endet mit dem Konto: offene Anträge gelten als abgelehnt bzw. verfallen, aktive und ruhende
 * Zuweisungen als entzogen (mit Sperrstand und abhängigen Delegationen wie bei `Assignments::revoke()`), laufende
 * Notfallzugriffe als widerrufen (Sichtung bleibt fällig), offene Anfragen zur Einsicht ins Plattformprotokoll, die das
 * Konto betreffen oder gestellt hat, fallen weg. Handelnd steht dann `system`.
 *
 * Jede Schreibweise der Kennung erhält ihre eigene Ersatzreferenz: So bleiben Prüfregeln, die zeichengenau vergleichen,
 * erfüllt. Spalten mit Fremdschlüssel oder vom Typ UUID (z. B. `role_requests` der Registry, auf `users` verwiesen)
 * bleiben dem Modul überlassen, das den Datensatz löscht.
 *
 * Im lokalen Betrieb ruft `SecurityLog::forget()` den Schritt auf (registriert im Service-Provider), mit Ident
 * `IdentAccountEvents::forgetSubject()` mit der Kennung zeichengenau (E102 b). Der Lauf steht als
 * `access.references_forgotten` im Sicherheitsprotokoll: nur Anzahlen, nie Kennung oder Ersatzreferenz.
 *
 * @internal
 */
final class AccountReferences
{
    /** Präfix der Ersatzreferenz; eine echte Kennung beginnt nie so. */
    public const PREFIX = 'forgotten:';

    /** Tabelle → Spalten, die eine Kontokennung tragen können. */
    public const COLUMNS = [
        'access_assignments' => ['subject', 'substitute_for', 'requested_by_id', 'decided_by_id', 'ended_by_id', 'created_by_id', 'updated_by_id'],
        'access_mappings' => ['approved_by_id', 'created_by_id', 'updated_by_id'],
        'access_manifest_releases' => ['requested_by_id', 'decided_by_id', 'created_by_id', 'updated_by_id'],
        'access_custom_roles' => ['archived_by_id', 'retired_by_id', 'created_by_id', 'updated_by_id'],
        'access_platform_assignments' => ['subject', 'requested_by_id', 'decided_by_id', 'ended_by_id', 'sighted_by_id', 'created_by_id', 'updated_by_id'],
        'access_role_proposals' => ['subject', 'decided_by_id', 'created_by_id', 'updated_by_id'],
        'access_emergency_grants' => ['subject', 'reviewed_by_id', 'created_by_id', 'updated_by_id'],
        'access_platform_audit_requests' => ['requested_by'],
        'access_closed_audit_requests' => ['requested_by'],
        'access_platform_cutover_marks' => ['account_id'],
        'command_requests' => ['account'],
        'role_requests' => ['target_user_id', 'requested_by_id', 'decided_by_id'],
        'access_state_entries' => ['entry_id', 'kept_from'],
        'guest_access_entries' => ['requested_by_id', 'decided_by_id', 'ended_by_id'],
    ];

    /**
     * Alle Tabellen mit ihren Spalten, dazu jene ausserhalb der Rechteverwaltung (F104 c, #398) unter ihrem eingestellten Namen.
     *
     * @return array<string, list<string>>
     */
    public static function columns(): array
    {
        return self::COLUMNS + [
            (string) config('eduksx.archive_offers.table', 'archive_offers') => ['decided_by_id', 'created_by_id', 'updated_by_id'],
            (string) config('eduksx.mail.table', 'mail_connections') => ['created_by_id', 'updated_by_id'],
        ];
    }

    /** Ist der Wert eine Ersatzreferenz nach {@see forget()}? */
    public static function isForgotten(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    /**
     * Konto vergessen: laufende Einträge beenden, dann die Kennung in allen Spalten ersetzen.
     *
     * @param  bool  $exact  true: Kennung aus Ident, zeichengenau (E102 b); false: lokale Kennung, ohne Unterschied der Schreibweise
     * @return int Anzahl der geänderten Zeilen
     */
    public static function forget(string $accountId, bool $exact = false): int
    {
        $id = $exact ? $accountId : strtolower($accountId);
        if ($id === '' || self::isForgotten($id) || $id === 'system') {
            return 0;
        }
        $map = self::columns();
        $tables = array_values(array_filter(array_keys($map), Schema::hasTable(...)));
        $settings = Str::isUuid($id) && Schema::hasTable('settings');   // andere Kennungen passen nicht in die Spalte
        if ($tables === [] && ! $settings) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        [$ended, $changed] = DB::transaction(function () use ($map, $tables, $settings, $id, $exact, $now): array {
            $ended = self::endRunning($tables, $id, $exact, $now);
            if (in_array('access_state_entries', $tables, true) && Schema::hasColumn('access_state_entries', 'kept_from')) {
                // Kopien von Sperren aus Ident braucht ein vergessenes Konto nicht mehr; mit ihnen fällt die Kennung aus Ident weg
                self::match(DB::table('access_state_entries'), 'entry_id', $id, $exact)->where('kept_from', '<>', '')->whereColumn('kept_from', '<>', 'entry_id')->delete();
            }
            $columns = [];
            $spellings = [];
            foreach ($tables as $table) {
                foreach ($map[$table] as $column) {
                    if (self::replaceable($table, $column)) {
                        $columns[] = [$table, $column];
                        foreach (self::match(DB::table($table), $column, $id, $exact)->distinct()->pluck($column)->all() as $value) {
                            $spellings[(string) $value] = true;
                        }
                    }
                }
            }
            // je Schreibweise eine Ersatzreferenz, für alle Spalten dieselbe: Gleichheit und Ungleichheit in einer Zeile bleiben
            $replacements = array_map(fn (): string => self::PREFIX.bin2hex(random_bytes(16)), $spellings);
            $changed = 0;
            foreach ($columns as [$table, $column]) {
                foreach ($replacements as $value => $replacement) {
                    $changed += DB::table($table)->where($column, (string) $value)->update([$column => $replacement]);
                }
            }

            if ($settings) {
                $changed += DB::table('settings')->whereIn('updated_by_id', array_unique([$id, strtolower($id), strtoupper($id)]))->update(['updated_by_id' => null]);
            }

            return [$ended, $changed];
        });
        if (($ended > 0 || $changed > 0) && SecurityLog::installed()) {
            SecurityLog::step('access.references_forgotten', null, 'ok', null, ['ended' => $ended, 'replaced' => $changed], null, Actor::system());
        }

        return $changed;
    }

    /**
     * @param  list<string>  $tables
     */
    private static function endRunning(array $tables, string $id, bool $exact, string $now): int
    {
        $ended = 0;
        if (in_array('access_assignments', $tables, true)) {
            $ended += self::endAssignments($id, $exact, $now);
        }
        foreach (['access_platform_assignments'] as $table) {
            if (! in_array($table, $tables, true)) {
                continue;
            }
            $ended += self::match(DB::table($table), 'subject', $id, $exact)->where('state', 'requested')
                ->update(['state' => 'rejected', 'decided_by_id' => 'system', 'decided_at' => $now, 'updated_at' => $now]);
            $ended += self::match(DB::table($table), 'subject', $id, $exact)->whereIn('state', ['active', 'suspended'])
                ->update(['state' => 'revoked', 'ended_by_id' => 'system', 'ended_at' => $now, 'updated_at' => $now]);
        }
        if (in_array('access_emergency_grants', $tables, true)) {
            $ended += self::match(DB::table('access_emergency_grants'), 'subject', $id, $exact)->whereNull('ended_at')
                ->update(['ended_at' => $now, 'end_kind' => 'revoked', 'review_due_on' => substr($now, 0, 10), 'updated_at' => $now]);
        }
        if (in_array('access_role_proposals', $tables, true)) {
            $ended += self::match(DB::table('access_role_proposals'), 'subject', $id, $exact)->where('state', 'open')
                ->update(['state' => 'expired', 'decided_at' => $now, 'previous_role' => null, 'updated_at' => $now]);
        }
        if (in_array('role_requests', $tables, true) && self::replaceable('role_requests', 'target_user_id')) {
            $ended += self::match(DB::table('role_requests'), 'target_user_id', $id, $exact)->where('status', 'pending')
                ->update([...(RoleRequest::keepsReason() ? ['reason' => null] : []), 'status' => 'expired', 'decided_at' => $now, 'updated_at' => $now]);
        }
        foreach (['access_platform_audit_requests', 'access_closed_audit_requests'] as $requests) {
            if (in_array($requests, $tables, true)) {
                $ended += self::match(DB::table($requests), 'account', $id, $exact)->delete() + self::match(DB::table($requests), 'requested_by', $id, $exact)->delete();
            }
        }
        if (in_array('guest_access_entries', $tables, true)) {   // offene Anträge zur Erfassung ohne Konto (UT9 g)
            $ended += self::match(DB::table('guest_access_entries'), 'requested_by_id', $id, $exact)->where('state', 'requested')->delete();
        }
        if (in_array('access_platform_cutover_marks', $tables, true)) {
            $ended += self::match(DB::table('access_platform_cutover_marks'), 'account_id', $id, $exact)->delete();
        }
        if (in_array('command_requests', $tables, true)) {
            $ended += self::match(DB::table('command_requests'), 'account', $id, $exact)->delete();
        }

        return $ended;
    }

    /** Lokale Zuweisungen wie {@see Assignments::revoke()}: Sperrstand, abhängige Delegationen, Version der Zeile. */
    private static function endAssignments(string $id, bool $exact, string $now): int
    {
        $ended = 0;
        $local = AccessState::local();
        $rows = self::match(DB::table('access_assignments'), 'subject', $id, $exact)->whereIn('state', ['requested', 'active', 'suspended'])->lockForUpdate()->get();
        foreach ($rows as $row) {
            $ended += self::endAssignment($row, $now, $local);
            foreach (DB::table('access_assignments')->where('delegated_from', $row->id)->whereIn('state', ['requested', 'active', 'suspended'])->lockForUpdate()->get() as $delegation) {
                $ended += self::endAssignment($delegation, $now, $local);
            }
        }

        return $ended;
    }

    private static function endAssignment(stdClass $row, string $now, bool $local): int
    {
        $open = $row->state === 'requested';
        if (! $open && $local) {
            AccessState::record((string) $row->organization_id, AccessState::ASSIGNMENT, 'revoked', (string) $row->id);
        }

        return DB::table('access_assignments')->where('id', $row->id)->where('state', $row->state)->update([
            ...($open ? ['state' => 'rejected', 'decided_by_id' => 'system', 'decided_at' => $now]
                : ['state' => 'revoked', 'ended_by_id' => 'system', 'ended_at' => $now]),
            'updated_at' => $now, 'updated_by_id' => 'system', 'lock_version' => (int) $row->lock_version + 1,
        ]);
    }

    /** Spalte vorhanden, ohne Fremdschlüssel und nicht vom Typ UUID? Sonst löscht das Modul den Datensatz selbst. */
    public static function replaceable(string $table, string $column): bool
    {
        if (! Schema::hasColumn($table, $column) || str_contains(strtolower(Schema::getColumnType($table, $column)), 'uuid')) {
            return false;
        }
        foreach (Schema::getForeignKeys($table) as $key) {
            if (in_array($column, $key['columns'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function match(Builder $query, string $column, string $id, bool $exact): Builder
    {
        if ($exact) {
            return $query->where($column, $id);
        }

        // Spaltenname stammt aus columns() (fest im Code) und wird vom Grammar gequotet; die Kennung geht als Bindung.
        $lower = 'lower('.$query->getGrammar()->wrap($column).')';

        return $query->where(new Expression($lower), '=', $id); // @phpstan-ignore argument.type (Spalte aus COLUMNS, kein Eingabewert)
    }
}
