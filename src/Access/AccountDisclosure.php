<?php

namespace EduKSX\Core\Access;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

/**
 * Plattformrollen und Vorschläge eines Kontos für die Auskunft (docs/KONZEPT-ROLLEN.md F84 b, F129; #365). Teil der
 * Auskunft aus dem Protokoll ({@see AuditLog::subject()}, {@see AuditLog::platformSubject()},
 * {@see PlatformAudit::confirmDisclosure()}): Diese prüfen das Recht und protokollieren die Einsicht.
 *
 * Genannt werden nur Angaben zum Konto selbst, in jedem Stand, solange die Zeile aufbewahrt wird. Wer beantragt,
 * bestätigt, entzogen oder gesichtet hat, steht nicht darin (Architektur RO16 PP9). Gelöscht wird nach der Frist
 * ({@see PlatformAssignments::prune()}, {@see RoleProposals}); beim Vergessen des Kontos ersetzt
 * {@see AccountReferences::forget()} die Kennung.
 *
 * @internal
 */
final class AccountDisclosure
{
    /**
     * Plattformrollen, älteste zuerst.
     *
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @return list<array{role: string, state: string, valid_from: string, valid_until: string, reference: string|null, requested_at: string, decided_at: string|null, reviewed_at: string|null, ended_at: string|null, dormant_at: string|null}>
     */
    public static function platformRoles(string $account, array $subjects = []): array
    {
        $out = [];
        foreach (self::rows(PlatformAssignments::TABLE, $account, $subjects) as $row) {
            $out[] = [
                'role' => (string) $row->role, 'state' => (string) $row->state,
                'valid_from' => self::time((string) $row->valid_from), 'valid_until' => self::time((string) $row->valid_until),
                'reference' => $row->reference === null ? null : (string) $row->reference,
                'requested_at' => self::time((string) $row->created_at), 'decided_at' => self::optional($row->decided_at),
                'reviewed_at' => self::optional($row->reviewed_at), 'ended_at' => self::optional($row->ended_at),
                'dormant_at' => self::optional($row->dormant_at ?? null),   // Spalte erst mit der Migration von #442
            ];
        }

        return $out;
    }

    /**
     * Vorschläge aus der Übernahme bisheriger Rollen, älteste zuerst. Mit Organisation nur deren Vorschläge, ohne nur
     * jene für Plattformrollen: Niemand sieht den Teil der anderen Stelle. `previous_role` nur, solange er offen ist.
     *
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @return list<array{role: string, previous_role: string|null, state: string, reference: string, created_at: string, expires_at: string, decided_at: string|null}>
     */
    public static function proposals(?string $organizationId, string $account, array $subjects = []): array
    {
        $out = [];
        foreach (self::rows(RoleProposals::TABLE, $account, $subjects) as $row) {
            if (($row->organization_id === null ? null : strtolower((string) $row->organization_id)) !== ($organizationId === null ? null : strtolower($organizationId))) {
                continue;
            }
            $out[] = [
                'role' => (string) $row->role, 'previous_role' => $row->previous_role === null ? null : (string) $row->previous_role,
                'state' => (string) $row->state, 'reference' => (string) $row->reference,
                'created_at' => self::time((string) $row->created_at), 'expires_at' => self::time((string) $row->expires_at),
                'decided_at' => self::optional($row->decided_at),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $subjects
     * @return list<stdClass>
     */
    private static function rows(string $table, string $account, array $subjects): array
    {
        $ids = array_values(array_unique(array_filter([$account, Str::isUuid($account) ? strtolower($account) : '', ...$subjects], fn (string $id): bool => $id !== '')));
        if ($ids === [] || ! Schema::hasTable($table)) {
            return [];
        }

        return array_values(DB::table($table)->whereIn('subject', $ids)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    private static function optional(mixed $time): ?string
    {
        return is_string($time) ? self::time($time) : null;
    }

    /** UTC, in der Form der Einträge des Protokolls. */
    private static function time(string $time): string
    {
        return str_replace(' ', 'T', substr($time, 0, 19)).'Z';
    }
}
