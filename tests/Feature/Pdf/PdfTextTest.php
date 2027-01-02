<?php

namespace EduKSX\Core\Tests\Feature\Pdf;

use EduKSX\Core\Pdf\PdfText;
use EduKSX\Core\Pdf\PdfUnreadable;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * PDF lesen (#650). Die Ablauftests laufen mit einem nachgestellten pdftotext, {@see test_echtes_programm()} mit dem echten, wo es
 * installiert ist.
 */
final class PdfTextTest extends TestCase
{
    private const FILES = __DIR__.'/../../Fixtures/pdf/';

    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/eduksx-pdf-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /** Nachgestelltes Programm mit diesem Ablauf. */
    private function program(string $script): void
    {
        File::put($this->directory.'/programm', "#!/bin/sh\n".$script."\n");
        chmod($this->directory.'/programm', 0755);
        config(['eduksx.pdf.pdftotext' => $this->directory.'/programm']);
    }

    /** @param  list<list<list<string>>>  $pages  Seiten, Zeilen, Wörter (bereits maskiert) */
    private function prints(array $pages, string $end = "</doc>\n</body>\n</html>\n"): void
    {
        $out = "<html><head><title>x</title></head>\n<body>\n<doc>\n";
        foreach ($pages as $lines) {
            $out .= "  <page width=\"595.000000\" height=\"842.000000\">\n";
            foreach ($lines as $i => $words) {
                $out .= "<flow>\n<block xMin=\"1\">\n<line xMin=\"1\">\n";
                foreach ($words as $j => $word) {
                    $out .= sprintf("<word xMin=\"%d.500000\" yMin=\"%d.000000\" xMax=\"%d.000000\" yMax=\"%d.000000\">%s</word>\n", $j * 50, $i * 20, $j * 50 + 40, $i * 20 + 10, $word);
                }
                $out .= "</line>\n</block>\n</flow>\n";
            }
            $out .= "  </page>\n";
        }
        File::put($this->directory.'/ausgabe', $out.$end);
        $this->program('cat "$(dirname "$0")/ausgabe"');
    }

    private function refused(string $file = 'normal.pdf'): string
    {
        try {
            PdfText::read(str_contains($file, '/') ? $file : self::FILES.$file);
        } catch (PdfUnreadable $e) {
            $this->assertNull($e->getPrevious());

            return $e->reason;
        }
        $this->fail('gelesen statt abgewiesen');
    }

    public function test_text_und_lage_der_woerter(): void
    {
        $this->prints([[['§', '1', 'Zweck', '&amp;', '&lt;/word&gt;'], ['Muster', "Schu\x01le"]], [['Seite', 'zwei']]]);
        $pdf = PdfText::read(self::FILES.'normal.pdf');
        $this->assertSame("§ 1 Zweck & </word>\n\nMuster Schule\n\nSeite zwei", $pdf->text());
        $this->assertSame([1, 2], array_map(fn ($page) => $page->number, $pdf->pages));
        $this->assertSame([595.0, 842.0], [$pdf->pages[0]->width, $pdf->pages[0]->height]);
        $this->assertCount(7, $pdf->pages[0]->words());
        $word = $pdf->pages[0]->lines()[1][1];
        $this->assertSame(['Schule', 50.5, 20.0, 90.0, 30.0], [$word->text, $word->left, $word->top, $word->right, $word->bottom]);
    }

    public function test_scan_wird_erkannt(): void
    {
        $full = [[str_repeat('a', 25)]];
        $little = [[str_repeat('a', 24), ' ']];
        $this->prints([$full, $little, $full]);
        $pdf = PdfText::read(self::FILES.'normal.pdf');
        $this->assertSame([2], $pdf->pagesWithoutText());
        $this->assertFalse($pdf->isScan());
        $this->prints([$full, []]);
        $this->assertFalse(PdfText::read(self::FILES.'normal.pdf')->isScan(), 'leere Rückseite');
        $this->prints([$full, [], []]);
        $this->assertTrue(PdfText::read(self::FILES.'normal.pdf')->isScan());
        $this->prints([[]]);
        $pdf = PdfText::read(self::FILES.'normal.pdf');
        $this->assertTrue($pdf->isScan());
        $this->assertSame('', $pdf->text());
        $this->assertSame([], $pdf->pages[0]->words());
    }

    /** Nie nur ein Teil des Textes: Jede Grenze führt zu einer festen Meldung. */
    public function test_grenzen(): void
    {
        $this->prints([[['a']], [['b']], [['c']]]);
        config(['eduksx.pdf.max_pages' => 3]);
        $this->assertCount(3, PdfText::read(self::FILES.'normal.pdf')->pages);
        config(['eduksx.pdf.max_pages' => 2]);
        $this->assertSame(PdfUnreadable::TOO_MANY_PAGES, $this->refused());
        config(['eduksx.pdf.max_pages' => 500, 'eduksx.pdf.max_output_bytes' => 100]);
        $this->assertSame(PdfUnreadable::TOO_MUCH_TEXT, $this->refused());
        config(['eduksx.pdf.max_output_bytes' => 100000, 'eduksx.pdf.max_bytes' => (int) filesize(self::FILES.'normal.pdf')]);
        $this->assertCount(3, PdfText::read(self::FILES.'normal.pdf')->pages);
        config(['eduksx.pdf.max_bytes' => (int) filesize(self::FILES.'normal.pdf') - 1]);
        $this->assertSame(PdfUnreadable::TOO_LARGE, $this->refused());
        config(['eduksx.pdf.max_bytes' => 100000, 'eduksx.pdf.seconds' => 1]);
        $this->program('exec sleep 20');
        $this->assertSame(PdfUnreadable::TIMEOUT, $this->refused());
    }

    /** Ein PDF innerhalb der Grenzen sprengt den Arbeitsspeicher nicht. */
    public function test_speicher_bei_viel_text(): void
    {
        $this->prints(array_fill(0, 400, array_fill(0, 40, array_fill(0, 10, 'Wort'))));
        $size = (int) filesize($this->directory.'/ausgabe');
        $this->assertGreaterThan(10_000_000, $size);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $pdf = PdfText::read(self::FILES.'normal.pdf');
        $this->assertLessThan(4 * $size, memory_get_peak_usage() - $before);
        $this->assertCount(400, $pdf->pages[399]->words());
    }

    /** Viele Meldungen des Programms bleiben weder im Speicher noch auf der Platte. */
    public function test_meldungen_des_programms_werden_verworfen(): void
    {
        $this->program('echo "Incorrect password" >&2; head -c 5000000 /dev/zero | tr "\\0" "x" >&2; exit 1');
        $this->assertSame(PdfUnreadable::LOCKED, $this->refused());
    }

    public function test_abgebrochene_ausgabe_gilt_nicht_als_gelesen(): void
    {
        $this->prints([[['Anfang']]], '');
        $this->assertSame(PdfUnreadable::DAMAGED, $this->refused());
        $this->prints([]);
        $this->assertSame(PdfUnreadable::DAMAGED, $this->refused());
    }

    public function test_fehler_des_programms(): void
    {
        foreach (['echo "Command Line Error: Incorrect password" >&2; exit 1' => PdfUnreadable::LOCKED, 'exit 3' => PdfUnreadable::LOCKED, 'echo geheim >&2; exit 1' => PdfUnreadable::DAMAGED, 'kill -XCPU $$' => PdfUnreadable::TIMEOUT, 'kill -SEGV $$' => PdfUnreadable::DAMAGED] as $script => $reason) {
            $this->program($script);
            $this->assertSame($reason, $this->refused(), $script);
        }
    }

    public function test_nur_dateien_die_ein_pdf_sind(): void
    {
        $this->prints([[['a']]]);
        File::put($this->directory.'/text.pdf', 'kein PDF');
        foreach ([$this->directory.'/text.pdf', $this->directory.'/fehlt.pdf', $this->directory, 'file://'.self::FILES.'normal.pdf', 'https://beispiel.example/a.pdf'] as $path) {
            $this->assertSame(PdfUnreadable::NOT_PDF, $this->refused($path), $path);
        }
    }

    /** Das Programm sieht keine Zugangsdaten, schreibt keine Dateien und hat eine Speichergrenze. */
    public function test_programm_laeuft_abgeschottet(): void
    {
        putenv('GEHEIM_TEST=abc');
        $_ENV['GEHEIM_TEST'] = 'abc';
        $this->program('test -z "$GEHEIM_TEST" || exit 3; test "$(ulimit -v)" = 65536 || exit 3; test "$(ulimit -f)" = 0 || exit 3; exit 1');
        config(['eduksx.pdf.memory_mb' => 64]);
        try {
            $this->assertSame(PdfUnreadable::DAMAGED, $this->refused());
        } finally {
            putenv('GEHEIM_TEST');
            unset($_ENV['GEHEIM_TEST']);
        }
    }

    public function test_ohne_programm_laeuft_das_modul_weiter(): void
    {
        $check = fn (): array => array_map(fn ($c): array => [$c->status, $c->name], SystemChecks::run());
        config(['eduksx.system.checks' => ['pdf'], 'eduksx.pdf.pdftotext' => $this->directory.'/fehlt']);
        $this->assertFalse(PdfText::available());
        $this->assertSame(PdfUnreadable::MISSING, $this->refused());
        $this->assertSame([], $check());
        config(['eduksx.pdf.enabled' => true]);
        $this->assertSame([['warning', 'PDF lesen']], $check());
        $this->program('exit 0');
        $this->assertSame([['ok', 'PDF lesen']], $check());
    }

    public function test_echtes_programm(): void
    {
        if (! PdfText::available()) {
            $this->markTestSkipped('pdftotext ist nicht installiert.');
        }
        $pdf = PdfText::read(self::FILES.'normal.pdf');
        $this->assertStringStartsWith("Reglement über die Schule\n\n§ 1 Zweck & <b>Ziel</b> der Muster-Schule", $pdf->text());
        $this->assertCount(2, $pdf->pages);
        $this->assertFalse($pdf->isScan());
        $this->assertEqualsWithDelta(72, $pdf->pages[0]->lines()[0][0]->left, 0.5);
        $this->assertTrue(PdfText::read(self::FILES.'scan.pdf')->isScan());
        $this->assertSame(PdfUnreadable::LOCKED, $this->refused('locked.pdf'));
        File::put($this->directory.'/kaputt.pdf', substr((string) File::get(self::FILES.'normal.pdf'), 0, 900));
        $this->assertSame(PdfUnreadable::DAMAGED, $this->refused($this->directory.'/kaputt.pdf'));
        config(['eduksx.pdf.max_pages' => 1]);
        $this->assertSame(PdfUnreadable::TOO_MANY_PAGES, $this->refused());
    }
}
