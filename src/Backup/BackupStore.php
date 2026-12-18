<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Ablage und Liste der Sicherungen (KONZEPT-DATENSICHERUNG SI7, SI8, SI14; #277).
 *
 * - Sicherungen des Core liegen unter `eduksx.backups.path`; je Sicherung eine verschlüsselte Datei
 *   `<id>.eduksx-backup` und daneben das Manifest `<id>.manifest.json` ({@see BackupWriter}). Die Liste liest nur die
 *   Manifeste – keine Tabelle in der Datenbank, die beim Wiederherstellen selbst zurückginge (SI7).
 * - Der Ordner des Betriebs (`eduksx.backups.operation_path`) wird nur gelesen: Datum und Grösse je Datei (SI8).
 * - Nach aussen nie Dateinamen oder Pfade ({@see BackupEntry::toPublicArray()}).
 * - Fristen (SI14): Sicherungen auf dem Server höchstens `retention_days` (30), danach gelöscht; das Manifest bleibt
 *   mit Zustand «gelöscht» `manifest_retention_days` (365) und fällt dann weg ({@see prune()}).
 *
 * @experimental
 */
final class BackupStore
{
    /** Format des Manifests und der Datei (§4.2). */
    public const FORMAT = 'eduksx-backup/1';

    public const EXTENSION = '.eduksx-backup';

    public const MANIFEST = '.manifest.json';

    public const PARTIAL = '.part';

    public static function directory(): string
    {
        return self::path('eduksx.backups.path', 'app/eduksx/sicherungen');
    }

    /** Ordner für Zwischenstände im Klartext (0700, SQLite-Kopie); nie im ausgelieferten Web-Ordner (§4.3). */
    public static function workDirectory(): string
    {
        return self::path('eduksx.backups.work_path', 'app/eduksx/sicherungen-arbeit');
    }

    public static function operationDirectory(): ?string
    {
        $configured = config('eduksx.backups.operation_path');

        return is_string($configured) && $configured !== '' ? rtrim($configured, '/') : null;
    }

    /** Ordner anlegen (0700) bzw. prüfen; wirft, wenn er nicht beschreibbar ist. */
    public static function ensureDirectory(string $directory): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Ablage der Sicherungen ist nicht beschreibbar.');
        }
        @chmod($directory, 0700);

        return $directory;
    }

    /**
     * Alle Sicherungen, neueste zuerst: die des Core (auch gelöschte, solange ihr Manifest besteht) und die des Betriebs.
     *
     * @return list<BackupEntry>
     */
    public static function entries(): array
    {
        $entries = [];
        foreach (self::manifests() as $manifest) {
            $entries[] = self::entryFromManifest($manifest);
        }
        array_push($entries, ...self::operationEntries());
        usort($entries, fn (BackupEntry $a, BackupEntry $b): int => $b->createdAt <=> $a->createdAt);

        return $entries;
    }

    /** Neueste vorhandene Sicherung (Core oder Betrieb), für die Systemprüfung. */
    public static function latest(): ?BackupEntry
    {
        foreach (self::entries() as $entry) {
            if (in_array($entry->state, [BackupEntry::PRESENT, BackupEntry::SENT], true)) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function manifest(string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $file = self::directory().'/'.$id.self::MANIFEST;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) && ($data['format'] ?? null) === self::FORMAT ? $data : null;
    }

    /** Datei einer vorhandenen Sicherung des Core (nur für Befehle auf dem Server und den Download, #280, #281). */
    public static function file(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $file = self::directory().'/'.$id.self::EXTENSION;

        return is_file($file) ? $file : null;
    }

    /** @param  array<string, mixed>  $manifest */
    public static function saveManifest(array $manifest): void
    {
        $id = (string) ($manifest['id'] ?? '');
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Manifest ohne gültige Kennung.');
        }
        $file = self::ensureDirectory(self::directory()).'/'.$id.self::MANIFEST;
        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n") === false) {
            @unlink($tmp);
            throw new RuntimeException('Manifest konnte nicht geschrieben werden.');
        }
        @chmod($tmp, 0600);
        if (! rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Manifest konnte nicht abgelegt werden.');
        }
    }

    /**
     * Fristen anwenden (SI14): Sicherungen nach `retention_days` löschen (Zustand «gelöscht», Eintrag
     * `backup.deleted` im Sicherheitsprotokoll), Manifeste gelöschter Sicherungen nach `manifest_retention_days`.
     *
     * @return array{deleted: int, manifests: int}
     */
    public static function prune(?Actor $actor = null): array
    {
        $now = CarbonImmutable::now('UTC');
        $deleted = 0;
        $manifests = 0;
        $keepManifest = self::manifestRetentionDays();
        foreach (self::manifests() as $manifest) {
            $id = (string) $manifest['id'];
            $state = (string) ($manifest['state'] ?? BackupEntry::PRESENT);
            if ($state !== BackupEntry::DELETED) {
                $expires = self::time($manifest['expires_at'] ?? null);
                if ($expires !== null && $expires->lessThanOrEqualTo($now)) {
                    self::delete($id, 'expired', $actor ?? Actor::system());
                    $deleted++;
                }

                continue;
            }
            $deletedAt = self::time($manifest['deleted_at'] ?? null);
            if ($deletedAt !== null && $deletedAt->addDays($keepManifest)->lessThanOrEqualTo($now)) {
                @unlink(self::directory().'/'.$id.self::MANIFEST);
                $manifests++;
            }
        }
        // abgebrochene Teildateien und Klartext-Zwischenstände (harter Abbruch, z. B. Speichermangel): nach 1 Stunde weg
        $limit = $now->subHour()->getTimestamp();
        foreach (glob(self::directory().'/*'.self::PARTIAL) ?: [] as $partial) {
            if (filemtime($partial) < $limit) {
                @unlink($partial);
            }
        }
        // Kopien für den Download (SI13): höchstens 1 Stunde
        $downloads = self::directory().'/'.BackupDownload::FOLDER;
        foreach (is_dir($downloads) ? array_diff(scandir($downloads) ?: [], ['.', '..']) : [] as $name) {
            if (filemtime($downloads.'/'.$name) < $limit) {
                @unlink($downloads.'/'.$name);
            }
        }
        $work = self::workDirectory();
        foreach (is_dir($work) ? array_diff(scandir($work) ?: [], ['.', '..']) : [] as $name) {
            $path = $work.'/'.$name;
            if (filemtime($path) < $limit) {
                self::remove($path);
            }
        }

        return ['deleted' => $deleted, 'manifests' => $manifests];
    }

    /** Sicherung löschen: Datei weg, Manifest mit Zustand «gelöscht», Eintrag im Sicherheitsprotokoll. */
    public static function delete(string $id, string $cause, Actor $actor): bool
    {
        $manifest = self::manifest($id);
        if ($manifest === null) {
            return false;
        }
        $file = self::directory().'/'.$id.self::EXTENSION;
        if (is_file($file) && ! @unlink($file)) {
            SecurityLog::step('backup.deleted', ['type' => 'backup', 'id' => $id], 'failed', null, ['cause' => $cause], null, $actor);

            return false;
        }
        $manifest['state'] = BackupEntry::DELETED;
        $manifest['deleted_at'] = CarbonImmutable::now('UTC')->toIso8601ZuluString();
        self::saveManifest($manifest);
        SecurityLog::step('backup.deleted', ['type' => 'backup', 'id' => $id], 'ok', null, ['cause' => $cause], null, $actor);

        return true;
    }

    /** Frist der Sicherungen auf dem Server in Tagen, höchstens 30 (SI14). */
    public static function retentionDays(): int
    {
        return max(1, min(30, (int) config('eduksx.backups.retention_days', 30)));
    }

    /** Frist des Manifests einer gelöschten Sicherung in Tagen, höchstens 365 (SI14). */
    public static function manifestRetentionDays(): int
    {
        return max(1, min(365, (int) config('eduksx.backups.manifest_retention_days', 365)));
    }

    /** Datei oder Ordner samt Inhalt löschen (Zwischenstände). */
    public static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::remove($path.'/'.$name);
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /** Liegengebliebene Zwischenstände (Klartext) bzw. Teildateien; leer im Normalfall. */
    public static function leftovers(): int
    {
        $count = count(glob(self::directory().'/*'.self::PARTIAL) ?: []);
        $work = self::workDirectory();
        if (is_dir($work)) {
            $count += count(array_diff(scandir($work) ?: [], ['.', '..']));
        }

        return $count;
    }

    /** @return list<array<string, mixed>> */
    private static function manifests(): array
    {
        $out = [];
        foreach (glob(self::directory().'/*'.self::MANIFEST) ?: [] as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && ($data['format'] ?? null) === self::FORMAT && Str::isUuid((string) ($data['id'] ?? '')) && self::time($data['created_at'] ?? null) !== null) {
                $out[] = $data;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $manifest */
    private static function entryFromManifest(array $manifest): BackupEntry
    {
        $state = (string) ($manifest['state'] ?? BackupEntry::PRESENT);
        $id = (string) $manifest['id'];
        // Datei fehlt, obwohl das Manifest «vorhanden» sagt: als gelöscht zeigen
        if ($state === BackupEntry::PRESENT && ! is_file(self::directory().'/'.$id.self::EXTENSION)) {
            $state = BackupEntry::DELETED;
        }

        return new BackupEntry(
            $id,
            self::time($manifest['created_at']) ?? CarbonImmutable::now('UTC'),
            (int) ($manifest['size'] ?? 0),
            BackupEntry::CORE,
            in_array($state, [BackupEntry::PRESENT, BackupEntry::SENT, BackupEntry::DELETED], true) ? $state : BackupEntry::DELETED,
            is_string($manifest['trigger'] ?? null) ? $manifest['trigger'] : null,
            self::time($manifest['expires_at'] ?? null),
        );
    }

    /** @return list<BackupEntry> */
    private static function operationEntries(): array
    {
        $directory = self::operationDirectory();
        if ($directory === null || ! is_dir($directory) || ! is_readable($directory)) {
            return [];
        }
        $out = [];
        foreach (scandir($directory) ?: [] as $name) {
            $file = $directory.'/'.$name;
            if ($name === '' || $name[0] === '.' || ! is_file($file)) {
                continue;
            }
            $size = (int) filesize($file);
            $out[] = new BackupEntry(null, CarbonImmutable::createFromTimestamp((int) filemtime($file), 'UTC'), $size, BackupEntry::OPERATION, $size > 0 ? BackupEntry::PRESENT : BackupEntry::EMPTY);
        }

        return $out;
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private static function path(string $key, string $default): string
    {
        $configured = config($key);

        return rtrim(is_string($configured) && $configured !== '' ? $configured : storage_path($default), '/');
    }
}
