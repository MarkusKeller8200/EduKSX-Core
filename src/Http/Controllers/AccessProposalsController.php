<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Access\ScopeTypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $who = $this->who($request);
        try {
            $proposals = RoleProposals::open($who['organization'], $who['account']);
        } catch (AssignmentRefused) {
            abort(403);
        }

        return response()->view('eduksx::access.proposals', [
            'proposals' => $proposals, 'days' => RoleProposals::validDays(),
            'scopeTypes' => array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN)),
        ])->withHeaders(self::HEADERS);
    }

    public function decide(Request $request, string $id, string $step): RedirectResponse
    {
        if (! in_array($step, ['bestaetigen', 'ablehnen'], true)) {
            abort(404);
        }
        $who = $this->who($request);
        if (! RoleProposals::belongsTo($id, $who['organization'])) {
            abort(404);   // nur Vorschläge der eigenen Organisation
        }
        $back = redirect()->route('eduksx.access.proposals')->withHeaders(self::HEADERS);
        try {
            if ($step === 'ablehnen') {
                RoleProposals::reject($id, $who['account']);

                return $back->with('status', __('eduksx::access.proposal_rejected'));
            }
            $data = $request->validate([
                'bereich_typ' => ['required', 'string', Rule::in(array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN)))],
                'bereich_wert' => ['nullable', 'required_unless:bereich_typ,organization', 'string', 'max:255'],
                'gueltig_bis' => ['nullable', 'date_format:Y-m-d'],
                'grundlage' => ['nullable', 'string', 'max:200'],
            ], [], [
                'bereich_typ' => __('eduksx::access.assignment_scope_type'), 'bereich_wert' => __('eduksx::access.assignment_scope_value'),
                'gueltig_bis' => __('eduksx::access.assignment_until'), 'grundlage' => __('eduksx::access.assignment_basis'),
            ]);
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

    /** @return array{organization: string, account: string} */
    private function who(Request $request): array
    {
        if (! RoleProposals::installed()) {
            abort(404);
        }

        return AccessAdmin::require($request, [AccessAdministration::ASSIGNMENTS_CREATE]);
    }
}
