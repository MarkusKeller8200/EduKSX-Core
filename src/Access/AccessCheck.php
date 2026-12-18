<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;

/**
 * Zugriffsprüfung nach dem neuen Rollenmodell aus einem geprüften Claim (docs/KONZEPT-ROLLEN.md «Einheitliche
 * serverseitige Prüfung», Etappe 2a, #148): verbindet Manifest (`eduksx.access`, Schema 2), Claim ({@see RoleClaim}),
 * Sperrstand ({@see AccessState}) und die reine Auswertung ({@see AccessResolver}).
 *
 *     $claim = RoleClaim::read($claims, Module::key(), $organizationId, $audience);
 *     AccessCheck::decide($claim, new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a']]))->allowed;
 *     AccessCheck::scopes($claim, new AccessRequest('pupils.read', $organizationId), ['class', 'site']);   // für die Abfrage
 *     AccessCheck::decidePlatform(PlatformClaim::read($claims, Module::key(), $audience), 'tenants.manage')->allowed;
 *
 * Geprüft wird jedes Mal neu gegen den lokalen Sperrstand: gesperrte Konten, Zuweisungen, Rollen, Gastsitzungen und
 * das Modul, die Konfigurationsversion (E56) und ob der Stand veraltet ist (R38). Die Art des Akteurs (E60) und Step-up
 * (zweiter Faktor, höchstens 15 Minuten alt, R7) liest die Prüfung aus dem Token. Der Claim muss zur Organisation der
 * Frage gehören (R22). Rechte im Plattformkontext prüft `decidePlatform()` gegen den eigenen Claim und den eigenen
 * Sperrstand (R45, E61, E62). Ohne eingeschalteten Sperrstand (`eduksx.access_state.enabled`) wird alles verweigert (R34),
 * ebenso bei lokalem Betrieb in Produktion ohne eigene Bestätigung (E59). Noch nicht angeschlossen sind die Gates von Laravel und die Anmeldung (#162): Module rufen
 * diese Klasse erst produktiv auf, wenn Etappe 2a abgeschlossen ist.
 *
 * @experimental
 */
final class AccessCheck
{
    public static function decide(RoleClaim $claim, AccessRequest $request): AccessDecision
    {
        if (! AccessState::enabled()) {
            return new AccessDecision(false, AccessDecision::STATE_DISABLED, $request->ability);
        }
        if (AccessState::localUnconfirmed()) {
            return new AccessDecision(false, AccessDecision::LOCAL_UNCONFIRMED, $request->ability);
        }
        if (strtolower($request->organizationId) !== $claim->organizationId) {
            return new AccessDecision(false, AccessDecision::NO_PATH, $request->ability);
        }

        return AccessResolver::decide(self::manifest(), AccessState::allowed($claim), $request, $claim->actor, AccessState::isStale($claim->organizationId), $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')));
    }

    /**
     * Prüfung eines Rechts im Plattformkontext aus dem Claim `eduksx_platform` (R45, E61) gegen den Sperrstand der
     * Plattform für dieses Modul (E62): gesperrte Konten, Zuweisungen, Rollen und das Modul, die
     * Konfigurationsversion der Plattform, und ein veralteter Stand verweigert alles.
     */
    public static function decidePlatform(PlatformClaim $claim, string $ability): AccessDecision
    {
        if (! AccessState::enabled()) {
            return new AccessDecision(false, AccessDecision::STATE_DISABLED, $ability);
        }
        if (AccessState::localUnconfirmed()) {
            return new AccessDecision(false, AccessDecision::LOCAL_UNCONFIRMED, $ability);
        }

        return AccessResolver::decidePlatform(self::manifest(), AccessState::allowedPlatform($claim), $ability, $claim->actor, AccessState::isStale(AccessState::PLATFORM), $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')));
    }

    /**
     * Geltungsbereiche je zulässigem Weg für die Einschränkung von Abfragen; leer = nichts sichtbar. `$types` nennt
     * die Typen, die das Modul in seine Abfrage übersetzt; Wege mit anderen Typen entfallen (R21, R34).
     *
     * @param  list<string>  $types
     * @return list<array<string, string>>
     */
    public static function scopes(RoleClaim $claim, AccessRequest $request, array $types): array
    {
        if (! AccessState::enabled() || AccessState::localUnconfirmed() || strtolower($request->organizationId) !== $claim->organizationId) {
            return [];
        }

        return AccessResolver::scopes(self::manifest(), AccessState::allowed($claim), $request, $types, $claim->actor, AccessState::isStale($claim->organizationId), $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC')));
    }

    /** @return array<array-key, mixed> */
    private static function manifest(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }
}
