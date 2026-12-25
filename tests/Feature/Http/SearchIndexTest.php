<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Http\SearchIndex;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Suchmaschinen (#209, EduKSX-Architektur#177 S5/S6): robots.txt, sitemap.xml und X-Robots-Tag. Nur in der Produktion
 * und nur die öffentlichen Seiten dürfen in den Index; sonst ist alles gesperrt.
 */
final class SearchIndexTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.url', 'https://modul.schule.example/');
        $app['config']->set('eduksx.search_index', [
            'enabled' => true,
            'public_paths' => ['/', '/info', '/info/eltern', '/hilfe'],
            'asset_paths' => ['/build/'],
            'setting' => null,
        ]);
        $app['config']->set('eduksx.settings.definitions', [
            'search_index.enabled' => ['type' => 'bool', 'label' => 'Suchmaschinen', 'default' => true],
        ]);
    }

    protected function defineRoutes($router): void
    {
        Route::get('/', fn () => 'start');
        Route::get('/info', fn () => 'info');
        Route::get('/info/eltern', fn () => 'eltern');
        Route::get('/verwaltung', fn () => 'angemeldet');
        Route::get('/eigen', fn () => response('eigen')->header('X-Robots-Tag', 'none'));
        Route::get('/hilfe', fn () => redirect('/info'));
    }

    protected function tearDown(): void
    {
        SearchIndex::when(null);
        $this->app?->detectEnvironment(fn (): string => 'testing');   // sonst fragt das Zurückrollen der Migrationen nach
        parent::tearDown();
    }

    private function production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
    }

    public function test_ausserhalb_der_produktion_ist_alles_gesperrt(): void
    {
        $this->get('/robots.txt')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee("User-agent: *\nDisallow: /\n", false)
            ->assertDontSee('Allow:', false)
            ->assertDontSee('Sitemap:', false);
        $this->get('/sitemap.xml')->assertNotFound();
        foreach (['/', '/info', '/verwaltung'] as $path) {
            $this->get($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        $this->assertSame('noindex, nofollow', SearchIndex::meta(Request::create('/info')));
    }

    public function test_in_produktion_nur_oeffentliche_seiten(): void
    {
        $this->production();

        $robots = (string) $this->get('/robots.txt')->assertOk()->getContent();
        $this->assertSame("User-agent: *\nAllow: /$\nAllow: /info$\nAllow: /info/eltern$\nAllow: /hilfe$\nAllow: /build/\nDisallow: /\n\n"
            ."Sitemap: https://modul.schule.example/sitemap.xml\n", $robots);

        $xml = (string) $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->getContent();
        $this->assertSame(4, substr_count($xml, '<loc>'));
        $this->assertStringContainsString('<loc>https://modul.schule.example/</loc>', $xml);
        $this->assertStringContainsString('<loc>https://modul.schule.example/info/eltern</loc>', $xml);
        $this->assertStringNotContainsString('verwaltung', $xml);

        $this->assertFalse($this->get('/info/eltern')->assertOk()->headers->has('X-Robots-Tag'));
        $this->assertFalse($this->call('HEAD', '/info')->headers->has('X-Robots-Tag'));
        $this->assertSame('index, follow', SearchIndex::meta(Request::create('/info/eltern')));
        $this->get('/verwaltung')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->post('/info')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/info?code=abc')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/hilfe')->assertRedirect('/info')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_in_produktion_ohne_oeffentliche_https_adresse_gesperrt(): void
    {
        $this->production();
        foreach (['', 'http://modul.schule.example', 'https://localhost', 'https://10.0.0.5'] as $url) {
            config(['app.url' => $url]);
            $this->assertFalse(SearchIndex::enabled(), $url);
        }
        $this->get('/sitemap.xml')->assertNotFound();
        $this->get('/info')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_falsche_pfade_zur_laufzeit_sperren_statt_fehler(): void
    {
        $this->production();
        config(['eduksx.search_index.public_paths' => ['/info', '/schueler/{id}']]);

        $this->get('/info')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/robots.txt')->assertOk()->assertSee("User-agent: *\nDisallow: /\n", false);
        $this->get('/sitemap.xml')->assertNotFound();

        config(['eduksx.search_index.public_paths' => ['/info'], 'eduksx.search_index.asset_paths' => ['/storage/']]);
        $this->get('/robots.txt')->assertOk()->assertDontSee('Allow:', false);
        $this->expectException(InvalidArgumentException::class);
        SearchIndex::assertConfigured();
    }

    public function test_einstellung_muss_wahr_falsch_sein(): void
    {
        $this->production();
        app(Settings::class)->define('search_index.text', ['type' => 'text', 'label' => 'Text', 'default' => 'nein']);
        config(['eduksx.search_index.setting' => 'search_index.text']);

        $this->assertFalse(SearchIndex::enabled());
    }

    public function test_kopfzeile_des_moduls_bleibt(): void
    {
        $this->get('/eigen')->assertHeader('X-Robots-Tag', 'none');
    }

    public function test_in_produktion_abschaltbar_ueber_einstellung(): void
    {
        config(['eduksx.search_index.setting' => 'search_index.enabled']);
        $this->production();
        $this->assertTrue(SearchIndex::enabled());

        app(Settings::class)->set(['search_index.enabled' => false]);
        $this->get('/robots.txt')->assertSee("Disallow: /\n", false)->assertDontSee('Allow:', false);
        $this->get('/sitemap.xml')->assertNotFound();
        $this->get('/info')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_unlesbare_einstellung_sperrt(): void
    {
        config(['eduksx.search_index.setting' => 'gibt.es.nicht']);
        $this->production();

        $this->assertFalse(SearchIndex::enabled());
        $this->get('/sitemap.xml')->assertNotFound();
    }

    /** #521: Bei einer Störung gilt nicht die Vorgabe «ein». */
    public function test_ohne_lesbare_einstellungen_gesperrt(): void
    {
        config(['eduksx.search_index.setting' => 'search_index.enabled']);
        $this->production();
        $this->assertTrue(SearchIndex::enabled());
        // Die Störung tritt vor der Datenbank auf: Ein echter Fehler bräche in PostgreSQL die Transaktion des Tests ab.
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, '"fehlt"')) {
                throw new QueryException('testing', $query, [], new RuntimeException('gestört'));
            }
        });
        $this->app?->instance(Settings::class, $broken = new Settings('fehlt'));
        $this->assertTrue($broken->enabled('search_index.enabled'), 'die Vorgabe');
        $this->assertFalse(SearchIndex::enabled());
        $this->get('/robots.txt')->assertDontSee('Allow:', false);
        $this->get('/sitemap.xml')->assertNotFound();

        // ein Wert aus der Umgebung ist auch ohne Datenbank bekannt
        $broken->define('search_index.enabled', ['type' => 'bool', 'label' => 'Suchmaschinen', 'default' => false, 'env' => 'EDUKSX_TEST_INDEX']);
        putenv('EDUKSX_TEST_INDEX=true');
        try {
            $this->assertTrue(SearchIndex::enabled());
        } finally {
            putenv('EDUKSX_TEST_INDEX');
        }
    }

    public function test_bedingung_des_moduls(): void
    {
        $this->production();
        SearchIndex::when(fn (): bool => false);
        $this->assertFalse(SearchIndex::enabled());
        $this->get('/sitemap.xml')->assertNotFound();

        SearchIndex::when(fn (): bool => throw new RuntimeException('Demo unklar'));
        $this->assertFalse(SearchIndex::enabled(), 'Fehler in der Bedingung: gesperrt');

        SearchIndex::when(null);
        $this->assertTrue(SearchIndex::enabled());
    }

    public function test_ohne_oeffentliche_seiten_keine_sitemap(): void
    {
        config(['eduksx.search_index.public_paths' => []]);
        $this->production();

        $this->get('/robots.txt')->assertSee("User-agent: *\nDisallow: /\n", false)->assertDontSee('Sitemap:', false);
        $this->get('/sitemap.xml')->assertNotFound();
    }

    /** @return iterable<string, array{string}> */
    public static function nieOeffentlich(): iterable
    {
        yield 'Platzhalter' => ['/schueler/{id}'];
        yield 'Parameter' => ['/info?code=1'];
        yield 'Anker' => ['/info#teil'];
        yield 'Muster' => ['/info/*'];
        yield 'Download' => ['/info/merkblatt.pdf'];
        yield 'relativ' => ['info'];
        yield 'Anmeldung' => ['/anmelden'];
        yield 'Anmeldung extern (Core)' => ['/anmelden/extern/edulog'];
        yield 'Demo' => ['/demo'];
        yield 'API' => ['/api/v1/terms'];
        yield 'Administration' => ['/admin/einstellungen'];
        yield 'Rechteverwaltung (Core)' => ['/rechte'];
        yield 'Bestätigung (Core)' => ['/bestaetigen'];
        yield 'Dienst (Core)' => ['/health'];
        yield 'Sitemap für Angemeldete' => ['/sitemap'];
        yield 'Zugang mit Code' => ['/zugang/eltern'];
        yield 'Zeilenumbruch' => ["/info\n"];
    }

    #[DataProvider('nieOeffentlich')]
    public function test_pfad_der_nie_oeffentlich_ist_wird_abgewiesen(string $path): void
    {
        config(['eduksx.search_index.public_paths' => ['/info', $path]]);

        $this->expectException(InvalidArgumentException::class);
        SearchIndex::paths();
    }

    public function test_ausgeschaltet_liefern_die_methoden_den_sicheren_zustand(): void
    {
        config(['eduksx.search_index.enabled' => false]);

        $this->assertFalse(SearchIndex::active());
        $this->assertFalse(SearchIndex::enabled());
        $this->assertSame("User-agent: *\nDisallow: /\n", SearchIndex::robots());
        $this->assertNull(SearchIndex::sitemapXml());
    }
}
