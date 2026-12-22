<?php

namespace EduKSX\Core\Service;

use EduKSX\Core\Federation\AccessTokenVerifier;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Provider;
use Illuminate\Support\Facades\Cache;

/**
 * Zugriffstoken von EduKSX-Ident für Dienste (Client Credentials; KONZEPT-PLATTFORM S2 «Zusatz mit Ident», #417), neben
 * den Servicekonten des Moduls und mit denselben Scopes. Ab Werk aus; einschalten mit
 * `eduksx.service_accounts.ident.enabled` und der Zielgruppe `eduksx.service_accounts.ident.audience`. Anbieter ist
 * `eduksx.federation.ident_provider`; die Routen der Anmeldung braucht es nicht.
 *
 * - Geprüft wird jedes Token ({@see AccessTokenVerifier}); gespeichert wird keines.
 * - Es gelten nur Scopes, die das Modul heute anbietet (`ServiceAccounts::scopes()`), nie alte Namen. Ident nennt sie im
 *   Claim `scope`; ein Token ohne einen solchen Scope hat keinen Zugang.
 * - Protokoll `service_account_audit`: erste Nutzung je Dienst und Stunde, fehlender Scope und abgewiesene Tokens
 *   (gleiche in kurzer Folge nur einmal). Nie das Token.
 *
 * @experimental
 */
final class IdentServiceTokens
{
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
        $caller = new ServiceCaller(ServiceCaller::IDENT, $verified->subject, array_values(array_intersect(array_keys(ServiceAccounts::scopes()), $verified->scopes)), $verified->organizationId);
        if ($caller->scopes !== []) {
            $this->log('ident_token.used', ['service' => $caller->id], 'ok', 3600);
        }

        return $caller;
    }

    /** Fehlender Scope ins Protokoll. */
    public function denied(ServiceCaller $caller, ?string $scope): void
    {
        $this->log('ident_token.used', ['service' => $caller->id, 'scope' => $scope, 'reason' => 'Scope fehlt'], 'denied', 300);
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
        if (! Cache::add('eduksx.ident_token.log.'.hash('sha256', $action.$result.json_encode($details)), 1, $quietSeconds)) {
            return;
        }
        ServiceAccounts::auditModel()::query()->create([
            'actor_label' => 'Dienst über Ident', 'action' => $action, 'details' => $details, 'result' => $result,
        ]);
    }
}
