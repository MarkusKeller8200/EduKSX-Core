<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Security\SecurityHolds;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Halt» der gemeinsamen Rechteverwaltung ({@see AuditHolds}; #188, E76, F83): laufende Halte und offene
 * Anträge ansehen, einen Schritt beantragen und als zweite Person bestätigen oder ablehnen. Die Regeln setzt
 * {@see AuditHolds} durch; die Seite ruft nur auf und zeigt an.
 *
 * - Jeder Schritt kommt per POST und verlangt eine frische Bestätigung mit dem zweiten Faktor ({@see StepUp}).
 * - Eingaben stehen weder in der Adresse noch in der Sitzung: Nach einem Fehler ist das Formular leer.
 *
 * @internal
 */
final class AccessHoldsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        $who = $this->who($request);
        try {
            $overview = AuditHolds::overview($who['organization'], $who['account']);
        } catch (AssignmentRefused) {
            abort(403);
        }

        return response()->view('eduksx::access.holds', [
            'holds' => $overview['holds'], 'requests' => $overview['requests'], 'kinds' => SecurityHolds::KINDS,
            'maxYears' => SecurityHolds::MAX_YEARS,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request): RedirectResponse
    {
        $who = $this->who($request);
        $back = redirect()->route('eduksx.access.holds')->withHeaders(self::HEADERS);
        if (! StepUp::isFresh($request)) {
            return $back->withErrors(['schritt' => __('eduksx::access.hold_step_up')]);
        }
        $text = function (string $field) use ($request): ?string {
            $value = $request->input($field);

            return is_string($value) && $value !== '' ? $value : null;
        };
        $step = match ($text('schritt')) {
            'verlaengern' => AuditHolds::EXTEND,
            'aufheben' => AuditHolds::RELEASE,
            default => AuditHolds::PLACE,
        };
        $payload = $step === AuditHolds::PLACE
            ? [
                'case_ref' => $text('geschaeftsnummer'), 'kind' => $text('anlass'), 'review_on' => $text('ueberpruefung'),
                'actor_id' => $text('ziel_art') === null ? $text('konto') : null,
                'target' => $text('ziel_art') !== null ? ['type' => $text('ziel_art'), 'id' => $text('konto')] : null,
                'from' => $text('von'), 'to' => $text('bis'),
            ]
            : ['hold_id' => $text('halt'), 'review_on' => $text('ueberpruefung')];
        try {
            AuditHolds::request($who['organization'], $who['account'], $step, $payload);
        } catch (AssignmentRefused $e) {
            return $back->withErrors(['schritt' => $e->problems]);
        }

        return $back->with('status', __('eduksx::access.hold_requested'));
    }

    public function decide(Request $request, string $id, string $step): RedirectResponse
    {
        $who = $this->who($request);
        if (! in_array($step, ['bestaetigen', 'ablehnen'], true)) {
            abort(404);
        }
        $back = redirect()->route('eduksx.access.holds')->withHeaders(self::HEADERS);
        if (! StepUp::isFresh($request)) {
            return $back->withErrors(['schritt' => __('eduksx::access.hold_step_up')]);
        }
        try {
            $step === 'bestaetigen'
                ? AuditHolds::confirm($who['organization'], $id, $who['account'])
                : AuditHolds::reject($who['organization'], $id, $who['account']);
        } catch (AssignmentRefused $e) {
            return $back->withErrors(['schritt' => $e->problems]);
        }

        return $back->with('status', __($step === 'bestaetigen' ? 'eduksx::access.hold_confirmed' : 'eduksx::access.hold_rejected'));
    }

    /**
     * Wer handelt; ohne das Recht hält der Baustein den abgewiesenen Versuch im Protokoll fest, die Antwort bleibt 403.
     *
     * @return array{organization: string, account: string}
     */
    private function who(Request $request): array
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_HOLD)) {
            try {
                AuditHolds::overview($who['organization'], $who['account']);
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }

        return $who;
    }
}
