<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Heikle Aktion nur nach frischer Bestätigung mit TOTP (#50, Alias `eduksx.step-up`). Sonst zur Bestätigungsseite;
 * danach wiederholt die Person die Aktion (nichts wird automatisch nachgeholt). API-Anfragen: 423 als problem+json.
 *
 * @experimental
 */
final class EnsureRecentTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if (StepUp::isFresh($request)) {
            return $next($request);
        }
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            // auch ausserhalb der API-Pfade als problem+json
            return Problem::fromThrowable(ProblemException::common(423, 'step_up_required', (string) __('eduksx::auth.step_up_required'), ['Cache-Control' => 'no-store']), $request);
        }
        if ($request->hasSession()) {
            $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : url()->previous());
        }

        return redirect()->route('eduksx.step-up')->with('status', __('eduksx::auth.step_up_required'));
    }
}
