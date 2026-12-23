<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Module;
use InvalidArgumentException;

/**
 * Einstellungen eines OIDC-Anbieters als Wertobjekt (docs/PLAN-OIDC-CLIENT-2026-12.md §2; KONZEPT-ANMELDUNG §4).
 *
 * - Aussteller nur über https; bei Entra genau `https://login.microsoftonline.com/{tid}/v2.0` mit fester Mandanten-ID,
 *   nie `common`, `organizations` oder `consumers` (Plan §3 Zeile 7).
 * - Scopes: immer `openid`; `profile` und `email` nur, wenn das Modul sie fachlich braucht (Auflage P2). Andere Scopes
 *   werden abgewiesen, damit nichts nachgeladen wird.
 * - Das Client-Geheimnis steht nie hier: es liegt verschlüsselt in den Einstellungen unter secretSetting() (Auflage P3);
 *   unbekannte Schlüssel wie `client_secret` werden abgewiesen.
 * - Art `ident` (#221): zusätzlich `offline_access` (immer gesetzt) und der Audience-Scope von Zitadel; `amr` zählt nur
 *   mit `second_factor`.
 * - `second_factor`: `amr` des Anbieters zählt nur als zweiter Faktor, wenn das für den Anbieter freigegeben ist
 *   (KONZEPT-ANMELDUNG §4, Plan §3 Zeile 4). Vorgabe: nein. Bei Google nicht erlaubt: Google belegt keinen Faktor
 *   (#353, {@see ProviderFactor}).
 * - Google (#353): Aussteller fest `https://accounts.google.com`; `domains` (Pflicht) nennt die Workspace-Domänen, deren
 *   `hd` angenommen wird. `domains` gibt es nur bei Google.
 *
 * @experimental
 */
