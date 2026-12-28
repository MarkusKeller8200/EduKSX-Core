<?php

namespace EduKSX\Core\Http\Controllers;

use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spreadsheet\Download;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Protokoll» der gemeinsamen Rechteverwaltung ({@see AuditLog}; #188, F66 a, F81): Einträge der eigenen
 * Organisation ansehen, Auskunft zu einem Konto geben und das Protokoll exportieren. Die Regeln setzt
 * {@see AuditLog} durch; die Seite ruft nur auf und zeigt an.
 *
 * - Die Liste filtert nach Aktion, Ergebnis und Zeitraum und zeigt weder Angaben noch Begründung eines Eintrags.
 * - Die Auskunft kommt per POST und direkt zurück: Das Konto steht weder in der Adresse noch in der Sitzung.
 * - Der Export verlangt das eigene Recht, eine Begründung und eine frische Bestätigung mit dem zweiten Faktor
 *   ({@see StepUp}).
 *
 * @internal
 */
final class AccessAuditController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        $who = $this->who($request, AccessAdministration::AUDIT_READ, 'entries');
        $filter = $this->filter($request, $request->query());
        if ($filter === null) {
            return redirect()->route('eduksx.access.audit')->withErrors(['filter' => __('eduksx::access.audit_filter_invalid')])->withHeaders(self::HEADERS);
        }
        $page = max(1, min(10000, (int) $request->query('seite', '1')));
        try {
            $result = AuditLog::entries($who['organization'], $who['account'], $filter['filter'], $page);
        } catch (AssignmentRefused) {
            abort(403);
        } catch (InvalidArgumentException) {
            return redirect()->route('eduksx.access.audit')->withErrors(['filter' => __('eduksx::access.audit_filter_invalid')])->withHeaders(self::HEADERS);
        }

        return $this->page($who, $filter['query'], $result, null);
    }

    public function disclose(Request $request): Response
    {
        $account = $request->input('konto');
        $valid = is_string($account) && $account !== '' && strlen($account) <= 255 && preg_match('/[@\s]/', $account) !== 1;
        $who = $this->who($request, AccessAdministration::AUDIT_READ, $valid ? 'subject' : 'entries', $valid ? (string) $account : null);
        if (! $valid) {
            // ohne die Eingabe in die Sitzung zu legen: dort könnte eine Adresse statt einer Kennung stehen
            return redirect()->route('eduksx.access.audit')->withErrors(['konto' => __('eduksx::access.assignment_lookup_hint')])->withHeaders(self::HEADERS);
        }
        try {
            $disclosure = AuditLog::subject($who['organization'], (string) $account, $who['account']);
        } catch (AssignmentRefused $e) {
            return redirect()->route('eduksx.access.audit')->withErrors(['schritt' => $e->problems])->withHeaders(self::HEADERS);
        }

        return $this->page($who, [], null, ['account' => (string) $account] + $disclosure);
    }

    public function export(Request $request): Response
    {
        $who = $this->who($request, AccessAdministration::AUDIT_EXPORT, 'export');
        $back = redirect()->route('eduksx.access.audit')->withHeaders(self::HEADERS);
        if (! StepUp::isFresh($request)) {
            // der Versuch ohne frischen zweiten Faktor steht im Protokoll (F82)
            SecurityLog::step('access.audit.exported', null, 'failed', $who['organization'],
                ['step_up' => false] + (Str::isUuid($who['account']) ? [] : ['by' => $who['account']]), null,
                new Actor('user', Str::isUuid($who['account']) ? $who['account'] : null));

            return $back->withErrors(['schritt' => __('eduksx::access.audit_step_up')]);
        }
        $filter = $this->filter($request, $request->only(['aktion', 'ergebnis', 'von', 'bis']));
        $reason = $request->input('begruendung');
        if ($filter === null || ! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 200) {
            return $back->withErrors(['schritt' => __($filter === null ? 'eduksx::access.audit_filter_invalid' : 'eduksx::access.audit_reason_required')]);
        }
        try {
            $export = AuditLog::export($who['organization'], $who['account'], $filter['filter'], trim($reason));
        } catch (AssignmentRefused $e) {
            return $back->withErrors(['schritt' => $e->problems]);
        } catch (InvalidArgumentException) {
            return $back->withErrors(['schritt' => __('eduksx::access.audit_filter_invalid')]);
        }
        $rows = $export['rows'];
        if (! $export['complete']) {
            $rows[] = [__('eduksx::access.audit_incomplete')];
        }
        $response = Download::table($request->input('format') === 'xlsx' ? 'xlsx' : 'csv', AuditLog::HEADER, $rows, 'sicherheitsprotokoll');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Wer handelt; ohne das Recht hält der Baustein den abgewiesenen Versuch im Protokoll fest, die Antwort bleibt 403.
     *
     * @return array{organization: string, account: string}
     */
    private function who(Request $request, string $right, string $step, ?string $account = null): array
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        if (! AccessAdmin::allows($who['organization'], $who['account'], $right)) {
            try {
                match ($step) {
                    // das Ziel aus der Eingabe einer Person ohne Recht kommt nur als UUID ins Protokoll (F82)
                    'subject' => ! Str::isUuid((string) $account) ? AuditLog::entries($who['organization'], $who['account']) : AuditLog::subject($who['organization'], (string) $account, $who['account']),
                    'export' => AuditLog::export($who['organization'], $who['account'], [], '-'),
                    default => AuditLog::entries($who['organization'], $who['account']),
                };
            } catch (AssignmentRefused) {
                // die Antwort bleibt dieselbe
            }
            abort(403);
        }

        return $who;
    }

    /**
     * Filter aus der Eingabe; null bei ungültigen Werten (nichts wird stillschweigend übergangen).
     *
     * @param  array<array-key, mixed>  $input
     * @return array{filter: array{action?: string, result?: string, from?: DateTimeImmutable, to?: DateTimeImmutable}, query: array<string, string>}|null
     */
    private function filter(Request $request, array $input): ?array
    {
        $input = array_filter(array_intersect_key($input, array_flip(['aktion', 'ergebnis', 'von', 'bis'])), fn (mixed $value): bool => $value !== null && $value !== '');
        $check = validator($input, [
            'aktion' => ['string', 'regex:/^[a-z][a-z0-9_.]{0,59}$/D'],
            'ergebnis' => ['string', Rule::in(SecurityLog::RESULTS)],
            'von' => ['string', 'date_format:Y-m-d'],
            'bis' => ['string', 'date_format:Y-m-d'],
        ]);
        if ($check->fails() || (isset($input['von'], $input['bis']) && $input['bis'] < $input['von'])) {
            return null;
        }
        $filter = [];
        $query = [];
        foreach (['aktion' => 'action', 'ergebnis' => 'result'] as $field => $key) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $filter[$key] = $query[$field] = $input[$field];
            }
        }
        if (isset($input['von']) && is_string($input['von'])) {
            $filter['from'] = new DateTimeImmutable($input['von'].'T00:00:00Z');
            $query['von'] = $input['von'];
        }
        if (isset($input['bis']) && is_string($input['bis'])) {
            $filter['to'] = new DateTimeImmutable($input['bis'].'T23:59:59Z');
            $query['bis'] = $input['bis'];
        }

        return ['filter' => $filter, 'query' => $query];
    }

    /**
     * @param  array{organization: string, account: string}  $who
     * @param  array<string, string>  $query
     * @param  array{entries: list<array<string, mixed>>, page: int, more: bool}|null  $result
     * @param  array{account: string, entries: list<array<string, mixed>>, complete: bool, scope: string, unlinked: bool, ambiguous: bool, proposals: list<array<string, string|null>>}|null  $disclosure
     */
    private function page(array $who, array $query, ?array $result, ?array $disclosure): Response
    {
        return response()->view('eduksx::access.audit', [
            'query' => $query, 'result' => $result, 'disclosure' => $disclosure, 'results' => SecurityLog::RESULTS,
            'platformAudit' => PlatformAudit::enabled(),   // sonst verspricht die Auskunft keine Zulieferung (#441)
            'exportable' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_EXPORT),
        ])->withHeaders(self::HEADERS);
    }
}
