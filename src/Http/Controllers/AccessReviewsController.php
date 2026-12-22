<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\Assignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite der gemeinsamen Rechteverwaltung für die jährliche Überprüfung der Zuweisungen ({@see AssignmentReview};
 * Etappe 10, #154): zeigt, was in diesem Durchgang noch zu bestätigen ist, und bestätigt einzelne Zuweisungen. Die
 * Regeln setzt {@see Assignments::review()} durch; die Seite ruft nur auf und zeigt an.
 *
 * @internal
 */
final class AccessReviewsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! AccessAdmin::allowsAssignments($who['organization'], $who['account'], AccessAdministration::REVIEWS_MANAGE)) {
            try {
                Assignments::reviewsDue($who['organization'], $who['account']);   // hält den abgewiesenen Versuch im Protokoll fest
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }
        $problems = [];
        try {
            $due = Assignments::reviewsDue($who['organization'], $who['account']);
        } catch (AssignmentRefused $e) {
            $due = [];
            $problems = $e->problems;
        }

        return response()->view('eduksx::access.reviews', [
            'due' => $due, 'problems' => $problems, 'deadline' => AssignmentReview::cycle()->deadline->format('Y-m-d'),
        ])->withHeaders(self::HEADERS);
    }

    public function confirm(Request $request, string $id): RedirectResponse
    {
        $who = AccessAdmin::require($request, [AccessAdministration::REVIEWS_MANAGE], true);
        $assignment = Assignments::find($id);
        if ($assignment === null || strtolower($assignment->organizationId) !== $who['organization']) {
            abort(404);   // nur Zuweisungen der eigenen Organisation
        }
        $back = redirect()->route('eduksx.access.reviews')->withHeaders(self::HEADERS);
        try {
            Assignments::review($id, $who['account']);
        } catch (AssignmentRefused $e) {
            return $back->withErrors(['schritt' => $e->problems]);
        }

        return $back->with('status', __('eduksx::access.review_done'));
    }
}
