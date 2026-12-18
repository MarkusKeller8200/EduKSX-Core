<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Verschlüsselte Sicherung der Datenbank erstellen (KONZEPT-DATENSICHERUNG §2, SI3, SI13; #278) bzw. das
 * Schlüsselpaar des Betriebs erzeugen. Der private Schlüssel gehört nie auf den Server (SI4).
 *
 * @internal
 */
final class BackupCommand extends Command
{
    protected $signature = 'eduksx:sicherung
        {--ausloeser=manual : manual, pre_update oder scheduled}
        {--grund= : Grund bzw. Geschäftsnummer (steht nur im Sicherheitsprotokoll, keine Personendaten)}
        {--schluesselpaar : Schlüsselpaar für den Betrieb erzeugen (nicht auf dem Server ausführen, wenn möglich)}';

    protected $description = 'Verschlüsselte Sicherung der Datenbank erstellen (Einzelsnapshot nach DB-Standard C2)';

    public function handle(): int
    {
        if ($this->option('schluesselpaar')) {
            // auf test, staging und prod nie: das private Schlüsselpaar landete im Verlauf des Servers (§4.3)
            if (BackupWriter::stage() !== 'dev') {
                $this->error('Das Schlüsselpaar nur auf dem Arbeitsplatz erzeugen, nicht auf einem Server (MarKusSX-Operation docs/DATENSICHERUNG-CORE.md).');

                return self::FAILURE;
            }
            $keys = BackupCipher::generateKeypair();
            $this->line('EDUKSX_BACKUP_PUBLIC_KEY='.$keys['public_key']);
            $this->warn('Privates Schlüsselpaar nur im Geheimnisspeicher des Betriebs ablegen (mit Notfallkopie offline), nie auf dem Server und nie in der Umgebung eines Moduls:');
            $this->line($keys['keypair']);

            return self::SUCCESS;
        }

        $trigger = is_string($this->option('ausloeser')) ? $this->option('ausloeser') : 'manual';
        if (! in_array($trigger, BackupWriter::TRIGGERS, true)) {
            $this->error('Auslöser: '.implode(', ', BackupWriter::TRIGGERS).'.');

            return self::INVALID;
        }
        $reason = is_string($this->option('grund')) && $this->option('grund') !== '' ? $this->option('grund') : null;

        try {
            $manifest = BackupWriter::create($trigger, Actor::console(), $reason);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sicherung erstellt: '.$manifest['id']);
        $this->line(array_sum((array) $manifest['tables']).' Zeilen in '.count((array) $manifest['tables']).' Tabellen, '.$manifest['size'].' Bytes, SHA-256 '.$manifest['sha256'].', Schlüssel '.$manifest['key_id'].'.');
        $this->line('Dateien ausserhalb der Datenbank sind nicht enthalten; sie sichert der Betrieb.');

        return self::SUCCESS;
    }
}
