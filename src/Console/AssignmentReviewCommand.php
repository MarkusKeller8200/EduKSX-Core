<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Überprüfung der lokalen Zuweisungen zum Schuljahreswechsel (Rollenkonzept R9, E28, E48; #156): erinnert ab
 * 1. Juni, sperrt nicht bestätigte Zuweisungen 30 Tage nach Schuljahresbeginn und meldet den letzten
 * Organisations-Admin und die letzte genehmigende Stelle, statt sie zu sperren. Läuft täglich über den Zeitplan.
 *
 * @internal
 */
final class AssignmentReviewCommand extends Command
{
    protected $signature = 'eduksx:zuweisungen-pruefen';

    protected $description = 'Überprüfung der Zuweisungen zum Schuljahreswechsel: erinnern, Versäumtes sperren (lokaler Betrieb)';

    public function handle(): int
    {
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments')) {
            $this->line('Nichts zu tun: nur im lokalen Betrieb mit eingeschaltetem Sperrstand und den Tabellen der Zuweisungen.');

            return self::SUCCESS;
        }
        $result = AssignmentReview::run();
        $this->line("Offen: {$result['due']}, gesperrt: {$result['suspended']}, gemeldet: {$result['reported']}.");

        return self::SUCCESS;
    }
}
