<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Data\Actor;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Sicherung zurückspielen, nur auf dem Server (KONZEPT-DATENSICHERUNG SI1, SI15–SI18; #281). Das Schlüsselpaar kommt
 * verdeckt von der Tastatur oder mit `--schluessel-stdin` über die Standardeingabe, nie als Argument, aus einer Datei
 * oder der Umgebung (§4.3). Ohne `--probelauf` braucht es die Kennung der Sicherung als Bestätigung.
 *
 * @internal
 */
final class BackupRestoreCommand extends Command
{
    protected $signature = 'eduksx:wiederherstellen
        {id : Kennung der Sicherung (eduksx:sicherungen)}
        {--probelauf : nur prüfen, nichts ändern}
        {--bestaetigen= : Kennung der Sicherung noch einmal, als Bestätigung}
        {--schluessel-stdin : Schlüsselpaar aus der Standardeingabe lesen (z. B. aus dem Geheimnisspeicher weitergeleitet)}
        {--umzug : Umzug in ein leeres System: auch Sicherheitsprotokoll, Halte und Sperrstand aus der Sicherung}';

    protected $description = 'Sicherung zurückspielen (Probelauf, Vorher-Sicherung, Wartungsmodus, Löschregister)';

    public function handle(): int
    {
        $id = is_string($this->argument('id')) ? $this->argument('id') : '';
        $dryRun = (bool) $this->option('probelauf');
        if (! $dryRun && $this->option('bestaetigen') !== $id) {
            $this->error('Zur Bestätigung die Kennung der Sicherung mit --bestaetigen= angeben. Zuerst --probelauf empfohlen.');

            return self::INVALID;
        }

        $keypair = $this->option('schluessel-stdin') ? trim((string) fgets(STDIN)) : trim((string) $this->secret('Schlüsselpaar des Betriebs (wird nicht angezeigt)'));
        if ($keypair === '') {
            $this->error('Ohne Schlüsselpaar kein Zurückspielen.');

            return self::INVALID;
        }

        try {
            $result = BackupRestore::run($id, $keypair, $dryRun, Actor::console(), null, (bool) $this->option('umzug'));
        } catch (BackupRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($keypair);
            }
        }

        $rows = 0;
        foreach ($result['restored'] as $table) {
            $rows += $result['tables'][$table] ?? 0;
        }
        $this->table(['Tabelle', 'Zeilen', 'Vorgehen'], array_map(
            fn (string $table): array => [$table, $result['tables'][$table] ?? 0, in_array($table, $result['kept'], true) ? 'bleibt aus dem laufenden System' : 'aus der Sicherung'],
            array_keys($result['tables']),
        ));
        if ($dryRun) {
            $this->info("Probelauf in Ordnung: {$rows} Zeilen in ".count($result['restored']).' Tabellen kämen zurück. Nichts geändert.');

            return self::SUCCESS;
        }
        $this->info("Zurückgespielt: {$rows} Zeilen in ".count($result['restored']).' Tabellen. Vorher-Sicherung: '.($result['pre_backup'] ?? 'keine (Umzug)').'.');
        $this->line('Löschregister angewendet: '.$result['erased'].' Datensätze entfernt. Dateien ausserhalb der Datenbank kommen aus der Sicherung des Betriebs.');

        if ($result['sessions'] === 'manual') {
            $this->warn('Die Sitzungen liessen sich nicht beenden: Bitte ihre Ablage jetzt leeren (bei Sitzungen im Cookie APP_KEY wechseln), damit sich alle Personen neu anmelden.');
        } else {
            $this->line('Alle Sitzungen sind beendet.');
        }

        return self::SUCCESS;
    }
}
