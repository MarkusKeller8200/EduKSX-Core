<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
 * Was noch läuft, endet mit dem Konto: offene Anträge gelten als abgelehnt bzw. verfallen, aktive und ruhende
 * Zuweisungen als entzogen, laufende Notfallzugriffe als widerrufen (Sichtung bleibt fällig), offene Anfragen zur
 * Einsicht ins Plattformprotokoll fallen weg. Handelnd steht dann `system`.
 *
 * Im lokalen Betrieb ruft `SecurityLog::forget()` den Schritt auf (registriert im Service-Provider), mit Ident
 * `IdentAccountEvents::forgetSubject()` mit der Kennung zeichengenau (E102 b). Der Lauf steht als
 * `access.references_forgotten` im Sicherheitsprotokoll: nur Anzahlen, nie Kennung oder Ersatzreferenz.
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
        'role_requests' => ['target_user_id', 'requested_by_id', 'decided_by_id'],
    ];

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
        $tables = array_filter(array_keys(self::COLUMNS), Schema::hasTable(...));
        if ($tables === []) {
            return 0;
        }
        $replacement = self::PREFIX.bin2hex(random_bytes(16));
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        [$ended, $changed] = DB::transaction(function () use ($tables, $id, $exact, $replacement, $now): array {
            $ended = self::endRunning($tables, $id, $exact, $now);
            $changed = 0;
            foreach ($tables as $table) {
                foreach (self::COLUMNS[$table] as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        continue;
                    }
                    // je Spalte einzeln: Die Prüfregeln vergleichen Spalten derselben Zeile; mit derselben Ersatzreferenz
                    // bleiben Gleichheit und Ungleichheit erhalten
                    $changed += self::match(DB::table($table), $column, $id, $exact)->update([$column => $replacement]);
                }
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
        foreach (['access_assignments', 'access_platform_assignments'] as $table) {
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
        if (in_array('role_requests', $tables, true)) {
            $ended += self::match(DB::table('role_requests'), 'target_user_id', $id, $exact)->where('status', 'pending')
                ->update(['status' => 'expired', 'decided_at' => $now, 'updated_at' => $now]);
        }
        if (in_array('access_platform_audit_requests', $tables, true)) {
            $ended += self::match(DB::table('access_platform_audit_requests'), 'account', $id, $exact)->delete();
        }

        return $ended;
    }

    private static function match(Builder $query, string $column, string $id, bool $exact): Builder
    {
        return $exact ? $query->where($column, $id) : $query->whereRaw('lower("'.$column.'") = ?', [$id]);
    }
}
