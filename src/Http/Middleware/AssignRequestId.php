<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Logging\TraceContext;
use EduKSX\Core\RequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jede Anfrage bekommt eine request_id (API-Standard C7, EduKSX\Core\RequestId): eingehendes `X-Request-Id`
 * übernehmen, wenn es ein sicheres Format hat, sonst eine ULID erzeugen. Steht danach im Request-Attribut, im
 * Laravel-Context (damit in jedem Protokolleintrag und in Aufträgen der Warteschlange) und in der Antwort-Kopfzeile. Dazu W3C `traceparent`
 * übernehmen oder neu beginnen (KONZEPT-PROTOKOLLIERUNG §7).
 *
 * @api
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = RequestId::forRequest($request);
        Context::add(RequestId::CONTEXT_KEY, $id);
        TraceContext::start($request->headers->get(TraceContext::HEADER));

        $response = $next($request);
        $response->headers->set(RequestId::HEADER, $id);

        return $response;
    }
}
