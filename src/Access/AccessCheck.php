<?php

namespace EduKSX\Core\Access;

/**
 * Zugriffsprüfung nach dem neuen Rollenmodell aus einem geprüften Claim (docs/KONZEPT-ROLLEN.md «Einheitliche
 * serverseitige Prüfung», Etappe 2a, #148): verbindet Manifest (`eduksx.access`, Schema 2), Claim ({@see RoleClaim}),
 * Sperrstand ({@see AccessState}) und die reine Auswertung ({@see AccessResolver}).
 *
 *     $claim = RoleClaim::read($claims, Module::key(), $organizationId, $audience);
 *     AccessCheck::decide($claim, new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a']]))->allowed;
 *     AccessCheck::scopes($claim, new AccessRequest('pupils.read', $organizationId));   // für die Abfrage
 *
 * Geprüft wird jedes Mal neu gegen den lokalen Sperrstand: gesperrte Konten, Zuweisungen, Rollen, Gastsitzungen und
 * das Modul, die Konfigurationsversion (E56) und ob der Stand veraltet ist (R38). Der Claim muss zur Organisation der
 * Frage gehören (R22). Ohne eingeschalteten Sperrstand (`eduksx.access_state.enabled`) wird alles verweigert (R34). Noch nicht angeschlossen sind die Gates von Laravel und die Anmeldung (#162): Module rufen
 * diese Klasse erst produktiv auf, wenn Etappe 2a abgeschlossen ist.
 *
 * @experimental
 */
final class AccessCheck
{
    public static function decide(RoleClaim $claim, AccessRequest $request): AccessDecision
    {
        if (! AccessState::enabled()) {
            return new AccessDecision(false, AccessDecision::STALE, $request->ability);
        }
        if (strtolower($request->organizationId) !== $claim->organizationId) {
            return new AccessDecision(false, AccessDecision::NO_PATH, $request->ability);
        }

        return AccessResolver::decide(self::manifest(), AccessState::allowed($claim), $request, AccessState::isStale($claim->organizationId));
    }

    /**
     * Geltungsbereiche je zulässigem Weg für die Einschränkung von Abfragen; leer = nichts sichtbar.
     *
     * @return list<array<string, string>>
     */
    public static function scopes(RoleClaim $claim, AccessRequest $request): array
    {
        if (! AccessState::enabled() || strtolower($request->organizationId) !== $claim->organizationId) {
            return [];
        }

        return AccessResolver::scopes(self::manifest(), AccessState::allowed($claim), $request, AccessState::isStale($claim->organizationId));
    }

    /** @return array<array-key, mixed> */
    private static function manifest(): array
    {
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }
}
