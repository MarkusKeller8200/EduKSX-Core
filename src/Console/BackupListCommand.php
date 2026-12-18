<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Backup\BackupEntry;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Data\Actor;
use Illuminate\Console\Command;

/**
 * Liste der Sicherungen auf dem Server und Fristen (KONZEPT-DATENSICHERUNG SI7, SI14; #277). Ohne Dateinamen und Pfade.
 *
 * @internal
 */
final class BackupListCommand extends Command
{
    protected $signature = 'eduksx:sicherungen {--prune : Sicherungen nach Frist löschen (30 Tage), Manifeste gelöschter Sicherungen nach 1 Jahr}';

    protected $description = 'Sicherungen auflisten bzw. nach Frist aufräumen';

    public function handle(): int
    {
        if ($this->option('prune')) {
            $result = BackupStore::prune(Actor::console());
            $this->line("{$result['deleted']} Sicherung(en) gelöscht, {$result['manifests']} Manifest(e) entfernt.");

            return self::SUCCESS;
        }

        $rows = array_map(fn (BackupEntry $e): array => [
            $e->createdAt->setTimezone((string) config('app.timezone', 'UTC'))->format('d.m.Y H:i'),
            number_format($e->size, 0, '.', "'"),
            $e->origin === BackupEntry::CORE ? 'Anwendung' : 'Betrieb',
            $e->state,
            $e->id ?? '',
        ], BackupStore::entries());
        if ($rows === []) {
            $this->line('Keine Sicherungen gefunden.');

            return self::SUCCESS;
        }
        $this->table(['Datum', 'Bytes', 'Herkunft', 'Zustand', 'Kennung'], $rows);

        return self::SUCCESS;
    }
}
