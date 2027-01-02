<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Trash\Trash;
use EduKSX\Core\Trash\TrashEntry;
use EduKSX\Core\Trash\TrashKind;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * Seite «Papierkorb» (A9, E4-8; #681) zu {@see Trash}: Ansehen darf, wer das Recht der Art hat. Wiederherstellen verlangt dazu
 * `eduksx.trash.restore_ability`, ein eigenes Recht der Administration, das keine andere Rolle erhält. {@see Trash::restore()} prüft
 * dasselbe, darum gilt es auch für die API.
 *
 * @internal
 */
final class TrashPage extends PageContent
{
    public const MANAGED = true;

    public static function steps(): array
    {
        return ['restore'];
    }

    public function data(Request $request): array
    {
        $organization = AdminPages::organization();
        $kind = $request->query('kind');
        $page = filter_var($request->query('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $found = Trash::page(is_string($kind) && $kind !== '' ? $kind : null, $page === false ? 1 : $page);
        $names = [];

        return ['trash' => [
            'items' => array_map(function (TrashEntry $entry) use (&$names, $organization): array {
                $by = $entry->deletedById;

                return [
                    'kind' => $entry->kind, 'kind_label' => $entry->kindLabel, 'id' => $entry->id, 'title' => $entry->title, 'deleted_at' => $entry->deletedAt,
                    'deleted_by' => $by === null ? null : $names[$by] ??= ['id' => $by, 'name' => self::member($by, $organization)?->name],
                    'purge_at' => $entry->purgeAt, 'restricted' => $entry->restricted,
                ];
            }, $found['entries']),
            'kinds' => array_values(array_map(fn (TrashKind $k): array => ['key' => $k->key(), 'label' => $k->label()], array_filter(Trash::kinds(), fn (TrashKind $k): bool => $k->allowed()))),
            'page' => $found['page'],
            'more' => $found['more'],
            'days' => Trash::days(),
            'can' => ['restore' => AdminPages::allows((string) AdminPages::manageAbility('trash'))],
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        AdminPages::organization();
        try {
            Trash::restore(self::text($request, 'kind', 60), self::text($request, 'id', 64));
        } catch (ModelNotFoundException) {
            self::deny('id', (string) __('eduksx::admin.not_possible'));
        }

        return null;
    }
}
