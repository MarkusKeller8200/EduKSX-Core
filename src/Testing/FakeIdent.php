<?php

namespace EduKSX\Core\Testing;

use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LogicException;
use OpenSSLAsymmetricKey;

/**
 * Test-Anbieter für EduKSX-Ident (#221, Auflage P221-13): Discovery, Schlüsselmenge, Token-Endpunkt (Code und
 * Refresh-Token mit Rotation) und Widerruf über `Http::fake`, mit Claims nach `spec/v2/oidc-claims`. Für Tests im Core
 * und in Modulen; ausserhalb der Testumgebung wirft er. Der Schlüssel entsteht zur Laufzeit, der Aussteller liegt unter
 * `.invalid` und wird in Produktion abgewiesen. Nur erfundene Kennungen, keine Namen oder Adressen.
 *
 *     // defineEnvironment(): Routen entstehen beim Start, deshalb vorher einschalten
 *     $app['config']->set('eduksx.federation.routes', true);
 *     // setUp()
 *     $ident = FakeIdent::install(module: 'registry');
 *     $ident->organization = '7f0c…'; $ident->roles = ['registry' => [[…Eintrag nach Schema…]]];
 *     $callback = $ident->authorize($this->get('/anmelden/extern/ident')->headers->get('Location'));
 *     $this->get($callback);   // angemeldet, Claims im Zustand
 *
 * @experimental
 */
final class FakeIdent
{
    public const ISSUER = 'https://ident.eduksx.invalid';

    public const KID = 'fake-ident-1';

    private static ?OpenSSLAsymmetricKey $signingKey = null;

    /** Pseudonymes Subjekt (erfunden). */
    public string $subject = 'fake-sub-0001';

    public string $organization = '00000000-0000-4000-8000-000000000001';

    /**
     * Zugehörigkeiten der Person (#439): Mit einer Liste wählt der Test-Anbieter wie Ident die mit `urn:eduksx:org:<ID>`
     * angeforderte Organisation; fremd angefordert oder mehrere ohne Angabe: keine Rollen. null = immer `$organization`.
     *
     * @var list<string>|null
     */
    public ?array $memberships = null;

    /** Version der Berechtigungskonfiguration in `eduksx_roles`. */
    public string $version = 'v1';

    /** @var array<string, list<array<string, mixed>>>|null Einträge je Modul für `eduksx_roles`; ab Werk eine Rolle, die kein Manifest kennt (Ident stellt kein Token ohne Rolle aus, OA4); null = kein Claim, mit leerem `eduksx_orgs` wie bei «nur Anmeldung» */
    public ?array $roles = [];

    /** @var list<array{role: string, since: string, until: string}> Im Modul ausgesetzte Rollen (`eduksx_roles.suspended`, #509) */
    public array $suspended = [];

    /** @var array{version: string, actor: string, modules: array<string, list<array<string, mixed>>>}|null */
    public ?array $platform = null;

    public string $actor = 'person';

    /** Anmeldung mit zweitem Faktor: `amr` = `pwd`, `otp`, `mfa` wie bei Zitadel; sonst nur `pwd` (#402). */
    public bool $mfa = false;

    /** @var list<string>|null `amr` genau so ausstellen (z. B. Passkey: `['user', 'mfa']`); null = nach {@see} */
    public ?array $amr = null;

    /** Merkmal `eduksx_passkey_required` (#396, PM1); null = Ident liefert es nicht. Andere Werte nur für Tests eines Fehlers. */
    public mixed $passkeyRequired = null;

    /** Zeitpunkt der Anmeldung (`auth_time`); null = jetzt bei jeder Anmeldung über den Code. */
    public ?int $authTime = null;

    /** Sitzung beim Anbieter (`sid`); null = kein Claim. */
    public ?string $sid = 'fake-sid-0001';

    /** false: Der Anbieter übergeht `prompt=login` und nimmt seine offene Sitzung (`auth_time` bleibt), #419. */
    public bool $freshLogin = true;

    /** @var array<string, mixed> Weitere Claims des ID-Tokens, z. B. erfundene Profilangaben (`email`, `email_verified`); diese nur mit dem Scope `email` bzw. `profile` (#489). */
    public array $extraClaims = [];

    /** Laufzeit der ID-Tokens in Sekunden (R18: höchstens 300). */
    public int $lifetime = 300;

