<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Ersten Organisations-Admin einer Organisation im lokalen Betrieb setzen (Rollenkonzept E25, E54; #156). Nur solange
 * die Organisation noch keinen hat; alle weiteren vergibt die Schule selbst. Das Konto ist eine stabile Referenz,
 * nie eine Adresse.
 *
 * @internal
 */
final class FirstAdminCommand extends Command
{
    protected $signature = 'eduksx:erster-admin {organisation : ID der Organisation (UUID)} {konto : stabile Referenz des Kontos}';

    protected $description = 'Ersten Organisations-Admin im lokalen Betrieb setzen';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments')) {
            $this->error('Nur im lokalen Betrieb mit eingeschaltetem Sperrstand und den Tabellen der Zuweisungen.');

            return self::FAILURE;
        }
        $organization = $this->argument('organisation');
        $account = $this->argument('konto');
        try {
            $id = Assignments::installFirstAdmin(is_string($organization) ? $organization : '', is_string($account) ? $account : '');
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
