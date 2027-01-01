<?php

namespace EduKSX\Core\Spreadsheet;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tabelle als Datei herunterladen (#96): Excel (.xlsx) oder CSV mit `Cache-Control: private, no-store`, weil Exporte
 * angemeldete Inhalte enthalten können. Meldet jeden Export als {@see TableExported}.
 *
 * Der Inhalt liegt nur im Arbeitsspeicher, nie als Datei auf dem Server (#572).
 *
 * Der Dateiname wird auf Buchstaben, Ziffern, Punkt, Binde- und Unterstrich gekürzt. Er soll den Inhalt beschreiben
 * («klasse-export»), nie eine Person nennen; das prüft Core nicht, das Modul wählt ihn.
 *
 *     return Download::table('xlsx', ['Name', 'Kürzel'], $rows, 'faecher');
 *
 * @experimental
 */
final class Download
{
    public const FORMATS = ['xlsx', 'csv'];

    /**
     * @param  list<string>  $header
     * @param  iterable<array<int|string, string|int|float|null>>  $rows
     * @param  bool  $singleLine  nur CSV: Zeilenumbrüche in Feldern durch Leerzeichen ersetzen (#572)
     */
    public static function table(string $format, array $header, iterable $rows, string $name, string $sheet = 'Tabelle', bool $singleLine = false): Response
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("Unbekanntes Format «{$format}». Erlaubt: ".implode(', ', self::FORMATS));
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = array_values(array_map(fn ($v): string => (string) $v, $row));
        }
        $filename = self::filename($name).'.'.$format;

        $response = $format === 'csv'
            ? self::file(SpreadsheetWriter::csv($header, $list, $singleLine), 'text/csv; charset=UTF-8', $filename)
            : self::file(SpreadsheetWriter::xlsx($header, $list, $sheet), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $filename);

        TableExported::dispatch($format, $filename, count($list));

        return $response;
    }

    /**
     * Beliebigen Inhalt als Anhang ausliefern, nie zwischengespeichert. Meldet **kein** {@see TableExported}: Wer damit
     * Personendaten ausliefert, protokolliert den Export selbst.
     */
    public static function file(string $content, string $type, string $filename): Response
    {
        return new Response($content, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="'.self::filename($filename).'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',   // nginx legt grosse Antworten sonst in temporären Dateien ab
        ]);
    }

    /** Nur Buchstaben, Ziffern, Punkt, Binde- und Unterstrich; leer → «export». */
    public static function filename(string $name): string
    {
        $clean = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-.');

        return $clean === '' ? 'export' : mb_substr($clean, 0, 100);
    }
}
