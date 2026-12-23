<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\RestRegister;
use Illuminate\Console\Command;
use LogicException;

/**
 * Feste Plattformrolle eines Notfallkontos setzen oder entfernen (Rollenkonzept F108 p, MX10; #442). Der einzige Weg:
 * Die Seite der Plattformrollen zeigt sie nur an. Mit Auftrag und Eintrag im Sicherheitsprotokoll.
 *
 * @internal
 */
final class EmergencyRoleCommand extends Command
{
    protected $signature = 'eduksx:notfallkonto-rolle {konto : stabile Referenz des Notfallkontos} {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags} {--entfernen : Rolle entfernen statt setzen}';

    protected $description = 'Feste Plattformrolle eines Notfallkontos setzen oder entfernen';

    public function handle(): int
    {
        $account = $this->argument('konto');
        $reference = $this->option('auftrag');
        $account = is_string($account) ? $account : '';
        $reference = is_string($reference) ? $reference : '';
        try {
            $this->line($this->option('entfernen') ? 'Rolle des Notfallkontos entfernt, Zuweisung '.EmergencyRole::remove($account, $reference).'.'
                : 'Rolle des Notfallkontos gesetzt, Zuweisung '.EmergencyRole::set($account, $reference).'. Sie gilt, bis dieser Befehl sie entfernt.');
            if ($this->option('entfernen') && RestRegister::paused()) {
                $this->warn('Das Ruheregister ist nicht auf dem Stand (eduksx:ruheregister); der Entzug steht dort vielleicht nicht. Nach dem nächsten Zurückspielen einer Sicherung die Rolle von Hand prüfen.');
            }
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
