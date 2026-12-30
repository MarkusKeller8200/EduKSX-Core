<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Events\IdentReconciliation;
use Illuminate\Console\Command;

/**
 * Ruheregister der lokalen Zuweisungen neben Ident (Rollenkonzept F108 n, MX6; #442): einrichten, prüfen, anwenden und
 * die Wege nach einer Wiederherstellung. Gibt nie IDs aus, nur Anzahlen.
 *
 * @internal
 */
final class RestRegisterCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:ruheregister
        {--einrichten : Ordner, Kopf mit Stichtag und heutigen Stand anlegen}
        {--anwenden : Register auf die Datenbank anwenden (nach einem Zurückspielen ohne eduksx:wiederherstellen)}
        {--alles-ruhen : alle lokalen Zuweisungen ruhen lassen und neu beginnen; nicht umkehrbar}
        {--freigeben : lokale Zuweisungen ohne Bestandsabgleich wieder wirken lassen}
        {--schluessel : neuen Schlüssel für EDUKSX_REST_REGISTER_KEY erzeugen}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Ruheregister der lokalen Zuweisungen neben Ident einrichten, prüfen und anwenden';

    public function handle(): int
    {
        if ($this->option('schluessel')) {
            $this->line('EDUKSX_REST_REGISTER_KEY='.ErasureRegister::generateKey());
            $this->warn('Den Schlüssel im Geheimnisspeicher des Betriebs ablegen, getrennt vom Schlüssel des Löschregisters.');

            return self::SUCCESS;
        }
        // beide Schritte betreffen alle Schulen: Auftrag, Kürzel und zwei Personen (MX6, §8o SB3)
        if (! $this->option('einrichten') && $this->option('alles-ruhen')) {
            return $this->proven('access', 'rest_everything', fn (): int => $this->act(), two: true);
        }
        if (! $this->option('einrichten') && ! $this->option('anwenden') && $this->option('freigeben')) {
            return $this->proven('access', 'rest_release', fn (): int => $this->act(), two: true);
        }

        return $this->act();
    }

    private function act(): int
    {
        $reference = $this->proofText('auftrag');
        try {
            if ($this->option('einrichten')) {
                $result = RestRegister::initialize();
                $this->info(($result['created'] ? 'Eingerichtet' : 'Bereits eingerichtet').', Stichtag '.$result['since'].'.');

                return self::SUCCESS;
            }
            if ($this->option('alles-ruhen')) {
                $result = RestRegister::restEverything($reference);
                $this->info($result['rested'].' Zuweisung(en) ruhen neu. Bis zum Pflichtlauf wirken nur Notfallkonten.');
                $this->warn('Die Schulen müssen das sofort erfahren (MX6). Meldet das Modul es nicht selbst (Ereignis CommandRun), bitte von Hand informieren.');
                if (! $result['complete']) {
                    $this->warn('Das bisherige Register deckt den Stand der Datenbank nicht ganz ab: Die festen Rollen der Notfallkonten sind beendet (neu setzen mit eduksx:notfallkonto-rolle), und gelöste Verknüpfungen mit EduKSX-Ident können zurück sein; bitte von Hand prüfen.');
                }
                IdentReconciliation::markRestored();

                return self::SUCCESS;
            }
            if ($this->option('anwenden')) {
                $this->info('Angewendet: '.RestRegister::restored().' Zuweisung(en) ruhen neu. Bis zum Pflichtlauf wirken nur Notfallkonten.');
                $this->warn('Bitte auch das Löschregister anwenden (eduksx:loeschregister --anwenden) und die Tokens der Servicekonten durchsehen: Gelöschte Konten und widerrufene Tokens können zurück sein.');
                IdentReconciliation::markRestored();

                return self::SUCCESS;
            }
            if ($this->option('freigeben')) {
                if (AccessState::connected() && IdentReconciliation::enabled()) {   // ohne Ident läuft kein Abgleich mehr
                    $this->error('Der Bestandsabgleich ist eingeschaltet: Er gibt nach dem gelungenen Pflichtlauf selbst frei.');

                    return self::FAILURE;
                }
                $this->warn('Sperren, Austritte und gelöschte Konten, die Ident seit der Sicherung gemeldet hat, holt dieser Weg nicht nach; bitte von Hand prüfen.');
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
        if ($status['enabled'] && $status['since'] === null && ! $status['behind']) {
            $this->warn('Noch nicht begonnen: Bis «--einrichten» gelaufen ist, hält nichts fest, was ruht.');

            return self::SUCCESS;
        }
        if (! $status['enabled'] && $status['behind']) {
            $this->error('Das Register ist begonnen, aber EDUKSX_REST_REGISTER_KEY fehlt oder ist ungültig: Es wirken nur Notfallkonten. Schlüssel wieder eintragen oder das Register mit «--alles-ruhen --auftrag=…» aufgeben.');

            return self::FAILURE;
        }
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
            $this->error('Pflichtlauf nach dem Zurückspielen offen: Es wirken nur Notfallkonten.'.(AccessState::connected() ? '' : ' Ident ist ausgeschaltet; freigeben mit --freigeben --auftrag=….'));
        }

        return $status['behind'] || $status['pending'] ? self::FAILURE : self::SUCCESS;
    }
}
