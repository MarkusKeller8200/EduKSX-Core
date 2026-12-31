<?php

namespace EduKSX\Core\Service;

use Closure;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentAccessClient;
use EduKSX\Core\Federation\AccessTokenVerifier;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Module;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Zugriffstoken von EduKSX-Ident für Dienste (Client Credentials; KONZEPT-PLATTFORM S2 «Zusatz mit Ident», #417), neben
 * den Servicekonten des Moduls und mit denselben Scopes. Ab Werk aus; einschalten mit
 * `eduksx.service_accounts.ident.enabled` und der Zielgruppe `eduksx.service_accounts.ident.audience`. Anbieter ist
 * `eduksx.federation.ident_provider`; die Routen der Anmeldung braucht es nicht.
 *
 * - Geprüft wird jedes Token ({@see AccessTokenVerifier}); gespeichert wird keines.
 * - Es gelten nur Scopes, die das Modul heute anbietet (`ServiceAccounts::scopes()`), nie alte Namen. Ident nennt sie im
 *   Claim `scope`; ein Token ohne einen solchen Scope hat keinen Zugang.
 * - Das Token gilt nur für eine Organisation dieser Instanz (`eduksx.service_accounts.ident.organizations` oder
 *   {@see organizationsUsing()}), ein Token des Plattformkontexts nur mit `…ident.platform` (#445). Ohne Angabe keines.
 * - Der Sperrstand von Ident gilt wie bei Personen (KONZEPT-ROLLEN DT7, #454): Ein gesperrter Dienst hat sofort keinen
 *   Zugang. Ist der Stand veraltet, unbekannt oder ausgeschaltet, gibt es ebenfalls keinen (503 statt 401).
 * - Protokoll `service_account_audit`: Zugriffe nach {@see ServiceAccessLog}, dazu fehlender Scope und abgewiesene Tokens
 *   (gleiche in kurzer Folge nur einmal). Nie das Token.
 *
 * @experimental
 */
final class IdentServiceTokens
{
    public const LABEL = 'Dienst über Ident';

    /** Gründe, bei denen das Token gültig sein kann und nur die Prüfung fehlt (503). */
    public const UNAVAILABLE = ['discovery_failed', 'jwks_failed', 'state_stale', 'state_disabled'];

    /** @var (Closure(string): bool)|null */
    private static ?Closure $organizations = null;

    /**
     * Zulässige Organisationen durch das Modul bestimmen, z. B. die aktiven Organisationen einer gemeinsamen Instanz.
     * Geht der Einstellung `organizations` vor; null = wieder die Einstellung.
     *
     * @param  (Closure(string $organizationId): bool)|null  $callback
     */
    public static function organizationsUsing(?Closure $callback): void
    {
        self::$organizations = $callback;
    }

    public static function enabled(): bool
    {
        return config('eduksx.service_accounts.ident.enabled', false) === true;
    }

    /** Sieht das Bearer-Token wie ein JWT aus? Tokens der Servicekonten enthalten nie einen Punkt. */
    public static function supports(#[\SensitiveParameter] ?string $token): bool
    {
        return $token !== null && self::enabled() && substr_count($token, '.') === 2;
    }

    /** Höchstzahl Aufrufe je Dienst und Minute. */
    public static function perMinute(): int
    {
        return max(1, (int) config('eduksx.service_accounts.ident.per_minute', 120));
    }

    /** Einrichtung prüfen: null, wenn passend; sonst ein Hinweis (`eduksx:anmeldung-pruefen`). */
    public static function misconfiguration(): ?string
    {
        return match (true) {
            self::provider() === null => 'eduksx.federation.ident_provider nennt keinen eingerichteten Anbieter.',
            self::audience() === '' => 'eduksx.service_accounts.ident.audience fehlt (Zielgruppe der API dieses Moduls).',
            ServiceAccounts::scopes() === [] => 'Das Modul bietet keine Scopes an (eduksx.service_accounts.scopes).',
            self::$organizations === null && self::organizations() === [] && ! self::platform() => 'Zulässige Organisationen dieser Instanz fehlen (EDUKSX_IDENT_SERVICE_ORGANIZATIONS oder IdentServiceTokens::organizationsUsing()); bis dahin gilt kein Token.',
            array_filter(self::organizations(), fn (string $id): bool => ! Str::isUuid($id)) !== [] => 'eduksx.service_accounts.ident.organizations enthält eine ungültige ID.',
            ! AccessState::enabled() || ! AccessState::connected() => 'Der Sperrstand von Ident ist ausgeschaltet (eduksx.access_state.enabled und ident_url); bis dahin gilt kein Token.',
            ! IdentAccessClient::configured() => 'Der Zugang zum Abgleich mit Ident fehlt (eduksx.access_state); ohne aktuellen Sperrstand gilt kein Token.',
            self::platform() && ! AccessState::platformNeeded() => 'eduksx.service_accounts.ident.platform verlangt ein Manifest im Modus platform oder hybrid; sonst fehlt der Sperrstand der Plattform.',
            default => null,
        };
    }

    /** Token prüfen; wirft FederationFailed mit festem Code. */
    public function authenticate(#[\SensitiveParameter] string $token): ServiceCaller
    {
        try {
            $provider = self::provider() ?? throw FederationFailed::because('not_configured');
            $verified = AccessTokenVerifier::verify($provider, self::audience(), $token);
        } catch (FederationFailed $e) {
            $this->log('ident_token.rejected', ['reason' => $e->reason], 'denied', 300);

            throw $e;
        }
        $problem = self::refused($verified->subject, $verified->organizationId);
        if ($problem !== null) {
            $this->log('ident_token.rejected', ['service' => $verified->subject, 'organization' => $verified->organizationId, 'reason' => $problem], 'denied', 300);

            throw FederationFailed::because($problem);
        }

        return new ServiceCaller(ServiceCaller::IDENT, $verified->subject, array_values(array_intersect(array_keys(ServiceAccounts::scopes()), $verified->scopes)), $verified->organizationId);
    }

    /** Fester Code, wenn ein gültiges Token hier nicht gilt: andere Organisation, gesperrt oder Sperrstand nicht aktuell. */
    private static function refused(string $service, ?string $organizationId): ?string
    {
        if (! ($organizationId === null ? self::platform() : self::serves($organizationId))) {
            return 'service_organization';
        }
        if (! AccessState::enabled() || ! AccessState::connected()) {
            return 'state_disabled';
        }
        $key = $organizationId ?? AccessState::PLATFORM;
        // eine bekannte Sperre gilt auch bei veraltetem Stand
        if (AccessState::isBlocked($key, AccessState::ACCOUNT, $service) || AccessState::isBlocked($key, AccessState::MODULE, Module::key())) {
            return 'service_blocked';
        }
        if (! AccessState::isStale($key, AccessState::IDENT)) {
            return null;
        }
        if ($organizationId !== null && ! AccessState::known($organizationId, AccessState::IDENT)) {
            AccessState::track($organizationId);   // wie bei der ersten Anmeldung (R38): Abgleich für diese Organisation aufnehmen
        }
        if (IdentAccessClient::configured() && Cache::add('eduksx.ident_token.sync.'.$key, 1, 30)) {
            app()->terminating(fn () => AccessState::sync($key));
        }

        return 'state_stale';
    }

    private static function serves(string $organizationId): bool
    {
        return self::$organizations !== null ? (self::$organizations)($organizationId) === true : in_array($organizationId, self::organizations(), true);
    }

    /** @return list<string> */
    private static function organizations(): array
    {
        $ids = config('eduksx.service_accounts.ident.organizations');
        $ids = is_string($ids) ? explode(',', $ids) : (array) $ids;

        return array_values(array_filter(array_map(fn (mixed $id): string => is_string($id) ? strtolower(trim($id)) : '', $ids), fn (string $id): bool => $id !== ''));
    }

    private static function platform(): bool
    {
        return config('eduksx.service_accounts.ident.platform', false) === true;
    }

    /** Fehlender Scope ins Protokoll. */
    public function denied(ServiceCaller $caller, ?string $scope): void
    {
        $this->log('ident_token.used', ['service' => $caller->id, 'organization' => $caller->organizationId, 'scope' => $scope, 'reason' => 'Scope fehlt'], 'denied', 300);
    }

    private static function provider(): ?Provider
    {
        $key = config('eduksx.federation.ident_provider');

        return is_string($key) && $key !== '' ? Federation::provider($key) : null;
    }

    private static function audience(): string
    {
        $audience = config('eduksx.service_accounts.ident.audience');

        return is_string($audience) ? trim($audience) : '';
    }

    /** @param  array<string, ?string>  $details */
    private function log(string $action, array $details, string $result, int $quietSeconds): void
    {
        $key = 'eduksx.ident_token.log.'.hash('sha256', $action.$result.json_encode($details));
        if (! Cache::add($key, 1, $quietSeconds)) {
            return;
        }
        try {
            ServiceAccounts::auditModel()::query()->create([
                'actor_label' => self::LABEL, 'action' => $action, 'details' => $details, 'result' => $result,
            ] + ServiceAccessLog::organization($details['organization'] ?? null));   // sonst sieht die Schule den Eintrag nicht
        } catch (Throwable $e) {
            Cache::forget($key);

            throw $e;
        }
    }
}
