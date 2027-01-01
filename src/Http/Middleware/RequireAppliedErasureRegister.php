<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Erasure\ErasureGuard;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Keine Anfragen, solange das Löschregister nicht angewendet ist (#653): Sonst erschienen gelöschte Personen aus einer
 * zurückgespielten Sicherung wieder. 503 mit Retry-After; Ausnahmen unter `eduksx.erasure_guard.paths`.
 *
 * @internal
 */
final class RequireAppliedErasureRegister
{
    private const TEXT = 'Die Anwendung ist vorübergehend nicht bereit.';

    public function handle(Request $request, Closure $next): Response
    {
        $open = array_filter((array) config('eduksx.erasure_guard.paths', []), is_string(...));
        if ($request->is(...$open) || ErasureGuard::applied()) {
            return $next($request);
        }
        if (rescue(fn (): bool => Cache::add('eduksx:erasure-guard', 1, 600), true, false)) {   // höchstens alle 10 Minuten
            Log::critical('eduksx.erasure.guard_holds', ['status' => ErasureGuard::status()]);
        }

        throw Problem::handles($request) ? new ProblemException(503, 'service_unavailable', self::TEXT, ['Retry-After' => '60'], true)
            : new HttpException(503, self::TEXT, null, ['Retry-After' => '60']);
    }
}
