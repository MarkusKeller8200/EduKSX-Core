<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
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
    use ProvesCommand;

    protected $signature = 'eduksx:plattformbetrieb {konto : stabile Referenz des Kontos}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Betriebsrolle der Plattform im lokalen Betrieb setzen (solange weniger als zwei bestehen)';

    public function handle(): int
    {
        $account = $this->argument('konto');
        $account = is_string($account) ? $account : '';

        return $this->proven('access', 'platform_operator', fn (): int => $this->install($account), account: $account, two: true, setup: true);
    }

    private function install(string $account): int
    {
        try {
            $id = PlatformAssignments::installOperator($account, $this->proofText('auftrag'));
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
