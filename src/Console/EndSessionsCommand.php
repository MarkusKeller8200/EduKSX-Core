<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Accounts\AllSessions;
use Illuminate\Console\Command;

/**
 * Notfall: alle Sitzungen beenden (#596). Ohne `--ausfuehren` nur Vorschau. Eine Person genügt (KONZEPT-ROLLEN §8o): Der Schritt
 * schützt, nimmt niemandem Rechte und muss sofort gehen; er läuft auch, wenn sich der Eintrag nicht schreiben lässt.
 *
 * @internal
 */
final class EndSessionsCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:sitzungen-beenden
        {--ausfuehren : Sitzungen beenden (ohne: nur Vorschau)}'.CommandProof::OPTIONS;

    protected $description = 'Notfall: alle Sitzungen und offenen Links beenden, alle melden sich neu an';

    public function handle(): int
    {
        if ($this->option('ausfuehren') !== true) {
            $this->show(AllSessions::preview(), 'nicht zählbar');
            $this->line('Vorschau, nichts geändert. Ausführen mit --ausfuehren --auftrag=… --kuerzel=….');

            return self::SUCCESS;
        }

        return $this->proven('accounts', 'sessions_end', function (): int {
            $rows = AllSessions::end();
            $this->show($rows, 'gescheitert');
            if (in_array(null, array_column($rows, 'count'), true)) {
                $this->error('Nicht alles ist beendet: Bitte wiederholen. Scheitern die Sitzungen, ihre Ablage von Hand leeren (SESSION_DRIVER) oder SESSION_COOKIE umbenennen.');

                return self::FAILURE;
            }
            $this->info('Alle müssen sich neu anmelden. Offene Einladungen und Links neu senden.');
            $this->line('Nicht beendet: Tokens von Servicekonten und Zugangslinks ohne Konto (sie verlangen einen neuen Code). Betroffene einzeln widerrufen.');

            return self::SUCCESS;
        }, always: true);
    }

    /** @param  list<array{name: string, label: string, count: int|null}>  $rows */
    private function show(array $rows, string $missing): void
    {
        $this->table(['Zugang', 'Anzahl'], array_map(fn (array $row): array => [$row['label'], $row['count'] ?? $missing], $rows));
    }
}
