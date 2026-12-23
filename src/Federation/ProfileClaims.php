<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Module;
use InvalidArgumentException;

/**
 * Profilabgleich bei der Anmeldung (Core #184, Fall F2, Entscheid K4, Auflage Q2): Nur die Claims aus
 * `eduksx.federation.profile_claims` gehen an das Modul ({@see ProfileSync::syncProfile()}), nur beim Anbieter
 * für Ident, nur im Speicher. Standard: leer, also kein Abgleich. Erlaubt sind höchstens {@see self::ALLOWED}; das Modul
 * begründet jedes Feld in seiner `docs/DATENSCHUTZ.md` (D1), `name` und `locale` nur mit eigenem Zweck. Fehlt ein Claim
 * im Token, kommt er als null an, damit eine Berichtigung oder Entfernung im Modul ankommt. Nennt Ident die E-Mail-Adresse nicht als bestätigt
 * (`email_verified` ist nicht true), fehlt der Schlüssel `email` ganz: Das Modul lässt seine Adresse dann unverändert (#414).
 *
 * **Erst beim Anlegen eines Kontos (KONZEPT-ANMELDUNG FA8, #489):** Verlangt der Anbieter der Art `ident` weder `profile` noch
 * `email` in seinen Scopes, bleibt die gewöhnliche Anmeldung minimal. Core fordert die Angaben dann nur in einer zweiten Anfrage
 * an, nach der bestätigten Hinweisseite und nur für ein neues Konto ({@see OffersAccount}); `syncProfile()` läuft nicht, also
 * bleiben die Angaben bestehender Konten unverändert. Stehen die Scopes beim Anbieter, kommen die Angaben bei jeder Anmeldung;
 * das ist bei der Art `ident` nur ein Übergang und in Produktion abgewiesen.
 *
 * Core legt die Angaben nie in Sitzung, Cache oder Protokoll und nie in eine Ausnahme.
 *
 * @experimental
 */
final class ProfileClaims
{
    public const ALLOWED = ['email', 'given_name', 'family_name', 'name', 'locale'];

    /** Scope, den der Anbieter für den Claim anfordern muss. */
    private const SCOPE = ['email' => 'email', 'given_name' => 'profile', 'family_name' => 'profile', 'name' => 'profile', 'locale' => 'profile'];

    /**
     * Freigegebene Claims; wirft bei unbekannten.
     *
     * @return list<string>
     */
    public static function configured(): array
    {
        $claims = array_values(array_unique(array_map('strval', (array) config('eduksx.federation.profile_claims', []))));
        $unknown = array_diff($claims, self::ALLOWED);
        if ($unknown !== []) {
            throw new InvalidArgumentException('eduksx.federation.profile_claims: nicht erlaubt: '.implode(', ', $unknown).' (nur '.implode(', ', self::ALLOWED).').');
        }

        return $claims;
    }

    /**
     * Fordert dieser Anbieter Name und Adresse nur für ein neues Konto an (#489)?
     *
     * @internal
     */
    public static function onDemand(?Provider $provider): bool
    {
        return $provider !== null && $provider->isIdent() && $provider->key === config('eduksx.federation.ident_provider')
            && array_intersect($provider->scopes, ['profile', 'email']) === [] && array_diff((array) config('eduksx.federation.profile_claims', []), ['locale']) !== [];
    }

    /**
     * Angaben für ein neues Konto nach der Hinweisseite: höchstens Name und E-Mail-Adresse (KONZEPT-ROLLEN GR6), nie die Sprache.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function accountClaims(): array
    {
        return array_values(array_diff(self::configured(), ['locale']));
    }

    /**
     * Scopes für die freigegebenen Angaben, nie mehr als nötig (Q2).
     *
     * @internal
     *
     * @param  list<string>|null  $claims  ohne Angabe alle freigegebenen
     * @return list<string>
     */
    public static function scopes(?array $claims = null): array
    {
        return array_values(array_unique(array_map(fn (string $c): string => self::SCOPE[$c], $claims ?? self::configured())));
    }

    /** Einrichtung prüfen: null, wenn passend; sonst ein Hinweis (Liste ungültig oder Scope beim Anbieter fehlt). */
    public static function misconfiguration(?Provider $provider): ?string
    {
        try {
            $claims = self::configured();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if ($provider === null) {
            return null;
        }
        if (self::onDemand($provider)) {
            return Federation::accounts() instanceof OffersAccount ? null
                : "Anbieter «{$provider->key}» liefert die profile_claims nur für ein neues Konto; das Kontomodell des Moduls setzt Federation\\OffersAccount nicht um.";
        }
        $needed = self::scopes();
        if ($claims !== [] && $provider->isIdent() && Module::isProduction()) {
            return "Anbieter «{$provider->key}» fordert Name oder E-Mail-Adresse bei jeder Anmeldung an; das ist nur auf test erlaubt. Scopes profile und email entfernen, Core fragt dann erst beim Anlegen eines Kontos.";
        }
        $missing = array_diff($needed, $provider->scopes);
        if ($missing !== []) {
            return "Anbieter «{$provider->key}» fordert die Scopes ".implode(', ', $missing).' nicht an, die profile_claims brauchen.';
        }
        // nur anfordern, was gebraucht wird (Q2)
        $extra = array_diff(array_intersect($provider->scopes, ['profile', 'email']), $needed);

        return $extra === [] ? null : "Anbieter «{$provider->key}» fordert ".implode(', ', $extra).' an, ohne dass profile_claims es braucht.';
    }

    /**
     * Freigegebene Angaben aus den geprüften Claims; leer ohne Freigabe oder bei einem anderen Anbieter. Passt die
     * Einrichtung zur Freigabe nicht, scheitert die Anmeldung mit `not_configured` (Q2); `eduksx:anmeldung-pruefen`
     * nennt den Grund. Ohne Freigabe wird nichts geprüft, damit bestehende Einrichtungen weiterlaufen.
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, ?string>
     */
    public static function from(Provider $provider, #[\SensitiveParameter] array $claims): array
    {
        if ($provider->key !== config('eduksx.federation.ident_provider')) {
            return [];
        }
        try {
            $configured = self::configured();
        } catch (InvalidArgumentException $e) {
            throw FederationFailed::because('not_configured', $e);
        }
        if (self::onDemand($provider)) {
            return [];   // nicht angefordert: auch dann nicht übernehmen, wenn der Anbieter sie ungefragt liefert
        }
        if ($configured === []) {
            return [];
        }
        if (self::misconfiguration($provider) !== null) {
            throw FederationFailed::because('not_configured');
        }

        return self::pick($configured, $claims);
    }

    /**
     * Angaben aus der zweiten Anfrage für ein neues Konto (#489).
     *
     * @internal
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, ?string>
     */
    public static function forAccount(#[\SensitiveParameter] array $claims): array
    {
        return self::pick(self::accountClaims(), $claims);
    }

    /**
     * @param  list<string>  $configured
     * @param  array<string, mixed>  $claims
     * @return array<string, ?string>
     */
    private static function pick(array $configured, #[\SensitiveParameter] array $claims): array
    {
        $profile = [];
        foreach ($configured as $claim) {
            $value = $claims[$claim] ?? null;
            if ($claim === 'email' && $value !== null && ($claims['email_verified'] ?? null) !== true) {
                continue;   // unbestätigte Adresse: weder übernehmen noch (als null) die bisherige entfernen (#414)
            }
            $profile[$claim] = is_string($value) && $value !== '' && mb_strlen($value) <= 255 ? $value : null;
        }

        return $profile;
    }
}
