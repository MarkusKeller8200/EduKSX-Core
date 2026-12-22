<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Access\ScopeTypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seiten der gemeinsamen Rechteverwaltung für Zuweisungen ({@see AccessAdmin}; Etappe 10, #154): Zuweisungen eines
 * Kontos ansehen, vergeben, genehmigen oder ablehnen, sperren, entsperren und entziehen. Die Regeln setzt
 * {@see Assignments} durch; die Seiten rufen nur auf und zeigen an.
 *
 * Es gibt keine Liste aller Konten: Wer Zuweisungen ansehen will, nennt das Konto. Jede Einsicht steht im
 * Sicherheitsprotokoll. Das Konto steht nie in der Adresse.
 *
 * @internal
 */
final class AccessAssignmentsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const RIGHTS = [
        AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::ASSIGNMENTS_CREATE, AccessAdministration::APPROVALS_REVIEW,
        AccessAdministration::APPROVALS_APPROVE,
    ];

    /** Schritt in der Adresse → Recht, das die Seite dafür mindestens verlangt (der Baustein prüft selbst noch einmal). */
    private const STEPS = [
        'genehmigen' => AccessAdministration::APPROVALS_APPROVE,
        'ablehnen' => AccessAdministration::APPROVALS_APPROVE,
        'sperren' => AccessAdministration::ASSIGNMENTS_SUSPEND,
        'entsperren' => AccessAdministration::ASSIGNMENTS_SUSPEND,
        'entziehen' => AccessAdministration::ASSIGNMENTS_REVOKE,
        'neu-vergeben' => AccessAdministration::ASSIGNMENTS_CREATE,
    ];

    public function index(Request $request): Response
    {
        $who = AccessAdmin::require($request, self::RIGHTS, true);
        $account = $request->session()->get('eduksx_access_konto');

        return $this->page($who, is_string($account) ? $account : null);
    }

    /** Zuweisungen eines Kontos zeigen: per POST, damit das Konto nicht in der Adresse steht. */
    public function account(Request $request): Response
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        $account = $request->input('konto');
        if (! is_string($account) || $account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            // ohne die Eingabe in die Sitzung zu legen: dort könnte eine Adresse statt einer Kennung stehen
            return redirect()->route('eduksx.access.assignments')->withErrors(['konto' => __('eduksx::access.assignment_lookup_hint')])->withHeaders(self::HEADERS);
        }
        if (! AccessAdmin::allowsAssignments($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_READ)) {
            try {
                Assignments::listFor($who['organization'], $account, $who['account']);   // hält den abgewiesenen Versuch im Protokoll fest
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }

        return $this->page($who, $account);
    }

    public function store(Request $request): RedirectResponse
    {
        $who = AccessAdmin::require($request, [AccessAdministration::ASSIGNMENTS_CREATE], true);
        $data = $request->validate([
            'konto' => ['required', 'string', 'max:255', 'regex:/^[^@\s]+$/'],
            'rolle' => ['required', 'string', 'max:120'],
            'bereich_typ' => ['required', 'string', Rule::in(array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN)))],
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
        $type = (string) $data['bereich_typ'];
        $value = $type === 'organization' ? $who['organization'] : (string) ($data['bereich_wert'] ?? '');
        $until = is_string($data['gueltig_bis'] ?? null) && $data['gueltig_bis'] !== '' ? new DateTimeImmutable($data['gueltig_bis'].' 23:59:59', $utc) : null;   // der genannte Tag gilt noch ganz
        $basis = is_string($data['grundlage'] ?? null) && trim($data['grundlage']) !== '' ? trim($data['grundlage']) : null;
        try {
            $id = Assignments::request(new Assignment(Assignment::PERSON, (string) $data['konto'], $who['organization'], (string) $data['rolle'], [],
                [$type => $value], new DateTimeImmutable($data['gueltig_ab'].' 00:00:00', $utc), $until, $basis), $who['account']);
        } catch (AssignmentRefused $e) {
            return redirect()->route('eduksx.access.assignments')->withErrors(['schritt' => $e->problems])->withInput($request->except(['grundlage', '_token']))->withHeaders(self::HEADERS);
        }
        $status = Assignments::state($id) === Assignments::ACTIVE ? 'assignment_done_granted' : 'assignment_done_requested';

        return $this->back($who, (string) $data['konto'], __('eduksx::access.'.$status));
    }

    public function step(Request $request, string $id, string $step): RedirectResponse
    {
        $who = AccessAdmin::require($request, [self::STEPS[$step] ?? abort(404)], true);
        $assignment = Assignments::find($id);
        if ($assignment === null || strtolower($assignment->organizationId) !== $who['organization']) {
            abort(404);   // nur Zuweisungen der eigenen Organisation
        }
        if (in_array($step, ['ablehnen', 'entziehen'], true) && ! $request->boolean('bestaetigt')) {
            // endgültige Schritte verlangen eine ausdrückliche Bestätigung (WCAG 3.3.4)
            return $this->back($who, $assignment->subject, null)->withErrors(['bestaetigt' => __('eduksx::access.confirm_required')]);
        }
        try {
            match ($step) {
                'genehmigen' => Assignments::approve($id, $who['account']),
                'ablehnen' => Assignments::reject($id, $who['account']),
                'sperren' => Assignments::suspend($id, $who['account']),
                'entsperren' => Assignments::resume($id, $who['account']),
                'neu-vergeben' => Assignments::reinstate($id, $who['account']),
                default => Assignments::revoke($id, $who['account']),
            };
        } catch (AssignmentRefused $e) {
            // Einzelheiten zum Stand nur für Personen, die Zuweisungen auch ansehen dürfen
            $readable = AccessAdmin::allowsAssignments($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_READ);

            return $this->back($who, $assignment->subject, null)->withErrors(['schritt' => $readable ? $e->problems : [__('eduksx::access.assignment_refused')]]);
        }

        return $this->back($who, $assignment->subject, __('eduksx::access.assignment_done_'.$step));
    }

    /**
     * Konto in dieser Organisation sperren oder die Sperre aufheben ({@see AccessLocks}); das Konto kommt aus dem
     * Formular, nie aus der Adresse.
     */
    public function lock(Request $request, string $step): RedirectResponse
    {
        // die Sperre eines Organisations-Admins hebt auch das Schulpräsidium auf (E72): Der Baustein prüft die Befugnis
        $who = AccessAdmin::require($request, [...self::RIGHTS, AccessAdministration::ASSIGNMENTS_SUSPEND]);
        $account = $request->input('konto');
        if (! in_array($step, ['sperren', 'entsperren'], true) || ! is_string($account) || $account === '' || strlen($account) > 255
            || preg_match('/[@\s]/', $account) === 1) {
            abort(404);
        }
        try {
            $step === 'sperren'
                ? AccessLocks::suspendAccount($who['organization'], $account, $who['account'])
                : AccessLocks::resumeAccount($who['organization'], $account, $who['account']);
        } catch (AccessLockRefused $e) {
            $readable = AccessAdmin::allowsAssignments($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_READ);

            return $this->back($who, $account, null)->withErrors(['schritt' => $readable ? $e->problems : [__('eduksx::access.assignment_refused')]]);
        }

        return $this->back($who, $account, __('eduksx::access.account_done_'.$step));
    }

    /**
     * Zurück zur Übersicht; das Konto bleibt für die nächste Anzeige in der Sitzung, nicht in der Adresse.
     *
     * @param  array{organization: string, account: string}  $who
     */
    private function back(array $who, string $account, ?string $status): RedirectResponse
    {
        $response = redirect()->route('eduksx.access.assignments')->withHeaders(self::HEADERS);
        if (AccessAdmin::allowsAssignments($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_READ)) {
            $response = $response->with('eduksx_access_konto', $account);
        }

        return $status !== null ? $response->with('status', $status) : $response;
    }

    /** @param  array{organization: string, account: string}  $who */
    private function page(array $who, ?string $account): Response
    {
        $can = fn (string $right): bool => AccessAdmin::allowsAssignments($who['organization'], $who['account'], $right);
        $list = null;
        $problems = [];
        if ($account !== null && $can(AccessAdministration::ASSIGNMENTS_READ)) {
            try {
                $list = Assignments::listFor($who['organization'], $account, $who['account']);
            } catch (AssignmentRefused $e) {
                $problems = $e->problems;
            }
        }
        $pending = [];
        if ($can(AccessAdministration::APPROVALS_APPROVE) || $can(AccessAdministration::APPROVALS_REVIEW)) {
            try {
                $pending = Assignments::pending($who['organization'], $who['account']);
            } catch (AssignmentRefused) {
                $pending = [];
            }
        }
        $roles = [...RoleCatalog::assignable(), ...array_keys(CustomRoles::parents($who['organization']))];
        sort($roles);

        return response()->view('eduksx::access.assignments', [
            'account' => $list !== null ? $account : null, 'list' => $list ?? [], 'problems' => $problems, 'pending' => $pending,
            'roles' => $roles, 'scopeTypes' => array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN)),
            'readable' => $can(AccessAdministration::ASSIGNMENTS_READ), 'creatable' => $can(AccessAdministration::ASSIGNMENTS_CREATE),
            'approving' => $can(AccessAdministration::APPROVALS_APPROVE), 'suspending' => $can(AccessAdministration::ASSIGNMENTS_SUSPEND),
            // Sperren von Konten und Vergabe nach den Regeln neben Ident; der Baustein prüft beides selbst (MX9, MX11)
            'accountSteps' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_SUSPEND),
            'led' => AccessState::connected() && IdentTransitions::concerns($who['organization']),
            'sessionRoles' => AccessSession::source(request()) === AccessState::IDENT
                ? array_values(array_unique(array_map(fn (Assignment $own): string => (string) $own->functionRole, ClaimAuthority::assignments($who['organization'], $who['account'])))) : null,
            'revoking' => $can(AccessAdministration::ASSIGNMENTS_REVOKE),
            'accountLocked' => $list !== null && AccessState::isBlocked($who['organization'], AccessState::ACCOUNT, $account),
        ])->withHeaders(self::HEADERS);
    }
}
