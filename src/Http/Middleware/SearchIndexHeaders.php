<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Http\SearchIndex;
use EduKSX\Core\Module;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `X-Robots-Tag: noindex, nofollow` für jede Antwort, die nicht in den Suchindex darf (EduKSX-Architektur#177 S5/S6,
 * #209): ausserhalb der Produktion immer (auch ohne `eduksx.search_index.enabled`), in der Produktion alle ausser
 * erfolgreichen Antworten (2xx) auf die öffentlichen Seiten. Eine Kopfzeile, die das Modul selbst gesetzt hat, bleibt.
 *
 * @experimental
 */
final class SearchIndexHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->headers->has(SearchIndex::HEADER)) {
            return $response;
        }
        if (! Module::isProduction() || ! $response->isSuccessful() || ! SearchIndex::allows($request)) {
            $response->headers->set(SearchIndex::HEADER, SearchIndex::NOINDEX);
        }

        return $response;
    }
}
