<?php

namespace EduKSX\Core\Security;

use FilesystemIterator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SplFileInfo;

/**
 * Ablage der Sitzungen als Ganzes: zählen und leeren (#278, #596). Nur Anzahlen, nie Inhalte.
 *
 * @internal
 */
final class SessionStore
{
    /** Zahl der Sitzungen; null: Der Core kann diese Ablage nicht zählen (Cookie, Redis …). */
    public static function count(): ?int
    {
        return match (config('session.driver')) {
            'database' => self::table()->count(),
            'file' => count(self::files()),
            'array', 'null' => 0,
            default => null,
        };
    }

    /**
     * Alle Sitzungen beenden. Der Cache bleibt: Ohne Sitzung führt kein Weg mehr zu den Anmeldezuständen darin; sie verfallen von selbst.
     *
     * @return int|null Anzahl; null: Der Core kann diese Ablage nicht leeren, ohne anderes mitzulöschen, oder ihm fehlt das Recht
     */
    public static function end(): ?int
    {
        $driver = config('session.driver');
        if ($driver === 'database') {
            return self::table()->delete();
        }
        if ($driver === 'file') {
            $ended = 0;
            foreach (self::files() as $path) {
                if (! @unlink($path) && is_file($path)) {
                    return null;   // z. B. anderer Benutzer als der Webserver
                }
                $ended++;
            }

            return $ended;
        }

        return $driver === 'array' || $driver === 'null' ? 0 : null;
    }

    private static function table(): Builder
    {
        $connection = config('session.connection');

        return DB::connection(is_string($connection) && $connection !== '' ? $connection : null)->table((string) config('session.table', 'sessions'));
    }

    /** @return list<string> Sitzungen heissen nach ihrer Kennung; .gitignore und Ordner bleiben */
    private static function files(): array
    {
        $path = (string) config('session.files');
        $files = [];
        foreach (is_dir($path) ? new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) : [] as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && ! $file->isLink() && preg_match('/^[A-Za-z0-9]{40}$/', $file->getFilename()) === 1) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
