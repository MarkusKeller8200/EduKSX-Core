<?php

namespace EduKSX\Core\Tests\Feature\Spreadsheet;

use EduKSX\Core\Spreadsheet\Download;
use EduKSX\Core\Spreadsheet\TableExported;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

/** Tabelle herunterladen (#96): Kopfzeilen, Dateiname, Meldung ohne Inhalte. */
final class DownloadTest extends TestCase
{
    public function test_csv_mit_kopfzeilen_und_meldung(): void
    {
        Event::fake([TableExported::class]);

        $response = Download::table('csv', ['Fach'], [['Mathematik'], ['=1']], 'fächer export');

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="f-cher-export.csv"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString("'=1", (string) $response->getContent());
        Event::assertDispatched(TableExported::class, fn (TableExported $e): bool => $e->format === 'csv' && $e->filename === 'f-cher-export.csv' && $e->rows === 2);
    }

    public function test_xlsx(): void
    {
        Event::fake([TableExported::class]);

        $response = Download::table('xlsx', ['Fach'], [], 'leer');

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('PK', (string) $response->getContent());
        Event::assertDispatched(TableExported::class, fn (TableExported $e): bool => $e->rows === 0 && $e->filename === 'leer.xlsx');
    }

    public function test_unbekanntes_format(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Download::table('pdf', ['Fach'], [], 'x');
    }

    public function test_dateiname(): void
    {
        $this->assertSame('export', Download::filename('../'));
        $this->assertSame('export', Download::filename(''));
        $this->assertSame('a-b.csv', Download::filename("a\"\r\nb.csv"));
        $this->assertSame(100, strlen(Download::filename(str_repeat('a', 300))));
    }
}
