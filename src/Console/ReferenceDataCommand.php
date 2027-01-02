<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Reference\ReferencePackage;
use EduKSX\Core\Reference\ReferencePackageInvalid;
use Illuminate\Console\Command;

/**
 * Datenpaket der Referenzlisten einlesen (#676, DB-Standard E4a). Ohne Auftrag und Kürzel: Das Paket enthält nur öffentliche
 * amtliche Listen, und der Update-Dienst ruft den Befehl selbst auf.
 *
 * @internal
 */
final class ReferenceDataCommand extends Command
{
    protected $signature = 'eduksx:referenzdaten
        {paket : Pfad zum Datenpaket (JSON)}
        {--sha256= : erwartete Prüfsumme des Pakets}';

    protected $description = 'Länder, Kantone, Gemeinden, Ortschaften und Sprachen aus dem Datenpaket einlesen';

    public function handle(): int
    {
        $path = $this->argument('paket');
        $sha256 = $this->option('sha256');
        if (! is_string($sha256) || $sha256 === '') {
            $this->error('Die Prüfsumme fehlt (--sha256).');

            return self::INVALID;
        }
        try {
            $reports = ReferencePackage::import(is_string($path) ? $path : '', $sha256);
        } catch (ReferencePackageInvalid $e) {
            $this->error($e->getMessage().' Es wurde nichts geändert.');

            return self::FAILURE;
        }
        foreach ($reports as $list => $report) {
            $this->line($report['skipped'] ? "{$list}: übergangen, ein neuerer Stand ist schon eingelesen."
                : sprintf('%s: neu %d, geändert %d, aufgehoben %d, Vorschläge für eigene Einträge %d.', $list, count($report['added']), count($report['changed']), count($report['ended']), $report['suggestions']));
            foreach (['added' => 'neu', 'changed' => 'geändert', 'ended' => 'aufgehoben'] as $key => $label) {
                if ($report[$key] !== [] && $this->output->isVerbose()) {
                    $this->line("  {$label}: ".implode(', ', $report[$key]));
                }
            }
        }

        return self::SUCCESS;
    }
}