    /** Token-Endpunkt: `ok`, `invalid_grant` (Refresh-Token abgelehnt), `no_id_token` (Antwort ohne ID-Token), `refused` (Ident stellt kein Token aus), `invalid_client` oder `down` (Fehler 503). */
    public string $mode = 'ok';

    /** false: Erneuerung liefert kein neues Refresh-Token (ohne Rotation). */
    public bool $rotate = true;

    /** Anzahl Erneuerungen über das Refresh-Token. */
    public int $refreshes = 0;

    /** @var list<string> Widerrufene Refresh-Tokens. */
    public array $revoked = [];

    /** @var list<array<string, string>> Abmeldungen mit ID-Token (`id_token_hint`), von Server zu Server (#456). */
    public array $endedSessions = [];

    /** false: Ident nimmt den Hinweis beim Abmelden nicht an. */
    public bool $acceptLogoutHint = true;

    /** @var list<array<string, string>> Parameter der Weiterleitungen zum Anbieter. */
    public array $authorizations = [];

    /** @var array<string, array{nonce: ?string, scope: string, requested: ?string}> Angaben der Weiterleitung je Code */
    private array $codes = [];

    /** Angeforderte Organisation; gilt auch für die Erneuerung. */
    private ?string $requested = null;

    /** Verlangte Scopes; gelten auch für die Erneuerung. */
    private string $scope = '';

    /** @var array<string, string> gültige Refresh-Tokens mit den Scopes, für die sie gelten */
    private array $validRefresh = [];

    private function __construct(public readonly string $key, public readonly string $clientId) {}

