<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Vorschläge» der gemeinsamen Rechteverwaltung ({@see RoleProposals}; #321, E83, F85): Vorschläge aus der
 * Übernahme bestehender Rollen für die eigene Organisation ansehen, mit Geltungsbereich und Frist bestätigen oder
 * ablehnen. Wirksam wird erst die Zuweisung, die aus der Bestätigung entsteht, nach allen Regeln der Zuweisungen.
 * Vorschläge für Plattformrollen stehen nur auf der Seite «Plattformbetrieb».
 *
 * @internal
 */
final class AccessProposalsController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        $who = $this->who($request, 'access.proposal.viewed');
        try {
            $proposals = RoleProposals::open($who['organization'], $who['account']);
        } catch (AssignmentRefused) {
            $this->note($who, 'access.proposal.viewed', 'not_allowed');
            abort(403);
        }

        return response()->view('eduksx::access.proposals', [
            'proposals' => $proposals, 'days' => RoleProposals::validDays(), 'scopeTypes' => self::scopeTypes(),
        ])->withHeaders(self::HEADERS);
    }

    public function decide(Request $request, string $id, string $step): RedirectResponse
    {
        if (! in_array($step, ['bestaetigen', 'ablehnen'], true)) {
            abort(404);
        }
        $action = $step === 'bestaetigen' ? 'access.proposal.confirmed' : 'access.proposal.rejected';
        $who = $this->who($request, $action);
        if (! RoleProposals::belongsTo($id, $who['organization'])) {
            $this->note($who, $action, 'not_found');   // nur Vorschläge der eigenen Organisation; ohne Ziel im Protokoll

            abort(404);
        }
        $back = redirect()->route('eduksx.access.proposals')->withHeaders(self::HEADERS);
        try {
            if ($step === 'ablehnen') {
                RoleProposals::reject($id, $who['account']);

                return $back->with('status', __('eduksx::access.proposal_rejected'));
            }
            $check = Validator::make($request->only(['bereich_typ', 'bereich_wert', 'gueltig_bis', 'grundlage']), [
                'bereich_typ' => ['required', 'string', Rule::in(self::scopeTypes())],
                'bereich_wert' => ['nullable', 'required_unless:bereich_typ,organization', 'string', 'max:255'],
                'gueltig_bis' => ['nullable', 'date_format:Y-m-d'],
                'grundlage' => ['nullable', 'string', 'max:200'],
            ], [], [
                'bereich_typ' => __('eduksx::access.assignment_scope_type'), 'bereich_wert' => __('eduksx::access.assignment_scope_value'),
                'gueltig_bis' => __('eduksx::access.assignment_until'), 'grundlage' => __('eduksx::access.assignment_basis'),
            ]);
            if ($check->fails()) {
                return $back->withErrors($check);   // ohne die Eingaben: Sie stehen nie in der Sitzung
            }
            $data = $check->validated();
            $type = (string) $data['bereich_typ'];
            $until = is_string($data['gueltig_bis'] ?? null) && $data['gueltig_bis'] !== ''
                ? new DateTimeImmutable($data['gueltig_bis'].' 23:59:59', new DateTimeZone('UTC')) : null;   // der genannte Tag gilt noch ganz
            $basis = is_string($data['grundlage'] ?? null) && trim($data['grundlage']) !== '' ? trim($data['grundlage']) : null;
            RoleProposals::confirm($id, $who['account'], [$type => $type === 'organization' ? $who['organization'] : (string) ($data['bereich_wert'] ?? '')], $until, $basis);
        } catch (AssignmentRefused $e) {
            return $back->withErrors(['schritt' => $e->problems]);
        }

        return $back->with('status', __('eduksx::access.proposal_confirmed'));
    }

    /** @return list<string> */
    private static function scopeTypes(): array
    {
        return array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN));
    }

    /**
     * Wer handelt; ohne das Recht steht der abgewiesene Versuch mit der Aktion des Pfads im Protokoll, die Antwort
     * bleibt 403.
     *
     * @return array{organization: string, account: string}
     */
    private function who(Request $request, string $action): array
    {
        if (! AccessAdmin::available() || ! RoleProposals::installed() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_CREATE)) {
            $this->note($who, $action, 'not_allowed');
            abort(403);
        }

        return $who;
    }

    /**
     * Abgewiesenen Versuch festhalten: unter der Organisation der handelnden Person, ohne Ziel und ohne Eingaben.
     *
     * @param  array{organization: string, account: string}  $who
     */
    private function note(array $who, string $action, string $reason): void
    {
        SecurityLog::step($action, null, 'denied', $who['organization'], ['reason' => $reason, ...PlatformAssignments::by($who['account'])], null,
            new Actor('user', Str::isUuid($who['account']) ? $who['account'] : null));
    }
}
