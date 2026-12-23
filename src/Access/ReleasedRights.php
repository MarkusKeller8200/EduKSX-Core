<?php

namespace EduKSX\Core\Access;

/**
 * Freigegebener Stand der Rechte bei Rollen aus Ident (Architektur KONZEPT-ROLLEN §8k FS4 bis FS9; docs/KONZEPT-ROLLEN.md
 * E113, #468): Ein Recht aus einer Modulrolle gilt nur, wenn die Schule (Plattform: der Plattformbetrieb) es in Ident
 * unter dieser Rolle freigegeben hat und seine Eigenschaften seither gleich sind. Ohne bekannten Stand gibt keine
 * Modulrolle ein Recht.
 *
 * Für lokale Zuweisungen gilt der lokale Stand ({@see ManifestReleases}). In einer Organisation, die Ident führt, muss ein
 * Recht aus einer übergangsweise noch geltenden lokalen Zuweisung in beiden Ständen freigegeben sein (FS7).
 *
 * @internal
 */
final class ReleasedRights
{
    /**
     * Manifest, nach dem dieser Claim geprüft wird.
     *
     * @return array<array-key, mixed>
     */
    public static function forClaim(RoleClaim|PlatformClaim $claim): array
    {
        if (AccessState::sourceOf($claim) === AccessState::IDENT) {
            return self::filtered(self::manifest(), $claim instanceof PlatformClaim ? AccessState::PLATFORM : $claim->organizationId, $claim->version);
        }

        return $claim instanceof PlatformClaim ? self::manifest() : self::local($claim->organizationId);
    }

    /**
     * Manifest für lokale Zuweisungen in dieser Organisation.
     *
     * @return array<array-key, mixed>
     */
    public static function local(string $organizationId): array
    {
        $manifest = ManifestReleases::effective($organizationId);

        return AccessState::connected() && IdentTransitions::installed() && IdentTransitions::concerns($organizationId)
            ? self::filtered($manifest, IdentTransitions::identOrganization($organizationId)) : $manifest;
    }

    /**
     * Manifest für den Umfang eines Notfallzugriffs (FS8): mit einer Plattformrolle aus Ident der Stand aus Ident, soweit
     * Ident die Organisation führt, sonst der lokale. Notfallkonten folgen immer dem lokalen Stand.
     *
     * @return array<array-key, mixed>
     */
    public static function forEmergency(PlatformClaim $claim, string $organizationId): array
    {
        $led = ! AccessState::beside() || IdentTransitions::concerns($organizationId);
        if (! $led || AccessState::sourceOf($claim) !== AccessState::IDENT || LocalStanding::isEmergencyAccount($claim->subject)) {
            return ManifestReleases::effective($organizationId);
        }

        return self::filtered(self::manifest(), IdentTransitions::installed() ? IdentTransitions::identOrganization($organizationId) : $organizationId);
    }

    /**
     * Steht das Recht in mindestens einer Modulrolle dieses Manifests?
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function grants(array $manifest, string $ability): bool
    {
        foreach (is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [] as $abilities) {
            if (is_array($abilities) && in_array($ability, $abilities, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Manifest des laufenden Moduls ohne Rücksicht auf Freigaben.
     *
     * @return array<array-key, mixed>
     */
    public static function manifest(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @param  string|null  $version  Version im Token; ohne Angabe die des jüngsten Abgleichs
     * @return array<array-key, mixed>
     */
    private static function filtered(array $manifest, string $key, ?string $version = null): array
    {
        return ManifestRelease::filter($manifest, AccessState::released($key, $version) ?? []);
    }
}
