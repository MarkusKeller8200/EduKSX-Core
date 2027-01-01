<?php

namespace EduKSX\Core\Spreadsheet;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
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
 * entpackt je Eintrag und gesamt dasselbe, höchstens {@see MAX_ZIP_ENTRIES} Einträge, {@see MAX_RATIO} als Packverhältnis und
 * {@see MAX_TEXT_BYTES} Text. {@see read()} liest das erste Blatt der Mappe und liefert Datumszellen als Zahl; {@see table()} liefert Datum,
 * Zeilennummern und ein wählbares sichtbares Blatt (#571). Fehler kommen als {@see SpreadsheetException} mit festem Text.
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

    /** Text aller gelesenen Zellen zusammen (#571): Geteilte Texte vervielfachen sich erst beim Lesen. */
    public const MAX_TEXT_BYTES = 50 * 1024 * 1024;

    /** Höchstes Verhältnis entpackt zu gepackt je Eintrag (#571); gilt für Einträge ab 1 MB, kleine packen oft besser. */
    public const MAX_RATIO = 500;

    private const RATIO_FROM = 1024 * 1024;

    /** Letzte Zeile eines Blatts in Excel. */
    private const MAX_LINE = 1048576;

    /**
     * @param  list<string>  $columns  Spaltennamen, die zurückgegeben werden (Whitelist); `header` nennt davon die, die
     *                                 in der Datei vorkommen, in der Reihenfolge der Datei
     * @param  int  $maxRows  höchstens so viele Datenzeilen, sonst Fehler
     * @return array{header: list<string>, rows: list<array<string, string>>}
     */
    public static function read(string $path, string $originalName, array $columns, int $maxRows = self::MAX_ROWS): array
    {
        ['header' => $header, 'rows' => $rows] = self::parse($path, $originalName, $columns, $maxRows, null, false);

        return ['header' => $header, 'rows' => $rows];
    }

    /**
     * Wie {@see read()}, für Importe mit Fehlerliste (#571): `lines` nennt zu jeder Zeile ihre Nummer in der Datei, wie Excel sie anzeigt.
     * Datumszellen kommen als `2026-08-17`, mit Uhrzeit als `2026-08-17 07:30`, reine Uhrzeiten als `07:30`. Gelesen wird das erste
     * sichtbare Blatt oder jenes mit dem Namen `$sheet`; ausgeblendete Blätter nie. Die Namen liefert {@see sheets()}.
     *
     *     $table = SpreadsheetReader::table($pfad, $originalname, ['Name', 'Geburtsdatum'], sheet: 'Klassenliste');
     *     foreach ($table['rows'] as $i => $row) { … "Zeile {$table['lines'][$i]}: …" }
     *
     * @param  list<string>  $columns
     * @param  string|null  $sheet  Name des Blatts; bei CSV ohne Wirkung
     * @return array{header: list<string>, rows: list<array<string, string>>, lines: list<int>, sheet: string|null}
     */
    public static function table(string $path, string $originalName, array $columns, int $maxRows = self::MAX_ROWS, ?string $sheet = null): array
    {
        return self::parse($path, $originalName, $columns, $maxRows, $sheet, true);
    }

    /**
     * Namen der sichtbaren Blätter einer .xlsx in der Reihenfolge der Mappe (#571); bei CSV leer.
     *
     * @return list<string>
     */
    public static function sheets(string $path, string $originalName): array
    {
        if (self::extension($originalName) !== 'xlsx') {
            return [];
        }

        return self::open($path, fn (ZipArchive $zip): array => array_map(fn (array $s): string => (string) $s['name'], array_values(array_filter(self::workbook($zip)['sheets'], fn (array $s): bool => $s['visible']))));
    }

    /**
     * @param  list<string>  $columns
     * @return array{header: list<string>, rows: list<array<string, string>>, lines: list<int>, sheet: string|null}
     */
    private static function parse(string $path, string $originalName, array $columns, int $maxRows, ?string $sheet, bool $extended): array
    {
        $name = null;
        if (self::extension($originalName) === 'xlsx') {
            [$table, $name] = self::open($path, fn (ZipArchive $zip): array => self::xlsx($zip, $sheet, $extended));
        } else {
            $table = self::csv($path);
        }
        if ($table === []) {
            throw new SpreadsheetException('Die Datei enthält keine Tabelle.');
        }

        $header = array_map(fn (string $h): string => trim($h), $table[array_key_first($table)]);
        unset($table[array_key_first($table)]);
        $wanted = array_flip($columns);
        $index = [];
        foreach ($header as $i => $title) {
            if (isset($wanted[$title])) {
                $index[$title] = $i;
            }
        }

        $rows = $lines = [];
        foreach ($table as $number => $line) {
            if (count($rows) >= $maxRows) {
                throw new SpreadsheetException('Mehr als '.$maxRows.' Zeilen – bitte aufteilen.');
            }
            $row = [];
            foreach ($index as $title => $i) {
                $row[$title] = trim($line[$i] ?? '');
            }
            if (implode('', $row) !== '') {
                $rows[] = $row;
                $lines[] = $number;
            }
        }

        return ['header' => array_keys($index), 'rows' => $rows, 'lines' => $lines, 'sheet' => $name];
    }

    private static function extension(string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        return in_array($extension, ['xlsx', 'csv', 'txt'], true) ? $extension : throw new SpreadsheetException('Nur Excel (.xlsx) oder CSV-Dateien.');
    }

    /**
     * @return array<int, array<int, string>> Nummer der Zeile → Zellen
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
        $number = 0;
        while (($line = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $table[++$number] = array_map(fn ($v): string => (string) $v, $line);
        }
        fclose($stream);

        return $table;
    }

    /**
     * @template T
     *
     * @param  Closure(ZipArchive): T  $read
     * @return T
     */
    private static function open(string $path, Closure $read): mixed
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

            return $read($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  bool  $extended  sichtbares Blatt wählen und Datumszellen als Datum liefern (#571)
     * @return array{array<int, array<int, string>>, string|null} Nummer der Zeile → Spalte → Text, dazu der Name des Blatts
     */
    private static function xlsx(ZipArchive $zip, ?string $wanted, bool $extended): array
    {
        ['sheets' => $sheets, 'date1904' => $date1904] = self::workbook($zip);
        if ($extended) {
            $sheets = array_values(array_filter($sheets, fn (array $s): bool => $s['visible'] && ($wanted === null || $s['name'] === $wanted)));
            if ($sheets === []) {
                throw new SpreadsheetException($wanted === null ? 'Die Excel-Datei hat kein sichtbares Tabellenblatt.' : 'Das gewählte Tabellenblatt gibt es in der Excel-Datei nicht, oder es ist ausgeblendet.');
            }
        }
        $shared = self::sharedStrings($zip);
        $dates = $extended ? self::dateStyles($zip) : [];
        $sheetXml = self::entry($zip, $sheets[0]['path']);
        if ($sheetXml === false) {
            throw new SpreadsheetException('Keine Tabelle in der Excel-Datei gefunden.');
        }

        $table = [];
        $number = $text = 0;
        foreach (self::xml($sheetXml)->sheetData->row ?? [] as $row) {
            // Zeilennummer aus der Datei; eine fehlende oder rückwärts laufende Angabe zählt einfach weiter
            $number = max($number + 1, min(self::MAX_LINE, (int) ($row['r'] ?? 0)));
            $cells = [];
            $next = 0;
            foreach ($row->c as $cell) {
                $col = isset($cell['r']) ? self::columnIndex((string) $cell['r']) : $next;
                if ($col >= self::MAX_COLUMNS) {
                    throw new SpreadsheetException('Die Excel-Datei hat zu viele Spalten.');
                }
                $value = self::cellValue($cell, $shared);
                if (isset($dates[(int) ($cell['s'] ?? 0)]) && in_array((string) ($cell['t'] ?? 'n'), ['n', 'd'], true)) {
                    $value = self::date($value, $date1904);
                }
                // Ein geteilter Text steht einmal in der Datei und beliebig oft im Blatt: Was gelesen wird, hat eine eigene Grenze
                $text += strlen($value);
                if ($text > self::MAX_TEXT_BYTES) {
                    throw new SpreadsheetException('Die Excel-Datei enthält zu viel Text (höchstens 50 MB).');
                }
                $cells[$col] = $value;
                $next = $col + 1;
            }
            if ($cells !== []) {
                $table[$number] = $cells;
            }
        }

        return [$table, $sheets[0]['name']];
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
            $packed = is_array($stat) ? max(1, (int) $stat['comp_size']) : 1;
            if ($size > self::MAX_UNPACKED_BYTES || $total > self::MAX_UNPACKED_BYTES || ($size > self::RATIO_FROM && $size > $packed * self::MAX_RATIO)) {
                throw $tooLarge;
            }
        }
    }

    /** Eintrag lesen, höchstens bis zur Grenze – auch wenn die Grössenangabe im Archiv nicht stimmt. */
    private static function entry(ZipArchive $zip, string $name): string|false
    {
        // Nur so viel Speicher belegen, wie der Eintrag angibt: PHP reserviert sonst für jeden Eintrag die ganze Grenze
        $stat = $zip->statName($name);
        $size = is_array($stat) ? min((int) $stat['size'], self::MAX_UNPACKED_BYTES) : 0;
        $data = $zip->getFromName($name, $size + 1);
        if (is_string($data) && strlen($data) > $size) {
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

    /**
     * Blätter der Mappe in ihrer Reihenfolge; ohne lesbares Verzeichnis das übliche erste Blatt.
     *
     * @return array{sheets: non-empty-list<array{name: string|null, visible: bool, path: string}>, date1904: bool}
     */
    private static function workbook(ZipArchive $zip): array
    {
        $fallback = ['name' => null, 'visible' => true, 'path' => 'xl/worksheets/sheet1.xml'];
        $workbook = self::entry($zip, 'xl/workbook.xml');
        $rels = self::entry($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook === false || $rels === false) {
            return ['sheets' => [$fallback], 'date1904' => false];
        }

        $paths = [];
        foreach (self::xml($rels)->Relationship as $rel) {
            $target = ltrim((string) $rel['Target'], '/');
            $paths[(string) $rel['Id']] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }
        $book = self::xml($workbook);
        $sheets = [];
        foreach ($book->sheets->sheet ?? [] as $sheet) {
            $id = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            $sheets[] = [
                'name' => (string) $sheet['name'],
                'visible' => in_array((string) ($sheet['state'] ?? 'visible'), ['', 'visible'], true),
                'path' => $paths[$id] ?? $fallback['path'],
            ];
        }

        return ['sheets' => $sheets === [] ? [$fallback] : $sheets, 'date1904' => in_array((string) ($book->workbookPr['date1904'] ?? ''), ['1', 'true'], true)];
    }

    /**
     * Zellformate, die ein Datum oder eine Uhrzeit anzeigen: eingebaute Nummern nach ECMA-376 §18.8.30 oder ein eigenes Format mit
     * Tag, Monat, Jahr, Stunde oder Sekunde. Dauern (`[h]:mm`) bleiben Zahlen.
     *
     * @return array<int, true>
     */
    private static function dateStyles(ZipArchive $zip): array
    {
        $xml = self::entry($zip, 'xl/styles.xml');
        if ($xml === false) {
            return [];
        }
        $styles = self::xml($xml);
        $custom = [];
        foreach ($styles->numFmts->numFmt ?? [] as $format) {
            $code = explode(';', (string) $format['formatCode'])[0];
            // Text in Anführungszeichen, einzelne Zeichen nach \, _ und * sowie Farben und Gebietsangaben zählen nicht
            $plain = (string) preg_replace('/"[^"]*"|[\\\\_*].|\[(?!h+\]|m+\]|s+\])[^\]]*\]/iu', '', $code);
            $custom[(int) $format['numFmtId']] = strcasecmp($plain, 'General') !== 0 && strcasecmp($plain, 'Standard') !== 0
                && preg_match('/[dmyhs]/i', $plain) === 1 && preg_match('/\[[hms]+\]/i', $plain) !== 1;
        }
        $dates = [];
        $index = 0;
        foreach ($styles->cellXfs->xf ?? [] as $xf) {
            $id = (int) ($xf['numFmtId'] ?? 0);
            $builtIn = ($id >= 14 && $id <= 22) || ($id >= 27 && $id <= 36) || $id === 45 || $id === 47 || ($id >= 50 && $id <= 58);
            if ($custom[$id] ?? $builtIn) {
                $dates[$index] = true;
            }
            $index++;
        }

        return $dates;
    }

    /** Zahl einer Datumszelle als Datum; was keines ergibt, bleibt, wie es in der Datei steht. */
    private static function date(string $value, bool $date1904): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:T(\d{2}:\d{2})\S*)?$/', $value, $m) === 1) {   // t="d": ISO 8601
            return $m[1].(($m[2] ?? '00:00') === '00:00' ? '' : ' '.$m[2]);
        }
        if (! is_numeric($value)) {
            return $value;
        }
        $seconds = (float) $value * 86400;
        if ($seconds < 0 || $seconds >= 2958466 * 86400) {
            return $value;
        }
        $seconds = (int) round($seconds);
        $days = intdiv($seconds, 86400);
        $time = gmdate($seconds % 60 === 0 ? 'H:i' : 'H:i:s', $seconds % 86400);
        if ($days === 0 && ! $date1904) {
            return $time;
        }
        if ($date1904) {
            $days += 1462;
        } elseif ($days === 60) {
            return $value;   // 29.2.1900 gibt es nur in Excel
        }
        $date = (new DateTimeImmutable('1899-12-'.($days < 60 ? '31' : '30'), new DateTimeZone('UTC')))->modify("+{$days} days")->format('Y-m-d');

        return $time === '00:00' ? $date : $date.' '.$time;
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
