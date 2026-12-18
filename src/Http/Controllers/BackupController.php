<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Backup\BackupDownload;
use EduKSX\Core\Backup\BackupEntry;
use EduKSX\Core\Backup\BackupFeatures;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Data\Actor;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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

    /**
     * Auftrag für den Download (#280, SI10–SI13): Zweck «move» und Geschäftsnummer Pflicht. Antwort: einmaliger Link,
     * höchstens 1 Stunde gültig, nur für dieselbe Person. Schalter aus → 404.
     */
    public function requestDownload(Request $request, string $id): Response
    {
        $actor = self::actor($request);
        try {
            $download = BackupDownload::request($id, (string) $request->input('purpose', ''), trim((string) $request->input('case_number', '')), $actor);
        } catch (BackupRefused $e) {
            abort_if($e->rule === 'feature', 404);

            return response()->json(['message' => $e->getMessage(), 'rule' => $e->rule], $e->rule === 'missing' ? 404 : ($e->rule === 'limit' ? 429 : 422), self::HEADERS);
        }

        return response()->json([
            'url' => route('eduksx.backups.download', ['token' => $download['token']]),
            'expires_at' => $download['expires_at'],
        ], 201, self::HEADERS + ['Referrer-Policy' => 'no-referrer']);
    }

    /** Einmaligen Link einlösen; die Kopie ist nach dem Versand gelöscht, auch bei Abbruch protokolliert. */
    public function download(Request $request, string $token): Response
    {
        abort_unless(BackupFeatures::enabled(BackupFeatures::DOWNLOAD), 404);
        $actor = self::actor($request);
        $copy = BackupDownload::take($token, $actor);
        abort_if($copy === null, 404);

        return response()->streamDownload(function () use ($copy, $actor): void {
            // auch bei Abbruch der Gegenstelle zu Ende laufen: Kopie löschen, protokollieren, Alarm (SI12)
            ignore_user_abort(true);
            $complete = false;
            try {
                $in = fopen($copy['path'], 'rb');
                if ($in !== false) {
                    while (! feof($in) && connection_aborted() === 0) {
                        echo (string) fread($in, 1 << 16);
                        flush();
                    }
                    $complete = feof($in);
                    fclose($in);
                }
            } finally {
                BackupDownload::finish($copy['path'], $copy['id'], $complete, $actor);
            }
        }, $copy['id'].BackupStore::EXTENSION, self::HEADERS + ['Content-Type' => 'application/octet-stream', 'Referrer-Policy' => 'no-referrer']);
    }

    private static function actor(Request $request): Actor
    {
        $id = $request->user()?->getAuthIdentifier();

        return new Actor('user', is_string($id) && Str::isUuid($id) ? $id : null);
    }
}
