<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ApprovingAuthority;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\ProcessingRestrictionRefused;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Http\Middleware\ResolveIdentClaims;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Schulpräsidium» der gemeinsamen Rechteverwaltung (docs/KONZEPT-ROLLEN.md E72, E84 h, HI6, F130; #422): was das
 * Schulpräsidium entscheidet, wenn sonst niemand kann. Die Regeln setzen {@see AuditHolds}, {@see ProcessingRestrictions}
 * und {@see AccessLocks} durch; die Seite ruft nur auf und zeigt an.
 *
 * - Halt und Aufheben der eingeschränkten Bearbeitung als zweite Person bestätigen, lokal und mit Ident. Gezeigt wird nur
 *   der offene Antrag, nie ein Eintrag des Protokolls oder ein Datensatz.
 * - Den einzigen Organisations-Admin entsperren (nur lokal, F71 a): Das Schulpräsidium gibt die Kennung ein. Die Antwort ist
 *   immer dieselbe, auch wenn nichts geschah: Sie verrät nicht, ob es das Konto gibt, ob es gesperrt ist und welche Rolle es hat.
 * - Jeder Schritt verlangt eine frische Bestätigung mit dem zweiten Faktor. Eingaben stehen weder in der Adresse noch in der
 *   Sitzung noch, wenn der Schritt nicht zulässig war, im Protokoll.
 *
 * @internal
 */
final class AccessAuthorityController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const VIEWED = 'access.authority.viewed';

    public function index(Request $request): Response
    {
        $who = $this->who($request);
        $holds = $restrictions = null;
        // mit dem eigenen Recht bestätigt das Schulpräsidium als zweite Person auf der Seite «Halt» (HI6)
        $ownHold = $this->holdsRight($who);
        try {
            if (AuditHolds::installed() && ! $ownHold) {
                $holds = AuditHolds::openForAuthority($who['organization'], $who['account']);
            }
            if (ProcessingRestrictions::installed()) {
                $restrictions = ProcessingRestrictions::openForAuthority($who['organization'], $who['account']);
            }
        } catch (AssignmentRefused|ProcessingRestrictionRefused) {
            abort(403);   // z. B. mit Ident ohne zweiten Faktor angemeldet; steht im Protokoll
        }

        return response()->view('eduksx::access.authority', [
            'holds' => $holds, 'restrictions' => $restrictions, 'ownHold' => $ownHold, 'unlock' => ! $who['account'] instanceof RoleClaim,
        ])->withHeaders(self::HEADERS);
    }

    public function confirm(Request $request, string $step, string $id): Response
    {
        if (! in_array($step, ['halt', 'einschraenkung'], true)) {
            abort(404);
        }
        $who = $this->who($request);
        $claim = $who['account'] instanceof RoleClaim ? $who['account'] : null;
        $back = redirect()->route('eduksx.access.authority')->withHeaders(self::HEADERS);
        try {
            $step === 'halt'
                ? AuditHolds::confirmAsApprovingAuthority($who['organization'], $id, $who['account'], $claim === null ? $request : null)
                : ProcessingRestrictions::confirmLiftAsApprovingAuthority($who['organization'], $id, $who['account'], $claim === null ? $request : null);
        } catch (AssignmentRefused|ProcessingRestrictionRefused $e) {
            if ($claim !== null && ! $claim->hasFreshSecondFactor(now()->toImmutable())) {
                // zur Bestätigung beim Anbieter; danach wiederholt die Person den Schritt (nichts wird nachgeholt)
                $response = ResolveIdentClaims::stepUp($request);
                $response->headers->set('Cache-Control', self::HEADERS['Cache-Control']);

                return $response;
            }

            return $back->withErrors(['schritt' => $e->problems]);
        }

        return $back->with('status', __($step === 'halt' ? 'eduksx::access.hold_confirmed' : 'eduksx::access.authority_restriction_confirmed'));
    }

    public function unlock(Request $request): Response
    {
        $who = $this->who($request);
        if ($who['account'] instanceof RoleClaim) {
            abort(404);   // mit Ident führt Ident die Sperren
        }
        $back = redirect()->route('eduksx.access.authority')->withHeaders(self::HEADERS);
        // wie beim Halt: die Bestätigung zählt nur für die Person, die in dieser Sitzung angemeldet ist
        if ((string) $request->user()?->getAuthIdentifier() !== $who['account'] || ! StepUp::isFresh($request)) {
            $this->note($who, 'access.authority.unlock_refused', 'failed', ['step_up' => false]);

            return $back->withErrors(['schritt' => __('eduksx::access.hold_step_up')]);
        }
        $account = $request->input('konto');
        $account = is_string($account) ? trim($account) : '';
        if (! AccessLocks::validAccount($account)) {
            return $back->withErrors(['konto' => __('eduksx::access.authority_unlock_hint')]);   // nur die Form, nichts über Konten
        }
        if (! AccessLocks::resumeAdminAsAuthority($who['organization'], $account, $who['account'])) {
            $this->note($who, 'access.authority.unlock_refused', 'denied');
        }

        return $back->with('status', __('eduksx::access.authority_unlock_done'));
    }

    /**
     * Wer handelt: nur das Schulpräsidium. Alle anderen erhalten 403; der Versuch steht im Protokoll.
     *
     * @return array{organization: string, account: string|RoleClaim}
     */
    private function who(Request $request): array
    {
        // neben Ident entscheidet die Quelle der Sitzung, nie ein Rückfall auf lokale Rechte (MX2–MX4), wie auf der Seite «Halt»
        if (ClaimAuthority::identMode() && AccessSession::source($request) === AccessState::IDENT && config('eduksx.access_admin.enabled', false) === true && $request->hasSession() && SecurityLog::installed()) {
            $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);
            if (! $claim instanceof RoleClaim) {
                abort(403);
            }
            $who = ['organization' => $claim->organizationId, 'account' => $claim];
        } else {
            if (! AccessAdmin::available() || ! $request->hasSession()) {
                abort(404);
            }
            $who = AccessAdmin::context($request) ?? abort(403);
        }
        if (! ApprovingAuthority::is($who['organization'], $who['account'])) {
            $this->note($who, self::VIEWED, 'denied');
            abort(403);
        }

        return $who;
    }

    /** @param  array{organization: string, account: string|RoleClaim}  $who */
    private function holdsRight(array $who): bool
    {
        return $who['account'] instanceof RoleClaim
            ? ClaimAuthority::templateEntry($who['account'], AccessAdministration::AUDIT_HOLD) !== null
            : AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_HOLD);
    }

    /**
     * Abgewiesener Versuch im Protokoll (wie F82), nie mit Eingaben.
     *
     * @param  array{organization: string, account: string|RoleClaim}  $who
     * @param  array<string, bool>  $details
     */
    private function note(array $who, string $action, string $result, array $details = []): void
    {
        if (! SecurityLog::installed() || ! Str::isUuid($who['organization'])) {
            return;
        }
        $claim = $who['account'] instanceof RoleClaim;
        $account = $who['account'] instanceof RoleClaim ? $who['account']->subject : $who['account'];
        $uuid = $claim ? ClaimAuthority::uuidOrNull($account) : (Str::isUuid($account) ? $account : null);
        SecurityLog::step($action, null, $result, strtolower($who['organization']), $details + ($uuid !== null ? [] : ['by' => $account]), null, new Actor('user', $uuid));
    }
}
