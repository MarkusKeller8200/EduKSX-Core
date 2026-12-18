<?php

namespace EduKSX\Core\Federation;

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
 * - `second_factor`: `acr`/`amr` des Anbieters zählen nur als zweiter Faktor, wenn das für den Anbieter freigegeben ist
 *   (KONZEPT-ANMELDUNG §4, Plan §3 Zeile 4). Vorgabe: nein.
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

    /** Mandanten-Platzhalter von Entra, die mehrere Mandanten zulassen und deshalb verboten sind. */
    public const ENTRA_MULTI_TENANT = ['common', 'organizations', 'consumers'];

    /** Erlaubte Einstellungen; alles andere (z. B. ein versehentlich eingetragenes `client_secret`) wird abgewiesen. */
    public const KEYS = ['kind', 'issuer', 'client_id', 'tenant_id', 'scopes', 'second_factor', 'label'];

    /** @param  list<string>  $scopes */
    private function __construct(
        public string $key,
        public ProviderKind $kind,
        public string $issuer,
        public string $clientId,
        public array $scopes,
        public ?string $tenantId,
        public bool $secondFactor,
        public ?string $label,
    ) {}

    /**
     * Aus der Konfiguration `eduksx.federation.providers.{key}` lesen; wirft bei jedem Verstoss.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(string $key, array $config): self
    {
        if (preg_match('/^[a-z][a-z0-9]{1,30}$/', $key) !== 1 || in_array($key, ['verknuepfen', 'abmelden'], true)) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Schlüssel nur aus Kleinbuchstaben und Ziffern (2 bis 31 Zeichen).");
        }
        $unknown = array_diff(array_map('strval', array_keys($config)), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("Anbieter «{$key}»: unbekannte Einstellung ".implode(', ', $unknown).'; das Client-Geheimnis gehört verschlüsselt in die Einstellungen.');
        }
        $kind = ProviderKind::tryFrom((string) ($config['kind'] ?? ''))
            ?? throw new InvalidArgumentException("Anbieter «{$key}»: Art muss entra oder generic sein.");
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
        } elseif (! self::isHttpsUrl($issuer)) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Aussteller muss eine https-Adresse ohne Anfrage und Fragment sein.");
        }

        $scopes = array_values(array_unique(array_map('strval', (array) ($config['scopes'] ?? ['openid']))));
        if (! in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }
        $ident = app()->bound('config') && $key === config('eduksx.federation.ident_provider');
        $unknown = array_values(array_filter(array_diff($scopes, self::SCOPES), fn (string $s): bool => ! $ident || preg_match(self::IDENT_AUDIENCE_SCOPE, $s) !== 1));
        if ($unknown !== []) {
            throw new InvalidArgumentException("Anbieter «{$key}»: Scopes nicht erlaubt: ".implode(', ', $unknown).' (nur '.implode(', ', self::SCOPES).').');
        }

        $label = isset($config['label']) ? trim((string) $config['label']) : null;

        return new self($key, $kind, $issuer, $clientId, $scopes, $tenantId, (bool) ($config['second_factor'] ?? false), $label === '' ? null : $label);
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
