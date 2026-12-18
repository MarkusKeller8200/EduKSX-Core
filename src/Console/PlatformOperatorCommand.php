<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\PlatformAssignments;
use Illuminate\Console\Command;
use LogicException;

/**
 * Betriebsrolle der Plattform im lokalen Betrieb auf schriftlichen Auftrag setzen (Rollenkonzept E82, E41; #292). Nur
 * solange weniger als zwei Betriebsrollen bestehen; alle weiteren Plattformrollen vergibt der Plattformbetrieb selbst
 * mit einer zweiten Person. Das Konto ist eine stabile Referenz, nie eine Adresse. Die Auftragsreferenz ist Pflicht
 * und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class PlatformOperatorCommand extends Command
{
    protected $signature = 'eduksx:plattformbetrieb {konto : stabile Referenz des Kontos} {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags}';

    protected $description = 'Betriebsrolle der Plattform im lokalen Betrieb setzen (solange weniger als zwei bestehen)';

    public function handle(): int
    {
        $account = $this->argument('konto');
        $reference = $this->option('auftrag');
        if (! is_string($reference) || trim($reference) === '') {
            $this->error('Bitte mit --auftrag die Geschäfts- oder Beschlussnummer des schriftlichen Auftrags angeben.');

            return self::FAILURE;
        }
        try {
            $id = PlatformAssignments::installOperator(is_string($account) ? $account : '', $reference);
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Betriebsrolle gesetzt, Zuweisung '.$id.'. Sie gilt 12 Monate und wird halbjährlich überprüft.');

        return self::SUCCESS;
    }
}
