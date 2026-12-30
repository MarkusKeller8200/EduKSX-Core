<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\RoleHandover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Rollen an Ident übergeben» der gemeinsamen Rechteverwaltung ({@see RoleHandover}; #528, F135): zeigt, welche lokal
 * geführten Rollen als Vorschlag übergeben würden und welche nicht, und stösst die Übergabe an. Bestätigt wird in Ident.
 *
 * @internal
 */
final class AccessHandoverController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        if (! RoleHandover::available()) {
            abort(404);
        }
        $overview = RoleHandover::overview($request) ?? abort(403);

        return response()->view('eduksx::access.handover', [...$overview, 'max' => RoleHandover::MAX_ENTRIES, 'days' => RoleHandover::DORMANT_DAYS])->withHeaders(self::HEADERS);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! RoleHandover::available()) {
            abort(404);
        }
        $started = RoleHandover::start($request, (array) $request->input('rollen', []));
        if ($started['url'] === null) {
            if ($started['problem'] === RoleHandover::NOT_POSSIBLE && ! RoleHandover::offered($request)) {
                abort(403);
            }

            return redirect()->route('eduksx.access.handover')->withErrors(['rollen' => __('eduksx::access.handover_problem_'.$started['problem'], ['max' => RoleHandover::MAX_ENTRIES])])->withHeaders(self::HEADERS);
        }

        return redirect()->away($started['url'])->withHeaders(self::HEADERS);
    }
}
