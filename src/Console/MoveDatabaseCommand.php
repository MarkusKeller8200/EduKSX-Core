<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Database\DatabaseMove;
use EduKSX\Core\Database\MoveAborted;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Umzug von SQLite nach PostgreSQL (#596). Die Ausgabe nennt Tabellen und Anzahlen, nie Inhalte. Steht das Ziel schon im Einsatz, ersetzt
 * der Umzug auch dessen Sicherheitsprotokoll: nur mit `--ersetzen` und zu zweit (KONZEPT-ROLLEN §8o).
 *
 * @internal
 */
final class MoveDatabaseCommand extends Command
{
    use ProvesCommand;

    protected $signature = 'eduksx:datenbank-umziehen
        {quelle : Pfad zur SQLite-Datei der bisherigen Instanz}
        {--probelauf : nur prüfen und zählen, nichts schreiben}
        {--ersetzen : Daten im Ziel überschreiben, auch wenn dort schon jemand arbeitet; zu zweit}
        {--verbindung= : Verbindung aus config/database.php für das Ziel, sonst die der Anwendung}'.CommandProof::OPTIONS_TWO;

    protected $description = 'Daten einer Instanz von SQLite nach PostgreSQL kopieren';

    public function handle(): int
    {
        $path = $this->argument('quelle');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            $this->error('Die SQLite-Datei wurde nicht gefunden oder ist nicht lesbar.');

            return self::FAILURE;
        }
        $name = $this->option('verbindung');
        $target = null;
        try {
            $target = DB::connection(is_string($name) && $name !== '' ? $name : null);
            $postgres = $target->getDriverName() === 'pgsql';
        } catch (Throwable) {
            $postgres = false;
        }
        if ($target === null || ! $postgres) {
            $this->error('Das Ziel ist nicht PostgreSQL (DB_CONNECTION oder --verbindung).');

            return self::FAILURE;
        }
        $move = new DatabaseMove(DatabaseMove::source($path), $target);
        try {
            $counts = $move->check();
            $used = $move->inUse($this->accountTables());
        } catch (MoveAborted $e) {
            $this->error('Umzug nicht möglich: '.$e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Umzug nicht möglich: '.class_basename($e));

            return self::FAILURE;
        }
        if ($this->option('probelauf') === true) {
            $this->show($counts);
            $this->info('Probelauf: '.array_sum($counts).' Zeilen in '.count($counts).' Tabellen. Nichts geschrieben.'.($used ? ' Im Ziel bestehen schon Konten: nur mit --ersetzen.' : ''));

            return self::SUCCESS;
        }
        $replace = $this->option('ersetzen') === true;
        if ($used && ! $replace) {
            $this->error('Im Ziel bestehen schon Konten. Mit --ersetzen überschreibt der Umzug alle Daten im Ziel, auch das Sicherheitsprotokoll. Vorher das Ziel sichern.');

            return self::FAILURE;
        }

        return $this->proven('access', $replace ? 'database_replace' : 'database_move', function () use ($move): int {
            try {
                $counts = $move->run();
            } catch (MoveAborted $e) {
                $this->error('Umzug abgebrochen, das Ziel ist unverändert: '.$e->getMessage());

                return self::FAILURE;
            }
            SecurityLog::step('database.moved', null, 'ok', null, ['tables' => count($counts), 'rows' => array_sum($counts)]);
            $this->show($counts);
            $this->info(array_sum($counts).' Zeilen in '.count($counts).' Tabellen kopiert, alle Anzahlen stimmen. Alle melden sich neu an. Danach die SQLite-Datei samt Kopien löschen.');

            return self::SUCCESS;
        }, scope: [is_string($name) ? $name : ''], two: $replace);
    }

    /** @return list<string> Tabellen der Konten */
    private function accountTables(): array
    {
        $tables = ['users'];
        foreach ((array) config('auth.providers', []) as $provider) {
            $model = is_array($provider) ? $provider['model'] ?? null : null;
            $tables[] = is_string($model) && is_subclass_of($model, Model::class) ? (new $model)->getTable() : (is_array($provider) && is_string($provider['table'] ?? null) ? $provider['table'] : 'users');
        }

        return array_values(array_unique($tables));
    }

    /** @param  array<string, int>  $counts */
    private function show(array $counts): void
    {
        $this->table(['Tabelle', 'Zeilen'], array_map(fn (string $table, int $rows): array => [$table, $rows], array_keys($counts), $counts));
    }
}
