<?php

namespace EduKSX\Core\Access;

use EduKSX\Core\Security\Alerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Muster 2 bis 4 von {@see Alerts} aus den Entscheiden der Zugriffsprüfung und den Zuweisungen (#298, #385).
 *
 * @internal
 */
final class AccessAlerts
{
    private const ATTRIBUTE = 'eduksx.alerts.request';

    /** Gründe, die nicht von der Person kommen (Störung, Einrichtung) oder nur eine Bestätigung verlangen: kein Hinweis auf Ausprobieren. */
    private const HARMLESS = [
        AccessDecision::MANIFEST_INVALID, AccessDecision::UNKNOWN_ABILITY, AccessDecision::STALE, AccessDecision::STATE_DISABLED, AccessDecision::LOCAL_UNCONFIRMED,
        AccessDecision::STEP_UP, AccessDecision::SECOND_FACTOR, AccessDecision::NOT_RELEASED, AccessDecision::RECORDS_MISSING, AccessDecision::AUDIT_UNAVAILABLE,
    ];

    /**
     * Entscheid zählen, nachdem er im Protokoll steht. Erlaubte Zugriffe nur von Personen, ohne Exporte (eigener Eintrag, zweiter
     * Faktor); Ablehnungen auch von Servicekonten.
     *
     * @param  array<string, mixed>  $entry  Eintrag von {@see AccessAudit::write()}
     */
    public static function decided(array $entry): void
    {
        $subject = $entry['subject'] ?? null;
        $kind = $entry['actor'] ?? null;
        if (! Alerts::enabled() || ! is_string($subject) || $subject === '' || ! in_array($kind, [RoleClaim::PERSON, RoleClaim::SERVICE], true)) {
            return;
        }
        Alerts::guarded(function () use ($entry, $subject, $kind): void {
            $organizationId = is_string($entry['organization_id'] ?? null) && Str::isUuid($entry['organization_id']) ? strtolower($entry['organization_id']) : null;
            $ability = is_string($entry['ability'] ?? null) ? $entry['ability'] : '';
            $records = array_values(array_filter((array) ($entry['records'] ?? []), is_string(...)));
            // ohne Referenz zählt dieselbe Prüfung je Anfrage einmal, auch wenn eine Seite sie mehrmals stellt
            $once = $ability.'|'.self::request();
            $owner = Str::isUuid($subject) ? strtolower($subject) : $subject;
            $target = $kind === RoleClaim::SERVICE ? 'service_account' : 'account';
            if (($entry['allowed'] ?? null) !== true) {
                if (in_array($entry['reason'] ?? null, self::HARMLESS, true)) {
                    return;
                }
                Alerts::count(Alerts::DENIALS, 'same', $owner, [$once], $organizationId, $owner, $ability.'|'.(is_string($entry['reason'] ?? null) ? $entry['reason'] : ''), $target);
                if ($records !== []) {
                    Alerts::count(Alerts::DENIALS, 'records', $owner, $records, $organizationId, $owner, '', $target);
                }

                return;
            }
            if ($kind !== RoleClaim::PERSON || ($entry['export'] ?? false) === true || str_starts_with(substr($ability, (int) strrpos($ability, '.') + 1), 'export')) {
                return;
            }
            // ohne Referenz ist ein Datensatz nur beim Lesen anzunehmen: Speichern ist kein Öffnen
            if (($entry['sensitive'] ?? false) === true && ($records !== [] || ! app()->bound('request') || request()->isMethodSafe())) {
                Alerts::count(Alerts::PROTECTED_RECORDS, 'sensitive', $owner, $records === [] ? [$once] : $records, $organizationId, $owner);
            }
            if (($entry['elevated'] ?? false) === true && $records !== []) {
                Alerts::count(Alerts::PROTECTED_RECORDS, 'elevated', $owner, $records, $organizationId, $owner);
            }
        });
    }

    /** Kennung der laufenden Anfrage. Nicht die request_id: Sie kann von aussen kommen, und wer immer dieselbe schickt, bliebe ungezählt. */
    private static function request(): string
    {
        if (! app()->bound('request') || request()->route() === null) {
            return (string) Str::uuid();   // Befehl oder Auftrag: jede Prüfung einzeln
        }
        $id = request()->attributes->get(self::ATTRIBUTE);
        if (! is_string($id)) {
            $id = (string) Str::uuid();
            request()->attributes->set(self::ATTRIBUTE, $id);
        }

        return $id;
    }

    /**
     * Zuweisung einer Organisation wird wirksam: Organisations-Admin oder eine Rolle, die nach der Zuordnung des Moduls eine zweite
     * Person verlangt (besonders schützenswerte Rechte, Freigaben, Halt, eingeschränkte Bearbeitung).
     */
    public static function assigned(string $assignmentId): void
    {
        self::elevated('access_assignments', $assignmentId, fn (object $row): bool => ($row->function_role ?? null) === Assignments::ORG_ADMIN || (bool) ($row->sensitive ?? false));
    }

    /** Zuweisung einer Plattformrolle wird wirksam. */
    public static function platformAssigned(string $assignmentId): void
    {
        self::elevated(PlatformAssignments::TABLE, $assignmentId, fn (object $row): bool => true);
    }

    /** @param  \Closure(object): bool  $applies */
    private static function elevated(string $table, string $id, \Closure $applies): void
    {
        if (! Alerts::enabled()) {
            return;
        }
        DB::afterCommit(fn () => Alerts::guarded(function () use ($table, $id, $applies): void {
            $row = DB::table($table)->where('id', $id)->first();
            if ($row === null || ! $applies($row)) {
                return;
            }
            $subject = (string) $row->subject;
            Alerts::report(Alerts::ELEVATED_RIGHTS, 'each', Str::isUuid($subject) ? strtolower($subject) : $subject, 1, isset($row->organization_id) ? (string) $row->organization_id : null, $subject,
                $row->actor === Assignment::PERSON ? 'account' : 'service_account');
        }));
    }
}
