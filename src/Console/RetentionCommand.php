<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Retention\RetentionRun;
use Illuminate\Console\Command;
use LogicException;

/**
 * Löschlauf nach den Fristen des Moduls (#595). Die Ausgabe nennt nur Anzahlen.
 *
 * @internal
 */
final class RetentionCommand extends Command
{
    protected $signature = 'eduksx:loeschlauf
        {--vorschau : nur zählen, nichts löschen und nichts protokollieren}
        {--tage=30 : in der Vorschau auch, was in so vielen Tagen fällig wird}';

    protected $description = 'Daten löschen, deren Aufbewahrungsfrist abgelaufen ist';

    public function handle(): int
    {
        $preview = $this->option('vorschau') === true;
        $days = $this->option('tage');
        if (! is_string($days) && ! is_int($days) || preg_match('/^\d{1,4}$/D', (string) $days) !== 1) {
            $this->error('--tage: eine ganze Zahl ab 0.');

            return self::INVALID;
        }
        try {
            $report = $preview ? RetentionRun::preview((int) $days) : RetentionRun::run();
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->table(['Art', 'Frist', $preview ? 'jetzt fällig' : 'gelöscht', ...($preview ? ["in {$days} Tagen"] : [])], array_map(fn (array $row): array => [
            $row['label'], $row['deadline'], $row['active'] ? $row['count'] : $row['count'].' (angehalten, nicht gelöscht)', ...($preview ? [$row['soon']] : []),
        ], $report->rows));
        $this->line("Zurückgestellt: {$report->waiting}, Fehler: {$report->failed}");
        if ($report->failed > 0) {
            $this->error('Nicht alles ging; die Art des Fehlers steht im Sicherheitsprotokoll (retention.failed).');
        }

        return $report->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