final readonly class Provider
{
    /** Erlaubte Scopes (Auflage P2). */
    public const SCOPES = ['openid', 'profile', 'email'];

    /**
     * Zusätzlich nur beim Anbieter aus `eduksx.federation.ident_provider`: Zielgruppe der Ident-API bei Zitadel, für den
     * Abruf der Modulliste (#232, Ausnahme zu P2 nach EduKSX-Architektur `PLAN-S3-S6-S7` §3).
     */
    public const IDENT_AUDIENCE_SCOPE = '/^urn:zitadel:iam:org:project:id:[0-9]{1,30}:aud$/';

    /** Zusätzlich nur bei der Art `ident`: Refresh-Token für die Erneuerung der Claims nach höchstens 5 Minuten (#221, P3a). */
    public const OFFLINE_SCOPE = 'offline_access';

    /** Mandanten-Platzhalter von Entra, die mehrere Mandanten zulassen und deshalb verboten sind. */
    public const ENTRA_MULTI_TENANT = ['common', 'organizations', 'consumers'];

    /** Erlaubte Einstellungen; alles andere (z. B. ein versehentlich eingetragenes `client_secret`) wird abgewiesen. */
    public const KEYS = ['kind', 'issuer', 'client_id', 'tenant_id', 'scopes', 'second_factor', 'label', 'domains'];

    /** Fester Aussteller von Google (OpenID-Connect-Referenz von Google, Claim `iss`). */
    public const GOOGLE_ISSUER = 'https://accounts.google.com';

    /** Eine Domäne mit mindestens einem Punkt, Teile aus Buchstaben, Ziffern und Bindestrich (wie Auth\AllowedDomains). */
    private const DOMAIN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /**
     * @param  list<string>  $scopes
     * @param  list<string>  $domains  nur Google: freigegebene Werte für `hd`, klein geschrieben
     */
    private function __construct(
        public string $key,
        public ProviderKind $kind,
        public string $issuer,
        public string $clientId,
        public array $scopes,
        public ?string $tenantId,
        public bool $secondFactor,
        public ?string $label,
        public array $domains = [],
    ) {}

    /**
     * Aus der Konfiguration `eduksx.federation.providers.{key}` lesen; wirft bei jedem Verstoss.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(string $key, array $config): self
    {
        if (preg_match('/^[a-z][a-z0-9]{1,30}$/', $key) !== 1 || in_array($key, ['verknuepfen', 'abmelden', 'konto'], true)) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Schlüssel nur aus Kleinbuchstaben und Ziffern (2 bis 31 Zeichen).");
        }
        $unknown = array_diff(array_map('strval', array_keys($config)), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("Anbieter «{$key}»: unbekannte Einstellung ".implode(', ', $unknown).'; das Client-Geheimnis gehört verschlüsselt in die Einstellungen.');
        }
        $kind = ProviderKind::tryFrom((string) ($config['kind'] ?? ''))
            ?? throw new InvalidArgumentException("Anbieter «{$key}»: Art muss entra, google, generic oder ident sein.");
        $issuer = rtrim(trim((string) ($config['issuer'] ?? '')), '/');
        $clientId = trim((string) ($config['client_id'] ?? ''));
        if ($clientId === '') {
            throw new InvalidArgumentException("Anbieter «{$key}»: Client-ID fehlt.");
        }

        $tenantId = null;
        if ($kind === ProviderKind::Entra) {
            $tenantId = strtolower(trim((string) ($config['tenant_id'] ?? '')));
            if (in_array($tenantId, self::ENTRA_MULTI_TENANT, true) || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $tenantId) !== 1) {
                throw new InvalidArgumentException("Anbieter «{$key}»: Entra braucht eine feste Mandanten-ID (UUID), «common» ist nicht erlaubt.");
            }
            $expected = 'https://login.microsoftonline.com/'.$tenantId.'/v2.0';
            if ($issuer === '') {
                $issuer = $expected;
            }
            if ($issuer !== $expected) {
                throw new InvalidArgumentException("Anbieter «{$key}»: Aussteller passt nicht zur Mandanten-ID.");
            }
        } elseif ($kind === ProviderKind::Google) {
            if ($issuer === '') {
                $issuer = self::GOOGLE_ISSUER;
            }
            if ($issuer !== self::GOOGLE_ISSUER) {
                throw new InvalidArgumentException("Anbieter «{$key}»: Google hat den festen Aussteller ".self::GOOGLE_ISSUER.'.');
            }
        } elseif (! self::isHttpsUrl($issuer)) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Aussteller muss eine https-Adresse ohne Anfrage und Fragment sein.");
        } elseif (str_ends_with((string) parse_url($issuer, PHP_URL_HOST), '.invalid') && Module::isProduction()) {
            // Test-Anbieter (Testing\FakeIdent, P221-13) nie in Produktion
            throw new InvalidArgumentException("Anbieter «{$key}»: Aussteller unter .invalid ist nur für Tests.");
        }

        $scopes = array_values(array_unique(array_map('strval', (array) ($config['scopes'] ?? ['openid']))));
        if (! in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }
        $ident = $kind === ProviderKind::Ident || (app()->bound('config') && $key === config('eduksx.federation.ident_provider'));
        if ($kind === ProviderKind::Ident && ! in_array(self::OFFLINE_SCOPE, $scopes, true)) {
            $scopes[] = self::OFFLINE_SCOPE;   // Erneuerung der Claims ohne neue Anmeldung (R18, #221)
        }
        $unknown = array_values(array_filter(array_diff($scopes, self::SCOPES), fn (string $s): bool => ! $ident || (preg_match(self::IDENT_AUDIENCE_SCOPE, $s) !== 1 && ($kind !== ProviderKind::Ident || $s !== self::OFFLINE_SCOPE))));
        if ($unknown !== []) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Scopes nicht erlaubt: ".implode(', ', $unknown).' (nur '.implode(', ', self::SCOPES).').');
        }

        $secondFactor = (bool) ($config['second_factor'] ?? false);
        $domains = self::domains($key, $kind, $config['domains'] ?? null);
        if ($kind === ProviderKind::Google && $secondFactor) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Google belegt keinen zweiten Faktor; second_factor bleibt aus.");
        }

        $label = isset($config['label']) ? trim((string) $config['label']) : null;

        return new self($key, $kind, $issuer, $clientId, $scopes, $tenantId, $secondFactor, $label === '' ? null : $label, $domains);
    }

    /**
     * Freigegebene Domänen für `hd` (#353): bei Google Pflicht, sonst nicht erlaubt.
     *
     * @return list<string>
     */
    private static function domains(string $key, ProviderKind $kind, mixed $value): array
    {
        if ($kind !== ProviderKind::Google) {
            if ($value !== null) {
                throw new InvalidArgumentException("Anbieter «{$key}»: domains gibt es nur bei Google.");
            }

            return [];
        }
        $list = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []);
        $domains = array_values(array_unique(array_filter(array_map(fn ($d): string => strtolower(trim((string) $d)), $list), fn (string $d): bool => $d !== '')));
        if ($domains === []) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Google braucht mindestens eine freigegebene Domäne (domains).");
        }
        foreach ($domains as $domain) {
            if (preg_match(self::DOMAIN, $domain) !== 1) {
                throw new InvalidArgumentException("Anbieter «{$key}»: «{$domain}» ist keine Domäne.");
            }
        }

        return $domains;
    }

    /** Ist das der Anbieter EduKSX-Ident mit Claims nach spec/v2 (#221)? */
    public function isIdent(): bool
    {
        return $this->kind === ProviderKind::Ident;
    }

    /** Schlüssel der Einstellung (Typ `secret`), unter dem das Client-Geheimnis verschlüsselt liegt. */
    public function secretSetting(): string
    {
        return 'federation.'.$this->key.'.client_secret';
    }

    /** Adresse der Discovery nach OpenID Connect Discovery 1.0 §4. */
    public function discoveryUrl(): string
    {
        return $this->issuer.'/.well-known/openid-configuration';
    }

    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['query'])
            && ! isset($parts['fragment'])
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }
}
