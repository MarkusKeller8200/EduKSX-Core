<?php

namespace EduKSX\Core\Access;

use Illuminate\Support\Str;

/**
 * Rollen, die ein Modul in der Rechteübersicht auch jenen zeigt, die sie nicht haben (Architektur KONZEPT-ROLLEN §8l RU5; #506):
 *
 *     'overview_roles' => ['subject_lead'],
 *
 * Freiwillig; ohne Angabe erscheint nichts. Der Schlüssel steuert nur die Anzeige, ändert kein Recht und zählt weder zum
 * freigegebenen Stand noch zur Version des Manifests. Zulässig sind nur fachliche Rollen für Personen in einer Organisation.
 *
 * @internal für {@see AccessManifest} und {@see RightsOverview}
 */
final class OverviewRoles
{
    /** Rechte mit diesem Anfang gehören zu Rechteverwaltung, Protokoll, Datensicherung oder Kontrolle, auch wenn das Manifest sie fachlich nennt. */
    private const EXCLUDED = ['access.', 'audit.', 'backups.', 'security.', 'security_log.'];

    /**
     * Verstösse der Angabe gegen RU5.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function problems(array $manifest): array
    {
        if (! array_key_exists(AccessManifest::OVERVIEW_ROLES, $manifest)) {
            return [];
        }
        $key = 'access.'.AccessManifest::OVERVIEW_ROLES;
        $marked = $manifest[AccessManifest::OVERVIEW_ROLES];
        if (! is_array($marked) || ! array_is_list($marked) || array_filter($marked, is_string(...)) !== $marked) {
            return [$key.': Liste von Modulrollen erwartet (RU5).'];
        }
        if (($manifest['mode'] ?? null) === 'platform') {
            return [$key.': In einem Modul der Plattform nicht zulässig (RU5).'];
        }
        $problems = count(array_unique($marked)) === count($marked) ? [] : [$key.': jede Modulrolle nur einmal.'];
        foreach (array_unique($marked) as $role) {
            $why = self::excluded($manifest, $role);
            if ($why !== null) {
                $problems[] = "{$key} «{$role}»: {$why} (RU5).";
            }
        }

        return $problems;
    }

    /**
     * Gekennzeichnete, zulässige Rollen, auch nach der Zuordnung, die für die Organisation gilt.
     *
     * @param  array<array-key, mixed>  $manifest  volles Manifest, `function_roles` wie in der Organisation
     * @return list<string>
     */
    public static function of(array $manifest): array
    {
        $marked = $manifest[AccessManifest::OVERVIEW_ROLES] ?? null;
        if (! is_array($marked) || ($manifest['mode'] ?? null) === 'platform') {
            return [];
        }

        return array_values(array_unique(array_filter($marked, fn (mixed $role): bool => is_string($role) && self::excluded($manifest, $role) === null)));
    }

    /**
     * Warum darf diese Rolle nicht ausgegraut erscheinen? Null, wenn sie es darf. Dieselben Rollen sind auch von der Vergabe
     * im Modul ausgeschlossen (VM3).
     *
     * @internal auch für {@see AssignableRoles}
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function excluded(array $manifest, string $role): ?string
    {
        $granted = is_array($manifest['roles'] ?? null) ? ($manifest['roles'][$role] ?? null) : null;
        if (! is_array($granted)) {
            return 'unbekannte Modulrolle';
        }
        if ($granted === []) {
            return 'die Zugangsrolle und Rollen ohne Rechte sind nicht zulässig';
        }
        if ($role === config('eduksx.access_platform.emergency_role') || $role === PlatformAudit::ROLE) {
            return 'die Rolle der Notfallkonten und der Kontrolle sind nicht zulässig';
        }
        if (in_array($role, SupplementaryRoles::moduleRoles($manifest), true)) {
            return 'die Rolle einer Zusatzrolle ist nicht zulässig (E133)';
        }
        foreach (is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [] as $functionRole => $moduleRoles) {
            $base = CustomRole::base((string) $functionRole, CustomRole::of($manifest)) ?? (string) $functionRole;
            if (is_array($moduleRoles) && in_array($role, $moduleRoles, true) && Str::startsWith($base, 'governance.')) {
                return 'Rollen für Funktionen der Governance sind nicht zulässig, auch keine gemischten';
            }
        }
        foreach ($granted as $ability) {
            $definition = is_string($ability) && is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
            if (! is_string($ability) || ! is_array($definition)) {
                return 'enthält ein unbekanntes Recht';
            }
            if (AccessManifest::context($manifest, $ability) !== 'organization') {
                return 'Plattformrollen sind nicht zulässig';
            }
            if (! in_array('person', (array) ($definition['actors'] ?? []), true)) {
                return "«{$ability}» gilt nicht für Personen";
            }
            if (($definition['category'] ?? null) !== 'functional' || ($definition['protection'] ?? 'system') === 'system'
                || AccessManifest::restrictsProcessing($ability) || Str::startsWith($ability, self::EXCLUDED)) {
                return "«{$ability}» gehört zu Rechteverwaltung, Kontrolle, Betrieb, Technik oder Datensicherung";
            }
        }

        return null;
    }
}
