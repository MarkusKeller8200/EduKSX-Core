<?php

namespace EduKSX\Core\Spreadsheet;

use SimpleXMLElement;
use ZipArchive;

/**
 * Liest die erste Tabelle einer XLSX- oder CSV-Datei als Zeilen mit Spaltennamen.
 *
 * Ohne Zusatzpaket (XLSX = ZIP mit XML). Nur Texte und Zahlen, keine Formeln,
 * keine Formatierung. Gelesen wird nur, was der Aufrufer per $columns verlangt –
 * alle anderen Spalten werden verworfen und nirgends gespeichert (#96, aus dem Glossary).
 *
 * Grenzen: höchstens {@see MAX_ROWS} Zeilen (oder `$maxRows`), CSV höchstens {@see MAX_UNPACKED_BYTES}, bei .xlsx
 * entpackt je Eintrag und gesamt dasselbe und höchstens {@see MAX_ZIP_ENTRIES} Einträge. Excel liest das erste Blatt
 * der Mappe. Fehler kommen als {@see SpreadsheetException} mit festem Text.
 *
 *     ['header' => $header, 'rows' => $rows] = SpreadsheetReader::read($file->getRealPath(), $file->getClientOriginalName(), ['Name', 'Kürzel']);
 *
 * @experimental
 */
final class SpreadsheetReader
{
    public const MAX_ROWS = 5000;

    /** Grenzen: Grösse einer CSV, Inhalt einer .xlsx (ZIP) entpackt je Datei und gesamt, Anzahl Einträge. */
    public const MAX_UNPACKED_BYTES = 50 * 1024 * 1024;

    public const MAX_ZIP_ENTRIES = 1000;

    /** Höchste Spalte wie in Excel (XFD = 16 384), schützt vor riesigen Zeilen aus gefälschten Zellbezügen. */
    public const MAX_COLUMNS = 16384;

    /**
     * @param  list<string>  $columns  Spaltennamen, die zurückgegeben werden (Whitelist); `header` nennt davon die, die
     *                                 in der Datei vorkommen, in der Reihenfolge der Datei
     * @param  int  $maxRows  höchstens so viele Datenzeilen, sonst Fehler
     * @return array{header: list<string>, rows: list<array<string, string>>}
     */
    public static function read(string $path, string $originalName, array $columns, int $maxRows = self::MAX_ROWS): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $table = match ($extension) {
            'xlsx' => self::xlsx($path),
            'csv', 'txt' => self::csv($path),
            default => throw new SpreadsheetException('Nur Excel (.xlsx) oder CSV-Dateien.'),
        };

        if ($table === []) {
            throw new SpreadsheetException('Die Datei enthält keine Tabelle.');
        }

        $header = array_map(fn (string $h): string => trim($h), array_shift($table));
        $wanted = array_flip($columns);
        $index = [];
        foreach ($header as $i => $name) {
            if (isset($wanted[$name])) {
                $index[$name] = $i;
            }
        }

        $rows = [];
        foreach ($table as $line) {
            if (count($rows) >= $maxRows) {
                throw new SpreadsheetException('Mehr als '.$maxRows.' Zeilen – bitte aufteilen.');
            }
            $row = [];
            foreach ($index as $name => $i) {
                $row[$name] = trim($line[$i] ?? '');
            }
            if (implode('', $row) !== '') {
                $rows[] = $row;
            }
        }

