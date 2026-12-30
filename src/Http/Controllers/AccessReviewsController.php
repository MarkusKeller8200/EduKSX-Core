<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\ReviewDesk;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\StepRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite der gemeinsamen Rechteverwaltung für die jährliche Überprüfung der Zuweisungen ({@see AssignmentReview};
 * Etappe 10, #154): zeigt, was in diesem Durchgang noch zu bestätigen ist, und bestätigt einzelne Zuweisungen. Alles
 * läuft über den Vertrag {@see ReviewDesk} (#516); die Seite ruft nur auf und zeigt an.
 *
 * @internal
 */
final class AccessReviewsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly ReviewDesk $desk) {}

    public function index(Request $request): Response
    {
        $who = $this->who($request);
        $due = [];
        $problems = [];
        try {
            $due = $this->desk->due($who);
        } catch (StepRefused $e) {
            abort_if($e->reason === StepReason::MissingRight || ! $this->desk->mayConfirm($who), 403);   // der Versuch steht im Protokoll
            if ($e->signIn !== null) {
                return redirect($e->signIn)->withHeaders(self::HEADERS);
            }
            $problems = [__('eduksx::access.reason_'.$e->reason->value)];
        }

        return response()->view('eduksx::access.reviews', [
            'due' => $due, 'problems' => $problems, 'deadline' => $this->desk->deadline($who)->format('Y-m-d'),
        ])->withHeaders(self::HEADERS);
    }

    public function confirm(Request $request, string $id): RedirectResponse
    {
        $who = $this->who($request);
        $version = $request->input('stand');
        $back = redirect()->route('eduksx.access.reviews')->withHeaders(self::HEADERS);
        try {
            $this->desk->confirm($who, $id, is_string($version) ? $version : '');
        } catch (StepRefused $e) {
            abort_if($e->reason === StepReason::NotFound, 404);   // nur Zuweisungen der eigenen Organisation
            abort_if(! $this->desk->mayConfirm($who), 403);

            return $e->signIn !== null ? redirect($e->signIn)->withHeaders(self::HEADERS) : $back->withErrors(['schritt' => __('eduksx::access.reason_'.$e->reason->value)]);
        }

        return $back->with('status', __('eduksx::access.review_done'));
    }

    private function who(Request $request): AccessActor
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);

        return new AccessActor($who['organization'], $who['account']);
    }
}
