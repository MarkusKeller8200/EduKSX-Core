<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Trennung der Organisationen auf dem Server prüfen ({@see RowSecurity}; DB-Standard B1 Regel 4, B5; #566): Richtlinie je Tabelle
 * «Organisation» und der Zugang der Anwendung. Ändert nichts.
 *
 * @internal
 */
final class RowSecurityCommand extends Command
{
    protected $signature = 'eduksx:trennung-pruefen';

    protected $description = 'Trennung der Organisationen in der Datenbank prüfen (PostgreSQL, Row-Level Security)';

    public function handle(): int
    {
        if (! RowSecurity::supported()) {
            $this->warn('Diese Datenbank kennt keine Row-Level Security; hier trennt nur der Code.');

            return self::SUCCESS;
        }
        $problems = RowSecurity::accessProblems();
        $checked = 0;
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            if (TableKinds::of($table['name']) !== TableKind::Organization) {
                continue;
            }
            if (in_array($table['name'], RowSecurity::CORE_EXEMPT, true)) {
                $this->line("Ausgenommen: {$table['name']} (Rechteverwaltung des Core)");

                continue;
            }
            $checked++;
            array_push($problems, ...RowSecurity::problems($table['name']));
        }
        foreach (RowSecurity::open() as $table) {
            if (TableKinds::of($table) !== TableKind::Organization) {
                $this->warn("Ohne Richtlinie, aber mit organization_id: {$table}. Hier trennt nur der Code.");
            }
        }
        foreach ($problems as $problem) {
            $this->error($problem);
        }
        if ($problems !== []) {
            return self::FAILURE;
        }
        $this->info("In Ordnung: {$checked} Tabellen getrennt, der Zugang unterliegt den Richtlinien.");

        return self::SUCCESS;
    }
}
