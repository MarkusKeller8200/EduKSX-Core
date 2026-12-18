<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;

/**
 * Systemprüfung `backup` (KONZEPT-DATENSICHERUNG §4.1, #277) für die Systemseite: letzte Sicherung zu alt, Schlüssel
 * fehlt, Ablage im ausgelieferten Web-Ordner, liegengebliebene Datei. Feste Hinweise ohne Pfade und ohne Schlüssel.
 * Die Systemseite übernimmt die Zeilen als eingebaute Prüfung `backup` (Bereich «Sicherung»), solange `list` an ist.
 *
 * @experimental
 */
final class BackupHealth
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    /** @return list<array{name: string, status: string, hint: string}> */
    public static function checks(): array
    {
        if (! BackupFeatures::enabled(BackupFeatures::LIST)) {
            return [];
        }

        return [self::age(), self::key(), self::location(), self::leftovers()];
    }

    /** @return array{name: string, status: string, hint: string} */
    private static function row(string $status, string $name, string $hint): array
    {
        return ['name' => $name, 'status' => $status, 'hint' => $hint];
    }

    /** @return array{name: string, status: string, hint: string} */
    private static function age(): array
    {
        $latest = BackupStore::latest();
        if ($latest === null) {
            return self::row(self::WARNING, 'Letzte Sicherung', 'Keine Sicherung gefunden: Ordner des Betriebs einbinden (EDUKSX_BACKUP_OPERATION_PATH) oder eduksx:sicherung ausführen.');
        }
        $hours = (int) config('eduksx.backups.max_age_hours', 26);
        $date = $latest->createdAt->setTimezone((string) config('app.timezone', 'UTC'))->format('d.m.Y H:i');
        if ($latest->createdAt->lessThan(CarbonImmutable::now()->subHours($hours))) {
            return self::row(self::WARNING, 'Letzte Sicherung', "Älter als {$hours} Stunden (zuletzt {$date}); Sicherung des Betriebs prüfen.");
        }

        return self::row(self::OK, 'Letzte Sicherung', "zuletzt {$date}");
    }

    /** @return array{name: string, status: string, hint: string} */
    private static function key(): array
    {
        $needed = BackupFeatures::enabled(BackupFeatures::CREATE) || BackupFeatures::enabled(BackupFeatures::DOWNLOAD);
        $valid = BackupCipher::configuredKeyValid();
        if ($valid) {
            return self::row(self::OK, 'Öffentlicher Schlüssel', 'gesetzt');
        }
        if (config('eduksx.backups.public_key') !== null && config('eduksx.backups.public_key') !== '') {
            return self::row(self::ERROR, 'Öffentlicher Schlüssel', 'EDUKSX_BACKUP_PUBLIC_KEY ist ungültig (base64, 32 Byte).');
        }

        return $needed
            ? self::row(self::ERROR, 'Öffentlicher Schlüssel', 'EDUKSX_BACKUP_PUBLIC_KEY fehlt: ohne Schlüssel keine Sicherung aus der Anwendung.')
            : self::row(self::OK, 'Öffentlicher Schlüssel', 'nicht nötig (Erstellen und Download aus)');
    }

    /** @return array{name: string, status: string, hint: string} */
    private static function location(): array
    {
        // ausgeliefert werden public/ und storage/app/public (über den Link public/storage)
        $served = array_map(fn (string $p): string => rtrim(realpath($p) ?: $p, '/').'/', [public_path(), storage_path('app/public')]);
        foreach ([BackupStore::directory(), BackupStore::workDirectory()] as $directory) {
            $resolved = rtrim(realpath($directory) ?: $directory, '/').'/';
            if (array_filter($served, fn (string $p): bool => str_starts_with($resolved, $p)) !== []) {
                return self::row(self::ERROR, 'Ablage', 'Die Ablage liegt im ausgelieferten Web-Ordner (public/ bzw. storage/app/public): EDUKSX_BACKUP_PATH bzw. EDUKSX_BACKUP_WORK_PATH ändern.');
            }
        }

        return self::row(self::OK, 'Ablage', 'ausserhalb des Web-Ordners');
    }

    /** @return array{name: string, status: string, hint: string} */
    private static function leftovers(): array
    {
        $count = BackupStore::leftovers();

        return $count === 0
            ? self::row(self::OK, 'Zwischenstände', 'keine')
            : self::row(self::WARNING, 'Zwischenstände', "{$count} liegengebliebene Datei(en) aus einer abgebrochenen Sicherung; eduksx:sicherungen --prune ausführen oder von Hand löschen.");
    }
}
