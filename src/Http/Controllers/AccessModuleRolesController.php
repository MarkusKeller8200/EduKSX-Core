<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\ModuleRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Rollen vergeben» der gemeinsamen Rechteverwaltung ({@see ModuleRoles}; #509, E121): Rollen dieses Moduls an einer Schule,
 * die Ident führt, geben, entziehen, aussetzen und die Aussetzung aufheben. Die Seite zeigt an und stösst an; bestätigt und
 * gespeichert wird in Ident.
 *
 * - Ohne Einrichtung im Modul gibt es die Seite nicht (404). Wer nicht vergeben darf, liest das auf der Seite: Der Core kennt das
 *   Recht nicht, er erfährt es von Ident (VM22 b).
 * - Der Suchtext steht weder in der Adresse noch in der Sitzung: Die Suche ist ein eigenes Formular.
 *
 * @internal
 */
final class AccessModuleRolesController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const STEPS = ['vergeben' => ModuleRoles::ASSIGN, 'entziehen' => ModuleRoles::REVOKE, 'aussetzen' => ModuleRoles::SUSPEND, 'aufheben' => ModuleRoles::RESUME];

    public function index(Request $request): Response
    {
        $this->open($request);

        return $this->page($request, null, 1, ModuleRoles::outcome($request));
    }

    /** Suche und Blättern, ohne Angaben in der Adresse. */
    public function search(Request $request): Response
    {
        $this->open($request);
        $search = $request->input('suche');

        return $this->page($request, is_string($search) ? $search : null, max(1, $request->integer('seite', 1)), null);
    }

    public function step(Request $request, string $step): RedirectResponse
    {
        $this->open($request);
        $action = self::STEPS[$step] ?? abort(404);
        $started = ModuleRoles::start($request, ['action' => $action, 'person' => $request->input('person'), 'role' => $request->input('rolle'),
            'until' => $request->input('bis'), 'reason' => $request->input('grund')], route('eduksx.access.module-roles', [], false));
        if ($started['url'] === null) {
            return redirect()->route('eduksx.access.module-roles')->withErrors(['schritt' => __('eduksx::access.module_roles_problem_'.$started['problem'])])->withHeaders(self::HEADERS);
        }

        return redirect()->away($started['url'])->withHeaders(self::HEADERS);
    }

    private function open(Request $request): void
    {
        if (! ModuleRoles::available() || ! $request->hasSession()) {
            abort(404);
        }
    }

    private function page(Request $request, ?string $search, int $page, ?string $outcome): Response
    {
        return response()->view('eduksx::access.module-roles', [
            ...ModuleRoles::people($request, $search, $page), 'search' => $search, 'page' => $page, 'outcome' => $outcome,
            'outcomeDone' => in_array($outcome, ModuleRoles::DONE, true), 'reasons' => ModuleRoles::REASONS,
        ])->withHeaders(self::HEADERS);
    }
}
