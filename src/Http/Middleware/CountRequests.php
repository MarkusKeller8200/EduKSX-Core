<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Platform\Metrics;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zählt Anfragen und Antwortzeiten für `GET /metrics` (Plattform S5, Qualität § 5; Core #161). Aktiv nur mit
 * `EDUKSX_METRICS_TOKEN`. Die Art der Anfrage kommt aus der Route (`->defaults('eduksx_class', 'export')`), sonst aus
 * der Methode: Lesen ohne Anmeldung `read_public`, mit Anmeldung oder Token `read`, alles andere `write`. Nicht gezählt
 * werden `/metrics`, `/health` und `/up`. Gezählt wird nur die Art, nie Pfad, Person oder Adresse.
 */
final class CountRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Metrics::enabled() || $request->is('metrics', 'health', 'up')) {
            return $next($request);
        }
        $started = microtime(true);
        $response = $next($request);
        Metrics::request(self::classify($request), $response->getStatusCode(), microtime(true) - $started);

        return $response;
    }

    public static function classify(Request $request): string
    {
        $route = $request->route();
        $class = $route instanceof Route ? ($route->defaults['eduksx_class'] ?? null) : null;
        if (is_string($class) && in_array($class, Metrics::CLASSES, true)) {
            return $class;
        }
        if (! $request->isMethodSafe()) {
            return 'write';
        }

        return $request->bearerToken() !== null || $request->user() !== null ? 'read' : 'read_public';
    }
}
