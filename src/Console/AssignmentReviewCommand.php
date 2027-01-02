<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformCutover;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServicePlatformRoles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Überprüfung der lokalen Zuweisungen zum Schuljahreswechsel (Rollenkonzept R9, E28, E48; #156): erinnert ab
 * 1. Juni, sperrt nicht bestätigte Zuweisungen 30 Tage nach Schuljahresbeginn und meldet den letzten
 * Organisations-Admin und die letzte genehmigende Stelle, statt sie zu sperren. Meldet bestehende Zuweisungen, die
 * gegen eine Regel der Vergabe verstossen, und unzulässige Zuordnungen, ohne sie zu ändern (F125, F126). Löscht beendete Zuweisungen nach der
 * Aufbewahrungsfrist (E40). Sperrt Plattformrollen nach versäumter halbjährlicher Überprüfung (E41, E82) und lässt
 * offene Vorschläge aus der Übernahme (E83) und offene Anträge nach 30 Tagen (#678) verfallen. Mit Ident hält er fest, welche lokalen Zuweisungen ruhen (E108). Läuft täglich über den Zeitplan.
 *
 * @internal
 */
final class AssignmentReviewCommand extends Command
{
    protected $signature = 'eduksx:zuweisungen-pruefen';

    protected $description = 'Überprüfung der Zuweisungen zum Schuljahreswechsel: erinnern, Versäumtes sperren (lokaler Betrieb)';

    public function handle(): int
    {
        // Löschen und Verfall hängen nicht am lokalen Betrieb: Auch nach dem Wechsel zu Ident bleibt nichts liegen
        $platformPruned = PlatformAssignments::prune();
        $proposals = RoleProposals::expire();
        if ($platformPruned + $proposals['expired'] + $proposals['pruned'] > 0) {
            $this->line("Plattformrollen gelöscht: {$platformPruned}. Vorschläge aus der Übernahme: verfallen {$proposals['expired']}, gelöscht {$proposals['pruned']}.");
        }
        $requests = [Assignments::expireRequests(), PlatformAssignments::expireRequests()];
        if (array_sum(array_column($requests, 'expired')) + array_sum(array_column($requests, 'pruned')) > 0) {
            $this->line('Offene Anträge: verfallen '.array_sum(array_column($requests, 'expired')).', gelöscht '.array_sum(array_column($requests, 'pruned')).'.');
        }
        if (AccessState::enabled()) {   // auch ohne Ident: Die Frist ruhender Zuweisungen läuft weiter
            $dormant = DormantAssignments::run();
            if ($dormant['rested'] + $dormant['ended'] > 0) {
                $this->line("Ruhende Zuweisungen: neu {$dormant['rested']}, nach der Frist beendet {$dormant['ended']}.");
            }
        }
        if (AccessState::enabled()) {
            $services = ServicePlatformRoles::run();
            if ($services['announced'] + $services['revoked'] > 0) {
                $this->line("Servicekonten mit lokaler Plattformrolle: angekündigt {$services['announced']}, Tokens widerrufen {$services['revoked']}.");
            }
        }
        if (AccessState::enabled() && PlatformCutover::remind()) {
            $this->line('Gemeldet: Lokale Plattformrollen ruhen bald, weil EduKSX-Ident angeschlossen ist.');
        }
        if (! AccessState::enabled() || ! AccessState::local() || ! Schema::hasTable('access_assignments')) {
            $this->line('Nichts zu tun: nur im lokalen Betrieb mit eingeschaltetem Sperrstand und den Tabellen der Zuweisungen.');

            return self::SUCCESS;
        }
        if (! SecurityLog::installed()) {
            $this->error('Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll sperrt und löscht der Befehl nichts.');

            return self::FAILURE;
        }
        $result = AssignmentReview::run();
        // nach einer fehlerhaften Einstellung oder dem Zurückspielen gilt vorübergehend nichts: dann nichts endgültig beenden (#474)
        $supplements = IdentAccounts::misconfigured() || RestRegister::paused() ? 0 : Assignments::endUnsupported(null, null, 'system');
        if ($supplements > 0) {
            $this->line("Zusatzrollen ohne Grundzuweisung beendet: {$supplements}.");
        }
        $violations = AssignmentReview::reportViolations();
        $pruned = Assignments::prune();
        Assignments::closeExpired();
        if (PlatformAssignments::enabled()) {
            $platform = PlatformAssignments::lockOverdue();
            PlatformAssignments::closeExpired();
            $this->line("Plattformrollen: gesperrt {$platform['suspended']}, gemeldet {$platform['reported']}.");
        }
        if (RoleMappings::enabled() && Schema::hasTable('access_manifest_releases')) {
            $released = ManifestReleases::sync();
            $this->line("Organisationen mit von selbst freigegebenen Rechten: {$released}.");
        }
        $mappings = RoleMappings::enabled() && Schema::hasTable('access_mappings') ? RoleMappings::reportViolations() : 0;
        if ($mappings > 0) {
            $this->warn("Zuordnungen, die einer Verwaltungsrolle das Recht für die eingeschränkte Bearbeitung geben, neu gemeldet: {$mappings}.");
        }
        if ($violations > 0) {
            $this->warn("Zuweisungen, die gegen eine Regel der Vergabe verstossen (ohne nötiges Enddatum oder unzulässige Kombination), neu gemeldet: {$violations}.");
        }
        $this->line("Offen: {$result['due']}, gesperrt: {$result['suspended']}, gemeldet: {$result['reported']}, nach Ablauf der Aufbewahrung gelöscht: {$pruned}.");

        return self::SUCCESS;
    }
}
