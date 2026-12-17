<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Module;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceAccounts;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API nur mit Token eines Servicekontos (#51, Quelle Glossary): «Authorization: Bearer <modul>_sa_…», optional mit
 * Scope (`eduksx.service-token:glossary:terms.read`). Keine Sitzung, kein Cookie; das Token steht danach unter dem
 * Attribut «service_token». Gültiges Token ohne Scope → 403 (RFC 6750), sonst 401 – beides als problem+json.
 *
 * @experimental
 */
final class AuthenticateServiceToken
{
    public function __construct(private readonly ServiceAccounts $accounts) {}

    public function handle(Request $request, Closure $next, ?string ...$scope): Response
    {
        // Laravel trennt Parameter am Doppelpunkt nicht, aber am Komma: Scope wieder zusammensetzen
        $needed = $scope === [] || $scope === [null] ? null : implode(',', array_filter($scope, 'is_string'));
        $realm = Module::key();
        $token = $this->accounts->authenticate($request->bearerToken(), $needed);
        if ($token === null && $needed !== null && $this->accounts->lacksScope($request->bearerToken(), $needed)) {
            throw ProblemException::common(403, 'forbidden', "Dem Token fehlt der Scope «{$needed}».", [
                'WWW-Authenticate' => 'Bearer realm="'.$realm.'", error="insufficient_scope", scope="'.$needed.'"',
                'Cache-Control' => 'no-store',
            ]);
        }
        if ($token === null) {
            throw ProblemException::common(401, 'unauthenticated', 'Gültiges Token eines Servicekontos nötig.', [
                'WWW-Authenticate' => 'Bearer realm="'.$realm.'"',
                'Cache-Control' => 'no-store',
            ]);
        }
        $request->attributes->set('service_token', $token);

        return $next($request);
    }
}
