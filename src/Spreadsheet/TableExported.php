<?php

namespace EduKSX\Core\Spreadsheet;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine Tabelle wurde als Datei ausgeliefert (#96). Trägt nur Format, Dateiname und Zahl der Zeilen, nie Inhalte; das
 * Modul hört darauf und protokolliert den Export mit eigenem Kontext (wer, welche Daten).
 *
 * @experimental
 */
final class TableExported
{
    use Dispatchable;

    public function __construct(
        public readonly string $format,
        public readonly string $filename,
        public readonly int $rows,
    ) {}
}
