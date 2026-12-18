<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use Illuminate\Console\Command;

/**
 * Löschregister (DB-Standard B3, #276): einrichten, prüfen, anwenden, Schlüssel erzeugen. Gibt nie IDs aus, nur
 * Anzahlen je Art.
 *
 * @internal
 */
final class ErasureRegisterCommand extends Command
{
    protected $signature = 'eduksx:loeschregister
        {--einrichten : Ordner und Kopf mit Stichtag anlegen}
        {--pruefen : Register lesen und die Kette prüfen}
        {--anwenden : Register auf die Datenbank anwenden (nach einer Wiederherstellung)}
        {--schluessel : Neuen Schlüssel für EDUKSX_ERASURE_KEY erzeugen}';

    protected $description = 'Löschregister ausserhalb der Datenbank einrichten, prüfen und anwenden';

    public function handle(): int
    {
        if ($this->option('schluessel')) {
            $this->line('EDUKSX_ERASURE_KEY='.ErasureRegister::generateKey());
            $this->warn('Den Schlüssel im Geheimnisspeicher des Betriebs ablegen; ohne ihn ist das Register nicht lesbar.');

            return self::SUCCESS;
        }

        try {
            if ($this->option('einrichten')) {
                $result = ErasureRegister::initialize();
                $this->info(($result['created'] ? 'Eingerichtet' : 'Bereits eingerichtet').', Stichtag '.$result['since'].'.');

                return self::SUCCESS;
            }
            if ($this->option('anwenden')) {
                $counts = ErasureRegister::apply();
                $this->info('Angewendet: '.array_sum($counts).' Zeile(n) entfernt.');
                foreach ($counts as $target => $count) {
                    $this->line("  {$target}: {$count}");
                }

                return self::SUCCESS;
            }
            $status = ErasureRegister::verify();
        } catch (ErasureRegisterUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("In Ordnung: {$status['entries']} Eintrag/Einträge in {$status['files']} Datei(en), Stichtag {$status['since']}.");
        foreach ($status['kinds'] as $kind => $count) {
            $this->line("  {$kind}: {$count}");
        }

        return self::SUCCESS;
    }
}
