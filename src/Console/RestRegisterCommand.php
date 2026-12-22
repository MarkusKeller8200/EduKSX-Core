<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Events\IdentReconciliation;
use Illuminate\Console\Command;

/**
 * Ruheregister der lokalen Zuweisungen neben Ident (Rollenkonzept F108 k, MX6; #442): einrichten, prüfen, anwenden und
 * die Wege nach einer Wiederherstellung. Gibt nie IDs aus, nur Anzahlen.
 *
 * @internal
 */
final class RestRegisterCommand extends Command
{
    protected $signature = 'eduksx:ruheregister
        {--einrichten : Ordner, Kopf mit Stichtag und heutigen Stand anlegen}
        {--anwenden : Register auf die Datenbank anwenden (nach einem Zurückspielen ohne eduksx:wiederherstellen)}
        {--alles-ruhen : alle lokalen Zuweisungen ruhen lassen und neu beginnen; nicht umkehrbar}
        {--freigeben : lokale Zuweisungen ohne Bestandsabgleich wieder wirken lassen}
        {--auftrag= : Geschäfts- oder Beschlussnummer, Pflicht bei --alles-ruhen und --freigeben}
        {--schluessel : neuen Schlüssel für EDUKSX_REST_REGISTER_KEY erzeugen}';

    protected $description = 'Ruheregister der lokalen Zuweisungen neben Ident einrichten, prüfen und anwenden';

    public function handle(): int
    {
        if ($this->option('schluessel')) {
            $this->line('EDUKSX_REST_REGISTER_KEY='.ErasureRegister::generateKey());
            $this->warn('Den Schlüssel im Geheimnisspeicher des Betriebs ablegen, getrennt vom Schlüssel des Löschregisters.');

            return self::SUCCESS;
        }
        $reference = $this->option('auftrag');
        $reference = is_string($reference) ? $reference : '';
        try {
            if ($this->option('einrichten')) {
                $result = RestRegister::initialize();
                $this->info(($result['created'] ? 'Eingerichtet' : 'Bereits eingerichtet').', Stichtag '.$result['since'].'.');

                return self::SUCCESS;
            }
            if ($this->option('alles-ruhen')) {
                $this->info(RestRegister::restEverything($reference).' Zuweisung(en) ruhen neu. Bis zum Pflichtlauf wirken nur Notfallkonten.');
                IdentReconciliation::markRestored();

                return self::SUCCESS;
            }
            if ($this->option('anwenden')) {
                $this->info('Angewendet: '.RestRegister::restored().' Zuweisung(en) ruhen neu. Bis zum Pflichtlauf wirken nur Notfallkonten.');
                IdentReconciliation::markRestored();

                return self::SUCCESS;
            }
            if ($this->option('freigeben')) {
                if (IdentReconciliation::enabled()) {
                    $this->error('Der Bestandsabgleich ist eingeschaltet: Er gibt nach dem gelungenen Pflichtlauf selbst frei.');

                    return self::FAILURE;
                }
                $this->info(RestRegister::release($reference) ? 'Freigegeben und protokolliert.' : 'Es war nichts gesperrt.');

                return self::SUCCESS;
            }
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (ErasureRegisterUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->show();
    }

    private function show(): int
    {
        $status = RestRegister::status();
        if (! $status['enabled']) {
            $this->warn('Nicht eingerichtet (EDUKSX_REST_REGISTER_KEY oder Tabelle fehlt): Nach dem Zurückspielen einer Sicherung könnten ruhende Zuweisungen wieder wirken.');

            return $status['pending'] ? self::FAILURE : self::SUCCESS;
        }
        if ($status['problem'] !== null) {
            $this->error($status['problem']);

            return self::FAILURE;
        }
        $this->info("In Ordnung: {$status['entries']} Eintrag/Einträge, Stichtag {$status['since']}.");
        if (! $status['separate']) {
            $this->warn('Das Register liegt im Speicher des Moduls und käme mit dessen Sicherung zurück; eigene Ablage einrichten (EDUKSX_REST_REGISTER_PATH).');
        }
        if ($status['behind']) {
            $this->error('Die Datenbank liegt hinter dem Register: Es wirken nur Notfallkonten, bis es angewendet ist (--anwenden).');
        } elseif ($status['pending']) {
            $this->error('Pflichtlauf nach dem Zurückspielen offen: Es wirken nur Notfallkonten.');
        }

        return $status['behind'] || $status['pending'] ? self::FAILURE : self::SUCCESS;
    }
}
