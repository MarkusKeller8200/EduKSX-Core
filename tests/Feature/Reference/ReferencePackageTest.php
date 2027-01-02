<?php

namespace EduKSX\Core\Tests\Feature\Reference;

use EduKSX\Core\Reference\ReferenceLists;
use EduKSX\Core\Reference\ReferencePackage;
use EduKSX\Core\Reference\ReferencePackageInvalid;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Datenpaket der Referenzlisten (#676, DB-Standard E4a, KONZEPT-SELBSTHOSTING §4.2a). */
final class ReferencePackageTest extends TestCase
{
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-00000000c002';

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'referenz');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/reference');
    }

    public function test_erstes_einlesen_und_wiederholung(): void
    {
        $report = $this->import(self::package());

        $this->assertSame(['added' => ['1', '2'], 'changed' => [], 'ended' => [], 'suggestions' => 0, 'skipped' => false], $report['municipalities']);
        $this->assertSame(['CH', 'Schweiz', 'Schweiz'], array_values((array) DB::table('localities')->join('countries', 'countries.id', 'country_id')
            ->select('iso_code', 'countries.name', 'nationality_name')->first()));
        $this->assertSame(5, DB::table(ReferenceLists::RELEASES)->count());
        $release = DB::table(ReferenceLists::RELEASES)->where('list_key', 'municipalities')->sole();
        $this->assertSame(['Testquelle', 'Stand 1', '2027-01', '2027.01'], [$release->source, $release->version, substr((string) $release->published_on, 0, 7), $release->package_version]);

        $before = $this->contents();
        $this->travel(1)->days();
        $again = $this->import(self::package());

        $this->assertSame([[], [], []], [$again['municipalities']['added'], $again['municipalities']['changed'], $again['municipalities']['ended']]);
        $this->assertSame($before, $this->contents(), 'mehrfaches Einlesen ändert nichts, auch keinen Zeitpunkt');
    }

    /** Neu, geändert, aufgehoben mit Nachfolger, im Paket nicht mehr enthalten: nichts wird gelöscht. */
    public function test_fusion_und_bericht(): void
    {
        $this->import(self::package());
        $next = self::package('2027.02');
        $next['lists']['municipalities']['published_on'] = '2027-02-01';
        $next['lists']['municipalities']['entries'] = [
            ['code' => '1', 'name' => 'Altdorf', 'canton' => 'ZH', 'valid_until' => '2027-01-31', 'successor' => '3'],
            ['code' => '3', 'name' => 'Neudorf', 'canton' => 'ZH', 'valid_from' => '2027-02-01'],
        ];
        $next['lists']['languages']['entries'][0]['name'] = 'Deutsch (neu)';

        $report = $this->import($next);

        $this->assertSame([['3'], [], ['1', '2']], [$report['municipalities']['added'], $report['municipalities']['changed'], $report['municipalities']['ended']]);
        $this->assertSame(['de'], $report['languages']['changed']);
        $rows = DB::table('municipalities')->get()->keyBy('bfs_number');
        $this->assertCount(3, $rows);
        $this->assertSame((int) $rows['3']->id, (int) $rows['1']->successor_id);
        $this->assertStringStartsWith('2027-02-01', (string) $rows['2']->valid_until, 'fehlt im Paket: endet mit dem Datum der Quelle');
        $stored = json_decode((string) DB::table(ReferenceLists::RELEASES)->where('list_key', 'municipalities')->orderByDesc('id')->value('report'), true);
        $this->assertSame(['added' => ['3'], 'changed' => [], 'ended' => ['1', '2'], 'suggestions' => 0], $stored);
        $this->assertSame([], $this->import($next)['municipalities']['ended'], 'zweites Mal ohne Wirkung');
    }

    public function test_eigene_eintraege_und_aktivierung_bleiben(): void
    {
        $this->import(self::package());
        $country = DB::table('countries')->value('id');
        foreach ([self::ORG => 'x-a', self::OTHER_ORG => 'x-b'] as $org => $code) {
            DB::table('localities')->insert(['code' => $code, 'postal_code' => '8999', 'name' => 'Musterhausen', 'country_id' => $country,
                'entry_source' => 'own', 'organization_id' => $org, 'is_active' => true]);
        }
        DB::table(ReferenceLists::STATES)->insert(['organization_id' => self::ORG, 'list_key' => 'localities', 'entry_id' => 1, 'is_active' => false]);
        $own = fn (): array => [DB::table('localities')->where('entry_source', 'own')->orderBy('id')->get()->all(), DB::table(ReferenceLists::STATES)->get()->all()];
        $before = $own();
        $next = self::package('2027.02');
        $next['lists']['localities']['entries'][] = ['code' => 'P-8999', 'postal_code' => '8999', 'name' => 'musterhausen', 'country' => 'CH'];

        $report = $this->import($next);

        $this->assertEquals($before, $own());
        $this->assertSame(2, $report['localities']['suggestions']);
        // jede Organisation sieht nur ihre eigenen Vorschläge
        $suggestions = ReferenceLists::suggestions(self::ORG);
        $this->assertSame([['localities', 'x-a', 'P-8999']], array_map(fn (array $s): array => [$s['list'], $s['code'], $s['successor_code']], $suggestions));
        DB::table('localities')->where('id', $suggestions[0]['entry_id'])->update(['successor_id' => $suggestions[0]['successor_id']]);
        $this->assertSame([], ReferenceLists::suggestions(self::ORG));
    }

    public function test_fehler_mitten_im_einlesen_laesst_den_alten_stand(): void
    {
        $this->import(self::package());
        $before = $this->contents();
        $next = self::package('2027.02');
        $next['lists']['countries']['entries'][] = ['code' => 'LI', 'name' => 'Liechtenstein'];
        $next['lists']['localities']['entries'][] = ['code' => 'P-1', 'postal_code' => '1', 'name' => 'Nirgends', 'country' => 'XX'];

        try {
            $this->import($next);
            $this->fail('Erwartet: abgewiesen.');
        } catch (ReferencePackageInvalid $e) {
            $this->assertStringContainsString('«XX» fehlt in «countries»', $e->getMessage());
        }
        $this->assertSame($before, $this->contents());

        $next = self::package('2027.02');
        $next['lists']['municipalities']['entries'][0]['successor'] = '99';
        $this->expectException(ReferencePackageInvalid::class);
        $this->import($next);
    }

    /** Das Image bringt den Stand seines Baus mit: Ein älteres Paket dreht nichts zurück. */
    public function test_aelteres_paket_wird_uebergangen(): void
    {
        $this->import(self::package('2027.02'));
        $before = $this->contents();
        $old = self::package('2026.12');
        $old['lists']['languages']['entries'][0]['name'] = 'Alt';

        $this->assertTrue($this->import($old)['languages']['skipped']);
        $this->assertSame($before, $this->contents());
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function invalid(): array
    {
        $entry = fn (array $with): callable => function (array $p) use ($with): array {
            $p['lists']['languages']['entries'][] = $with;

            return $p;
        };

        return [
            'Format' => [fn (array $p): array => [...$p, 'format' => 'anders/1'], 'Unbekanntes Format'],
            'Version' => [fn (array $p): array => [...$p, 'version' => '2027.13'], 'Jahr.Monat'],
            'ohne Liste' => [fn (array $p): array => [...$p, 'lists' => []], 'keine Liste'],
            'unbekannte Liste' => [fn (array $p): array => [...$p, 'lists' => ['users' => []]], 'Unbekannte Liste: users'],
            'leere Liste' => [fn (array $p): array => [...$p, 'lists' => ['languages' => [...$p['lists']['languages'], 'entries' => []]]], 'Liste «languages»'],
            'Code eigener Einträge' => [$entry(['code' => 'x-eigen', 'name' => 'Eigen']), 'Eintrag 2'],
            'doppelter Code' => [$entry(['code' => 'de', 'name' => 'Deutsch']), 'Eintrag 2'],
            'ohne Name' => [$entry(['code' => 'fr']), 'Eintrag 2'],
            'falsches Datum' => [$entry(['code' => 'fr', 'name' => 'Französisch', 'valid_until' => '2027-02-30']), 'Eintrag 2'],
            'Ende vor Beginn' => [$entry(['code' => 'fr', 'name' => 'Französisch', 'valid_from' => '2027-02-02', 'valid_until' => '2027-02-01']), 'Eintrag 2'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_ungueltiges_paket_wird_abgewiesen(callable $change, string $message): void
    {
        $this->expectException(ReferencePackageInvalid::class);
        $this->expectExceptionMessage($message);
        $this->import($change(self::package()));
    }

    /** Die Datenbank hält mitgelieferte und eigene Einträge auch ohne den Core auseinander. */
    public function test_eigener_eintrag_ohne_praefix_wird_von_der_datenbank_abgewiesen(): void
    {
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('languages')->insert(['iso_code' => 'zz', 'name' => 'Eigen', 'entry_source' => 'own', 'organization_id' => self::ORG, 'is_active' => true]));   // Sicherungspunkt für PostgreSQL
    }

    public function test_befehl(): void
    {
        file_put_contents($this->file, json_encode(self::package()));
        $hash = (string) hash_file('sha256', $this->file);

        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file])->expectsOutputToContain('Prüfsumme fehlt')->assertExitCode(2);
        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file, '--sha256' => str_repeat('0', 64)])->expectsOutputToContain('Es wurde nichts geändert')->assertFailed();
        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file.'-fehlt', '--sha256' => $hash])->assertFailed();
        $this->assertSame(0, DB::table('countries')->count());

        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file, '--sha256' => $hash, '-v' => true])
            ->expectsOutputToContain('municipalities: neu 2, geändert 0, aufgehoben 0')->expectsOutputToContain('neu: 1, 2')->assertSuccessful();
        file_put_contents($this->file, json_encode(self::package('2026.01')));
        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file, '--sha256' => hash_file('sha256', $this->file)])->expectsOutputToContain('übergangen')->assertSuccessful();
        file_put_contents($this->file, '{');
        $this->artisan('eduksx:referenzdaten', ['paket' => $this->file, '--sha256' => hash('sha256', '{')])->expectsOutputToContain('kein gültiges JSON')->assertFailed();
    }

    public function test_tabellen_entsprechen_dem_db_standard(): void
    {
        $this->assertDatabaseConforms();
    }

    /** @return array<string, mixed> erfundene Listen */
    private static function package(string $version = '2027.01'): array
    {
        $list = fn (array $entries): array => ['source' => 'Testquelle', 'version' => 'Stand 1', 'published_on' => '2027-01-01', 'entries' => $entries];

        return ['format' => ReferencePackage::FORMAT, 'version' => $version, 'lists' => [
            'localities' => $list([['code' => 'P-8001', 'postal_code' => '8001', 'name' => 'Altdorf', 'country' => 'CH', 'municipality' => '1']]),
            'countries' => $list([['code' => 'CH', 'name' => 'Schweiz', 'nationality_name' => 'Schweiz']]),
            'languages' => $list([['code' => 'de', 'name' => 'Deutsch']]),
            'cantons' => $list([['code' => 'ZH', 'name' => 'Zürich', 'country' => 'CH']]),
            'municipalities' => $list([['code' => '1', 'name' => 'Altdorf', 'canton' => 'ZH'], ['code' => '2', 'name' => 'Beidorf', 'canton' => 'ZH']]),
        ]];
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, array{added: list<string>, changed: list<string>, ended: list<string>, suggestions: int, skipped: bool}>
     */
    private function import(array $package): array
    {
        file_put_contents($this->file, json_encode($package, JSON_THROW_ON_ERROR));

        return ReferencePackage::import($this->file, (string) hash_file('sha256', $this->file));
    }

    private function contents(): string
    {
        return (string) json_encode(array_map(fn (string $t): array => DB::table($t)->orderBy('id')->get()->all(), [...array_keys(ReferenceLists::LISTS), ReferenceLists::RELEASES]));
    }
}