    /**
     * Anbieter `$key` der Art `ident` einrichten und den Anbieter nachstellen. Setzt `eduksx.module` und das
     * Client-Geheimnis über die Umgebung. Die Routen der Federation (`eduksx.federation.routes`) muss der Test schon in
     * `defineEnvironment()` einschalten.
     */
    public static function install(string $module, string $key = 'ident', string $clientId = 'fake-client-1', bool $secondFactor = true): self
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('FakeIdent gibt es nur in Tests.');
        }
        $fake = new self($key, $clientId);
        $fake->roles = [$module => [['role' => 'fake_role', 'scopes' => ['organization' => $fake->organization], 'inherited' => false, 'assignment' => 'fake-assignment-0001', 'source_role' => 'pedagogy.teacher']]];
        config([
            'eduksx.module' => $module,
            'eduksx.federation.providers.'.$key => ['kind' => 'ident', 'issuer' => self::ISSUER, 'client_id' => $clientId, 'second_factor' => $secondFactor],
        ]);
        putenv('EDUKSX_FEDERATION_'.strtoupper($key).'_SECRET=fake-secret-0001');
        self::$signingKey ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]) ?: throw new LogicException('Kein Schlüssel.');
        $details = (array) openssl_pkey_get_details(self::$signingKey);
        $jwk = ['kty' => 'RSA', 'kid' => self::KID, 'alg' => 'RS256', 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])];
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/oauth/v2/authorize',
                'token_endpoint' => self::ISSUER.'/oauth/v2/token',
                'jwks_uri' => self::ISSUER.'/oauth/v2/keys',
                'end_session_endpoint' => self::ISSUER.'/oidc/v1/end_session',
                'revocation_endpoint' => self::ISSUER.'/oauth/v2/revoke',
            ]),
            self::ISSUER.'/oauth/v2/keys' => Http::response(['keys' => [$jwk]]),
            self::ISSUER.'/oauth/v2/token' => fn (ClientRequest $request) => $fake->token($request),
            self::ISSUER.'/oauth/v2/revoke' => function (ClientRequest $request) use ($fake) {
                parse_str($request->body(), $form);
                $token = is_string($form['token'] ?? null) ? $form['token'] : '';
                $fake->revoked[] = $token;
                unset($fake->validRefresh[$token]);

                return Http::response('', 200);
            },
            self::ISSUER.'/oidc/v1/end_session' => function (ClientRequest $request) use ($fake) {
                parse_str($request->body(), $form);
                /** @var array<string, string> $form */
                $fake->endedSessions[] = $form;

                return $fake->acceptLogoutHint ? Http::response('', 302, ['Location' => $form['post_logout_redirect_uri'] ?? '']) : Http::response(['error' => 'invalid_request'], 400);
            },
        ]);

        return $fake;
    }

    /** Ident zieht alle Refresh-Tokens zurück (z. B. nach einer Sperre). */
    public function revokeAll(): void
    {
        $this->validRefresh = [];
    }

    /**
     * Weiterleitung zum Anbieter auswerten und die Rücksprungadresse mit Code bilden (wie nach einer Anmeldung).
     */
    public function authorize(string $location): string
    {
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        $this->authorizations[] = $query;
        $code = 'fake-code-'.count($this->authorizations);
        $requested = preg_match('/(?:^| )urn:eduksx:org:(\S+)/', $query['scope'] ?? '', $match) === 1 ? $match[1] : null;
        $this->codes[$code] = ['nonce' => $query['nonce'] ?? null, 'scope' => $query['scope'] ?? '', 'requested' => $requested];
        if (($query['prompt'] ?? null) === 'login' && $this->freshLogin) {
            $this->authTime = CarbonImmutable::now()->getTimestamp();
        }

        return $query['redirect_uri'].'?'.http_build_query(['code' => $code, 'state' => $query['state'], 'iss' => self::ISSUER]);
    }

    /**
     * Claims eines ID-Tokens wie Ident sie ausstellt (für eigene Prüfungen).
     *
     * @return array<string, mixed>
     */
    public function claims(?string $nonce = null): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = ['iss' => self::ISSUER, 'sub' => $this->subject, 'aud' => $this->clientId, 'iat' => $now, 'exp' => $now + $this->lifetime, 'auth_time' => $this->authTime ?? $now];
        if ($this->sid !== null) {
            $claims['sid'] = $this->sid;
        }
        if ($nonce !== null) {
            $claims['nonce'] = $nonce;
        }
        $claims['amr'] = $this->amr ?? ($this->mfa ? ['pwd', 'otp', 'mfa'] : ['pwd']);
        if ($this->passkeyRequired !== null) {
            $claims['eduksx_passkey_required'] = $this->passkeyRequired;
        }
        if ($this->roles !== null) {
            $organization = $this->organization();
            // nur die Organisation des Tokens, nie die übrigen Zugehörigkeiten (OA4)
            $claims['eduksx_orgs'] = $organization !== null ? [['id' => $organization, 'name' => 'Schule Beispiel']] : [];
            if ($organization !== null) {
                $claims['eduksx_roles'] = ['organization_id' => $organization, 'version' => $this->version, 'actor' => $this->actor, 'modules' => (object) $this->roles] + ($this->suspended === [] ? [] : ['suspended' => $this->suspended]);
            }
        } elseif ($this->platform === null) {
            $claims['eduksx_orgs'] = [];
        }
        if ($this->platform !== null) {
            $claims['eduksx_platform'] = $this->platform;
        }

        return $this->extraClaims + $claims;
    }

    /**
     * Logout-Token für die Abmeldung vom Anbieter (Back-Channel-Logout, #415), für dieses Subjekt und diese Sitzung.
     *
     * @param  array<string, mixed>  $claims  abweichende Claims; null entfernt einen (z. B. `['sid' => null]`)
     */
    public function logoutToken(array $claims = [], string $type = 'logout+jwt'): string
    {
        $now = CarbonImmutable::now()->getTimestamp();

        return self::sign(array_filter($claims + [
            'iss' => self::ISSUER, 'aud' => $this->clientId, 'iat' => $now, 'exp' => $now + 120, 'jti' => 'fake-jti-'.bin2hex(random_bytes(8)),
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object) []], 'sub' => $this->subject, 'sid' => $this->sid,
        ], fn (mixed $value): bool => $value !== null), $type);
    }

    /**
     * Zugriffstoken eines Dienstes aus Client Credentials (#417), wie Ident es ausstellt.
     *
     * @param  list<string>  $scopes  Rechte im Claim `scope`
     * @param  array<string, mixed>  $claims  abweichende Claims; null entfernt einen
     */
    public function serviceToken(string $audience, array $scopes, array $claims = [], string $type = 'JWT'): string
    {
        $now = CarbonImmutable::now()->getTimestamp();

        return self::sign(array_filter($claims + [
            'iss' => self::ISSUER, 'sub' => 'fake-service-0001', 'client_id' => 'fake-service-0001', 'aud' => [$audience], 'iat' => $now, 'nbf' => $now,
            'exp' => $now + $this->lifetime, 'jti' => 'fake-jti-'.bin2hex(random_bytes(8)), 'scope' => implode(' ', $scopes),
            'eduksx_orgs' => [['id' => $this->organization, 'name' => 'Schule Beispiel']],
            'eduksx_roles' => ['organization_id' => $this->organization, 'version' => $this->version, 'actor' => 'service', 'modules' => (object) []],
        ], fn (mixed $value): bool => $value !== null), $type);
    }

    /**
     * Beliebige Claims mit dem Schlüssel des nachgestellten Anbieters unterschreiben.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function sign(array $claims, string $type = 'JWT'): string
    {
        return JWT::encode($claims, self::$signingKey ?? throw new LogicException('Kein Schlüssel.'), 'RS256', self::KID, ['typ' => $type]);
    }

    /** Organisation des Tokens, gewählt wie in Ident. */
    private function organization(): ?string
    {
        if ($this->memberships === null) {
            return $this->organization;
        }
        if ($this->requested !== null) {
            return in_array($this->requested, $this->memberships, true) ? $this->requested : null;
        }

        return count($this->memberships) === 1 ? $this->memberships[0] : null;
    }

    /**
     * Name und Adresse nur mit dem passenden Scope, wie Zitadel (#489).
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private function scoped(array $claims): array
    {
        $scopes = explode(' ', $this->scope);
        $hidden = [...(in_array('email', $scopes, true) ? [] : ['email', 'email_verified']), ...(in_array('profile', $scopes, true) ? [] : ['name', 'given_name', 'family_name', 'locale'])];

        return array_diff_key($claims, array_flip($hidden));
    }

    private function token(ClientRequest $request): mixed
    {
        parse_str($request->body(), $form);
        if ($this->mode === 'down') {
            return Http::response(['error' => 'temporarily_unavailable'], 503);
        }
        if ($this->mode === 'refused') {
            return Http::response(['error' => 'invalid_request'], 403);   // wie Zitadel nach der Ablehnung durch die Brücke (#504)
        }
        if ($this->mode === 'invalid_client') {
            return Http::response(['error' => 'invalid_client'], 401);
        }
        $grant = $form['grant_type'] ?? null;
        $nonce = null;
        if ($grant === 'refresh_token') {
            $presented = is_string($form['refresh_token'] ?? null) ? $form['refresh_token'] : '';
            if ($this->mode === 'invalid_grant' || ! isset($this->validRefresh[$presented])) {
                return Http::response(['error' => 'invalid_grant'], 400);
            }
            $this->refreshes++;
            $this->scope = $this->validRefresh[$presented];   // die Erneuerung liefert, was die Anmeldung verlangt hat
            if (! $this->rotate) {
                return Http::response(['id_token' => JWT::encode($this->scoped($this->claims()), self::$signingKey ?? throw new LogicException('Kein Schlüssel.'), 'RS256', self::KID), 'token_type' => 'Bearer', 'expires_in' => $this->lifetime]);
            }
            unset($this->validRefresh[$presented]);   // Rotation
        } elseif ($grant === 'authorization_code') {
            ['nonce' => $nonce, 'scope' => $this->scope, 'requested' => $this->requested] = $this->codes[is_string($form['code'] ?? null) ? $form['code'] : ''] ?? ['nonce' => null, 'scope' => $this->scope, 'requested' => $this->requested];
            $this->authTime ??= CarbonImmutable::now()->getTimestamp();
        } else {
            return Http::response(['error' => 'unsupported_grant_type'], 400);
        }
        $refresh = 'fake-refresh-'.bin2hex(random_bytes(8));
        $offline = in_array('offline_access', explode(' ', $this->scope), true);
        if ($offline) {
            $this->validRefresh[$refresh] = $this->scope;
        }

        return Http::response(($this->mode === 'no_id_token' ? [] : [
            'id_token' => JWT::encode($this->scoped($this->claims($nonce)), self::$signingKey ?? throw new LogicException('Kein Schlüssel.'), 'RS256', self::KID),
        ]) + [
            'access_token' => 'fake-access-'.bin2hex(random_bytes(8)),
            'token_type' => 'Bearer',
            'expires_in' => $this->lifetime,
        ] + ($offline ? ['refresh_token' => $refresh] : []));
    }
}
