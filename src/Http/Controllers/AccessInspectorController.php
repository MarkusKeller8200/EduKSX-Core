<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessInspector;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Access\ScopeTypes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite der gemeinsamen Rechteverwaltung für den Rechte-Inspektor ({@see AccessInspector}; Etappe 10, #154): Warum
 * hat ein Konto ein Recht für ein Objekt, oder warum nicht? Die Seite ruft nur auf und zeigt an.
 *
 * Die Anfrage kommt per POST und die Antwort direkt zurück: Das geprüfte Konto steht weder in der Adresse noch in der
 * Sitzung. Jede Abfrage steht im Sicherheitsprotokoll, auch die abgewiesene.
 *
 * @internal
 */
final class AccessInspectorController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        $who = AccessAdmin::require($request, [AccessAdministration::INSPECTOR_USE]);

        return $this->page($who, null, null);
    }

    public function explain(Request $request): Response
    {
        if (! AccessAdmin::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = AccessAdmin::context($request) ?? abort(403);
        $allowed = AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::INSPECTOR_USE);
        $types = array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN));
        $account = $request->input('konto');
        if (! is_string($account) || $account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            // ohne die Eingabe in die Sitzung zu legen: dort könnte eine Adresse statt einer Kennung stehen
            if (! $allowed) {
                abort(403);
            }

            return redirect()->route('eduksx.access.inspector')->withErrors(['konto' => __('eduksx::access.assignment_lookup_hint')])->withHeaders(self::HEADERS);
        }
        if (! $allowed) {
            try {
                // hält den abgewiesenen Versuch im Protokoll fest; die Antwort bleibt dieselbe
                AccessInspector::explain($who['organization'], $account, new AccessRequest(is_string($request->input('recht')) ? $request->input('recht') : '', $who['organization']), $who['account']);
            } catch (MappingRefused) {
                // abgewiesen
            }
            abort(403);
        }
        $data = validator($request->only(['recht', 'bereich_typ', 'bereich_wert']), [
            'recht' => ['required', 'string', Rule::in($this->abilities($who['organization']))],
            'bereich_typ' => ['required', 'string', Rule::in($types)],
            'bereich_wert' => ['nullable', 'required_unless:bereich_typ,organization', 'string', 'max:255'],
        ], [], [
            'recht' => __('eduksx::access.ability'), 'bereich_typ' => __('eduksx::access.assignment_scope_type'),
            'bereich_wert' => __('eduksx::access.assignment_scope_value'),
        ]);
        if ($data->fails()) {
            return redirect()->route('eduksx.access.inspector')->withErrors($data)->withHeaders(self::HEADERS);
        }
        $type = (string) $request->input('bereich_typ');
        $value = $type === 'organization' ? $who['organization'] : (string) $request->input('bereich_wert', '');
        $query = ['konto' => $account, 'recht' => (string) $request->input('recht'), 'bereich_typ' => $type, 'bereich_wert' => $type === 'organization' ? '' : $value];
        try {
            $result = AccessInspector::explain($who['organization'], $account,
                new AccessRequest($query['recht'], $who['organization'], $value === '' ? [] : [$type => [$value]]), $who['account']);
        } catch (MappingRefused $e) {
            return redirect()->route('eduksx.access.inspector')->withErrors(['schritt' => $e->problems])->withHeaders(self::HEADERS);
        }

        if (! AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::ASSIGNMENTS_READ)) {
            $result['assignments'] = null;   // die Liste der Zuweisungen verlangt das Leserecht (F70)
        }

        return $this->page($who, $query, $result);
    }

    /** @return list<string> */
    private function abilities(string $organization): array
    {
        $manifest = RoleMappings::manifest($organization);
        $abilities = array_map(strval(...), array_keys(is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : []));
        sort($abilities);

        return $abilities;
    }

    /**
     * @param  array{organization: string, account: string}  $who
     * @param  array{konto: string, recht: string, bereich_typ: string, bereich_wert: string}|null  $query
     * @param  array<string, mixed>|null  $result
     */
    private function page(array $who, ?array $query, ?array $result): Response
    {
        return response()->view('eduksx::access.inspector', [
            'abilities' => $this->abilities($who['organization']), 'query' => $query, 'result' => $result,
            'scopeTypes' => array_values(array_diff(ScopeTypes::keys(), ScopeTypes::NEVER_IN_TOKEN)),
        ])->withHeaders(self::HEADERS);
    }
}
