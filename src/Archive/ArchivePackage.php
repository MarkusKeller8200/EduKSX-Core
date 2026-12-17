<?php

namespace EduKSX\Core\Archive;

use InvalidArgumentException;

/**
 * Inhalt eines Archivangebots (KONZEPT-DATENSCHUTZ-ZH §5): Dokumente und Ansichten als PDF/A (erzeugt das Modul),
 * Metadaten und Tabellen als CSV (UTF-8, Kopfzeile mit deutscher Beschreibung nach DB A8). ArchiveOffers schreibt
 * dazu das Verzeichnis `verzeichnis.csv` und die Prüfsummen `pruefsummen.sha256`.
 *
 * @experimental
 */
final class ArchivePackage
{
    /** @var array<string, array{content: string, description: string}> */
    private array $files = [];

    /** PDF/A-Datei des Moduls (Inhalt als Bytes). */
    public function addPdf(string $name, string $content, string $description = ''): self
    {
        if (! str_ends_with(strtolower($name), '.pdf') || ! str_starts_with($content, '%PDF-')) {
            throw new InvalidArgumentException("«{$name}» ist kein PDF.");
        }

        return $this->add($name, $content, $description);
    }

    /**
     * Tabelle als CSV (UTF-8 mit BOM für Excel, Trennzeichen Semikolon wie in der Schweiz üblich).
     *
     * @param  array<string, string>  $columns  Spalte → deutsche Beschreibung (Kopfzeile)
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function addCsv(string $name, array $columns, iterable $rows, string $description = ''): self
    {
        if (! str_ends_with(strtolower($name), '.csv')) {
            throw new InvalidArgumentException("«{$name}» muss auf .csv enden.");
        }
        $lines = [self::csvLine(array_values($columns))];
        foreach ($rows as $row) {
            $lines[] = self::csvLine(array_map(fn (string $column): string => self::scalar($row[$column] ?? null), array_keys($columns)));
        }

        return $this->add($name, "\u{FEFF}".implode("\r\n", $lines)."\r\n", $description);
    }

    /** @return array<string, array{content: string, description: string}> */
    public function files(): array
    {
        return $this->files;
    }

    private function add(string $name, string $content, string $description): self
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/', $name) !== 1 || in_array($name, ['verzeichnis.csv', 'pruefsummen.sha256'], true)) {
            throw new InvalidArgumentException("Ungültiger Dateiname «{$name}» (klein, ohne Pfad).");
        }
        if (isset($this->files[$name])) {
            throw new InvalidArgumentException("Datei «{$name}» doppelt.");
        }
        $this->files[$name] = ['content' => $content, 'description' => $description];

        return $this;
    }

    /** @param  list<string>  $values */
    public static function csvLine(array $values): string
    {
        return implode(';', array_map(function (string $value): string {
            // Formeln in Excel verhindern (CSV-Injection)
            if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $value = "'".$value;
            }

            return '"'.str_replace('"', '""', $value).'"';
        }, $values));
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'ja' : 'nein',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d\TH:i:sP'),
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }
}
