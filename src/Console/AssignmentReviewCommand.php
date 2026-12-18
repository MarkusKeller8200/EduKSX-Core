<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Überprüfung der lokalen Zuweisungen zum Schuljahreswechsel (Rollenkonzept R9, E28, E48; #156): erinnert ab
 * 1. Juni, sperrt nicht bestätigte Zuweisungen 30 Tage nach Schuljahresbeginn und meldet den letzten
 * Organisations-Admin und die letzte genehmigende Stelle, statt sie zu sperren. Löscht beendete Zuweisungen nach der
 * Aufbewahrungsfrist (E40). Läuft täglich über den Zeitplan.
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
        if (! SecurityLog::installed()) {
            $this->error('Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll sperrt und löscht der Befehl nichts.');

            return self::FAILURE;
        }
        $result = AssignmentReview::run();
        $pruned = Assignments::prune();
        Assignments::closeExpired();
        if (RoleMappings::enabled() && Schema::hasTable('access_manifest_releases')) {
            $released = ManifestReleases::sync();
            $this->line("Organisationen mit von selbst freigegebenen Rechten: {$released}.");
        }
        $this->line("Offen: {$result['due']}, gesperrt: {$result['suspended']}, gemeldet: {$result['reported']}, nach Ablauf der Aufbewahrung gelöscht: {$pruned}.");

        return self::SUCCESS;
    }
}
