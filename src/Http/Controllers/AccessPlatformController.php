<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Plattformbetrieb» der gemeinsamen Rechteverwaltung ({@see PlatformAssignments}; #321, E82, F84): Plattformrollen
 * im lokalen Betrieb ansehen, beantragen, als zweite Person bestätigen, überprüfen, wieder aufnehmen und entziehen,
 * dazu die Vorschläge für Plattformrollen aus der Übernahme ({@see RoleProposals}, E83). Die Regeln setzt der Baustein
 * durch; die Seite ruft nur auf und zeigt an.
 *
 * - Die Frische des zweiten Faktors prüft der Core hier selbst ({@see StepUp}), bei jedem Schritt; ohne sie zeigt die
 *   Seite keine Daten. Die Bestätigung selbst nimmt weiterhin das Modul entgegen.
 * - Wer die wirksame Betriebsrolle nicht hat, erhält 403; der Versuch steht im Sicherheitsprotokoll, gleiche Versuche
 *   desselben Kontos je Zeitfenster als ein Eintrag mit Anzahl (F81 d, E91).
 * - Die Seite verlangt das angemeldete Konto, keine Organisation: Plattformrollen gelten für keine (R45, E91).
 * - Eingaben stehen weder in der Adresse noch in der Sitzung: Nach einem Fehler ist das Formular leer.
 *
 * @internal
 */
final class AccessPlatformController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const STEPS = [
        'bestaetigen' => 'access.platform.approved', 'ablehnen' => 'access.platform.rejected', 'ueberpruefen' => 'access.platform.reviewed',
        'fortsetzen' => 'access.platform.resumed', 'entziehen' => 'access.platform.revoked', 'neu-vergeben' => 'access.platform.reinstated',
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
        if (($stop = $this->factor($request, $account, 'access.platform.requested')) !== null) {
            return $stop;
        }
        $check = Validator::make($request->only(['konto', 'rolle', 'gueltig_bis']), [
            'konto' => ['required', 'string', 'max:255', 'regex:/^[^@\s]+$/'],
            'rolle' => ['required', 'string', Rule::in(PlatformAssignments::roles())],
            'gueltig_bis' => ['required', 'date_format:Y-m-d'],
        ], [], [
            'konto' => __('eduksx::access.assignment_account'), 'rolle' => __('eduksx::access.platform_role'),
            'gueltig_bis' => __('eduksx::access.assignment_until'),
        ]);
        if ($check->fails()) {
            return $this->back()->withErrors($check);   // ohne die Eingaben: Sie stehen nie in der Sitzung
        }
        $data = $check->validated();
        try {
            PlatformAssignments::request(Assignment::PERSON, (string) $data['konto'], (string) $data['rolle'], self::endOf((string) $data['gueltig_bis']), $account, true);
        } catch (AssignmentRefused $e) {
            return $this->back()->withErrors(['schritt' => $e->problems]);
        }

        return $this->back()->with('status', __('eduksx::access.platform_requested'));
    }

    public function step(Request $request, string $id, string $step): RedirectResponse
    {
        $action = self::STEPS[$step] ?? abort(404);
        $account = $this->who($request, $action);
        if (($stop = $this->factor($request, $account, $action)) !== null) {
            return $stop;
        }
        if (in_array($step, ['ablehnen', 'entziehen'], true) && ! $request->boolean('bestaetigt')) {
            // endgültige Schritte verlangen eine ausdrückliche Bestätigung (WCAG 3.3.4)
            return $this->back()->withErrors(['bestaetigt' => __('eduksx::access.confirm_required')]);
        }
        try {
            match ($step) {
                'bestaetigen' => PlatformAssignments::approve($id, $account, true),
                'ablehnen' => PlatformAssignments::reject($id, $account),
                'ueberpruefen' => PlatformAssignments::review($id, $account, true),
                'fortsetzen' => PlatformAssignments::resume($id, $account, true),
                'neu-vergeben' => PlatformAssignments::reinstate($id, $account, true),
                default => PlatformAssignments::revoke($id, $account, true),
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
        $action = $step === 'bestaetigen' ? 'access.proposal.confirmed' : 'access.proposal.rejected';
        $account = $this->who($request, $action);
        if (($stop = $this->factor($request, $account, $action)) !== null) {
            return $stop;
        }
        if (! RoleProposals::belongsTo($id, null)) {
            // Vorschläge einer Organisation bearbeitet deren Seite; der Versuch steht ohne Ziel im Protokoll
            $details = ['reason' => 'not_found', ...PlatformAssignments::by($account)];
            AccessAudit::deniedOnce($action, null, ['user', Str::isUuid($account) ? $account : null], $details,
                fn () => SecurityLog::step($action, null, 'denied', null, $details, null, new Actor('user', Str::isUuid($account) ? $account : null)));
            abort(404);
        }
        try {
            if ($step === 'bestaetigen') {
                $check = Validator::make($request->only(['gueltig_bis']), ['gueltig_bis' => ['required', 'date_format:Y-m-d']], [],
                    ['gueltig_bis' => __('eduksx::access.assignment_until')]);
                if ($check->fails()) {
                    return $this->back()->withErrors($check);
                }
                RoleProposals::confirmPlatform($id, $account, self::endOf((string) $check->validated()['gueltig_bis']), true);
            } else {
                RoleProposals::reject($id, $account);
            }
        } catch (AssignmentRefused $e) {
            return $this->back()->withErrors(['schritt' => $e->problems]);
        }

        return $this->back()->with('status', __($step === 'bestaetigen' ? 'eduksx::access.proposal_confirmed_platform' : 'eduksx::access.proposal_rejected'));
    }

    /**
     * Jeder Schritt verlangt eine frische Bestätigung mit dem zweiten Faktor, auch das Ablehnen; ohne sie steht der
     * Versuch mit der Aktion des Pfads im Sicherheitsprotokoll, ohne Eingaben.
     */
    private function factor(Request $request, string $account, string $action): ?RedirectResponse
    {
        if (StepUp::isFresh($request)) {
            return null;
        }
        try {
            PlatformAssignments::assertOperator($account, false, $action);
        } catch (AssignmentRefused) {
            // die Antwort nennt nur den fehlenden Faktor
        }

        return $this->back()->withErrors(['schritt' => __('eduksx::access.hold_step_up')]);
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
        $account = AccessAdmin::account($request) ?? abort(403);   // ohne Organisation: Plattformrollen gelten für keine (R45, E91)
        if (! PlatformAssignments::isOperator($account)) {
            try {
                PlatformAssignments::assertOperator($account, false, $action);
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }

        return $account;
    }
}
