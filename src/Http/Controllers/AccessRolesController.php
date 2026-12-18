<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\CustomRoleRefused;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\RoleCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seiten der gemeinsamen Rechteverwaltung für die eigenen Rollen der Schule ({@see AccessAdmin}; Etappe 10, #154):
 * Liste, Entwurf und Freigabe, Ablösen, geführte Migration, Archivieren und Sperren, je mit Wirkungsanzeige. Die
 * Regeln setzen {@see CustomRoles} und {@see AccessLocks} durch; die Seiten rufen nur auf und zeigen an.
 *
 * @internal
 */
final class AccessRolesController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    /** Schritt in der Adresse → Recht, das die Seite dafür mindestens verlangt (der Baustein prüft selbst noch einmal). */
    private const STEPS = [
        'freigeben' => AccessAdministration::ROLES_CREATE,
        'abloesen' => AccessAdministration::ROLES_ARCHIVE,
        'zuruecknehmen' => AccessAdministration::ROLES_UPDATE,
        'migrieren' => AccessAdministration::ROLES_ARCHIVE,
        'archivieren' => AccessAdministration::ROLES_ARCHIVE,
        'sperren' => AccessAdministration::ROLES_SUSPEND,
        'entsperren' => AccessAdministration::ROLES_SUSPEND,
    ];

    public function index(Request $request): Response
    {
        $who = AccessAdmin::require($request, [AccessAdministration::ROLES_READ]);
        $roles = [];
        foreach (CustomRoles::all($who['organization']) as $role) {
            $roles[] = [...$role, 'locked' => $role['state'] !== 'archived' && AccessLocks::roleBlocked($who['organization'], $role['key'])];
        }
        $parents = RoleCatalog::assignable();
        foreach ($roles as $role) {
            if ($role['state'] === 'active') {
                $parents[] = $role['key'];
            }
        }
        sort($parents);

        return response()->view('eduksx::access.roles', [
            'roles' => $roles, 'parents' => $parents,
            'creatable' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::ROLES_CREATE),
        ])->withHeaders(self::HEADERS);
    }

    public function store(Request $request): RedirectResponse
    {
        $who = AccessAdmin::require($request, [AccessAdministration::ROLES_CREATE]);
        $data = $request->validate([
            'key' => ['required', 'string', 'max:120'], 'parent' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:100'], 'draft' => ['nullable', 'boolean'],
        ], [], ['key' => __('eduksx::access.role_key'), 'parent' => __('eduksx::access.role_parent'), 'name' => __('eduksx::access.role_name')]);
        try {
            if ((bool) ($data['draft'] ?? false)) {
                CustomRoles::draft($who['organization'], (string) $data['key'], (string) $data['parent'], (string) $data['name'], $who['account']);
            } else {
                CustomRoles::create($who['organization'], (string) $data['key'], (string) $data['parent'], (string) $data['name'], $who['account']);
            }
        } catch (CustomRoleRefused $e) {
            return redirect()->route('eduksx.access.roles')->withErrors(['schritt' => $e->problems])->withInput()->withHeaders(self::HEADERS);
        }

        return redirect()->route('eduksx.access.role', ['key' => (string) $data['key']])->with('status', __('eduksx::access.role_done_store'))->withHeaders(self::HEADERS);
    }

    public function show(Request $request, string $key): Response
    {
        $who = AccessAdmin::require($request, [AccessAdministration::ROLES_READ]);
        $role = $this->role($who['organization'], $key);
        $can = fn (string $right): bool => AccessAdmin::allows($who['organization'], $who['account'], $right);
        $locked = $role['state'] !== 'archived' && AccessLocks::roleBlocked($who['organization'], $key);
        $own = $role['state'] !== 'archived' && AccessLocks::lockedItself($who['organization'], $key);
        $steps = [];
        foreach (match ($role['state']) {
            'draft' => ['freigeben', 'archivieren'],
            'active' => ['abloesen'],
            'retired' => [...($role['successor'] !== null ? ['migrieren'] : []), 'zuruecknehmen', 'archivieren'],
            default => [],
        } as $step) {
            if ($can(self::STEPS[$step])) {
                $steps[] = $step;
            }
        }
        if (in_array($role['state'], ['active', 'retired'], true) && $can(AccessAdministration::ROLES_SUSPEND)) {
            $steps[] = $own ? 'entsperren' : 'sperren';
        }
        $resume = null;
        if ($own && $can(AccessAdministration::ROLES_SUSPEND)) {
            try {
                $resume = AccessLocks::resumeImpact($who['organization'], $key, $who['account']);
            } catch (AccessLockRefused) {
                $resume = null;
            }
        }
        $successors = array_values(array_filter(
            [...RoleCatalog::assignable(), ...array_keys(CustomRoles::parents($who['organization']))], fn (string $other): bool => $other !== $key,
        ));
        sort($successors);

        return response()->view('eduksx::access.role', [
            'role' => $role, 'locked' => $locked, 'impact' => $role['state'] === 'archived' ? null : CustomRoles::impact($who['organization'], $key),
            'resume' => $resume, 'steps' => $steps, 'successors' => $successors,
        ])->withHeaders(self::HEADERS);
    }

    public function step(Request $request, string $key, string $step): RedirectResponse
    {
        $who = AccessAdmin::require($request, [self::STEPS[$step] ?? abort(404)]);
        $this->role($who['organization'], $key);
        if ($step === 'archivieren' && ! $request->boolean('bestaetigt')) {
            // endgültiger Schritt: verlangt eine ausdrückliche Bestätigung (WCAG 3.3.4)
            return redirect()->route('eduksx.access.role', ['key' => $key])->withErrors(['bestaetigt' => __('eduksx::access.confirm_required')])->withHeaders(self::HEADERS);
        }
        $successor = $request->input('successor');
        $result = null;
        try {
            match ($step) {
                'freigeben' => CustomRoles::activate($who['organization'], $key, $who['account']),
                'abloesen' => CustomRoles::retire($who['organization'], $key, $who['account'], is_string($successor) && $successor !== '' ? $successor : null),
                'zuruecknehmen' => CustomRoles::reinstate($who['organization'], $key, $who['account']),
                'migrieren' => $result = CustomRoles::migrate($who['organization'], $key, $who['account']),
                'archivieren' => CustomRoles::archive($who['organization'], $key, $who['account']),
                'sperren' => AccessLocks::suspendRole($who['organization'], $key, $who['account']),
                default => AccessLocks::resumeRole($who['organization'], $key, $who['account']),
            };
        } catch (CustomRoleRefused|AccessLockRefused $e) {
            return redirect()->route('eduksx.access.role', ['key' => $key])->withErrors(['schritt' => $e->problems])->withHeaders(self::HEADERS);
        }
        $status = is_array($result) ? __('eduksx::access.role_done_migrieren', $result) : __('eduksx::access.role_done_'.$step);

        return redirect()->route('eduksx.access.role', ['key' => $key])->with('status', $status)->withHeaders(self::HEADERS);
    }

    /**
     * Eigene Rolle dieser Organisation oder 404.
     *
     * @return array{key: string, parent: string, name: string, archived: bool, state: string, successor: string|null}
     */
    private function role(string $organizationId, string $key): array
    {
        foreach (CustomRoles::all($organizationId) as $role) {
            if ($role['key'] === $key) {
                return $role;
            }
        }
        abort(404);
    }
}
