<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Backup\BackupEntry;
use EduKSX\Core\Backup\BackupFeatures;
use EduKSX\Core\Backup\BackupStore;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Seite «Sicherungen» (S2, E3-1, E3-2; #680): nur die Liste. Kein Download, kein Wiederherstellen, weder Dateinamen noch Pfade; auch die
 * Kennung fehlt, weil die Datei danach heisst.
 *
 * @internal
 */
final class BackupsPage extends PageContent
{
    public function data(Request $request): array
    {
        $enabled = BackupFeatures::enabled(BackupFeatures::LIST);
        $entries = $enabled ? array_slice(BackupStore::entries(), 0, max(1, (int) config('eduksx.backups.list_limit', 50))) : [];

        return ['backups' => [
            'enabled' => $enabled,
            'items' => array_map(fn (BackupEntry $entry): array => Arr::except($entry->toPublicArray(), ['id']), $entries),
        ]];
    }
}
