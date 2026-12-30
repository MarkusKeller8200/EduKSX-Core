<?php

namespace EduKSX\Core\Access;

/**
 * Betriebsrolle und Vergaberecht der Plattform im Manifest (Architektur KONZEPT-ROLLEN SB7, Schema SP25; #555):
 *
 *     'operator_role' => 'platform_operator',
 *     'grant_ability' => 'platform.assign',
 *
 * - `operator_role` nennt eine Modulrolle, deren Rechte alle im Kontext `platform` liegen und die nicht fachlich ist (E82, E87).
 * - `grant_ability` nennt ein Recht im Kontext `platform` mit `category: access`, das in keiner fachlichen Plattformrolle steht
 *   (E88, FP3). Fehlt es, vergibt niemand in der leichten Stufe.
 * - Die Konfiguration `eduksx.access_platform` gilt nur, solange das Manifest nichts nennt. Widersprechen sich beide, gilt keine.
 *
 * @internal
 */
final class PlatformRoleSource
{
    /**
     * Angabe aus dem Manifest, sonst aus der Konfiguration; geprüft wird sie dort, wo sie gilt ({@see PlatformAssignments}).
     *
     * @param  'operator_role'|'grant_ability'  $key
     */
    public static function value(string $key): ?string
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $configured = config('eduksx.access_platform.'.$key);
        $configured = is_string($configured) && $configured !== '' ? $configured : null;
        if (! array_key_exists($key, $manifest)) {
            return $configured;
        }
        $named = $manifest[$key];

        return is_string($named) && ($configured === null || $configured === $named) && self::problems($manifest) === [] ? $named : null;
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function problems(array $manifest): array
    {
        $given = array_values(array_filter([AccessManifest::OPERATOR_ROLE, AccessManifest::GRANT_ABILITY], fn (string $key): bool => array_key_exists($key, $manifest)));
        if ($given === []) {
            return [];
        }
        if (($manifest['mode'] ?? null) === 'organization') {
            return array_map(fn (string $key): string => "access.{$key}: nur im Modus platform oder hybrid zulässig (SB7).", $given);
        }
        $light = AccessManifest::functionalPlatformRoles($manifest);
        $roles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $problems = [];
        if (in_array(AccessManifest::OPERATOR_ROLE, $given, true)) {
            $role = $manifest[AccessManifest::OPERATOR_ROLE];
            $granted = is_string($role) ? ($roles[$role] ?? null) : null;
            $why = match (true) {
                ! is_array($granted) || $granted === [] => 'unbekannte oder leere Modulrolle',
                in_array($role, $light, true) => 'eine fachliche Plattformrolle ist nie die Betriebsrolle',
                array_filter($granted, fn (mixed $ability): bool => ! is_string($ability) || AccessManifest::context($manifest, $ability) !== 'platform') !== [] => 'alle Rechte liegen im Kontext platform',
                default => null,
            };
            if ($why !== null) {
                $problems[] = 'access.'.AccessManifest::OPERATOR_ROLE.": {$why} (E82, SB7).";
            }
        }
        if (in_array(AccessManifest::GRANT_ABILITY, $given, true)) {
            $ability = $manifest[AccessManifest::GRANT_ABILITY];
            $definition = is_string($ability) && is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
            $why = match (true) {
                ! is_string($ability) || ! is_array($definition) => 'unbekanntes Recht',
                ($definition['category'] ?? null) !== 'access' || AccessManifest::context($manifest, $ability) !== 'platform' => 'ein Recht im Kontext platform mit category: access',
                array_filter($light, fn (string $role): bool => in_array($ability, (array) ($roles[$role] ?? []), true)) !== [] => 'steht in einer fachlichen Plattformrolle',
                default => null,
            };
            if ($why !== null) {
                $problems[] = 'access.'.AccessManifest::GRANT_ABILITY.": {$why} (E88, SB7).";
            }
        }

        return $problems;
    }
}
