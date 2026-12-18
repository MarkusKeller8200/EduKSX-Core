<?php

namespace EduKSX\Core\Tests\Unit\Spreadsheet;

use EduKSX\Core\Spreadsheet\SpreadsheetException;
use EduKSX\Core\Spreadsheet\SpreadsheetReader;
use EduKSX\Core\Spreadsheet\SpreadsheetWriter;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Excel und CSV lesen und schreiben (#96). Nur erfundene Werte. */
final class SpreadsheetTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function file(string $content, string $suffix): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tab').$suffix;
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    public function test_csv_mit_bom_semikolon_und_formelschutz(): void
    {
        $csv = SpreadsheetWriter::csv(['Fach', 'Wert'], [['Mathematik', '=1+1'], ['Deutsch', 42], ['@Musik', null]]);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("Fach;Wert\n", $csv);
        $this->assertStringContainsString("Mathematik;'=1+1\n", $csv);
        $this->assertStringContainsString("Deutsch;42\n", $csv);
        $this->assertStringContainsString("'@Musik;\n", $csv);
    }

    public function test_safe(): void
    {
        foreach (['=A1', '+1', '-1', '@x', "\tx", "\rx"] as $value) {
            $this->assertSame("'".$value, SpreadsheetWriter::safe($value));
        }
        $this->assertSame('Text', SpreadsheetWriter::safe('Text'));
        $this->assertSame('', SpreadsheetWriter::safe(''));
    }

    public function test_csv_hin_und_zurueck_nur_verlangte_spalten(): void
    {
        $path = $this->file(SpreadsheetWriter::csv(['Name', 'Kürzel', 'Geheim'], [['Mathematik', 'MA', 'x'], ['', '', ''], ['Deutsch', 'DE', 'y']]), '.csv');

        $table = SpreadsheetReader::read($path, 'faecher.csv', ['Name', 'Kürzel']);

        $this->assertSame(['Name', 'Kürzel'], $table['header']);
        $this->assertSame([['Name' => 'Mathematik', 'Kürzel' => 'MA'], ['Name' => 'Deutsch', 'Kürzel' => 'DE']], $table['rows']);
    }

    public function test_csv_windows_1252_und_komma(): void
    {
        $path = $this->file(mb_convert_encoding("Name,Ort\nZürich,Höngg\n", 'Windows-1252', 'UTF-8'), '.csv');

        $this->assertSame([['Name' => 'Zürich', 'Ort' => 'Höngg']], SpreadsheetReader::read($path, 'x.CSV', ['Name', 'Ort'])['rows']);
    }

    public function test_xlsx_hin_und_zurueck(): void
    {
        $path = $this->file(SpreadsheetWriter::xlsx(['Name', 'Kürzel'], [['Mathe & Co <1>', 'MA'], ['Deutsch', 'DE']], 'Fächer'), '.xlsx');

        $table = SpreadsheetReader::read($path, 'faecher.xlsx', ['Name', 'Kürzel']);

        $this->assertSame([['Name' => 'Mathe & Co <1>', 'Kürzel' => 'MA'], ['Name' => 'Deutsch', 'Kürzel' => 'DE']], $table['rows']);
    }

    public function test_zeilenlimit(): void
    {
        $path = $this->file(SpreadsheetWriter::csv(['Name'], [['a'], ['b'], ['c']]), '.csv');

        $this->assertCount(3, SpreadsheetReader::read($path, 'x.csv', ['Name'], maxRows: 3)['rows']);
        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('Mehr als 2 Zeilen');
        SpreadsheetReader::read($path, 'x.csv', ['Name'], maxRows: 2);
    }

    public function test_falsche_endung_und_leere_datei(): void
    {
        $path = $this->file('', '.csv');
        try {
            SpreadsheetReader::read($path, 'x.pdf', ['Name']);
            $this->fail('Endung nicht abgewiesen');
        } catch (SpreadsheetException $e) {
            $this->assertSame('Nur Excel (.xlsx) oder CSV-Dateien.', $e->getMessage());
        }
        $this->expectExceptionMessage('keine Tabelle');
        SpreadsheetReader::read($path, 'x.csv', ['Name']);
    }

    public function test_beschaedigte_xlsx(): void
    {
        $path = $this->file('kein zip', '.xlsx');

        $this->expectException(SpreadsheetException::class);
        SpreadsheetReader::read($path, 'x.xlsx', ['Name']);
    }

    public function test_zu_viele_spalten(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="ZZZZZZZ1" t="inlineStr"><is><t>x</t></is></c></row></sheetData></worksheet>');
        $zip->close();

        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('zu viele Spalten');
        SpreadsheetReader::read($path, 'breit.xlsx', ['x']);
    }

    public function test_zip_bombe_wird_abgewiesen(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('0', SpreadsheetReader::MAX_UNPACKED_BYTES + 1024));
        $zip->close();
        $this->assertLessThan(1024 * 1024, (int) filesize($path));

        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('zu gross');
        SpreadsheetReader::read($path, 'bombe.xlsx', ['name']);
    }
}
