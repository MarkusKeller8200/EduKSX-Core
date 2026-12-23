<?php

namespace EduKSX\Core\Http\Controllers;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Http\Middleware\ResolveIdentClaims;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Halt» der gemeinsamen Rechteverwaltung ({@see AuditHolds}; #188, E76, F83): laufende Halte und offene
 * Anträge ansehen, einen Schritt beantragen und als zweite Person bestätigen oder ablehnen. Die Regeln setzt
 * {@see AuditHolds} durch; die Seite ruft nur auf und zeigt an.
 *
 * - Jeder Schritt kommt per POST und verlangt eine frische Bestätigung mit dem zweiten Faktor: lokal aus der Sitzung
 *   ({@see StepUp}), mit Ident aus dem Token; fehlt sie, schickt die Seite zur Bestätigung beim Anbieter
 *   ({@see ResolveIdentClaims::stepUp()}, HI7).
 * - Mit Ident (HI10, #320) handelt der geprüfte Claim der Anfrage ({@see AccessGates::ROLE_CLAIM}, Middleware
 *   `ResolveIdentClaims`); die übrige Rechteverwaltung bleibt lokal.
 * - Eingaben stehen weder in der Adresse noch in der Sitzung: Nach einem Fehler ist das Formular leer.
 *
 * @internal
 */
final class AccessHoldsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        $who = $this->who($request, 'access.audit.holds_viewed');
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

    public function store(Request $request): Response
    {
        $who = $this->who($request, 'access.audit.hold_requested');
        $back = redirect()->route('eduksx.access.holds')->withHeaders(self::HEADERS);
        if (! $this->fresh($request, $who)) {
            $this->note($who, 'access.audit.hold_requested', 'failed');

            return $this->stepUp($request, $who, $back);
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

    public function decide(Request $request, string $id, string $step): Response
    {
        if (! in_array($step, ['bestaetigen', 'ablehnen'], true)) {
            abort(404);
        }
        $action = $step === 'bestaetigen' ? 'access.audit.hold_confirmed' : 'access.audit.hold_rejected';
        $who = $this->who($request, $action);
        $back = redirect()->route('eduksx.access.holds')->withHeaders(self::HEADERS);
        if (! $this->fresh($request, $who)) {
            $this->note($who, $action, 'failed');

            return $this->stepUp($request, $who, $back);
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
     * Wer handelt; ohne das Recht steht der abgewiesene Versuch mit der Aktion des Pfads im Protokoll, ohne Eingaben,
     * die Antwort bleibt 403.
     *
     * @return array{organization: string, account: string|RoleClaim}
     */
    private function who(Request $request, string $action): array
    {
        // neben Ident entscheidet die Quelle der Sitzung, nicht der Anschluss (MX2, MX3; #478); nie ein Rückfall auf lokale Rechte (MX4)
        if (ClaimAuthority::identMode() && AccessSession::source($request) === AccessState::IDENT && config('eduksx.access_admin.enabled', false) === true && $request->hasSession() && SecurityLog::installed()) {
            $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);
            if (! $claim instanceof RoleClaim) {
                abort(403);
            }
            $who = ['organization' => $claim->organizationId, 'account' => $claim];
            if (! ClaimAuthority::usable($claim, $claim->organizationId) || ClaimAuthority::templateEntry($claim, AccessAdministration::AUDIT_HOLD) === null) {
                $this->note($who, $action, 'denied');
                abort(403);
            }

            return $who;
        }
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_HOLD)) {
            $this->note($who, $action, 'denied');
            abort(403);
        }

        return $who;
    }

    /** @param  array{organization: string, account: string|RoleClaim}  $who */
    private function fresh(Request $request, array $who): bool
    {
        return $who['account'] instanceof RoleClaim ? $who['account']->hasFreshSecondFactor(CarbonImmutable::now('UTC')) : StepUp::isFresh($request);
    }

    /** @param  array{organization: string, account: string|RoleClaim}  $who */
    private function stepUp(Request $request, array $who, RedirectResponse $back): Response
    {
        if ($who['account'] instanceof RoleClaim) {
            // zur Bestätigung beim Anbieter; danach wiederholt die Person den Schritt (nichts wird nachgeholt)
            $response = ResolveIdentClaims::stepUp($request);
            $response->headers->set('Cache-Control', self::HEADERS['Cache-Control']);

            return $response;
        }

        return $back->withErrors(['schritt' => __('eduksx::access.hold_step_up')]);
    }

    /**
     * Versuch ohne Recht oder ohne frischen zweiten Faktor im Protokoll festhalten (wie F82), nie mit Eingaben.
     *
     * @param  array{organization: string, account: string|RoleClaim}  $who
     */
    private function note(array $who, string $action, string $result): void
    {
        if (! SecurityLog::installed() || ! Str::isUuid($who['organization'])) {
            return;
        }
        $account = $who['account'] instanceof RoleClaim ? $who['account']->subject : $who['account'];
        $uuid = $who['account'] instanceof RoleClaim ? ClaimAuthority::uuidOrNull($account) : (Str::isUuid($account) ? $account : null);
        SecurityLog::step($action, null, $result, strtolower($who['organization']),
            ($result === 'failed' ? ['step_up' => false] : []) + ($uuid !== null ? [] : ['by' => $account]), null,
            new Actor('user', $uuid));
    }
}
