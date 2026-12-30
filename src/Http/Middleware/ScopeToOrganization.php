<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServiceCaller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Datenbankkontext der Organisation für die ganze Anfrage (`eduksx.organization`; {@see RowSecurity}, DB-Standard B1 Regel 4, #566).
 * Läuft nach der Anmeldung und vor dem Auflösen der Modelle aus der Adresse. Ohne geprüfte Mitgliedschaft: 403.
 *
 * Die Anfrage läuft in einer Transaktion. Auch eine Abweisung und ein Fehler im Code schreiben fest, was bis dahin geschah, wie ohne
 * diese Middleware; Einträge im Protokoll bleiben so erhalten. Sie gehört nur an Routen, die Tabellen «Organisation» brauchen: Wer
 * protokolliert, hält das Ende der Protokollkette bis zum Schluss der Anfrage. Hat PostgreSQL
 * die Transaktion nach einem Fehler aufgegeben, wird nichts gespeichert, und die Antwort ist nie ein Erfolg.
 *
 * @internal Middleware `eduksx.organization`
 */
final class ScopeToOrganization
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $caller = $request->attributes->get(ServiceCaller::ATTRIBUTE);
        // bei einem Dienst steht die Organisation im geprüften Token, sonst entscheidet die Mitgliedschaft
        $organizationId = $caller instanceof ServiceCaller ? $caller->organizationId : RowSecurity::organizationOf($request);
        if ($organizationId === null || ! Str::isUuid($organizationId)) {
            abort(403);
        }
        $organizationId = strtolower($organizationId);
        OrganizationContext::set($organizationId);
        $response = null;
        try {
            RowSecurity::run($organizationId, function () use ($request, $next, &$response): void {
                $response = $next($request);
            });
        } catch (PDOException $e) {
            // 25P02: die Transaktion war schon aufgegeben; die Antwort nennt den ersten Fehler
            if ($e->getCode() !== '25P02' || $response === null || $response->getStatusCode() < 400) {
                throw $e;
            }
            // mit der Transaktion sind auch Einträge im Protokoll weg; dieser hält fest, dass etwas fehlt
            rescue(fn () => SecurityLog::installed() ? SecurityLog::step('database.request_aborted', null, 'failed', $organizationId, ['status' => $response->getStatusCode()]) : null);
        }
        if ($response instanceof StreamedResponse && ($callback = $response->getCallback()) !== null) {
            // der Inhalt entsteht erst nach der Middleware
            $response->setCallback(fn () => RowSecurity::run($organizationId, fn () => $callback()));
        }

        return $response ?? abort(500);
    }
}
