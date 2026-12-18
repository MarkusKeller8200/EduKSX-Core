<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Backup\BackupEntry;
use EduKSX\Core\Backup\BackupFeatures;
use EduKSX\Core\Backup\BackupStore;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Sicherungen» (KONZEPT-DATENSICHERUNG §2, SI8, SI9; #277): Liste mit Datum, Grösse, Herkunft und Zustand,
 * als Seite oder JSON. Nie Dateinamen oder Pfade. Routen, Middleware und Recht (`backups.read`, nur Plattformkontext,
 * SI11) legt das Modul fest (`eduksx.backups.routes`, `middleware`); ist der Schalter `list` aus, antwortet sie 404.
 *
 * @internal
 */
final class BackupController
{
    private const HEADERS = ['Cache-Control' => 'no-store, private'];

    public function index(Request $request): Response
    {
        abort_unless(BackupFeatures::enabled(BackupFeatures::LIST), 404);
        $entries = array_slice(BackupStore::entries(), 0, (int) config('eduksx.backups.list_limit', 50));
        $items = array_map(fn (BackupEntry $entry): array => $entry->toPublicArray(), $entries);
        $features = BackupFeatures::all();

        if ($request->expectsJson()) {
            return response()->json(['features' => $features, 'items' => $items], 200, self::HEADERS);
        }

        return response()->view('eduksx::backups.index', ['features' => $features, 'items' => $items], 200, self::HEADERS);
    }
}
