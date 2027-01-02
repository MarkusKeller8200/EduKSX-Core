<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\AccountOffer;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\ModuleAssignment;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderFactor;
use EduKSX\Core\Federation\TokenClient;
use EduKSX\Core\Federation\TokenSet;
use EduKSX\Core\Module;
use Firebase\JWT\JWT;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Claims von EduKSX-Ident je Anfrage an die Zugriffsprüfung (Core #221; docs/KONZEPT-ROLLEN.md «Claim und Entzug»,
 * R7, R18, R38, E56; Schema `spec/v2/oidc-claims`). Ein Modul mit Schema 2 braucht dafür keinen eigenen Code:
 *
 *     // bootstrap/app.php: nach StartSession und der Anmeldung
 *     $middleware->web(append: [ResolveIdentClaims::class]);   // Middleware des Core (Http)
 *     // AppServiceProvider::boot()
 *     AccessGates::registerFromRequest();
 *
 * **Zustand je Sitzung (P3a, Auflagen P221-2 bis P221-8):** Nach der Anmeldung über den Anbieter der Art `ident`
 * liegen die geprüften Claims (nur {@see KEEP}, nie `eduksx_orgs`) und das Refresh-Token verschlüsselt im Cache. Der
 * Schlüssel ist aus `APP_KEY` und einem zufälligen Griff (256 Bit) abgeleitet; in der Sitzung steht nur der Griff, nie
 * ein Token, das Subjekt oder die Organisation (P3, Q7). Ein Cache-Abzug allein gibt nichts preis; auch die
 * Verzeichnisse je Subjekt und Organisation tragen nur HMAC-Werte. Der Griff wechselt
 * bei jeder Anmeldung und jedem Step-up; der alte Eintrag wird sofort gelöscht. Gelöscht wird ausserdem beim Abmelden
 * (mit Widerruf beim Anbieter), beim Ablauf der Sitzung, bei gescheiterter Erneuerung, bei gesperrtem Konto, bei
 * Löschung von Konto oder Organisation in Ident und wenn eine andere Person angemeldet ist. Die Lebensdauer im Cache
 * ist höchstens die Dauer der Sitzung (Sicherheitsnetz, ersetzt das Löschen nicht). Wird er gelöscht, während eine
 * parallele Anfrage erneuert, entsteht er nicht neu ({@see replace()}, #409).
 *
 * **Je Anfrage ({@see resolve()}):** Vor Ablauf des Tokens (weniger als {@see RENEW_BEFORE} Sekunden) oder wenn die
 * Version im Claim von der Konfigurationsversion im lokalen Sperrstand abweicht (E56), wird mit dem Refresh-Token
 * erneuert, nur bei aktuellem Sperrstand (R38, P221-10). Das neue ID-Token wird voll geprüft und muss dasselbe Subjekt
 * und dieselbe Organisation nennen; sonst endet die Sitzung. Scheitert die Erneuerung, ist der Zustand weg und die
 * Gates verweigern. Danach liegen {@see RoleClaim} und {@see PlatformClaim} in den Anfrage-Attributen
 * ({@see AccessGates::ROLE_CLAIM}, {@see AccessGates::PLATFORM_CLAIM}).
 *
 * **Step-up (R7):** `ResolveIdentClaims::stepUp()` schickt zur Bestätigung beim Anbieter (`prompt=login`, `max_age=0`);
 * der Rücksprung ersetzt den Zustand nur bei gleichem Subjekt, gleicher Organisation, `auth_time` nach dem Start und
 * belegtem, freigegebenem zweiten Faktor ({@see completeStepUp()}, {@see ProviderFactor}).
 *
 * **Zweiter Faktor (#402):** Der Beleg steht in `amr`, nicht in `acr`. Im Zustand bleibt nur das Ergebnis: `amr` ist
 * `['mfa']` oder fehlt; welche Mittel (Passwort, Code, Passkey) die Person verwendet hat, wird verworfen (FA3).
 *
 * @experimental
 */
final class IdentClaims
{
    /** Schlüssel des Griffs in der Sitzung (nur der Griff). */
    public const SESSION = 'eduksx.federation.ident';

    /** Griff des Zustands, der auf das Anlegen eines Kontos wartet ({@see hold()}, #489). */
    public const SESSION_HELD = 'eduksx.federation.ident_held';

    /** Erneuern, wenn das Token in weniger als so vielen Sekunden abläuft. */
    public const RENEW_BEFORE = 30;

    /** Claims, die im Zustand bleiben (Auflage P221-8); alles andere wird verworfen. `amr` nur als Ergebnis ({@see minimize()}). */
    public const KEEP = ['iss', 'sub', 'aud', 'azp', 'exp', 'iat', 'sid', 'auth_time', 'eduksx_roles', 'eduksx_platform'];

    /** Nur mit diesen Angaben (technisch, Rollen, Organisation) wird ein ID-Token für das Abmelden aufbewahrt (FA8). */
    private const LOGOUT_CLAIMS = [...self::KEEP, 'nbf', 'jti', 'nonce', 'at_hash', 'c_hash', 's_hash', 'acr', 'amr', 'client_id', 'eduksx_orgs', 'eduksx_passkey_required'];

    /** Anfrage-Attribut mit dem festen Code, warum keine Claims vorliegen (für Hinweis oder Weiterleitung). */
    public const FAILURE = 'eduksx.ident_claims.failure';

    /** Anfrage-Attribut: Diese Anfrage hat die Sitzung beendet, mit festem Code; die Middleware antwortet dann selbst (#487). */
    public const ENDED = 'eduksx.ident_claims.ended';

    /** Längste Lebensdauer im Cache in Sekunden (absolute Sitzungsdauer, AN5). */
    public const MAX_TTL = 720 * 60;

    /** Höchstdauer der Sperre beim Erneuern: Token-Endpunkt und Schlüsselmenge je bis 10 s, mit Reserve. */
    public const LOCK_SECONDS = 40;

    /** Frühestens nach so vielen Sekunden erneut erneuern, wenn nur die Version abweicht (E56). */
    public const VERSION_RETRY = 60;

    private const PREFIX = 'eduksx.ident_claims.';

    /** So lange bleibt die Löschmarke stehen, deutlich länger als eine Erneuerung dauern kann ({@see LOCK_SECONDS}). */
    private const GONE_SECONDS = 600;

    /**
     * Nach erfolgreicher Anmeldung bzw. Step-up: Zustand neu anlegen (neuer Griff, alter Eintrag gelöscht).
     *
     * @param  array<string, mixed>  $claims  geprüfte Claims ({@see IdTokenVerifier::verifyWithClaims()})
     * @param  int|null  $since  Beginn der Sitzung nach einer Bestätigung; null = jetzt
     */
    public static function store(Request $request, Provider $provider, array $claims, TokenSet $tokens, ?string $nonce, string $accountId, ?int $since = null): void
    {
        if (! $provider->isIdent() || ! $request->hasSession()) {
            return;
        }
        $old = ($oldHandle = self::handle($request)) !== null ? self::drop($oldHandle) : null;
        $request->session()->forget(self::SESSION);
        if ($old !== null && $old['refresh'] !== null && $old['refresh'] !== $tokens->refreshToken && ($oldProvider = self::provider($old)) !== null) {
            TokenClient::revoke($oldProvider, $old['refresh']);   // altes Refresh-Token braucht niemand mehr (D1)
        }
        self::begin($request, $provider, self::state($provider, $claims, $tokens, $nonce, $accountId, $since));
    }

    /**
     * Minimale Tokens der ersten Anfrage aufbewahren, bis das Konto angelegt ist (FA8, AB2, #489): eigener Griff, höchstens
     * {@see AccountOffer::TTL} Sekunden, ohne Konto und ohne Wirkung auf die Zugriffsprüfung. Danach {@see adopt()} oder
     * {@see releaseHeld()}.
     *
     * @internal
     *
     * @param  array<string, mixed>  $claims
     */
    public static function hold(Request $request, Provider $provider, array $claims, TokenSet $tokens, ?string $nonce): void
    {
        self::releaseHeld($request);
        $handle = JWT::urlsafeB64Encode(random_bytes(32));
        $state = self::state($provider, $claims, $tokens, $nonce, '');
        self::save($handle, $state, AccountOffer::TTL);
        self::index($handle, $provider, $state['claims']);   // Sperre und Löschung in Ident erreichen auch ihn
        $request->session()->put(self::SESSION_HELD, $handle);
    }

    /**
     * Wartet noch ein Zustand auf das Konto? Nein nach Ablauf und nach einer Sperre oder Löschung in Ident.
     *
     * @internal
     */
    public static function held(Request $request): bool
    {
        $handle = $request->session()->get(self::SESSION_HELD);

        return is_string($handle) && self::load($handle) !== null;
    }

    /**
     * Aufbewahrten Zustand für das eben angemeldete Konto übernehmen; false, wenn er fehlt.
     *
     * @internal
     */
    public static function adopt(Request $request, Provider $provider, string $accountId): bool
    {
        $handle = $request->session()->pull(self::SESSION_HELD);
        $state = is_string($handle) ? self::drop($handle) : null;
        if ($state === null || $state['provider'] !== $provider->key) {
            self::revokeTaken($state);

            return false;
        }
        self::discard($request);   // Zustand einer früheren Anmeldung in dieser Sitzung
        self::begin($request, $provider, ['account' => $accountId, 'since' => CarbonImmutable::now()->getTimestamp()] + $state);

        return true;
    }

    /**
     * Aufbewahrten Zustand löschen und sein Refresh-Token widerrufen (Abbruch, Verknüpfen, Fehler).
     *
     * @internal
     */
    public static function releaseHeld(Request $request): void
    {
        self::revokeTaken(self::takeHeld($request));
    }

    /**
     * Aufbewahrten Zustand löschen, ohne Aufruf beim Anbieter; danach {@see revokeTaken()}.
     *
     * @internal
     *
     * @return array{provider: string, refresh: ?string, ...}|null
     */
    public static function takeHeld(Request $request): ?array
    {
        $handle = $request->session()->pull(self::SESSION_HELD);

        return is_string($handle) ? self::drop($handle) : null;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at: null, id_token: ?string, since: int}
     */
    private static function state(Provider $provider, array $claims, TokenSet $tokens, ?string $nonce, string $accountId, ?int $since = null): array
    {
        return [
            'provider' => $provider->key,
            'account' => $accountId,
            'claims' => self::minimize($provider, $claims),
            'refresh' => $tokens->refreshToken,
            'nonce_hash' => $nonce !== null ? hash('sha256', $nonce) : null,
            'renewed_at' => null,
            'id_token' => self::logoutHint($claims, $tokens),
            'since' => $since ?? CarbonImmutable::now()->getTimestamp(),
        ];
    }

    /** @param  array{claims: array<string, mixed>, ...}  $state */
    private static function begin(Request $request, Provider $provider, array $state): void
    {
        $handle = JWT::urlsafeB64Encode(random_bytes(32));
        self::save($handle, $state);
        self::index($handle, $provider, $state['claims']);
        $request->session()->put(self::SESSION, $handle);
        $organization = self::organizationOf($state['claims']);
        if ($organization !== null && AccessState::enabled() && AccessState::ident()) {
            AccessState::track($organization);   // Abgleich für diese Organisation aufnehmen (R38)
        }
    }

    /**
     * Darf dieses Token hier anmelden (KONZEPT-ANMELDUNG OA5, #487)? Ohne Rolle für dieses Modul nur, wenn die Installation selbst als
     * «nur Anmeldung» hinterlegt ist ({@see Federation::loginOnly()}); nie aus dem Token abgeleitet. Vor dem Anlegen, Verknüpfen und Anmelden.
     *
     * @internal
     *
     * @param  array<string, mixed>  $claims
     *
     * @throws FederationFailed `organization_mismatch` bei widersprüchlicher Organisation, `organization_returned` nach dem Rückweg (AU4), `no_assignment` ohne Rolle
     */
    public static function assertAccepted(Provider $provider, #[\SensitiveParameter] array $claims): void
    {
        if (! $provider->isIdent()) {
            return;
        }
        if (! self::consistent($claims)) {
            throw FederationFailed::because('organization_mismatch');
        }
        if (self::returned($claims)) {
            throw FederationFailed::because('organization_returned');
        }
        if (! Federation::loginOnly($provider) && self::assigned($provider, $claims, [RoleClaim::PERSON, RoleClaim::GUEST]) === null) {
            throw FederationFailed::because('no_assignment');
        }
    }

    /**
     * Nennt das Token eine Organisation, die auf die lokale Anmeldung zurückgekehrt ist (AU4)? Erst eine neue Zuordnung von Hand gibt sie Ident wieder.
     *
     * @param  array<string, mixed>  $claims
     */
    private static function returned(#[\SensitiveParameter] array $claims): bool
    {
        $organization = self::organizationOf($claims);

        return $organization !== null && IdentTransitions::returned($organization);
    }

    /**
     * Nennen `eduksx_orgs` und `eduksx_roles` dieselbe, einzige Organisation oder beide keine (OA5)?
     *
     * @param  array<string, mixed>  $claims
     */
    private static function consistent(#[\SensitiveParameter] array $claims): bool
    {
        $organizations = $claims['eduksx_orgs'] ?? [];
        $organization = self::organizationOf($claims);
        if (! is_array($organizations)) {
            return false;
        }
        $ids = array_map(fn (mixed $entry): ?string => is_array($entry) && is_string($entry['id'] ?? null) ? strtolower($entry['id']) : null, array_values($organizations));

        return $ids === ($organization === null ? [] : [$organization]);
    }

    /**
     * Zuweisung der Person zu diesem Modul aus den eben geprüften Claims, für das Anlegen eines Kontos (#414); null ohne
     * geltende Rolle, bei ungültigen Claims und bei Anbietern ausser Ident. Speichert nichts.
     *
     * @param  array<string, mixed>  $claims  geprüfte Claims ({@see IdTokenVerifier::verifyWithClaims()})
     */
    public static function assignment(Provider $provider, #[\SensitiveParameter] array $claims): ?ModuleAssignment
    {
        return self::assigned($provider, $claims, [RoleClaim::PERSON]);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  list<string>  $actors  für diese Arten von Handelnden
     */
    private static function assigned(Provider $provider, #[\SensitiveParameter] array $claims, array $actors): ?ModuleAssignment
    {
        $module = config('eduksx.module');
        if (! $provider->isIdent() || Federation::loginOnly($provider) || ! is_string($module) || $module === '' || (AccessState::enabled() && ! AccessState::connected())) {
            return null;   // ohne Adresse von Ident gilt kein Token über Ident (MX21)
        }
        // nur was die Zuweisung ausmacht: eine unbrauchbare Angabe zur Person macht das Token nicht ungültig
        $claims = self::withObjects(array_intersect_key($claims, array_flip([...self::KEEP, 'eduksx_orgs'])));
        $now = CarbonImmutable::now('UTC');
        $roles = [];
        $platformRoles = [];
        $suspended = false;
        try {
            if (isset($claims['eduksx_roles'])) {
                $claim = RoleClaim::read($claims, $module, (string) self::organizationOf($claims), $provider->clientId, $now);
                if (! in_array($claim->actor, $actors, true)) {
                    return null;   // Gäste und Dienste erhalten kein Konto, Dienste melden sich nie an
                }
                $roles = array_values(array_unique(array_map(fn (ClaimEntry $e): string => $e->role, SupplementaryRoles::withoutDetours(ReleasedRights::manifest(), $claim->entriesAt($now)))));
                $suspended = $claim->suspended !== [];
            }
            if (isset($claims['eduksx_platform'])) {
                $platform = PlatformClaim::read($claims, $module, $provider->clientId, $now);
                if (! in_array($platform->actor, $actors, true)) {
                    return null;
                }
                $platformRoles = array_values(array_unique(array_map(fn (PlatformEntry $e): string => $e->role, $platform->entriesAt($now))));
            }
        } catch (InvalidRoleClaim) {
            return null;
        }

        if ($roles === [] && $platformRoles === [] && $suspended) {
            // alle Rollen im Modul ausgesetzt: weiterhin zugewiesen, darum anmelden (VM11); ein neues Konto entsteht damit nicht
            return new ModuleAssignment(self::organizationOf($claims), [], [], false);
        }

        return $roles === [] && $platformRoles === [] ? null : new ModuleAssignment($roles !== [] ? self::organizationOf($claims) : null, $roles, $platformRoles, $platformRoles !== [] || AccessRole::opensAccount((array) config('eduksx.access', []), $roles));
    }

    /**
     * Claims der laufenden Anfrage bereitstellen, bei Bedarf vorher erneuern (Middleware `ResolveIdentClaims`).
     */
    public static function resolve(Request $request): void
    {
        $request->attributes->remove(AccessGates::ROLE_CLAIM);
        $request->attributes->remove(AccessGates::PLATFORM_CLAIM);
        $handle = self::handle($request);
        if ($handle === null) {
            return;
        }
        $state = self::load($handle);
        $provider = $state !== null ? self::provider($state) : null;
        if ($state === null || $provider === null) {
            $request->session()->forget(self::SESSION);

            return;
        }
        $user = Auth::guard(self::guard())->id();
        if ($user === null || (string) $user !== $state['account']) {
            // abgemeldet oder eine andere Person: der Zustand gehört nicht mehr zu dieser Sitzung
            self::discard($request);

            return;
        }
        $organization = self::organizationOf($state['claims']);
        if ($organization !== null && AccessState::enabled() && AccessState::isBlocked($organization, AccessState::ACCOUNT, (string) $state['claims']['sub'])) {
            self::fail($request, 'account_locked', $provider, $state['account']);

            return;
        }

        if (self::returned($state['claims'])) {
            self::fail($request, 'organization_returned', $provider, $state['account']);

            return;
        }

        if (self::needsRenewal($state)) {
            if (! self::stateCurrent($state['claims'])) {
                // Erneuerung nur bei aktuellem Sperrstand (R38); bis zum Ablauf gilt das Token wie ausgestellt
                $request->attributes->set(self::FAILURE, 'state_stale');
            } else {
                $state = self::renew($request, $handle, $provider);
                if ($state === null) {
                    return;
                }
            }
        }

        self::publish($request, $provider, $state['claims']);
    }

    /**
     * Token jetzt erneuern, auch wenn es noch gilt, und die Claims der Anfrage ersetzen: für Abfragen, die Ident nur kurz nach
     * einer eigenen Lieferung beantwortet (Architektur KONZEPT-ROLLEN VM22 k; {@see ModuleRoles}). Höchstens einmal je
     * {@see VERSION_RETRY} Sekunden; false, wenn nicht erneuert wurde. Scheitert die Erneuerung beim Anbieter, endet der Zustand
     * wie sonst auch.
     *
     * @internal
     */
    public static function refresh(Request $request): bool
    {
        $handle = self::handle($request);
        $state = $handle !== null ? self::load($handle) : null;
        $provider = $state !== null ? self::provider($state) : null;
        if ($handle === null || $state === null || $provider === null || $state['refresh'] === null || (string) Auth::guard(self::guard())->id() !== $state['account']
            || ! self::renewable($state) || ! self::stateCurrent($state['claims'])) {
            return false;
        }
        $issued = $state['claims']['iat'] ?? null;
        $request->attributes->remove(AccessGates::ROLE_CLAIM);
        $request->attributes->remove(AccessGates::PLATFORM_CLAIM);
        $state = self::renew($request, $handle, $provider, true);
        if ($state === null) {
            return false;
        }
        self::publish($request, $provider, $state['claims']);

        return ($state['claims']['iat'] ?? null) !== $issued;
    }

    /**
     * Liegt die letzte Lieferung lange genug zurück für eine Erneuerung auf Wunsch?
     *
     * @param  array{claims: array<string, mixed>, ...}  $state
     */
    private static function renewable(array $state): bool
    {
        $issued = $state['claims']['iat'] ?? null;

        return ! is_int($issued) || CarbonImmutable::now()->getTimestamp() - $issued >= self::VERSION_RETRY;
    }

    /** Anbieter des laufenden Zustands, für die Bestätigung (R7); null ohne Zustand. */
    public static function providerKey(Request $request): ?string
    {
        $handle = self::handle($request);
        $state = $handle !== null ? self::load($handle) : null;

        return $state['provider'] ?? null;
    }

    /**
     * Organisation aus den geprüften Claims dieser Sitzung, für das Protokoll (#428); null ohne Claims, bei einer
     * anderen Person oder einem anderen Anbieter.
     */
    public static function organization(Request $request, string $provider): ?string
    {
        $handle = self::handle($request);
        $state = $handle !== null ? self::load($handle) : null;

        return $state !== null && $state['provider'] === $provider && (string) Auth::guard(self::guard())->id() === $state['account'] ? self::organizationOf($state['claims']) : null;
    }

    /**
     * Organisation dieser Sitzung für die Anzeige im Modul (KONZEPT-ANMELDUNG §4b OA9, #464): nur die Kennung aus dem
     * geprüften Token, nie ein Name. Null in einer lokalen Sitzung (auch neben Ident), ohne gültigen Zustand, bei einer
     * anderen Person, nur mit Plattformrollen und bei «nur Anmeldung» ({@see Federation::loginOnly()}). Das Modul zeigt
     * seinen eigenen Namen dazu; für Rechte zählt weiterhin nur die Prüfung des Core. Die Kennung bleibt auch zwischen Ablauf
     * und Erneuerung des Tokens sichtbar, denn die Organisation wechselt innerhalb einer Sitzung nie (OA6).
     */
    public static function sessionOrganization(Request $request): ?string
    {
        $provider = self::providerKey($request);

        return $provider !== null ? self::organization($request, $provider) : null;
    }

    /** Läuft für diese Sitzung ein Zustand beim Anbieter? (Voraussetzung für die Bestätigung, P221-11) */
    public static function active(Request $request, Provider $provider): bool
    {
        $handle = self::handle($request);
        $state = $handle !== null ? self::load($handle) : null;

        return $state !== null && $state['provider'] === $provider->key && (string) Auth::guard(self::guard())->id() === $state['account'];
    }

    /**
     * Rücksprung der Bestätigung (R7, P221-11): gleiches Subjekt, gleiche Organisation, Anmeldung nach dem Start der
     * Bestätigung und mit zweitem Faktor. Sonst `step_up_failed`; bei fremdem Subjekt oder fremder Organisation endet
     * zusätzlich die Sitzung.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function completeStepUp(Request $request, Provider $provider, array $claims, TokenSet $tokens, string $nonce, int $startedAt): void
    {
        $handle = self::handle($request);
        $state = $handle !== null ? self::load($handle) : null;
        $account = (string) Auth::guard(self::guard())->id();
        if ($state === null || $state['provider'] !== $provider->key || $account !== $state['account']) {
            throw FederationFailed::because('step_up_failed');
        }
        $mismatch = self::mismatch($state['claims'], $claims);
        if ($mismatch !== null) {
            self::endSession($request, $mismatch, $provider, $state['account']);

            throw FederationFailed::because($mismatch);
        }
        // nach dem Abgleich der Person und vor dem zweiten Faktor: nur mit Passwort soll der Hinweis auf den Passkey kommen (PM8, #396)
        PasskeyEnforcement::assert($provider, $claims);
        $authTime = $claims['auth_time'] ?? null;
        if (! ProviderFactor::proven($provider, $claims) || ! is_int($authTime) || $authTime < $startedAt - RoleClaim::CLOCK_SKEW) {
            throw FederationFailed::because('step_up_failed');
        }
        self::store($request, $provider, $claims, $tokens, $nonce, $account, $state['since'] ?? null);
        PasskeyEnforcement::rememberProof($request, $provider, $claims, $account);
        FederationAudit::record('step_up.succeeded', $provider->key, $account, organizationId: self::organizationOf($state['claims']));
    }

    /** Zustand der Sitzung löschen und das Refresh-Token beim Anbieter widerrufen (Abmelden, Ablauf der Sitzung). */
    public static function forget(Request $request): void
    {
        self::discard($request);
        if ($request->hasSession()) {
            AccountOffer::close($request);   // offene Hinweisseite in derselben Sitzung (#489)
            self::releaseHeld($request);
        }
    }

    /**
     * Antwort des Anbieters, die nicht in den Zustand kommt (gescheiterte Bestätigung oder Anmeldung, #405): das neue
     * Refresh-Token beim Anbieter widerrufen. Hält die laufende Sitzung dasselbe Token, bleibt es gültig.
     *
     * @internal
     */
    public static function revokeUnused(Request $request, Provider $provider, TokenSet $tokens): void
    {
        if ($tokens->refreshToken === null) {
            return;
        }
        try {
            $handle = self::handle($request);
            $state = $handle !== null ? self::load($handle) : null;
        } catch (\Throwable) {
            $state = null;   // Cache nicht erreichbar: im Zweifel widerrufen (#409)
        }
        if (($state['refresh'] ?? null) !== $tokens->refreshToken) {
            TokenClient::revoke($provider, $tokens->refreshToken);
        }
    }

    /**
     * Ident löscht oder sperrt ein Konto (P221-5): alle Zustände dieses Subjekts löschen. Das Refresh-Token widerruft
     * der Core hier nicht: Es ist mit dem Griff aus der Sitzung verschlüsselt und ohne ihn nicht lesbar (P221-3). Die
     * Ungültigkeit bei Sperre und Löschung ist Sache von Ident (P221-9, offen; Aufteilung zu #409).
     */
    public static function forgetSubject(string $issuer, string $subject): void
    {
        self::forgetIndex(self::indexKey('subject', $issuer."\n".$subject));
    }

    /** Ident löscht eine Organisation (P221-5): alle Zustände mit Claims dieser Organisation löschen. */
    public static function forgetOrganization(string $organizationId): void
    {
        self::forgetIndex(self::indexKey('organization', strtolower($organizationId)));
    }

    /**
     * Erneuern unter Sperre, damit parallele Anfragen das rotierte Refresh-Token nicht doppelt verwenden.
     *
     * @param  bool  $early  auch vor der Zeit ({@see refresh()})
     * @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int}|null
     */
    private static function renew(Request $request, string $handle, Provider $provider, bool $early = false): ?array
    {
        $key = self::key($handle);
        try {
            $metadata = Discovery::metadata($provider);   // vor der Sperre: Abruf beim Anbieter zählt nicht zur Sperrdauer
        } catch (FederationFailed) {
            return self::stillValid($request, $handle, 'refresh_failed');
        }
        try {
            return Cache::lock($key.'.lock', self::LOCK_SECONDS)->block(8, function () use ($request, $handle, $provider, $metadata, $early): ?array {
                $state = self::load($handle);
                if ($state === null) {
                    $request->session()->forget(self::SESSION);

                    return null;
                }
                if (! self::needsRenewal($state) && ! ($early && self::renewable($state))) {
                    return $state;   // eine parallele Anfrage hat schon erneuert
                }
                if ($state['refresh'] === null) {
                    self::fail($request, 'refresh_failed', $provider, $state['account']);

                    return null;
                }
                $tokens = null;
                try {
                    try {
                        $tokens = TokenClient::refresh($provider, $metadata, $state['refresh']);
                        $claims = IdTokenVerifier::verifyWithClaims($provider, $tokens->idToken, null, $state['nonce_hash'])[2];
                    } catch (FederationFailed $e) {
                        self::fail($request, in_array($e->reason, ['refresh_failed', 'not_configured', 'discovery_failed', 'jwks_failed'], true) ? 'refresh_failed' : 'claims_invalid', $provider, $state['account']);
                        if ($tokens !== null && $tokens->refreshToken !== $state['refresh']) {
                            self::revokeUnused($request, $provider, $tokens);   // das rotierte Token kommt nicht mehr in den Zustand (#405)
                        }

                        return null;
                    }
                    $mismatch = self::mismatch($state['claims'], $claims);
                    if ($mismatch !== null) {
                        self::endSession($request, $mismatch, $provider, $state['account']);
                        if ($tokens->refreshToken !== $state['refresh']) {
                            self::revokeUnused($request, $provider, $tokens);
                        }

                        return null;
                    }
                    $renewed = $state;
                    $renewed['claims'] = self::minimize($provider, $claims);
                    $renewed['refresh'] = $tokens->refreshToken;
                    $renewed['id_token'] = self::logoutHint($claims, $tokens);
                    $renewed['renewed_at'] = CarbonImmutable::now()->getTimestamp();
                    if (! self::replace($handle, $renewed)) {
                        // inzwischen abgemeldet, neu bestätigt oder gelöscht: nichts neu anlegen (#409)
                        $request->session()->forget(self::SESSION);
                        if ($tokens->refreshToken !== null) {
                            TokenClient::revoke($provider, $tokens->refreshToken);
                        }

                        return null;
                    }

                    return $renewed;
                } catch (\Throwable $e) {
                    if ($tokens !== null && $tokens->refreshToken !== $state['refresh']) {
                        self::revokeUnused($request, $provider, $tokens);   // unerwarteter Fehler: das neue Token bleibt nicht zurück (#409)
                    }

                    throw $e;
                }
            });
        } catch (LockTimeoutException) {
            // nicht gelöscht: die andere Anfrage erneuert; bis zum Ablauf gilt das Token wie ausgestellt
            return self::stillValid($request, $handle, 'refresh_failed');
        }
    }

    /**
     * Erneuerung jetzt nicht möglich: den Zustand weiter verwenden, solange das Token nicht abgelaufen ist.
     *
     * @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int}|null
     */
    private static function stillValid(Request $request, string $handle, string $reason): ?array
    {
        $request->attributes->set(self::FAILURE, $reason);
        $state = self::load($handle);
        $exp = $state['claims']['exp'] ?? null;

        return $state !== null && is_int($exp) && $exp > CarbonImmutable::now()->getTimestamp() ? $state : null;
    }

    /** @param  array<string, mixed>  $claims */
    private static function publish(Request $request, Provider $provider, array $claims): void
    {
        $module = config('eduksx.module');
        if (! is_string($module) || $module === '') {
            $request->attributes->set(self::FAILURE, 'not_configured');

            return;
        }
        if (! $provider->secondFactor) {
            unset($claims['amr']);   // zählt nur bei freigegebenem zweiten Faktor, auch wenn die Freigabe später endet (Plan §3 Regel 4)
        }
        $claims = self::withObjects($claims);
        $now = CarbonImmutable::now('UTC');
        if (isset($claims['eduksx_roles'])) {
            try {
                // eduksx_orgs ist im Schema Pflicht, gewährt aber keine Rechte und bleibt nicht im Zustand (P221-8)
                $request->attributes->set(AccessGates::ROLE_CLAIM, RoleClaim::read($claims + ['eduksx_orgs' => []], $module, (string) self::organizationOf($claims), $provider->clientId, $now));
            } catch (InvalidRoleClaim) {
                $request->attributes->set(self::FAILURE, 'claims_invalid');
            }
        }
        if (isset($claims['eduksx_platform'])) {
            try {
                $request->attributes->set(AccessGates::PLATFORM_CLAIM, PlatformClaim::read(isset($claims['eduksx_roles']) ? $claims + ['eduksx_orgs' => []] : $claims, $module, $provider->clientId, $now));
            } catch (InvalidRoleClaim) {
                $request->attributes->set(self::FAILURE, 'claims_invalid');
            }
        }
    }

    /**
     * Erneuern? Bei Ablauf immer; bei abweichender Version (E56) höchstens alle {@see VERSION_RETRY} Sekunden, damit
     * eine noch nicht nachgeführte Version bei Ident nicht jede Anfrage erneuert.
     *
     * @param  array{claims: array<string, mixed>, renewed_at?: ?int}  $state
     */
    private static function needsRenewal(array $state): bool
    {
        $claims = $state['claims'];
        $exp = $claims['exp'] ?? null;
        if (! is_int($exp) || $exp - CarbonImmutable::now()->getTimestamp() < self::RENEW_BEFORE) {
            return true;
        }
        $renewed = $state['renewed_at'] ?? null;
        if (! AccessState::enabled() || (is_int($renewed) && CarbonImmutable::now()->getTimestamp() - $renewed < self::VERSION_RETRY)) {
            return false;
        }
        // E56: abweichende Konfigurationsversion → neues Token
        $organization = self::organizationOf($claims);
        $roles = $claims['eduksx_roles'] ?? null;
        if ($organization !== null && is_array($roles)) {
            $known = AccessState::configurationVersion($organization);
            if ($known !== null && $known !== ($roles['version'] ?? null)) {
                return true;
            }
        }
        $platform = $claims['eduksx_platform'] ?? null;
        if (is_array($platform)) {
            $known = AccessState::configurationVersion(AccessState::PLATFORM);
            if ($known !== null && $known !== ($platform['version'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $claims */
    private static function stateCurrent(array $claims): bool
    {
        if (! AccessState::enabled() || ! AccessState::ident()) {
            return true;
        }
        $organization = self::organizationOf($claims);
        if ($organization !== null && AccessState::isStale($organization)) {
            return false;
        }

        return ! isset($claims['eduksx_platform']) || ! AccessState::platformNeeded() || ! AccessState::isStale(AccessState::PLATFORM);
    }

    /**
     * Gleiches Subjekt und gleiche Organisation? Sonst der feste Code (P221-10).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function mismatch(array $before, array $after): ?string
    {
        if (! is_string($after['sub'] ?? null) || ! hash_equals((string) $before['sub'], $after['sub'])) {
            return 'subject_mismatch';
        }
        // eine geänderte Wahl in Ident wirkt nie auf eine laufende Sitzung (OA6); «nur Anmeldung» bindet an keine Organisation
        if (! self::consistent($after) || self::organizationOf($before) !== (Federation::loginOnly() ? null : self::organizationOf($after))) {
            return 'organization_mismatch';
        }

        return null;
    }

    /**
     * `modules` ohne Eintrag ist nach dem Dekodieren eine leere Liste, das Schema verlangt ein Objekt. Sonst gälte ein Token
     * ohne Modulrollen als ungültig, auch wenn die Person Plattformrollen hat.
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private static function withObjects(array $claims): array
    {
        foreach (['eduksx_roles', 'eduksx_platform'] as $name) {
            if (is_array($claims[$name] ?? null) && ($claims[$name]['modules'] ?? null) === []) {
                $claims[$name]['modules'] = (object) [];
            }
        }

        return $claims;
    }

    /** @param  array<string, mixed>  $claims */
    private static function organizationOf(array $claims): ?string
    {
        $roles = $claims['eduksx_roles'] ?? null;
        $id = is_array($roles) ? ($roles['organization_id'] ?? null) : null;

        return is_string($id) && $id !== '' ? strtolower($id) : null;
    }

    /**
     * Nur {@see KEEP}, dazu vom Faktor des Anbieters das Ergebnis als `amr` = `['mfa']`, nie die Rohwerte (FA3, #402).
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private static function minimize(Provider $provider, array $claims): array
    {
        $kept = array_intersect_key($claims, array_flip(self::KEEP));
        if (Federation::loginOnly()) {
            unset($kept['eduksx_roles'], $kept['eduksx_platform']);
        }
        self::reportContradiction($kept['eduksx_roles'] ?? null);

        return ProviderFactor::proven($provider, $claims) ? $kept + ['amr' => [ProviderFactor::MFA]] : $kept;
    }

    /**
     * Führt das Token eine Rolle zugleich als Eintrag und als ausgesetzt, gilt der Eintrag ({@see RoleClaim::$suspended}). Das ist
     * ein Fehler bei Ident: melden, ohne Person, Organisation und Rolle (VM21), höchstens alle fünf Minuten.
     */
    private static function reportContradiction(#[\SensitiveParameter] mixed $roles): void
    {
        $suspended = is_array($roles) && is_array($roles['suspended'] ?? null) ? array_column($roles['suspended'], 'role') : [];
        $module = config('eduksx.module');
        if ($suspended === [] || ! is_string($module)) {
            return;
        }
        $modules = $roles['modules'] ?? null;
        $entries = is_array($modules) && is_array($modules[$module] ?? null) ? $modules[$module] : [];
        if (array_intersect($suspended, array_column($entries, 'role')) !== [] && Cache::add(self::PREFIX.'suspended_contradiction', 1, 300)) {
            Log::warning('eduksx.ident_claims.suspended_contradiction', ['module' => $module]);
        }
    }

    /** @param  bool  $always  auch bei gleichem Fehler in kurzer Folge protokollieren, z. B. jedes Ende einer Sitzung */
    private static function fail(Request $request, string $reason, Provider $provider, string $account, bool $always = false): void
    {
        self::discard($request);
        $request->attributes->set(self::FAILURE, $reason);
        // gleiche Fehler in kurzer Folge nur einmal (P221-12)
        if ($always || Cache::add(self::PREFIX.'audit.'.hash('sha256', $account."\n".$reason), 1, 300)) {
            FederationAudit::record('claims.discarded', $provider->key, $account, $reason);
        }
    }

    /** Fremdes Subjekt oder fremde Organisation: Zustand weg, Sitzung beendet (P221-10, P221-11); im Protokoll nie die abweichende Organisation (OA8). */
    private static function endSession(Request $request, string $reason, Provider $provider, string $account): void
    {
        self::fail($request, $reason, $provider, $account, always: true);
        AccountOffer::close($request);
        self::releaseHeld($request);
        Auth::guard(self::guard())->logout();
        Federation::invalidate($request->session());
        $request->attributes->set(self::ENDED, $reason);
    }

    /**
     * Zustand beim Abmelden durch die Person herausnehmen, noch ohne Aufruf beim Anbieter: Zuerst endet die Sitzung im Modul,
     * dann folgt {@see revokeTaken()} (KONZEPT-ANMELDUNG §4c, AB6). `id_token` ist das zuletzt erhaltene ID-Token, nur als
     * Hinweis für den Aussteller und nie ein Beleg für etwas (AB1, AB4, AB11).
     *
     * @internal `FederationController::logout()`
     *
     * @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int}|null
     */
    public static function take(Request $request): ?array
    {
        $handle = self::handle($request);
        if ($handle === null) {
            return null;
        }
        $request->session()->forget(self::SESSION);

        return self::drop($handle);
    }

    /**
     * Refresh-Token eines herausgenommenen Zustands beim Anbieter widerrufen.
     *
     * @internal
     *
     * @param  array{provider: string, refresh: ?string, ...}|null  $state
     */
    public static function revokeTaken(#[\SensitiveParameter] ?array $state): void
    {
        $provider = $state !== null && $state['refresh'] !== null ? self::provider($state) : null;
        if ($provider !== null) {
            TokenClient::revoke($provider, (string) $state['refresh']);
        }
    }

    /**
     * ID-Token zum Aufbewahren, nur wenn es beim Abmelden etwas bewirkt: Ident beendet damit die Sitzung, die es nennt (AB9).
     * Trägt es Name, Adresse oder sonst eine Angabe ausser {@see LOGOUT_CLAIMS}, wird es nie aufbewahrt, gleich wofür das Modul
     * sie angefordert hat (Architektur FA8). Das Abmelden führt dann über die Seite mit Hinweis (AB7).
     * `eduksx_orgs` kann den Namen der Organisation des Tokens enthalten; er liegt nur in diesem Token, verschlüsselt, und wird nie
     * ausgewertet oder angezeigt (AB1).
     *
     * @param  array<string, mixed>  $claims
     */
    private static function logoutHint(array $claims, TokenSet $tokens): ?string
    {
        foreach (array_keys($claims) as $name) {
            if (! in_array($name, self::LOGOUT_CLAIMS, true) && ! str_starts_with((string) $name, 'urn:zitadel:iam:org:')) {
                return null;
            }
        }

        return is_string($claims['sid'] ?? null) && $claims['sid'] !== '' ? $tokens->idToken : null;
    }

    private static function discard(Request $request): void
    {
        if ($request->hasSession()) {
            $state = self::take($request);
            $request->session()->forget(self::SESSION);
            self::revokeTaken($state);
        }
    }

    private static function handle(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }
        $handle = $request->session()->get(self::SESSION);

        return is_string($handle) && strlen($handle) === 43 ? $handle : null;
    }

    /** @param  array{provider: string}  $state */
    private static function provider(array $state): ?Provider
    {
        try {
            $provider = Federation::provider($state['provider']);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $provider !== null && $provider->isIdent() ? $provider : null;
    }

    private static function guard(): ?string
    {
        $guard = config('eduksx.federation.guard');

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    private static function key(string $handle): string
    {
        return self::PREFIX.hash('sha256', $handle);
    }

    /** Schlüssel aus APP_KEY und Griff (HKDF, Auflage P221-3). */
    private static function encrypter(string $handle): Encrypter
    {
        return new Encrypter(hash_hkdf('sha256', self::appKey(), 32, 'eduksx.ident_claims.v1', $handle), 'aes-256-gcm');
    }

    /** @param  array<string, mixed>  $state */
    private static function save(string $handle, array $state, int $limit = self::MAX_TTL): void
    {
        // nie länger als die Sitzung höchstens dauert, auch nicht nach Erneuerungen (AB4)
        $left = is_int($state['since'] ?? null) ? $state['since'] + self::MAX_TTL - CarbonImmutable::now()->getTimestamp() : self::MAX_TTL;
        $ttl = max(1, min($limit, $left, max(60, (int) config('session.lifetime', 120) * 60)));
        Cache::put(self::key($handle), self::encrypter($handle)->encryptString((string) json_encode($state, JSON_THROW_ON_ERROR)), $ttl);
    }

    /**
     * Abgelaufene Zustände entfernen (AB4): Laravel löscht sie im Cache-Treiber `database` erst beim nächsten Lesen, das nach dem
     * Schliessen des Browsers nie kommt. Redis und Memcached löschen selbst; `file` eignet sich für den Betrieb nicht.
     */
    public static function prune(): int
    {
        return self::pruneStore(Cache::getStore(), Cache::getDefaultDriver(), [self::PREFIX, AccountOffer::PREFIX]);
    }

    /**
     * @internal auch für {@see AccessOrigin::prune()}
     *
     * @param  list<string>  $prefixes
     */
    public static function pruneStore(Store $store, string $name, array $prefixes): int
    {
        if (! $store instanceof DatabaseStore) {
            return 0;
        }
        $table = config('cache.stores.'.$name.'.table', 'cache');

        return $store->getConnection()->table(is_string($table) ? $table : 'cache')
            ->where(function (Builder $query) use ($store, $prefixes): void {
                foreach ($prefixes as $prefix) {
                    $query->orWhere('key', 'like', $store->getPrefix().$prefix.'%');
                }
            })
            ->where('expiration', '<=', CarbonImmutable::now()->getTimestamp())->delete();
    }

    /**
     * Zustand nach der Erneuerung ersetzen, ausser er wurde inzwischen gelöscht. Die Marke steht vor dem Löschen: Wer
     * danach speichert, sieht sie und räumt selbst auf; wer davor speichert, dessen Zustand liest und löscht {@see drop()}.
     *
     * @param  array<string, mixed>  $state
     */
    private static function replace(string $handle, array $state): bool
    {
        $key = self::key($handle);
        if (! Cache::has($key)) {
            return false;
        }
        self::save($handle, $state);
        if (Cache::has($key.'.gone')) {
            Cache::forget($key);

            return false;
        }

        return true;
    }

    /**
     * Zustand löschen und zurückgeben, was zuletzt darin stand.
     *
     * @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int}|null
     */
    private static function drop(string $handle): ?array
    {
        self::markGone(self::key($handle));
        $state = self::load($handle);
        Cache::forget(self::key($handle));

        return $state;
    }

    /** Löschmarke ohne Inhalt; der Schlüssel ist nur der Hash des Griffs. */
    private static function markGone(string $key): void
    {
        Cache::put($key.'.gone', 1, self::GONE_SECONDS);
    }

    /** @return array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int}|null */
    private static function load(string $handle): ?array
    {
        $payload = Cache::get(self::key($handle));
        if (! is_string($payload)) {
            return null;
        }
        try {
            $state = json_decode(self::encrypter($handle)->decryptString($payload), true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
        if (! is_array($state) || ! is_string($state['provider'] ?? null) || ! is_string($state['account'] ?? null) || ! is_array($state['claims'] ?? null) || ! is_string($state['claims']['sub'] ?? null)) {
            return null;
        }

        /** @var array{provider: string, account: string, claims: array<string, mixed>, refresh: ?string, nonce_hash: ?string, renewed_at?: ?int, id_token?: ?string, since?: int} $state */
        return $state;
    }

    /**
     * Verzeichnis je Subjekt und Organisation (nur Hashes der Cache-Schlüssel), damit Ereignisse von Ident löschen können.
     *
     * @param  array<string, mixed>  $claims
     */
    private static function index(string $handle, Provider $provider, array $claims): void
    {
        $keys = [self::indexKey('subject', $provider->issuer."\n".$claims['sub'])];
        $organization = self::organizationOf($claims);
        if ($organization !== null) {
            $keys[] = self::indexKey('organization', $organization);
        }
        foreach ($keys as $index) {
            $add = function () use ($index, $handle): void {
                $entries = array_values(array_filter((array) Cache::get($index, []), fn ($k): bool => is_string($k) && Cache::has($k)));
                $entries[] = self::key($handle);
                Cache::put($index, array_values(array_unique($entries)), self::MAX_TTL);
            };
            try {
                Cache::lock($index.'.lock', 5)->block(3, $add);   // gleichzeitige Anmeldungen verlieren keinen Eintrag (D3)
            } catch (LockTimeoutException) {
                $add();
            }
        }
    }

    /** Schlüssel des Verzeichnisses: HMAC mit einem aus APP_KEY abgeleiteten Schlüssel, nie ein blosser Hash (D2). */
    private static function indexKey(string $kind, string $value): string
    {
        return self::PREFIX.$kind.'.'.hash_hmac('sha256', $value, hash_hkdf('sha256', self::appKey(), 32, 'eduksx.ident_claims.index'));
    }

    private static function appKey(): string
    {
        $appKey = (string) config('app.key');

        return str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
    }

    private static function forgetIndex(string $index): void
    {
        foreach ((array) Cache::pull($index, []) as $key) {
            if (is_string($key) && str_starts_with($key, self::PREFIX)) {
                self::markGone($key);
                Cache::forget($key);
            }
        }
    }

    /**
     * Nennt das geprüfte Token die Betriebsrolle dieses Moduls, jetzt gültig und nicht gesperrt (KONZEPT-ROLLEN §8p PE3)? Fehlt etwas
     * oder ist der Stand von Ident veraltet: nein.
     *
     * @internal für das Verknüpfen
     *
     * @param  array<string, mixed>  $claims
     */
    public static function namesOperator(#[\SensitiveParameter] array $claims, string $audience): bool
    {
        if (! AccessState::enabled() || ! AccessState::beside() || ! isset($claims['eduksx_platform']) || AccessState::isStale(AccessState::PLATFORM, AccessState::IDENT)) {
            return false;
        }
        try {
            $claim = PlatformClaim::read(self::withObjects(array_intersect_key($claims, array_flip([...self::KEEP, 'eduksx_orgs']))), Module::key(), $audience, CarbonImmutable::now());
        } catch (InvalidRoleClaim) {
            return false;
        }
        $role = PlatformAssignments::operatorRole();

        return $claim->actor === RoleClaim::PERSON && array_filter(AccessState::allowedPlatform($claim), fn (PlatformEntry $entry): bool => $entry->role === $role) !== [];
    }
}
