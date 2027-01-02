<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Admin\AdminPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang zu einer gemeinsamen Administrationsseite (#600, KONZEPT-ADMINSEITEN ADS1, ADS7), Alias `eduksx.admin-page:<Seite>`.
 *
 * Reihenfolge: Wer das Recht nicht hat, erhält 403, ohne vorher nach dem zweiten Faktor gefragt zu werden. Wer es hat, bestätigt wo
 * nötig frisch; danach entscheidet das Gate. Die Antwort wird nie zwischengespeichert.
 *
 * @internal
 */
final class EnsureAdminPage
{
    public function handle(Request $request, Closure $next, string $page): Response
    {
        abort_unless(AdminPages::isEnabled($page), 404);
        $ability = AdminPages::ability($page);
        $own = isset(AdminPages::CONTENT[$page]) ? AdminPages::CONTENT[$page]::allowed($request) : null;
        if ($own !== null) {
            abort_unless($own, 403);
            $response = $next($request);
        } elseif (AdminPages::needsStepUp($page) && AdminPages::shows($ability)) {
            $response = app(EnsureRecentTwoFactor::class)->handle($request, fn (): Response => $this->open($request, $next, $ability));
        } else {
            $response = $this->open($request, $next, $ability);
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function open(Request $request, Closure $next, string $ability): Response
    {
        Gate::authorize($ability);

        return $next($request);
    }
}
