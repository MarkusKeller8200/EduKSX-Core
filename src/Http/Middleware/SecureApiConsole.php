<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\System\ContentPolicy;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kopfzeilen der Seiten mit Scalar und Swagger UI (#606, KONZEPT-ADMINSEITEN ADS14), Alias `eduksx.api-console`: Der Browser spricht nur
 * mit dem eigenen Server. Telemetrie, Proxy, KI-Funktionen, fremde Schriften und Prüfdienst laufen damit ins Leere, auch wenn eine
 * neue Version eines Pakets sie wieder einschaltet. Gilt unabhängig vom Modus der {@see ContentPolicy} und mit oder ohne
 * {@see SecurityHeaders}.
 *
 * @internal
 */
final class SecureApiConsole
{
    private const DIRECTIVES = [
        "frame-ancestors 'self'", "object-src 'none'", "base-uri 'self'", "default-src 'self'", "connect-src 'self'", "font-src 'self' data:", "img-src 'self' data: blob:", "style-src 'self' 'unsafe-inline'",
        "worker-src 'self' blob:", "form-action 'self'",
    ];

    /** Regel mit dem Einmalwert dieser Antwort; zusätzliche fremde Quellen des Moduls gelten hier nicht. */
    public static function policy(): string
    {
        $nonce = (string) Vite::cspNonce();

        return implode('; ', [...self::DIRECTIVES, "script-src 'self'".(preg_match('~^[A-Za-z0-9+/_-]{16,}={0,2}$~D', $nonce) === 1 ? " 'nonce-{$nonce}'" : '')]);
    }

    public static function applies(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && in_array('eduksx.api-console', $route->gatherMiddleware(), true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (Vite::cspNonce() === null) {
            Vite::useCspNonce();
        }
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', self::policy());
        $response->headers->remove('Content-Security-Policy-Report-Only');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
