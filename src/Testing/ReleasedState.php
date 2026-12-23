<?php

namespace EduKSX\Core\Testing;

use EduKSX\Core\Access\AssignableRoles;
use EduKSX\Core\Access\ManifestRelease;

/**
 * Freigegebener Stand der Rechte für nachgebildete Antworten von Ident (`spec/v2/access-state`, Feld `released`;
 * docs/KONZEPT-ROLLEN.md E113): Ohne ihn gibt keine Rolle aus Ident ein Recht.
 *
 *     AccessState::applyState([..., 'released' => ReleasedState::of()]);                       // alles freigegeben
 *     AccessState::applyState([..., 'released' => ReleasedState::of($manifestVorDemUpdate)]);  // Stand vor einem Update
 *
 * @experimental
 */
final class ReleasedState
{
    /**
     * @param  array<array-key, mixed>|null  $manifest  ohne Angabe das Manifest des Moduls (`eduksx.access`)
     * @return array{roles: object, assignable_roles?: list<string>}
     */
    public static function of(?array $manifest = null): array
    {
        $manifest ??= (array) config('eduksx.access', []);
        $roles = array_filter(ManifestRelease::snapshot($manifest), fn (string $group): bool => ! str_starts_with($group, '@'), ARRAY_FILTER_USE_KEY);

        $assignable = AssignableRoles::of($manifest);

        return ['roles' => (object) array_map(fn (array $abilities): object => (object) $abilities, $roles)] + ($assignable === [] ? [] : ['assignable_roles' => $assignable]);
    }
}
