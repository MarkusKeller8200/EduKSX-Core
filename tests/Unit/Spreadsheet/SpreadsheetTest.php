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

    /**
     * Mappe mit ausgeblendeter Anleitung und zwei sichtbaren Blättern, Datumsformaten und einer leeren Zeile.
     *
     * @param  array<string, string>  $extra  weitere oder ersetzte Einträge
     */
    private function book(array $extra = []): string
    {
        $path = $this->file('', '.xlsx');
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $sheet = fn (string $rows): string => "<worksheet {$main}><sheetData>{$rows}</sheetData></worksheet>";
        $text = fn (string $ref, string $t): string => "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>{$t}</t></is></c>";
        $entries = $extra + [
            'xl/workbook.xml' => "<workbook {$main} xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets>"
                .'<sheet name="Anleitung" sheetId="1" state="hidden" r:id="rId1"/><sheet name="Klasse" sheetId="2" r:id="rId2"/><sheet name="Orte" sheetId="3" r:id="rId3"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Target="worksheets/a.xml"/><Relationship Id="rId2" Target="worksheets/b.xml"/><Relationship Id="rId3" Target="/xl/worksheets/c.xml"/></Relationships>',
            'xl/styles.xml' => "<styleSheet {$main}><numFmts count=\"4\"><numFmt numFmtId=\"164\" formatCode=\"[$-807]dd\\.mm\\.yyyy;@\"/><numFmt numFmtId=\"165\" formatCode=\"0.00&quot; days&quot;\"/>"
                .'<numFmt numFmtId="166" formatCode="[h]:mm"/><numFmt numFmtId="167" formatCode="General"/></numFmts>'
                .'<cellXfs><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/><xf numFmtId="165"/><xf numFmtId="166"/><xf numFmtId="22"/><xf numFmtId="20"/><xf numFmtId="167"/></cellXfs></styleSheet>',
            'xl/worksheets/a.xml' => $sheet('<row r="1">'.$text('A1', 'Name').'</row>'),
            'xl/worksheets/b.xml' => $sheet('<row r="3">'.$text('A3', 'Name').$text('B3', 'Wert').'</row>'
                .'<row r="4">'.$text('A4', 'eingebaut').'<c r="B4" s="1"><v>45123</v></c></row>'
                .'<row r="5"><c r="A5"/></row>'
                .'<row r="7">'.$text('A7', 'eigenes').'<c r="B7" s="2"><v>45123</v></c></row>'
                .'<row r="8">'.$text('A8', 'Einheit').'<c r="B8" s="3"><v>45123</v></c></row>'
                .'<row r="9">'.$text('A9', 'Dauer').'<c r="B9" s="4"><v>1.5</v></c></row>'
                .'<row r="10">'.$text('A10', 'mit Zeit').'<c r="B10" s="5"><v>45123.3125</v></c></row>'
                .'<row r="11">'.$text('A11', 'Zeit').'<c r="B11" s="6"><v>0.3125</v></c></row>'
                .'<row r="12">'.$text('A12', 'Zahl').'<c r="B12" s="7"><v>45123</v></c></row>'
                .'<row r="13">'.$text('A13', 'ISO').'<c r="B13" s="1" t="d"><v>2023-07-16T00:00:00</v></c></row>'
                .'<row r="14">'.$text('A14', 'Januar 1900').'<c r="B14" s="1"><v>1</v></c></row>'
                .'<row r="15">'.$text('A15', 'zu gross').'<c r="B15" s="1"><v>9999999999</v></c></row>'),
            'xl/worksheets/c.xml' => $sheet('<row>'.$text('A1', 'Ort').'</row><row>'.$text('A2', 'Musterdorf').'</row>'),
        ];
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_datum_und_zeilennummern_wie_in_excel(): void
    {
        $table = SpreadsheetReader::table($this->book(), 'klasse.xlsx', ['Name', 'Wert']);

        $this->assertSame('Klasse', $table['sheet']);
        $this->assertSame([4, 7, 8, 9, 10, 11, 12, 13, 14, 15], $table['lines']);
        $this->assertSame([
            'eingebaut' => '2023-07-16', 'eigenes' => '2023-07-16', 'Einheit' => '45123', 'Dauer' => '1.5', 'mit Zeit' => '2023-07-16 07:30',
            'Zeit' => '07:30', 'Zahl' => '45123', 'ISO' => '2023-07-16', 'Januar 1900' => '1900-01-01', 'zu gross' => '9999999999',
        ], array_column($table['rows'], 'Wert', 'Name'));
    }

    public function test_datum_im_system_1904(): void
    {
        $book = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<workbookPr date1904="1"/><sheets><sheet name="Klasse" sheetId="2" r:id="rId2"/></sheets></workbook>';

        $table = SpreadsheetReader::table($this->book(['xl/workbook.xml' => $book]), 'klasse.xlsx', ['Wert']);

        $this->assertSame('2027-07-17', $table['rows'][0]['Wert']);
    }

    public function test_sichtbares_blatt_waehlen_ausgeblendetes_nie(): void
    {
        $path = $this->book();

        $this->assertSame(['Klasse', 'Orte'], SpreadsheetReader::sheets($path, 'klasse.xlsx'));
        $this->assertSame([], SpreadsheetReader::sheets($path, 'klasse.csv'));
        $table = SpreadsheetReader::table($path, 'klasse.xlsx', ['Ort'], sheet: 'Orte');
        $this->assertSame([['Ort' => 'Musterdorf']], $table['rows']);
        $this->assertSame([2], $table['lines']);
        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('ausgeblendet');
        SpreadsheetReader::table($path, 'klasse.xlsx', ['Name'], sheet: 'Anleitung');
    }

    public function test_read_bleibt_wie_bisher(): void
    {
        $this->assertSame(['header' => ['Name'], 'rows' => []], SpreadsheetReader::read($this->book(), 'klasse.xlsx', ['Name', 'Wert']));
    }

    public function test_zeilennummern_bei_csv(): void
    {
        $path = $this->file("Name\n\"a\nb\"\n\nc\n", '.csv');

        $table = SpreadsheetReader::table($path, 'x.csv', ['Name']);

        $this->assertSame([2, 4], $table['lines']);
        $this->assertNull($table['sheet']);
    }

    public function test_packverhaeltnis(): void
    {
        $path = $this->book(['xl/media/leer.bin' => str_repeat('0', 2 * 1024 * 1024)]);

        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('ungewöhnlich aufgebaut');
        SpreadsheetReader::read($path, 'x.xlsx', ['Name']);
    }

    public function test_geteilter_text_vervielfacht_sich_nicht_unbegrenzt(): void
    {
        $cells = str_repeat('<c t="s"><v>0</v></c>', 600);
        $path = $this->book([
            'xl/sharedStrings.xml' => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>'.str_repeat('a', 100000).'</t></si></sst>',
            'xl/worksheets/a.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row>'.$cells.'</row></sheetData></worksheet>',
        ]);

        $this->expectException(SpreadsheetException::class);
        $this->expectExceptionMessage('zu viel Text');
        SpreadsheetReader::read($path, 'x.xlsx', ['Name']);
    }

    public function test_zeilenumbruch_in_csv_wird_leerzeichen(): void
    {
        $csv = SpreadsheetWriter::csv(['Name', 'Notiz'], [['a', "eins\r\nzwei\ndrei"], ['b', "\n=1"]], singleLine: true);

        $this->assertStringContainsString('a;"eins zwei drei"', $csv);
        $this->assertStringContainsString("b;\"' =1\"", $csv);
        $this->assertSame(3, substr_count($csv, "\n"));
        $this->assertStringContainsString("\"eins\r\nzwei", SpreadsheetWriter::csv(['Notiz'], [["eins\r\nzwei"]]));
    }

    public function test_grosser_export_ohne_datei_auf_der_platte(): void
    {
        $dir = sys_get_temp_dir().'/core-tab-'.bin2hex(random_bytes(6));
        mkdir($dir);
        touch($dir, $before = time() - 1000);   // jede Datei darin, auch eine gleich wieder gelöschte, ändert diese Zeit
        $code = 'require "vendor/autoload.php"; $r = array_fill(0, 30000, [str_repeat("x", 100)]);'
            .'$c = EduKSX\\Core\\Spreadsheet\\SpreadsheetWriter::csv(["A"], $r); $x = EduKSX\\Core\\Spreadsheet\\SpreadsheetWriter::xlsx(["A"], $r);'
            .'echo strlen($c) > 3000000 && str_starts_with($x, "PK") ? "ok" : "nein";';
        $process = proc_open([PHP_BINARY, '-d', 'sys_temp_dir='.$dir, '-d', 'memory_limit=512M', '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        proc_close($process);
        clearstatcache();

        $this->assertSame('ok', $out);
        $this->assertSame($before, filemtime($dir), 'Im Ordner für temporäre Dateien ist etwas entstanden.');
        rmdir($dir);
    }
}
