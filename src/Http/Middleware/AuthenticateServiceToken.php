<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Module;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Service\IdentServiceTokens;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceAccountToken;
use EduKSX\Core\Service\ServiceCaller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * API nur mit Token eines Servicekontos (#51, Quelle Glossary): «Authorization: Bearer <modul>_sa_…», optional mit
 * Scope (`eduksx.service-token:glossary:terms.read`). Keine Sitzung, kein Cookie; das Token steht danach unter dem
 * Attribut «service_token». Gültiges Token ohne Scope → 403 (RFC 6750), sonst 401 – beides als problem+json.
 *
 * Mit `eduksx.service_accounts.ident.enabled` nimmt sie zusätzlich Zugriffstoken von Ident an (Client Credentials, #417):
 * gleiche Scopes, gleiche Fehler, dazu ein Abruflimit je Dienst (429). Wer aufruft, steht bei beiden Arten als
 * {@see ServiceCaller} unter «service_caller»; «service_token» gibt es nur bei Servicekonten. Zugelassene Zugriffe hält
 * {@see ServiceAccessLog} bei beiden Arten gleich fest (#446).
 *
 * @experimental
 */
final class AuthenticateServiceToken
{
    public function __construct(private readonly ServiceAccounts $accounts, private readonly IdentServiceTokens $ident) {}

    public function handle(Request $request, Closure $next, ?string ...$scope): Response
    {
        // Laravel trennt Parameter am Doppelpunkt nicht, aber am Komma: Scope wieder zusammensetzen
        $needed = $scope === [] || $scope === [null] ? null : implode(',', array_filter($scope, 'is_string'));
        [$caller, $token] = $this->identify($request, $needed);
        ServiceAccessLog::record($request, $caller, $needed, $token);
        if ($token !== null) {
            $request->attributes->set('service_token', $token);
        }
        $request->attributes->set(ServiceCaller::ATTRIBUTE, $caller);

        $response = $next($request);
        ServiceAccessLog::assertRecorded($request, $response);

        return $response;
    }

    /**
     * Wer aufruft, geprüft, aber noch ohne Eintrag zum Zugriff: Den schreibt, wer danach Daten herausgibt ({@see ServiceAccessLog::record()}).
     *
     * @internal auch für MCP-Server (#651), deren Werkzeuge je einen eigenen Scope verlangen
     *
     * @return array{0: ServiceCaller, 1: ServiceAccountToken|null}
     *
     * @throws ProblemException 401, 403, 429 oder 503
     */
    public function identify(Request $request, ?string $needed): array
    {
        $realm = Module::key();
        $bearer = $request->bearerToken();
        if ($bearer !== null && IdentServiceTokens::supports($bearer)) {
            return [$this->identCaller($bearer, $needed, $realm), null];
        }
        $token = $this->accounts->authenticate($bearer, $needed);
        if ($token === null && $needed !== null && $this->accounts->lacksScope($bearer, $needed)) {
            throw self::insufficientScope($realm, $needed);
        }
        if ($token === null) {
            throw ProblemException::common(401, 'unauthenticated', 'Gültiges Token eines Servicekontos nötig.', [
                'WWW-Authenticate' => 'Bearer realm="'.$realm.'"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return [new ServiceCaller(ServiceCaller::ACCOUNT, (string) $token->account->getKey(), ServiceAccounts::current($token->account->scopes), $token->account->organization_id), $token];
    }

    /** Dienst mit Zugriffstoken von Ident: gültig, innerhalb des Abruflimits und mit dem verlangten Scope. */
    private function identCaller(#[\SensitiveParameter] string $bearer, ?string $needed, string $realm): ServiceCaller
    {
        try {
            $caller = $this->ident->authenticate($bearer);
        } catch (FederationFailed $e) {
            if (in_array($e->reason, IdentServiceTokens::UNAVAILABLE, true)) {
                throw ProblemException::common(503, 'service_unavailable', 'Das Token lässt sich im Moment nicht prüfen.', ['Retry-After' => '60', 'Cache-Control' => 'no-store']);
            }

            throw ProblemException::common(401, 'unauthenticated', 'Gültiges Zugriffstoken nötig.', [
                'WWW-Authenticate' => 'Bearer realm="'.$realm.'", error="invalid_token"',
                'Cache-Control' => 'no-store',
            ]);
        }
        $limit = 'eduksx-ident-service:'.PseudonymousKey::of('eduksx-ident-service', $caller->id);
        if (RateLimiter::tooManyAttempts($limit, IdentServiceTokens::perMinute())) {
            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Anfragen dieses Dienstes.', ['Retry-After' => (string) RateLimiter::availableIn($limit), 'Cache-Control' => 'no-store']);
        }
        RateLimiter::hit($limit, 60);
        // auch ohne verlangten Scope braucht es mindestens einen des Moduls: sonst genügte ein beliebiges Token von Ident
        if ($caller->scopes === [] || ($needed !== null && ! $caller->hasScope($needed))) {
            $this->ident->denied($caller, $needed);

            throw self::insufficientScope($realm, $needed);
        }

        return $caller;
    }

    private static function insufficientScope(string $realm, ?string $needed): ProblemException
    {
        return ProblemException::common(403, 'forbidden', $needed !== null ? "Dem Token fehlt der Scope «{$needed}»." : 'Dem Token fehlt ein Scope dieses Moduls.', [
            'WWW-Authenticate' => 'Bearer realm="'.$realm.'", error="insufficient_scope"'.($needed !== null ? ', scope="'.$needed.'"' : ''),
            'Cache-Control' => 'no-store',
        ]);
    }
}
