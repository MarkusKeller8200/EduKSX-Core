<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Access\GuestAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Angemeldete Seiten nicht im Browser aufbewahren (#656, API-Standard B5): Mit Anmeldung oder mit einer Sitzung ohne Konto
 * ({@see GuestAccess::session()}) trägt jede Antwort der Gruppe `web` `Cache-Control: no-store, private`. So ruft nach dem
 * Abmelden niemand sie am selben Gerät mit «Zurück» wieder auf. Ausdrücklich öffentliche Antworten (`public` mit `max-age` oder
 * `s-maxage`) und Aufrufe ohne Anmeldung bleiben, wie sie sind. `public` allein genügt nicht: Das setzt `response()->file()`
 * und `response()->download()` von selbst, auch für ein Dokument über eine Person. Ab Werk eingeschaltet (`eduksx.security_headers.no_store_when_authenticated`).
 *
 * Inertia merkt sich Seiten zusätzlich selbst im Verlauf des Browsers; das verhindert keine Kopfzeile. Ein Modul mit Inertia
 * verschlüsselt den Verlauf (`inertia.history.encrypt`) und ruft beim Abmelden `Inertia::clearHistory()` auf.
 *
 * @api
 */
final class NoStoreWhenAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (self::signedIn($request) && ! self::public($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    private static function public(Response $response): bool
    {
        $headers = $response->headers;

        return $headers->hasCacheControlDirective('public') && ($headers->hasCacheControlDirective('max-age') || $headers->hasCacheControlDirective('s-maxage'));
    }

    /** Ohne Abfrage der Datenbank, und ohne «Angemeldet bleiben» auszulösen: Die Anmeldung steht im Guard oder in der Sitzung. */
    private static function signedIn(Request $request): bool
    {
        if (Auth::guard()->hasUser() || $request->attributes->get(GuestAccess::ACTIVE) === true) {
            return true;
        }

        return $request->hasSession()
            && array_any(array_keys($request->session()->all()), fn (int|string $key): bool => preg_match('/^login_.+_[0-9a-f]{40}$/D', (string) $key) === 1);
    }
}
