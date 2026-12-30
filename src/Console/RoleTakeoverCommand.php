<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Access\RoleTakeoverSource;
use Illuminate\Console\Command;
use LogicException;

/**
 * Bestehende Rollen des Moduls als Vorschläge übernehmen (Rollenkonzept E83; #292). Wirksam wird nichts: Die Schule
 * bestätigt jeden Vorschlag in der Rechteverwaltung und wählt den Geltungsbereich, Vorschläge für Plattformrollen
 * bestätigt der Plattformbetrieb mit einer zweiten Person. Mit `--probe` wird nur gezählt. Die Ausgabe nennt nur
 * Anzahlen, keine Konten.
 *
 * @internal
 */
final class RoleTakeoverCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:rollen-uebernehmen {--probe : nur zählen, nichts anlegen}'.CommandProof::OPTIONS;

    protected $description = 'Bestehende Rollen als Vorschläge ins Rollenmodell übernehmen (lokaler Betrieb)';

    public function handle(): int
    {
        // eine Person genügt: Wirksam wird nichts, die Schule bestätigt jeden Vorschlag
        return $this->proven('access', $this->option('probe') ? 'role_takeover_probe' : 'role_takeover', fn (): int => $this->propose());
    }

    private function propose(): int
    {
        if (! app()->bound(RoleTakeoverSource::class)) {
            $this->error('Das Modul hat keine Quelle der bisherigen Rollen gebunden (Access\RoleTakeoverSource).');

            return self::FAILURE;
        }
        if (RoleProposals::map() === []) {
            $this->error('Die Zuordnung der bisherigen Rollen fehlt oder nennt keine gültige Rolle (eduksx.access_takeover.map).');

            return self::FAILURE;
        }
        $probe = (bool) $this->option('probe');
        try {
            $result = RoleProposals::propose(app(RoleTakeoverSource::class)->accounts(), $this->proofText('auftrag'), $probe);
        } catch (AssignmentRefused $e) {
            foreach ($e->problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line(($probe ? 'Probelauf, nichts angelegt. Neue Vorschläge wären: ' : 'Vorschläge angelegt: ').$result['created']
            .", schon vorhanden: {$result['known']}, übersprungen (keine Zuordnung oder ungültig): {$result['skipped']}.");
        if (! $probe && $result['created'] > 0) {
            $this->line('Offene Vorschläge verfallen nach '.RoleProposals::validDays().' Tagen.');
        }

        return self::SUCCESS;
    }
}
