<?php

namespace EduKSX\Core\Tests\Feature\Archive;

use EduKSX\Core\Archive\ArchiveOffer;
use EduKSX\Core\Archive\ArchiveOfferChanged;
use EduKSX\Core\Archive\ArchiveOffers;
use EduKSX\Core\Archive\ArchivePackage;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/** «Anbieten, dann löschen» (DB-Standard B3, DB-E20; KONZEPT-DATENSCHUTZ-ZH §5; #62). */
final class ArchiveOffersTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    /** @var list<string> */
    private array $deleted = [];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/archive');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->deleted = [];
        ArchiveOffers::deleteUsing('protocols', function (array $ids, ArchiveOffer $offer): void {
            array_push($this->deleted, ...$ids);
        });
    }

    protected function tearDown(): void
    {
        ArchiveOffers::deleteUsing('protocols', null);
        parent::tearDown();
    }

    private function package(): ArchivePackage
    {
        return (new ArchivePackage)
            ->addPdf('protokoll-2020-01.pdf', "%PDF-1.7\n% PDF/A-Testinhalt\n", 'Protokoll Januar 2020')
            ->addCsv('protokolle.csv', ['id' => 'ID', 'title' => 'Titel', 'held_on' => 'Sitzungsdatum'], [
                ['id' => 'p1', 'title' => 'Schulkonferenz; Januar', 'held_on' => '2020-01-15'],
                ['id' => 'p2', 'title' => '=SUMME(A1)', 'held_on' => '2020-02-12'],
            ], 'Metadaten der Protokolle');
    }

    public function test_offer_writes_package_with_index_and_checksums(): void
    {
        Event::fake([ArchiveOfferChanged::class]);
        $offers = app(ArchiveOffers::class);

        $offer = $offers->offer('protocols', 'protocol', ['p1', 'p2', 'p1'], $this->package(), '0190a000-0000-7000-8000-000000000001');

        $this->assertSame(['p1', 'p2'], $offer->fresh()->subject_ids);
        $this->assertSame('offered', $offer->status);
        $this->assertSame(2, $offer->file_count);
        $files = $offers->files($offer);
        sort($files);
        $this->assertSame([
            $offer->package_path.'/protokoll-2020-01.pdf',
            $offer->package_path.'/protokolle.csv',
            $offer->package_path.'/pruefsummen.sha256',
            $offer->package_path.'/verzeichnis.csv',
        ], $files);
        $this->assertTrue($offers->verify($offer));

        $csv = (string) Storage::disk('local')->get($offer->package_path.'/protokolle.csv');
        $this->assertStringStartsWith("\u{FEFF}\"ID\";\"Titel\";\"Sitzungsdatum\"\r\n", $csv);
        $this->assertStringContainsString('"Schulkonferenz; Januar"', $csv);
        $this->assertStringContainsString("\"'=SUMME(A1)\"", $csv, 'Formel entschärft');
        $this->assertStringContainsString('Protokoll Januar 2020', (string) Storage::disk('local')->get($offer->package_path.'/verzeichnis.csv'));

        Storage::disk('local')->put($offer->package_path.'/protokolle.csv', 'verändert');
        $this->assertFalse($offers->verify($offer));
        Event::assertDispatched(ArchiveOfferChanged::class, fn ($e) => $e->kind === 'offered');
        $this->assertSame([], $this->deleted, 'Anbieten löscht nichts');
    }

    public function test_decision_deletes_records_and_package(): void
    {
        Event::fake([ArchiveOfferChanged::class]);
        $offers = app(ArchiveOffers::class);
        $offer = $offers->offer('protocols', 'protocol', ['p1', 'p2'], $this->package());
        $path = $offer->package_path;

        $decided = $offers->decide($offer, 'taken_over', 'user-7', 'Übernommen vom Gemeindearchiv');

        $this->assertSame(['p1', 'p2'], $this->deleted);
        $this->assertSame('taken_over', $decided->status);
        $this->assertNotNull($decided->deleted_records_at);
        $this->assertNull($decided->package_path);
        $this->assertFalse(Storage::disk('local')->exists($path.'/protokolle.csv'));
        $this->assertSame('archive.taken_over', DB::table('security_events')->orderByDesc('id')->value('action'));
        $this->assertTrue(SecurityLog::verify()['valid']);
        Event::assertDispatched(ArchiveOfferChanged::class, fn ($e) => $e->kind === 'deleted');

        $this->expectException(RuntimeException::class);
        $offers->decide($offer, 'not_archival', 'user-7');
    }

    public function test_failing_deletion_keeps_offer_open(): void
    {
        $offers = app(ArchiveOffers::class);
        $offer = $offers->offer('protocols', 'protocol', ['p1'], $this->package());
        ArchiveOffers::deleteUsing('protocols', fn () => throw new RuntimeException('Löschung fehlgeschlagen'));

        try {
            $offers->decide($offer, 'not_archival', 'user-7');
            $this->fail('Fehler erwartet');
        } catch (RuntimeException $e) {
            $this->assertSame('Löschung fehlgeschlagen', $e->getMessage());
        }
        $this->assertSame('offered', $offer->fresh()->status);
        $this->assertTrue($offers->verify($offer->fresh()), 'Paket bleibt');
    }

    public function test_reminds_but_never_deletes(): void
    {
        Event::fake([ArchiveOfferChanged::class]);
        $offers = app(ArchiveOffers::class);
        Carbon::setTestNow('2026-01-01 08:00:00');
        $offer = $offers->offer('protocols', 'protocol', ['p1'], $this->package());

        Carbon::setTestNow('2026-03-31 08:00:00');
        $this->assertSame(0, $offers->remindDue());
        Carbon::setTestNow('2026-04-02 08:00:00');
        $this->assertSame(1, $offers->remindDue());
        $this->assertSame(0, $offers->remindDue(), 'nicht sofort erneut');
        Carbon::setTestNow('2026-07-02 08:00:00');
        $this->artisan('eduksx:archivangebote')->expectsOutputToContain('1 Archivangebot(e) erinnert.')->assertSuccessful();
        Carbon::setTestNow();

        $this->assertSame(2, $offer->fresh()->reminder_count);
        $this->assertSame('offered', $offer->fresh()->status);
        $this->assertSame([], $this->deleted);
        Event::assertDispatchedTimes(ArchiveOfferChanged::class, 3);
    }

    public function test_pending_ids_are_not_offered_twice(): void
    {
        $offers = app(ArchiveOffers::class);
        $offers->offer('protocols', 'protocol', ['p1', 'p2'], $this->package(), '0190a000-0000-7000-8000-00000000000a');
        $offers->offer('protocols', 'protocol', ['p3'], $this->package(), '0190a000-0000-7000-8000-00000000000b');

        $this->assertSame(['p1', 'p2', 'p3'], $offers->pendingIds('protocols'));
        $this->assertSame(['p3'], $offers->pendingIds('protocols', '0190a000-0000-7000-8000-00000000000b'));
        $this->assertSame([], $offers->pendingIds('minutes'));
    }

    public function test_rules_for_offer_and_package(): void
    {
        $offers = app(ArchiveOffers::class);
        foreach ([
            fn () => $offers->offer('unknown', 'x', ['1'], $this->package()),
            fn () => $offers->offer('protocols', 'x', [], $this->package()),
            fn () => $offers->offer('protocols', 'x', ['1'], new ArchivePackage),
            fn () => (new ArchivePackage)->addPdf('a.pdf', 'kein pdf'),
            fn () => (new ArchivePackage)->addCsv('../a.csv', [], []),
            fn () => (new ArchivePackage)->addCsv('verzeichnis.csv', [], []),
            fn () => $offers->decide(new ArchiveOffer(['kind' => 'protocols']), 'deleted', 'u'),
        ] as $i => $step) {
            try {
                $step();
                $this->fail("Schritt {$i} hätte scheitern müssen.");
            } catch (InvalidArgumentException|RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_table_conforms_to_standard(): void
    {
        config(['eduksx.manifest.standards.db' => '1.5']);
        $this->assertSame([], TableKinds::problems('archive_offers'));
        foreach (Schema::getColumnListing('archive_offers') as $column) {
            $this->assertTrue(DataClasses::has('archive_offers', $column), $column);
        }
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('archive_offers')->insert([
            'id' => '0190a000-0000-7000-8000-0000000000aa', 'kind' => 'protocols', 'subject_type' => 'x', 'subject_ids' => '[]',
            'status' => 'taken_over', 'package_checksum' => str_repeat('a', 64), 'file_count' => 1, 'offered_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