        return ['header' => array_keys($index), 'rows' => $rows];
    }

    /**
     * @return list<list<string>>
     */
    private static function csv(string $path): array
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new SpreadsheetException('Die Datei konnte nicht gelesen werden.');
        }
        if ($size > self::MAX_UNPACKED_BYTES) {
            throw new SpreadsheetException('Die Datei ist zu gross (höchstens 50 MB).');
        }
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $counts = [';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ','), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delimiter = (string) array_key_first($counts);

        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new SpreadsheetException('CSV konnte nicht gelesen werden.');
        }
        fwrite($stream, $content);
        rewind($stream);

        $table = [];
        while (($line = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $table[] = array_map(fn ($v): string => (string) $v, $line);
        }
        fclose($stream);

        return $table;
    }

    /**
     * @return list<list<string>>
     */
    private static function xlsx(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new SpreadsheetException('PHP-Erweiterung «zip» fehlt – Excel-Dateien können nicht gelesen werden.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new SpreadsheetException('Die Excel-Datei ist beschädigt oder keine .xlsx-Datei.');
        }

        try {
            self::checkLimits($zip);
            $shared = self::sharedStrings($zip);
            $sheetXml = self::entry($zip, self::firstSheetPath($zip));
            if ($sheetXml === false) {
                throw new SpreadsheetException('Keine Tabelle in der Excel-Datei gefunden.');
            }

            $sheet = self::xml($sheetXml);
            $table = [];
            foreach ($sheet->sheetData->row ?? [] as $row) {
                $cells = [];
                $next = 0;
                foreach ($row->c as $cell) {
                    $col = isset($cell['r']) ? self::columnIndex((string) $cell['r']) : $next;
                    if ($col >= self::MAX_COLUMNS) {
                        throw new SpreadsheetException('Die Excel-Datei hat zu viele Spalten.');
                    }
                    $cells[$col] = self::cellValue($cell, $shared);
                    $next = $col + 1;
                }
                if ($cells === []) {
                    continue;
                }
                $line = array_fill(0, max(array_keys($cells)) + 1, '');
                foreach ($cells as $col => $value) {
                    $line[$col] = $value;
                }
                $table[] = array_values($line);
            }

            return $table;
        } finally {
            $zip->close();
        }
    }

    /** Stark komprimierte oder ungewöhnlich aufgebaute Dateien abweisen, bevor etwas entpackt wird. */
    private static function checkLimits(ZipArchive $zip): void
    {
        $tooLarge = new SpreadsheetException('Die Excel-Datei ist zu gross oder ungewöhnlich aufgebaut (entpackt höchstens 50 MB).');
        if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
            throw $tooLarge;
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $size = is_array($stat) ? (int) $stat['size'] : 0;
            $total += $size;
            if ($size > self::MAX_UNPACKED_BYTES || $total > self::MAX_UNPACKED_BYTES) {
                throw $tooLarge;
            }
        }
    }

    /** Eintrag lesen, höchstens bis zur Grenze – auch wenn die Grössenangabe im Archiv nicht stimmt. */
    private static function entry(ZipArchive $zip, string $name): string|false
    {
        $data = $zip->getFromName($name, self::MAX_UNPACKED_BYTES + 1);
        if (is_string($data) && strlen($data) > self::MAX_UNPACKED_BYTES) {
            throw new SpreadsheetException('Die Excel-Datei ist zu gross oder ungewöhnlich aufgebaut (entpackt höchstens 50 MB).');
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = self::entry($zip, 'xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $strings = [];
        foreach (self::xml($xml)->si as $item) {
            if (isset($item->t)) {
                $strings[] = (string) $item->t;

                continue;
            }
            $text = '';
            foreach ($item->r as $run) {
                $text .= (string) $run->t;
            }
            $strings[] = $text;
        }

        return $strings;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = self::entry($zip, 'xl/workbook.xml');
        $rels = self::entry($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook === false || $rels === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $first = self::xml($workbook)->sheets->sheet[0] ?? null;
        $relId = $first?->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? null;

        foreach (self::xml($rels)->Relationship as $rel) {
            if ((string) $rel['Id'] === (string) $relId) {
                $target = ltrim((string) $rel['Target'], '/');

                return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * @param  list<string>  $shared
     */
    private static function cellValue(SimpleXMLElement $cell, array $shared): string
    {
        $type = (string) ($cell['t'] ?? 'n');

        return match ($type) {
            's' => $shared[(int) $cell->v] ?? '',
            'inlineStr' => (string) ($cell->is->t ?? ''),
            'b' => ((string) $cell->v) === '1' ? 'ja' : 'nein',
            default => (string) ($cell->v ?? ''),
        };
    }

    private static function columnIndex(string $reference): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($reference)) ?? '';
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    private static function xml(string $content): SimpleXMLElement
    {
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($xml === false) {
            throw new SpreadsheetException('Die Excel-Datei konnte nicht gelesen werden.');
        }

        return $xml;
    }
}
