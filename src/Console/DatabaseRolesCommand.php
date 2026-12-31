<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Database\DatabaseRoles;
use EduKSX\Core\Module;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * SQL für die Datenbankzugänge nach DB-Standard B5 ausgeben ({@see DatabaseRoles}; #566). Führt nichts aus und nennt keine Kennwörter.
 *
 * @internal
 */
final class DatabaseRolesCommand extends Command
{
    protected $signature = 'eduksx:datenbank-zugaenge {datenbank : Name der Datenbank} {--schema= : Schema, sonst der Schlüssel des Moduls}';

    protected $description = 'SQL für die getrennten Datenbankzugänge ausgeben (PostgreSQL, Row-Level Security)';

    public function handle(): int
    {
        $prefix = str_replace('-', '_', Module::key());
        $database = $this->argument('datenbank');
        $schema = $this->option('schema');
        try {
            $statements = DatabaseRoles::statements($prefix, is_string($database) ? $database : '', is_string($schema) && $schema !== '' ? $schema : $prefix);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $this->line('-- Einmal als Verwaltung des Datenbankservers ausführen. Danach je Zugang ein eigenes Kennwort setzen (psql: \password <zugang>).');
        $this->line('-- Zugänge «platform_…» umgehen die Trennung der Organisationen: Ihre Kennwörter stehen nie in der Umgebung der Anwendung.');
        foreach ($statements as $statement) {
            $this->line($statement.';');
        }

        return self::SUCCESS;
    }
}
