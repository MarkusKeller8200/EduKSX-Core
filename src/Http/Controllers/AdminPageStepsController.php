<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Pages\PageContent;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seiten der Etappen 2 bis 4 (#679 bis #681): Daten und Schritte aus {@see AdminPages::CONTENT}. Recht, frische Bestätigung und `no-store`
 * prüft die Middleware der Route.
 *
 * @internal
 */
final class AdminPageStepsController
{
    public function show(Request $request): mixed
    {
        $page = self::page($request);

        return AdminPages::render($page, self::content($page)->data($request), $request);
    }

    /** Ohne Ergebnis zurück zur Seite; ein Ergebnis steht nur in dieser Antwort, nie in der Sitzung. */
    public function step(Request $request): mixed
    {
        $page = self::page($request);
        $content = self::content($page);
        $step = (string) $request->route('step');
        $manage = AdminPages::manageAbility($page);
        if ($manage !== null) {
            Gate::authorize($manage);
        }
        try {
            $result = $content->step($request, $step);
        } catch (ProblemException|ValidationException $e) {
            $errors = $e instanceof ValidationException ? $e->errors() : $e->errors;
            if ($errors === [] || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                throw $e;
            }

            // nur die Meldungen: Laravel legte sonst alle Eingaben in die Sitzung, auch Geheimnisse und Namen (ADS3)
            return redirect()->route(AdminPages::routeName($page), [], 303)->withErrors($errors);
        }
        if ($result instanceof Response) {
            return $result;
        }
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['done' => true, 'result' => $result]);
        }
        if ($result === null) {
            return redirect()->route(AdminPages::routeName($page), [], 303)->with('status', __('eduksx::admin.done'));
        }

        return AdminPages::render($page, [...$content->data($request), 'result' => $result], $request);
    }

    private static function page(Request $request): string
    {
        $page = $request->route('page');
        abort_unless(is_string($page) && isset(AdminPages::CONTENT[$page]), 404);

        return $page;
    }

    private static function content(string $page): PageContent
    {
        return app(AdminPages::CONTENT[$page]);
    }
}
