<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Claims von EduKSX-Ident je Anfrage an die Zugriffsprüfung (#221, Alias `eduksx.ident-claims`): erneuert bei Bedarf
 * und legt `RoleClaim`/`PlatformClaim` in die Anfrage ({@see IdentClaims}). Im Modul nach `StartSession`, in der Gruppe
 * `web`: `$middleware->web(append: [\EduKSX\Core\Http\Middleware\ResolveIdentClaims::class])`, dazu
 * `AccessGates::registerFromRequest()`. Ohne Anmeldung über Ident ändert sich nichts.
 *
 * @experimental
 */
final class ResolveIdentClaims
{
    public function handle(Request $request, Closure $next): Response
    {
        IdentClaims::resolve($request);
        $ended = $request->attributes->get(IdentClaims::ENDED);
        if (is_string($ended) && ! SessionTimeout::isEntry($request)) {   // Einstiegsseite: ohne Anmeldung weiter (#573)
            return self::ended($request, $ended);
        }

        return $next($request);
    }

    /**
     * Sitzung beendet, weil das erneuerte Token für eine andere Organisation oder Person gilt (OA6, #487): zur neuen Anmeldung,
     * ohne die Anfrage noch auszuführen. Der Hinweis nennt nur den Wechsel, nie die Organisationen.
     */
    private static function ended(Request $request, string $reason): Response
    {
        $message = (string) __($reason === 'organization_mismatch' ? 'eduksx::auth.federation_organization_changed' : 'eduksx::auth.federation_failed');
        if ($request->expectsJson()) {
            return Problem::fromThrowable(ProblemException::common(401, 'unauthenticated', $message, ['Cache-Control' => 'no-store']), $request);
        }

        return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, $message);
    }

    /**
     * Antwort, wenn die Zugriffsprüfung `step_up_required` meldet (R7): API 423 als problem+json, im Browser
     * Weiterleitung zur Bestätigung beim Anbieter. Danach wiederholt die Person die Aktion (nichts wird nachgeholt).
     */
    public static function stepUp(Request $request): Response
    {
        $provider = IdentClaims::providerKey($request);
        if ($provider === null || $request->expectsJson()) {
            return Problem::fromThrowable(ProblemException::common(423, 'step_up_required', (string) __('eduksx::auth.step_up_required'), ['Cache-Control' => 'no-store']), $request);
        }
        $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : self::sameOrigin(url()->previous()));

        return redirect()->route('eduksx.federation.step-up', ['provider' => $provider]);
    }

    /** Nur Adressen der eigenen Anwendung als Ziel nach der Bestätigung (keine offene Weiterleitung über den Referer). */
    private static function sameOrigin(string $url): string
    {
        $base = url('/');

        return $url === $base || str_starts_with($url, rtrim($base, '/').'/') ? $url : $base;
    }
}
