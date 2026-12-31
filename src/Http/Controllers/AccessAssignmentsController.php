<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentDesk;
use EduKSX\Core\Access\AssignmentStep;
use EduKSX\Core\Access\AssignmentWish;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LocalAssignmentDesk;
use EduKSX\Core\Access\RoleHandover;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\StepRefused;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seiten der gemeinsamen Rechteverwaltung für Zuweisungen ({@see AccessAdmin}; Etappe 10, #154): Zuweisungen eines
 * Kontos ansehen, vergeben, genehmigen oder ablehnen, sperren, entsperren und entziehen. Alles läuft über den Vertrag
 * {@see AssignmentDesk} (#516); die Seiten rufen nur auf und zeigen an.
 *
 * Es gibt keine Liste aller Konten: Wer Zuweisungen ansehen will, nennt das Konto. Jede Einsicht steht im
 * Sicherheitsprotokoll. Das Konto steht nie in der Adresse.
 *
 * @internal
 */
final class AccessAssignmentsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    /** Schritt in der Adresse → Schritt des Vertrags. */
    private const STEPS = [
        'genehmigen' => AssignmentStep::Approve, 'ablehnen' => AssignmentStep::Reject, 'sperren' => AssignmentStep::Suspend,
        'entsperren' => AssignmentStep::Resume, 'entziehen' => AssignmentStep::Revoke, 'neu-vergeben' => AssignmentStep::Reinstate,
    ];

    public function __construct(private readonly AssignmentDesk $desk) {}

    public function index(Request $request): Response
    {
        $who = $this->who($request);
        if (! $this->desk->mayRead($who) && ! $this->desk->mayRequest($who) && ! $this->desk->mayReview($who) && ! $this->grants($who)) {
            abort(403);
        }
        $account = $request->session()->get('eduksx_access_konto');

        return $this->page($who, is_string($account) && $this->desk->mayRead($who) ? $account : null);
    }

    /** Zuweisungen eines Kontos zeigen: per POST, damit das Konto nicht in der Adresse steht. */
    public function account(Request $request): Response
    {
        $who = $this->who($request);
        $account = self::reference($request->input('konto'));
        if ($account === null) {
            // ohne die Eingabe in die Sitzung zu legen: dort könnte eine Adresse statt einer Kennung stehen
            return redirect()->route('eduksx.access.assignments')->withErrors(['konto' => __('eduksx::access.assignment_lookup_hint')])->withHeaders(self::HEADERS);
        }

        return $this->page($who, $account);   // ohne Recht: 403, und der Versuch steht im Protokoll
    }

    public function store(Request $request): RedirectResponse
    {
        $who = $this->who($request);
        if (! $this->desk->mayRequest($who) && ! $this->grants($who)) {
            abort(403);
        }
        $data = $request->validate([
            'konto' => ['required', 'string', 'max:255', 'regex:/^[^@\s]+$/'],
            'rolle' => ['required', 'string', 'max:120'],
            'bereich_typ' => ['required', 'string', Rule::in($this->desk->scopeTypes($who))],
            'bereich_wert' => ['nullable', 'required_unless:bereich_typ,organization', 'string', 'max:255'],
            'gueltig_ab' => ['required', 'date_format:Y-m-d'],
            'gueltig_bis' => ['nullable', 'date_format:Y-m-d'],
            'grundlage' => ['nullable', 'string', 'max:200'],
        ], [], [
            'konto' => __('eduksx::access.assignment_account'), 'rolle' => __('eduksx::access.function_role'),
            'bereich_typ' => __('eduksx::access.assignment_scope_type'), 'bereich_wert' => __('eduksx::access.assignment_scope_value'),
            'gueltig_ab' => __('eduksx::access.assignment_from'), 'gueltig_bis' => __('eduksx::access.assignment_until'),
            'grundlage' => __('eduksx::access.assignment_basis'),
        ]);
        $utc = new DateTimeZone('UTC');
        $until = is_string($data['gueltig_bis'] ?? null) && $data['gueltig_bis'] !== '' ? new DateTimeImmutable($data['gueltig_bis'].' 23:59:59', $utc) : null;   // der genannte Tag gilt noch ganz
        $basis = is_string($data['grundlage'] ?? null) && trim($data['grundlage']) !== '' ? trim($data['grundlage']) : null;
        try {
            $granted = $this->desk->request($who, new AssignmentWish((string) $data['konto'], (string) $data['rolle'], (string) $data['bereich_typ'],
                is_string($data['bereich_wert'] ?? null) ? $data['bereich_wert'] : null, new DateTimeImmutable($data['gueltig_ab'].' 00:00:00', $utc), $until, $basis));
        } catch (StepRefused $e) {
            if ($e->signIn !== null) {
                return redirect($e->signIn)->withHeaders(self::HEADERS);
            }

            return redirect()->route('eduksx.access.assignments')->withErrors(['schritt' => self::text($e->reason)])->withInput($request->except(['grundlage', '_token']))->withHeaders(self::HEADERS);
        }

        return $this->back($who, (string) $data['konto'], __('eduksx::access.'.($granted ? 'assignment_done_granted' : 'assignment_done_requested')));
    }

    public function step(Request $request, string $id, string $step): RedirectResponse
    {
        $wanted = self::STEPS[$step] ?? abort(404);
        $who = $this->who($request);
        $account = self::reference($request->input('konto'));   // nur für die nächste Anzeige; über den Schritt entscheidet der Eintrag
        $version = $request->input('stand');
        if ($wanted->final() && ! $request->boolean('bestaetigt')) {
            // endgültige Schritte verlangen eine ausdrückliche Bestätigung (WCAG 3.3.4)
            return $this->back($who, $account, null)->withErrors(['bestaetigt' => __('eduksx::access.confirm_required')]);
        }
        try {
            $this->desk->step($who, $id, $wanted, is_string($version) ? $version : '');
        } catch (StepRefused $e) {
            abort_if($e->reason === StepReason::NotFound, 404);   // nur Zuweisungen der eigenen Organisation
            // wer die Seite gar nicht hat, bekommt 403; sonst dieselbe Antwort wie bei jedem anderen Grund, damit der Statuscode nichts über den Eintrag sagt
            abort_if($e->reason === StepReason::MissingRight && ! $this->desk->mayRead($who) && ! $this->desk->mayRequest($who) && ! $this->desk->mayReview($who), 403);
            if ($e->signIn !== null) {
                return redirect($e->signIn)->withHeaders(self::HEADERS);
            }

            // Einzelheiten zum Stand nur für Personen, die Zuweisungen auch ansehen dürfen
            return $this->back($who, $account, null)->withErrors(['schritt' => $this->desk->mayRead($who) ? self::text($e->reason) : __('eduksx::access.assignment_refused')]);
        }

        return $this->back($who, $account, __('eduksx::access.assignment_done_'.$step));
    }

    /**
     * Konto in dieser Organisation sperren oder die Sperre aufheben ({@see AccessLocks}); gehört nicht zum
     * Vertrag und gibt es nur mit den Tabellen des Core. Das Konto kommt aus dem
     * Formular, nie aus der Adresse.
     */
    public function lock(Request $request, string $step): RedirectResponse
    {
        // das Schulpräsidium entsperrt nur über seine Seite (E72, F130 c): mit zweitem Faktor und neutraler Antwort
        $who = AccessAdmin::require($request, [AccessAdministration::ASSIGNMENTS_SUSPEND]);
        $actor = new AccessActor($who['organization'], $who['account']);
        $account = $request->input('konto');
        if (! $this->desk instanceof LocalAssignmentDesk || ! in_array($step, ['sperren', 'entsperren'], true) || ! is_string($account) || $account === '' || strlen($account) > 255
            || preg_match('/[@\s]/', $account) === 1) {
            abort(404);
        }
        try {
            $step === 'sperren'
                ? AccessLocks::suspendAccount($who['organization'], $account, $who['account'])
                : AccessLocks::resumeAccount($who['organization'], $account, $who['account']);
        } catch (AccessLockRefused $e) {
            return $this->back($actor, $account, null)->withErrors(['schritt' => $this->desk->mayRead($actor) ? $e->problems : [__('eduksx::access.assignment_refused')]]);
        }

        return $this->back($actor, $account, __('eduksx::access.account_done_'.$step));
    }

    private function who(Request $request): AccessActor
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);

        return new AccessActor($who['organization'], $who['account']);
    }

    /** Darf die Person vergeben, auch wenn hier zurzeit nichts zu vergeben ist (Ident führt)? Dann sagt die Seite, warum. */
    private function grants(AccessActor $who): bool
    {
        return $this->desk instanceof LocalAssignmentDesk
            && AccessAdmin::allowsAssignments($who->organizationId, $who->account, AccessAdministration::ASSIGNMENTS_CREATE);
    }

    private static function reference(mixed $account): ?string
    {
        return is_string($account) && $account !== '' && strlen($account) <= 255 && preg_match('/[@\s]/', $account) !== 1 ? $account : null;
    }

    private static function text(StepReason $reason): string
    {
        return __('eduksx::access.reason_'.$reason->value);
    }

    /** Zurück zur Übersicht; das Konto bleibt für die nächste Anzeige in der Sitzung, nicht in der Adresse. */
    private function back(AccessActor $who, ?string $account, ?string $status): RedirectResponse
    {
        $response = redirect()->route('eduksx.access.assignments')->withHeaders(self::HEADERS);
        if ($account !== null && $this->desk->mayRead($who)) {
            $response = $response->with('eduksx_access_konto', $account);
        }

        return $status !== null ? $response->with('status', $status) : $response;
    }

    /** Verlangt schon die Einsicht eine frische Anmeldung, geht es zuerst dorthin (GV6). */
    private function signIn(StepRefused $e): void
    {
        if ($e->signIn !== null) {
            throw new HttpResponseException(redirect($e->signIn)->withHeaders(self::HEADERS));
        }
    }

    private function page(AccessActor $who, ?string $account): Response
    {
        $list = null;
        $problems = [];
        $pending = [];
        if ($account !== null) {
            try {
                $list = $this->desk->assignments($who, $account);
            } catch (StepRefused $e) {
                abort_if($e->reason === StepReason::MissingRight, 403);
                $this->signIn($e);
                $problems = [self::text($e->reason)];
            }
        }
        if ($this->desk->mayReview($who)) {
            try {
                $pending = $this->desk->pending($who);
            } catch (StepRefused $e) {
                $this->signIn($e);
                $problems[] = self::text($e->reason);
            }
        }
        $local = $this->desk instanceof LocalAssignmentDesk;

        return response()->view('eduksx::access.assignments', [
            'account' => $list !== null ? $account : null, 'list' => $list ?? [], 'problems' => $problems, 'pending' => $pending,
            'slugs' => array_flip(array_map(fn (AssignmentStep $step): string => $step->value, self::STEPS)),
            'roles' => $this->desk->roles($who), 'scopeTypes' => $this->desk->scopeTypes($who),
            'readable' => $this->desk->mayRead($who), 'creatable' => $this->desk->mayRequest($who),
            // nur mit den Tabellen des Core: Sperren von Konten und Vergabe neben Ident; der Baustein prüft beides selbst (MX9, MX11)
            'accountSteps' => $local && AccessAdmin::allows($who->organizationId, $who->account, AccessAdministration::ASSIGNMENTS_SUSPEND),
            'led' => $local && AccessState::connected() && IdentTransitions::concerns($who->organizationId),
            'reassign' => $local && RoleHandover::reassignmentNotice($who->organizationId),
            'sessionRoles' => $local && AccessSession::source(request()) === AccessState::IDENT
                ? array_values(array_unique(array_map(fn (Assignment $own): string => (string) $own->functionRole, ClaimAuthority::assignments($who->organizationId, $who->account)))) : null,
            'accountLocked' => $local && $list !== null && AccessState::isBlocked($who->organizationId, AccessState::ACCOUNT, $account),
        ])->withHeaders(self::HEADERS);
    }
}
