<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\EndsFederatedSessions;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Beendet eine über den Anbieter angemeldete Sitzung, sobald er die Abmeldung gemeldet hat (#415,
 * {@see FederatedSessions}). Core hängt sie mit `eduksx.federation.backchannel_logout` selbst an die Gruppe `web`; für
 * andere Gruppen mit Sitzung heisst sie `eduksx.federation.session`. Eine Abfrage je Anfrage, nur für Sitzungen über den
 * Anbieter.
 *
 * @experimental
 */
final class EndFederatedSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! FederatedSessions::ended($request)) {
            return $next($request);
        }
        $name = config('eduksx.federation.guard');
        $guard = Auth::guard(is_string($name) && $name !== '' ? $name : null);
        $user = $guard->user();
        $accounts = Federation::accounts();
        if ($user !== null && $accounts instanceof EndsFederatedSessions) {
            $accounts->endingSession($request, $user);
        }
        IdentClaims::forget($request);   // Claims und Refresh-Token mit der Sitzung (#221, P221-5)
        if ($user !== null) {
            $guard->logout();
        }
        Federation::invalidate($request->session());
        if (SessionTimeout::isEntry($request)) {
            return $next($request);   // Einstiegsseite: ohne Anmeldung weiter (#573)
        }

        return $request->expectsJson()
            ? response()->json(['message' => __('eduksx::auth.session_ended_by_provider')], 401)
            : redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with('status', __('eduksx::auth.session_ended_by_provider'));
    }
}
