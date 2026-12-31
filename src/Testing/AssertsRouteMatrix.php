<?php

namespace EduKSX\Core\Testing;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prüft jede Route eines Moduls (Architektur KONZEPT-API-GUIDELINE C10 Nr. 5, #631): ohne Anmeldung, mit fremder Kennung und mit
 * zu tiefer Rolle. Für die üblichen Tests von Laravel:
 *
 *     use AssertsRouteMatrix;
 *
 *     public function test_jede_route_weist_unbefugte_ab(): void
 *     {
 *         $this->assertRouteMatrix(RouteMatrix::make(login: '/anmelden')->…);
 *     }
 *
 * Abgewiesen heisst ohne Anmeldung 401, 403, 404 oder die Weiterleitung zur Anmeldeseite, mit einem Konto nur 403 oder 404: Verlangt
 * die Route dann noch eine Anmeldung, war das Konto nicht angemeldet, und die Abweisung belegt nichts über sein Recht. Eine Fehlermeldung zu den Eingaben (422) zählt nicht:
 * Dann hat die Route vor dem Recht die Eingaben geprüft. Die Prüfung ersetzt keine Tests zum Inhalt: Ob eine Liste fremde
 * Einträge zeigt, sieht sie nicht.
 *
 * @experimental
 */
trait AssertsRouteMatrix
{
    public function assertRouteMatrix(RouteMatrix $matrix): void
    {
        $routes = $this->matrixRoutes();
        $entries = $matrix->entries();
        $this->assertSame([], array_values(array_diff(array_keys($routes), array_keys($entries))),
            'Routen ohne Eintrag in der Testmatrix: mit guarded() oder, begründet, mit public() angeben (C10 Nr. 5).');
        $this->assertSame([], array_values(array_diff(array_keys($entries), array_keys($routes))),
            'Einträge der Testmatrix ohne Route: entfernen.');

        $problems = [];
        foreach ($entries as $key => $entry) {
            if (! $entry->public) {
                array_push($problems, ...$this->matrixProblems($matrix, $key, $entry, $routes[$key]));
            }
        }
        $this->matrixReset();
        $this->assertSame([], $problems, 'Routen weisen nicht ab oder lassen das zulässige Konto nicht durch (C10 Nr. 5).');
    }

    /** @return array<string, Route> «METHODE /pfad» → Route, ohne HEAD */
    private function matrixRoutes(): array
    {
        $routes = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[$method.' '.$route->getDomain().'/'.ltrim($route->uri(), '/')] = $route;
            }
        }

        return $routes;
    }

    /** @return list<string> */
    private function matrixProblems(RouteMatrix $matrix, string $key, RouteMatrixEntry $entry, Route $route): array
    {
        $method = explode(' ', $key, 2)[0];
        $parameters = $entry->parameters !== null ? ($entry->parameters)() : [];
        $data = $entry->data !== null ? ($entry->data)() : [];
        $url = app('url')->toRoute($route, $parameters, true);
        $send = function (?string $actor) use ($matrix, $method, $url, $data, $entry): TestResponse {
            $this->matrixReset();
            if ($actor !== null) {
                $matrix->sign($actor);
            }

            return $entry->json ? $this->json($method, $url, $data) : $this->call($method, $url, $data);
        };

        $problems = [];
        $cases = [['ohne Anmeldung', null]];
        foreach ($entry->foreign as $actor) {
            $cases[] = ["fremde Kennung, «{$actor}»", $actor];
        }
        foreach ($entry->tooLow as $actor) {
            $cases[] = ["zu tiefe Rolle, «{$actor}»", $actor];
        }
        foreach ($cases as [$label, $actor]) {
            $before = $entry->unchanged !== null ? ($entry->unchanged)() : null;
            $response = $send($actor);
            if ($actor !== null && $this->matrixSignInRequired($matrix, $response)) {
                $problems[] = "{$key}: {$label}: nicht angemeldet, Antwort {$this->matrixAnswer($response)}; actor() prüfen";
            } elseif (! $this->matrixRefused($matrix, $response) && ! ($entry->unchanged !== null && $this->matrixRefusedWithErrors($response))) {
                $problems[] = "{$key}: {$label}: nicht abgewiesen, Antwort {$this->matrixAnswer($response)}";
            }
            if ($entry->unchanged !== null && ($entry->unchanged)() != $before) {
                $problems[] = "{$key}: {$label}: Daten geändert";
            }
        }
        // zuletzt, weil die Anfrage den Datensatz ändern darf; ohne sie belegte die Abweisung nichts (falscher Pfad, fehlender Datensatz)
        $response = $send($entry->as);
        $status = $response->getStatusCode();
        if ($this->matrixRefused($matrix, $response) || in_array($status, [405, 419, 429], true) || $status >= 500
            || ($entry->unchanged !== null && $this->matrixRefusedWithErrors($response))) {
            $problems[] = "{$key}: zulässiges Konto «{$entry->as}» abgewiesen, Antwort {$this->matrixAnswer($response)}";
        }

        return $problems;
    }

    /** @param  TestResponse<Response>  $response */
    private function matrixRefused(RouteMatrix $matrix, TestResponse $response): bool
    {
        return in_array($response->getStatusCode(), [403, 404], true) || $this->matrixSignInRequired($matrix, $response);
    }

    /** @param  TestResponse<Response>  $response */
    private function matrixSignInRequired(RouteMatrix $matrix, TestResponse $response): bool
    {
        if ($response->getStatusCode() === 401) {
            return true;
        }
        $target = $response->isRedirect() ? parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) : null;

        return $matrix->login !== null && $response->isRedirect() && '/'.trim((string) $target, '/') === $matrix->login;
    }

    /** @param  TestResponse<Response>  $response */
    private function matrixRefusedWithErrors(TestResponse $response): bool
    {
        return $response->isRedirect() && app('session.store')->has('errors');
    }

    /** @param  TestResponse<Response>  $response */
    private function matrixAnswer(TestResponse $response): string
    {
        return match (true) {
            $response->isRedirect() => $response->getStatusCode().' nach '.parse_url((string) $response->headers->get('Location'), PHP_URL_PATH),
            $response->getStatusCode() === 429 => '429 (Drosselung im Test ausschalten oder den Zähler leeren)',
            default => (string) $response->getStatusCode(),
        };
    }

    private function matrixReset(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->flushHeaders();
        $this->defaultCookies = $this->unencryptedCookies = [];
        app()->forgetScopedInstances();
    }
}
