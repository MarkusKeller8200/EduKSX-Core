<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Letzter Weg im lokalen Betrieb (Rollenkonzept E72; #156): die Sperre eines Organisations-Admins auf schriftlichen
 * Auftrag der Schule aufheben, wenn die Organisation keinen wirksamen Organisations-Admin mehr hat. Die
 * Auftragsreferenz ist Pflicht und steht im Sicherheitsprotokoll; sie enthält keine Namen.
 *
 * @internal
 */
final class ResumeAdminCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:admin-entsperren {zuweisung : ID der gesperrten Zuweisung (UUID)}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Sperre eines Organisations-Admins auf Auftrag der Schule aufheben (lokaler Betrieb)';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments') || ! SecurityLog::installed()) {
            $this->error('Nur im lokalen Betrieb mit eingeschaltetem Sperrstand, den Tabellen der Zuweisungen und dem Sicherheitsprotokoll.');

            return self::FAILURE;
        }
        $id = $this->argument('zuweisung');
        $id = is_string($id) ? strtolower($id) : '';
        $row = Str::isUuid($id) ? DB::table('access_assignments')->where('id', $id)->first(['organization_id', 'subject']) : null;

        return $this->proven('access', 'resume_admin', fn (): int => $this->resume($id), $row !== null ? (string) $row->organization_id : null, $row !== null ? (string) $row->subject : null, [$id], two: true);
    }

    private function resume(string $id): int
    {
        try {
            Assignments::resumeByOrder($id, $this->proofText('auftrag'));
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
