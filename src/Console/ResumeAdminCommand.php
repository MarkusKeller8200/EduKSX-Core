<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Letzter Weg im lokalen Betrieb (Rollenkonzept E72; #156): die Sperre eines Organisations-Admins auf schriftlichen
 * Auftrag der Schule aufheben, wenn die Organisation keinen wirksamen Organisations-Admin mehr hat. Die
 * Auftragsreferenz ist Pflicht und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class ResumeAdminCommand extends Command
{
    protected $signature = 'eduksx:admin-entsperren {zuweisung : ID der gesperrten Zuweisung (UUID)} {--auftrag= : Geschäfts- oder Beschlussnummer des schriftlichen Auftrags der Schule}';

    protected $description = 'Sperre eines Organisations-Admins auf Auftrag der Schule aufheben (lokaler Betrieb)';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments') || ! SecurityLog::installed()) {
            $this->error('Nur im lokalen Betrieb mit eingeschaltetem Sperrstand, den Tabellen der Zuweisungen und dem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $id = $this->argument('zuweisung');
        $reference = $this->option('auftrag');
        try {
            Assignments::resumeByOrder(is_string($id) ? $id : '', is_string($reference) ? $reference : '');
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $this->line('Sperre aufgehoben und protokolliert.');

        return self::SUCCESS;
    }
}
