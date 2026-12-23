<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\MatrixExport;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Access\RoleMatrix;
use EduKSX\Core\Http\Middleware\SecurityHeaders;
use EduKSX\Core\Spreadsheet\Download;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Seiten der gemeinsamen Rechteverwaltung ({@see AccessAdmin}; Etappe 10, #154): Matrix und Zuordnung
 * Funktionsrolle → Modulrollen mit Vorschau, Freigabe, Veröffentlichung und Zurücksetzen. Die Regeln setzt
 * {@see RoleMappings} durch; die Seiten rufen nur auf und zeigen an.
 *
 * @internal
 */
final class AccessAdminController
{
    /** Kein Zwischenspeichern. Das Einbetten in fremde Seiten verhindert {@see SecurityHeaders} in der Gruppe `web`. */
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    private const STEPS = ['einreichen' => 'submit', 'freigeben' => 'approve', 'ablehnen' => 'reject', 'veroeffentlichen' => 'publish'];

    /**
     * Matrix und Einstieg: Wer sie nicht öffnen darf, kommt auf die erste Seite, die offen steht (#507), sonst 403.
     */
    public function index(Request $request): BaseResponse
    {
        $open = $request->hasSession() ? AccessAdmin::navigation($request) : [];
        if (($open['index'] ?? true) === false && ($first = array_search(true, $open, true)) !== false) {
            return redirect()->route('eduksx.access.'.str_replace('_', '-', $first))->withHeaders(self::HEADERS);
        }
        $who = $this->who($request, [AccessAdministration::ROLES_READ, AccessAdministration::MAPPINGS_READ]);
        $manifest = RoleMappings::manifest($who['organization']);

        return $this->page('eduksx::access.index', [
            'rows' => RoleMatrix::rows($manifest, RoleMappings::current($who['organization'])),
            'version' => RoleMappings::version($who['organization']),
            'mappings' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::MAPPINGS_READ),
            'exportable' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::MATRIX_EXPORT),
        ]);
    }

    /** Matrix als Datei (R10): Rollen und Rechte, keine Personen; jeder Export steht im Sicherheitsprotokoll. */
    public function export(Request $request): BaseResponse
    {
        $who = $this->who($request, [AccessAdministration::MATRIX_EXPORT]);
        $format = $request->input('format') === 'xlsx' ? 'xlsx' : 'csv';
        try {
            $matrix = MatrixExport::create($who['organization'], $who['account']);
        } catch (MappingRefused $e) {
            return redirect()->route('eduksx.access.index')->withErrors(['schritt' => $e->problems]);
        }
        $response = Download::table($format, RoleMatrix::HEADER, RoleMatrix::table($matrix['rows']), 'rollen-rechte');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function mapping(Request $request): BaseResponse
    {
        $who = $this->who($request, [AccessAdministration::MAPPINGS_READ]);
        $manifest = RoleMappings::manifest($who['organization']);
        $template = config('eduksx.access.function_roles');
        $template = is_array($template) ? $template : [];
        $current = RoleMappings::current($who['organization']);
        $effective = is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [];
        $custom = is_array($manifest['custom_roles'] ?? null) ? $manifest['custom_roles'] : [];
        $roles = array_values(array_unique(array_map(strval(...), [...array_keys($template), ...array_keys($custom), ...array_keys($current)])));
        sort($roles);
        $lines = [];
        foreach ($roles as $role) {
            $lines[] = [
                'role' => $role, 'state' => RoleMapping::state($current, $role),
                'template' => self::names($template[$role] ?? []), 'effective' => self::names($effective[$role] ?? []),
            ];
        }
        $moduleRoles = array_map(strval(...), array_keys(is_array($manifest['roles'] ?? null) ? $manifest['roles'] : []));
        sort($moduleRoles);

        return $this->page('eduksx::access.mapping', [
            'lines' => $lines, 'moduleRoles' => $moduleRoles, 'version' => RoleMappings::version($who['organization']),
            'open' => RoleMappings::open($who['organization'], $who['account']),
            'editable' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::MAPPINGS_UPDATE),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $who = $this->who($request, [AccessAdministration::MAPPINGS_UPDATE]);
        // Zeilen mit Index: Rollenschlüssel enthalten Punkte und taugen nicht als Feldnamen
        $data = $request->validate([
            'lines' => ['required', 'array', 'max:500'],
            'lines.*.role' => ['required', 'string', 'max:120'],
            'lines.*.mode' => ['required', 'string', 'in:'.RoleMapping::STANDARD.','.RoleMapping::INDIVIDUAL.','.RoleMapping::NONE],
            'lines.*.roles' => ['array', 'max:500'],
            'lines.*.roles.*' => ['string', 'max:120'],
        ]);
        $custom = [];
        foreach ((array) $data['lines'] as $line) {
            if (! is_array($line) || ! is_string($line['role'] ?? null)) {
                continue;
            }
            if (($line['mode'] ?? null) === RoleMapping::INDIVIDUAL) {
                $custom[$line['role']] = self::names($line['roles'] ?? []);
            } elseif (($line['mode'] ?? null) === RoleMapping::NONE) {
                $custom[$line['role']] = [];
            }
        }

        return $this->draft($who, $custom);
    }

    /** Auf die Vorlage des Moduls zurücksetzen: ein Entwurf ohne Anpassung, mit derselben Vorschau und Freigabe. */
    public function reset(Request $request): RedirectResponse
    {
        return $this->draft($this->who($request, [AccessAdministration::MAPPINGS_UPDATE]), []);
    }

    public function show(Request $request, string $id): BaseResponse
    {
        $who = $this->who($request, [AccessAdministration::MAPPINGS_READ]);
        try {
            $version = RoleMappings::preview($who['organization'], $id, $who['account']);
        } catch (MappingRefused) {
            abort(404);
        }
        $update = AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::MAPPINGS_UPDATE);
        $approve = AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::APPROVALS_APPROVE) && ! $version['own'];
        $steps = match (true) {
            $version['outdated'] => [],
            $version['state'] === RoleMappings::VALIDATED && $version['needs_approval'] => $update ? ['einreichen'] : [],
            $version['state'] === RoleMappings::VALIDATED, $version['state'] === RoleMappings::APPROVED => $update ? ['veroeffentlichen'] : [],
            $version['state'] === RoleMappings::SUBMITTED => $approve ? ['freigeben', 'ablehnen'] : [],
            default => [],
        };

        $manifest = RoleMappings::manifest($who['organization']);
        $abilities = [];
        foreach (is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [] as $key => $ability) {
            $label = is_array($ability) && is_string($ability['label'] ?? null) && $ability['label'] !== '' ? $ability['label'] : (string) $key;
            $abilities[(string) $key] = ['label' => $label, 'sensitive' => is_array($ability) && ($ability['sensitive'] ?? false) === true,
                'elevated' => is_array($ability) && ($ability[AccessManifest::ELEVATED] ?? false) === true];
        }

        return $this->page('eduksx::access.version', ['version' => $version, 'steps' => $steps, 'abilities' => $abilities]);
    }

    public function step(Request $request, string $id, string $step): RedirectResponse
    {
        $who = $this->who($request, [AccessAdministration::MAPPINGS_UPDATE, AccessAdministration::APPROVALS_APPROVE]);
        $call = self::STEPS[$step] ?? abort(404);
        // wer freigibt oder ablehnt, muss die Wirkung sehen können: nie eine Freigabe ohne Sicht auf die Version
        if (! AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::MAPPINGS_READ)) {
            abort(403);
        }
        if (RoleMappings::state($who['organization'], $id) === null) {
            abort(404);   // nur Versionen der eigenen Organisation
        }
        try {
            match ($call) {
                'submit' => RoleMappings::submit($id, $who['account']),
                'approve' => RoleMappings::approve($id, $who['account']),
                'reject' => RoleMappings::reject($id, $who['account']),
                default => RoleMappings::publish($id, $who['account']),
            };
        } catch (MappingRefused $e) {
            return redirect()->route('eduksx.access.version', ['id' => $id])->withErrors(['schritt' => $e->problems])->withHeaders(self::HEADERS);
        }

        return redirect()->route('eduksx.access.version', ['id' => $id])->with('status', __('eduksx::access.done_'.$call))->withHeaders(self::HEADERS);
    }

    /**
     * @param  array{organization: string, account: string}  $who
     * @param  array<string, list<string>>  $custom
     */
    private function draft(array $who, array $custom): RedirectResponse
    {
        try {
            $id = RoleMappings::draft($who['organization'], $custom, $who['account']);
            RoleMappings::validate($id, $who['account']);
        } catch (MappingRefused $e) {
            return redirect()->route('eduksx.access.mapping')->withErrors(['schritt' => $e->problems])->withHeaders(self::HEADERS);
        }

        return redirect()->route('eduksx.access.version', ['id' => $id])->with('status', __('eduksx::access.done_draft'))->withHeaders(self::HEADERS);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data): BaseResponse
    {
        return response()->view($view, $data)->withHeaders(self::HEADERS);
    }

    /**
     * Angemeldeter Kontext mit mindestens einem der Rechte; sonst 404 (nicht eingeschaltet) oder 403.
     *
     * @param  list<string>  $rights
     * @return array{organization: string, account: string}
     */
    private function who(Request $request, array $rights): array
    {
        return AccessAdmin::require($request, $rights);
    }

    /** @return list<string> */
    private static function names(mixed $list): array
    {
        return array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
    }
}
