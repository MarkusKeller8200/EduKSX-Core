<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Erasure\ErasureGuard;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use Illuminate\Console\Command;
use InvalidArgumentException;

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
        {--probelauf : Mit --anwenden: nur zählen, was gelöscht würde}
        {--schluessel-verloren : Mit --notfall: Der bisherige Schlüssel ist verloren}
        {--notfall= : Notfallweg bei fehlendem, gekürztem oder unlesbarem Register, mit Geschäftsnummer des Auftrags}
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
                $trial = (bool) $this->option('probelauf');
                $counts = $trial ? ErasureRegister::preview() : ErasureRegister::apply();
                $this->info($trial ? 'Probelauf, nichts geändert: '.array_sum($counts).' Zeile(n) würden entfernt.' : 'Angewendet: '.array_sum($counts).' Zeile(n) entfernt.');
                foreach ($counts as $target => $count) {
                    $this->line("  {$target}: {$count}");
                }

                return self::SUCCESS;
            }
            $reference = $this->option('notfall');
            if (is_string($reference)) {
                $result = ErasureRegister::recover($reference, (bool) $this->option('schluessel-verloren'));
                $this->info('Angewendet, soweit lesbar: '.array_sum($result['applied'])." Zeile(n) entfernt, {$result['entries']} Eintrag/Einträge übernommen. Ein neues Register hat begonnen; ältere Sicherungen lassen sich nicht mehr zurückspielen.");
                $this->warn('Was im Register fehlte, kennt der Core nicht: Löschungen seit der Sicherung von Hand mit Ident und den Gesuchen abgleichen (Notfallweg N3).');

                return self::SUCCESS;
            }
            $status = ErasureRegister::verify();
        } catch (ErasureRegisterUnavailable|InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("In Ordnung: {$status['entries']} Eintrag/Einträge in {$status['files']} Datei(en), Stichtag {$status['since']}.");
        foreach ($status['kinds'] as $kind => $count) {
            $this->line("  {$kind}: {$count}");
        }
        if (ErasureGuard::active() && ErasureGuard::status() !== ErasureGuard::OK) {
            $this->error(ErasureGuard::MESSAGES[ErasureGuard::status()]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
