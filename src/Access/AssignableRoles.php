<?php

namespace EduKSX\Core\Access;

/**
 * Rollen, die sich im Modul vergeben lassen; gespeichert wird in Ident (Architektur KONZEPT-ROLLEN §8m VM3, VM18, VM19; #509):
 *
 *     'assignable_roles' => ['editor'],
 *
 * Freiwillig; ohne Angabe ist keine Rolle vergebbar. Der Schlüssel zählt zum freigegebenen Stand und zur Version des Manifests:
 * Eine neue Rolle wirkt erst, wenn die Schule sie dafür freigibt, eine entfernte sofort nicht mehr. Hier dient er nur der Anzeige
 * ({@see ModuleRoles}); ob ein Schritt möglich ist, entscheidet Ident. Lokale Zuweisungen berührt er nicht (VM1).
 *
 * @internal
 */
final class AssignableRoles
{
    /** Gruppe im gehaltenen Stand aus Ident ({@see AccessState::released()}), neben den Modulrollen. */
    public const RELEASED = '@assignable';

    /**
     * Verstösse der Angabe gegen VM3 und VM18.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function problems(array $manifest): array
    {
        if (! array_key_exists(AccessManifest::ASSIGNABLE_ROLES, $manifest)) {
            return [];
        }
        $key = 'access.'.AccessManifest::ASSIGNABLE_ROLES;
        $marked = $manifest[AccessManifest::ASSIGNABLE_ROLES];
        if (! is_array($marked) || ! array_is_list($marked) || array_filter($marked, is_string(...)) !== $marked) {
            return [$key.': Liste von Modulrollen erwartet (VM18).'];
        }
        if (($manifest['mode'] ?? null) === 'platform') {
            return [$key.': In einem Modul der Plattform nicht zulässig (VM18).'];
        }
        $problems = count(array_unique($marked)) === count($marked) ? [] : [$key.': jede Modulrolle nur einmal.'];
        foreach (array_unique($marked) as $role) {
            $why = self::excluded($manifest, $role);
            if ($why !== null) {
                $problems[] = "{$key} «{$role}»: {$why} (VM3).";
            }
        }

        return $problems;
    }

    /**
     * Gekennzeichnete, zulässige Rollen.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function of(array $manifest): array
    {
        $marked = $manifest[AccessManifest::ASSIGNABLE_ROLES] ?? null;
        if (! is_array($marked) || ($manifest['mode'] ?? null) === 'platform') {
            return [];
        }

        return array_values(array_unique(array_filter($marked, fn (mixed $role): bool => is_string($role) && self::excluded($manifest, $role) === null)));
    }

    /**
     * Gekennzeichnet und von der Schule nach dem jüngsten Abgleich freigegeben (VM19). Nur für die Anzeige.
     *
     * @param  string  $organizationId  Kennung der Organisation in Ident
     * @return list<string>
     */
    public static function released(string $organizationId): array
    {
        return array_values(array_intersect(self::of(ReleasedRights::manifest()), AccessState::released($organizationId)[self::RELEASED] ?? []));
    }

    /**
     * Warum lässt sich diese Rolle nicht im Modul vergeben? Null, wenn sie es tut. Strenger als die Rechteübersicht: auch keine
     * besonders schützenswerten Angaben, keine geschützten Feldgruppen und nichts, was nicht für die ganze Schule gilt (VM22 a).
     *
     * @param  array<array-key, mixed>  $manifest
     */
    private static function excluded(array $manifest, string $role): ?string
    {
        $why = OverviewRoles::excluded($manifest, $role);
        if ($why !== null) {
            return $why;
        }
        foreach ($manifest['roles'][$role] as $ability) {
            $definition = $manifest['abilities'][$ability];
            if (($definition['sensitive'] ?? true) !== false) {
                return "«{$ability}» betrifft besonders schützenswerte Angaben";
            }
            if (($definition[AccessManifest::ELEVATED] ?? false) !== false || str_ends_with($ability, AccessManifest::PROTECTED_SUFFIX)) {
                return "«{$ability}» betrifft eine geschützte Feldgruppe";
            }
            if (! in_array('organization', (array) ($definition['scope_types'] ?? []), true)) {
                return "«{$ability}» gilt nicht für die ganze Organisation";
            }
        }

        return null;
    }
}
