<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Auth\StepUp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Plattformbetrieb» der gemeinsamen Rechteverwaltung ({@see PlatformAssignments}; #321, E82, F84): Plattformrollen
 * im lokalen Betrieb ansehen, beantragen, als zweite Person bestätigen, überprüfen, wieder aufnehmen und entziehen,
 * dazu die Vorschläge für Plattformrollen aus der Übernahme ({@see RoleProposals}, E83). Die Regeln setzt der Baustein
 * durch; die Seite ruft nur auf und zeigt an.
 *
 * - Den frischen zweiten Faktor prüft der Core hier selbst ({@see StepUp}); ohne ihn zeigt die Seite keine Daten.
 * - Wer die wirksame Betriebsrolle nicht hat, erhält 403; der Versuch steht im Sicherheitsprotokoll.
 * - Eingaben stehen weder in der Adresse noch in der Sitzung: Nach einem Fehler ist das Formular leer.
 *
 * @internal
 */
final class AccessPlatformController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const STEPS = [
        'bestaetigen' => 'access.platform.approved', 'ablehnen' => 'access.platform.rejected', 'ueberpruefen' => 'access.platform.reviewed',
        'fortsetzen' => 'access.platform.resumed', 'entziehen' => 'access.platform.revoked',
    ];

    public function index(Request $request): Response
    {
        $account = $this->who($request, 'access.platform.viewed');
        $fresh = StepUp::isFresh($request);
        $items = [];
        $proposals = [];
        if ($fresh) {
            try {
                $items = PlatformAssignments::overview($account, true);
                $proposals = RoleProposals::installed() ? RoleProposals::open(null, $account) : [];
            } catch (AssignmentRefused) {
                abort(403);
            }
        }

        return response()->view('eduksx::access.platform', [
            'fresh' => $fresh, 'stepUp' => Route::has('eduksx.step-up') ? route('eduksx.step-up') : null, 'items' => $items, 'proposals' => $proposals,
            'account' => $account, 'roles' => PlatformAssignments::roles(), 'maxMonths' => PlatformAssignments::MAX_MONTHS,
            'reviewMonths' => PlatformAssignments::REVIEW_MONTHS,
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = $this->who($request, 'access.platform.requested');
        $data = $request->validate([
            'konto' => ['required', 'string', 'max:255', 'regex:/^[^@\s]+$/'],
            'rolle' => ['required', 'string', Rule::in(PlatformAssignments::roles())],
            'gueltig_bis' => ['required', 'date_format:Y-m-d'],
        ], [], [
            'konto' => __('eduksx::access.assignment_account'), 'rolle' => __('eduksx::access.platform_role'),
            'gueltig_bis' => __('eduksx::access.assignment_until'),
        ]);
        try {
            PlatformAssignments::request(Assignment::PERSON, (string) $data['konto'], (string) $data['rolle'], self::endOf((string) $data['gueltig_bis']),
                $account, StepUp::isFresh($request));
        } catch (AssignmentRefused $e) {
            return $this->back()->withErrors(['schritt' => $e->problems]);
        }

        return $this->back()->with('status', __('eduksx::access.platform_requested'));
    }

    public function step(Request $request, string $id, string $step): RedirectResponse
    {
        $account = $this->who($request, self::STEPS[$step] ?? abort(404));
        if (in_array($step, ['ablehnen', 'entziehen'], true) && ! $request->boolean('bestaetigt')) {
            // endgültige Schritte verlangen eine ausdrückliche Bestätigung (WCAG 3.3.4)
            return $this->back()->withErrors(['bestaetigt' => __('eduksx::access.confirm_required')]);
        }
        $fresh = StepUp::isFresh($request);
        try {
            match ($step) {
                'bestaetigen' => PlatformAssignments::approve($id, $account, $fresh),
                'ablehnen' => PlatformAssignments::reject($id, $account),
                'ueberpruefen' => PlatformAssignments::review($id, $account, $fresh),
                'fortsetzen' => PlatformAssignments::resume($id, $account, $fresh),
                default => PlatformAssignments::revoke($id, $account, $fresh),
            };
        } catch (AssignmentRefused $e) {
            return $this->back()->withErrors(['schritt' => $e->problems]);
        }

        return $this->back()->with('status', __('eduksx::access.platform_done_'.$step));
    }

    public function proposal(Request $request, string $id, string $step): RedirectResponse
    {
        if (! in_array($step, ['bestaetigen', 'ablehnen'], true) || ! RoleProposals::installed()) {
            abort(404);
        }
        $account = $this->who($request, $step === 'bestaetigen' ? 'access.proposal.confirmed' : 'access.proposal.rejected');
        if (! RoleProposals::belongsTo($id, null)) {
            abort(404);   // Vorschläge einer Organisation bearbeitet deren Seite
        }
        try {
            if ($step === 'bestaetigen') {
                $data = $request->validate(['gueltig_bis' => ['required', 'date_format:Y-m-d']], [], ['gueltig_bis' => __('eduksx::access.assignment_until')]);
                RoleProposals::confirmPlatform($id, $account, self::endOf((string) $data['gueltig_bis']), StepUp::isFresh($request));
            } else {
                RoleProposals::reject($id, $account);
            }
        } catch (AssignmentRefused $e) {
            return $this->back()->withErrors(['schritt' => $e->problems]);
        }

        return $this->back()->with('status', __($step === 'bestaetigen' ? 'eduksx::access.proposal_confirmed_platform' : 'eduksx::access.proposal_rejected'));
    }

    /** Der genannte Tag gilt noch ganz. */
    private static function endOf(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day.' 23:59:59', new DateTimeZone('UTC'));
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('eduksx.access.platform')->withHeaders(self::HEADERS);
    }

    /**
     * Handelndes Konto mit wirksamer Betriebsrolle; sonst 404 (Baustein aus, keine Sitzung) oder 403. Den abgewiesenen
     * Versuch hält der Baustein mit der Aktion des Pfads im Sicherheitsprotokoll fest, ohne Eingaben.
     */
    private function who(Request $request, string $action): string
    {
        if (! AccessAdmin::available() || ! PlatformAssignments::enabled() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! PlatformAssignments::isOperator($who['account'])) {
            try {
                PlatformAssignments::assertOperator($who['account'], false, $action);
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }

        return $who['account'];
    }
}
