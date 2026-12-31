<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Ersten Organisations-Admin einer Organisation im lokalen Betrieb setzen (Rollenkonzept E25, E54; #156). Nur solange
 * die Organisation noch keinen hat; alle weiteren vergibt die Schule selbst. Das Konto ist eine stabile Referenz,
 * nie eine Adresse. Die Auftragsreferenz ist Pflicht und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class FirstAdminCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:erster-admin {organisation : ID der Organisation (UUID)} {konto : stabile Referenz des Kontos}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Ersten Organisations-Admin im lokalen Betrieb setzen';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments') || ! SecurityLog::installed()) {
            $this->error('Nur im lokalen Betrieb mit eingeschaltetem Sperrstand, den Tabellen der Zuweisungen und dem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $organization = $this->argument('organisation');
        $account = $this->argument('konto');
        $organization = is_string($organization) ? $organization : '';
        $account = is_string($account) ? $account : '';

        return $this->proven('access', 'first_admin', fn (): int => $this->install($organization, $account), $organization, $account, [$organization], two: true, setup: true);
    }

    private function install(string $organization, string $account): int
    {
        try {
            $id = Assignments::installFirstAdmin($organization, $account, $this->proofText('auftrag'));
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $this->line('Organisations-Admin gesetzt, Zuweisung '.$id.'.');

        return self::SUCCESS;
    }
}
