<?php

namespace EduKSX\Core\Mcp;

use Closure;
use EduKSX\Core\Http\Middleware\AuthenticateServiceToken;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Service\ServiceCaller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Vor jedem MCP-Server (#651): ausgeschaltet 404, Begrenzung je Herkunft und je Token, Token eines Servicekontos oder Dienstes prüfen.
 * Ein mitgeschicktes Token muss gültig sein, auch wo keines nötig ist. Fehler kommen immer als problem+json.
 *
 * @internal eingebaut über {@see McpServer::route()}
 */
final class GuardMcpServer
{
    public function __construct(private readonly AuthenticateServiceToken $tokens) {}

    public function handle(Request $request, Closure $next, string $mode = ''): Response
    {
        if (! in_array($mode, ['', 'token'], true)) {
            throw new InvalidArgumentException('eduksx.mcp kennt nur «token» oder keine Angabe.');
        }
        try {
            if (! McpServer::enabled()) {
                throw ProblemException::common(404, 'not_found');
            }
            self::limit('origin', (string) $request->ip(), 'per_minute_origin', 300);
            if ($mode === 'token' || $request->headers->has('Authorization')) {
                [$caller, $token] = $this->tokens->identify($request, null);
                self::limit('caller', $caller->kind.'|'.$caller->id, 'per_minute', 60);
                $request->attributes->set(ServiceCaller::ATTRIBUTE, $caller);
                $request->attributes->set('service_token', $token);
            }
        } catch (ProblemException $e) {
            $response = Problem::fromThrowable($e, $request);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private static function limit(string $kind, string $who, string $config, int $default): void
    {
        $key = 'eduksx-mcp:'.$kind.':'.PseudonymousKey::of('eduksx-mcp', $who);
        $limit = config('eduksx.mcp.'.$config, $default);
        if (RateLimiter::tooManyAttempts($key, is_int($limit) && $limit > 0 ? $limit : $default)) {
            throw ProblemException::common(429, 'too_many_requests', 'Zu viele Anfragen.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, 60);
    }
}
