<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\Admin\PageAccess;
use EduKSX\Core\Admin\Sitemap;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\CoreServiceProvider;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;

/** Gemeinsame Administrationsseiten: Gerüst (#600), «Zugriff je Seite» (#601) und Sitemap (#602). Bisheriges Rechtemodell. */
final class AdminPagesTest extends TestCase
{
    use AssertsConformance;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen'],
                'terms.export' => ['scope_action' => 'read', 'label' => 'Begriffe exportieren'],
                'system.read' => ['scope_action' => 'admin', 'label' => 'System ansehen'],
                'accounts.manage' => ['scope_action' => 'admin', 'label' => 'Konten verwalten'],
            ],
            'roles' => ['reader' => ['terms.read'], 'editor' => ['reader', 'terms.export'], 'admin' => ['editor', 'system.read']],
        ]);
        $app['config']->set('eduksx.step_up.routes', true);
        $app['config']->set('eduksx.admin_pages', [
            'middleware' => ['web', 'auth'],
            'single_organization' => true,
            'pages' => [
                'access' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'zugriff', 'counts_ability' => 'accounts.manage'],
                'sitemap' => ['enabled' => true, 'ability' => 'terms.read', 'view' => 'sitemap'],
                'system' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'system', 'path' => '/admin/zustand/'],
            ],
        ]);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function (): void {
            Route::get('begriffe', fn () => 'Liste')->middleware(['auth', 'can:terms.read']);
            Route::get('begriffe/export', fn () => 'csv')->middleware(['auth', 'can:terms.export']);
            Route::get('begriffe/{term}', fn () => 'Begriff')->middleware(['auth', 'can:terms.read']);
            Route::get('info', fn () => 'öffentlich');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        Abilities::registerGates(fn (mixed $user): array => (array) $user->roles);
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
        Navigation::using(fn (Request $request): array => [
            ['id' => 'begriffe', 'label' => 'Begriffe', 'items' => [
                ['id' => 'begriffe.liste', 'label' => 'Alle Begriffe', 'href' => '/begriffe', 'ability' => 'terms.read', 'also' => [['label' => 'PDF', 'ability' => 'terms.export']]],
            ]],
            ['id' => 'info', 'label' => 'Info', 'href' => '/info'],
        ]);
        Sitemap::page('begriffe.liste', 'begriffe/{id}', 'Begriff', via: 'Alle Begriffe');
    }

    protected function tearDown(): void
    {
        AdminPages::renderUsing(null);
        Navigation::forget();
        Sitemap::forget();
        PageAccess::countsUsing(null);
        parent::tearDown();
    }

    private function as(string ...$roles): self
    {
        $this->actingAs(new GenericUser(['id' => 'konto-1', 'roles' => $roles]));

        return $this;
    }

    /** @return list<string> */
    private function menu(): array
    {
        return array_column(Navigation::admin(request()), 'id');
    }

    public function test_page_needs_login_and_right_and_is_never_cached(): void
    {
        Route::get('login', fn () => 'Anmeldung')->name('login');
        $this->get('/admin/zustand')->assertRedirect('/login');
        $this->as('editor')->get('/admin/zustand')->assertForbidden();

        $response = $this->as('admin')->get('/admin/zustand')->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('system', $response->json('view'));
        $this->assertSame(['key' => 'system', 'label' => 'Systemzustand', 'group' => 'system'], $response->json('page'));
        $this->assertSame('demo', $response->json('system.module'));
        $this->assertArrayNotHasKey('environment', $response->json('system'));
    }

    public function test_menu_shows_only_what_the_person_may_open(): void
    {
        $this->as('admin');
        $this->assertSame(['eduksx.administration', 'eduksx.system'], $this->menu());
        $this->as('reader');
        $this->assertSame([['id' => 'eduksx.administration', 'label' => 'Administration', 'items' => [['id' => 'eduksx.sitemap', 'label' => 'Sitemap', 'href' => '/sitemap']]]], Navigation::admin(request()));
        $this->as();
        $this->assertSame([], $this->menu());
        $this->assertSame(['info'], array_column(Navigation::groups(request()), 'id'));
    }

    public function test_module_adds_and_replaces_own_entries(): void
    {
        Navigation::add(AdminPages::DEVELOPER, ['id' => 'laufzeit', 'label' => 'Alt', 'href' => '/admin/laufzeit', 'ability' => 'system.read']);
        Navigation::add(AdminPages::DEVELOPER, ['id' => 'laufzeit', 'label' => 'Laufzeit', 'href' => '/admin/laufzeit', 'ability' => 'system.read']);
        Navigation::add(AdminPages::SYSTEM, ['id' => 'verborgen', 'label' => 'X', 'href' => '/x', 'visible' => false]);
        $this->as('admin');
        $groups = array_column(Navigation::admin(request()), null, 'id');
        $this->assertSame([['id' => 'laufzeit', 'label' => 'Laufzeit', 'href' => '/admin/laufzeit']], $groups['eduksx.developer']['items']);
        $this->assertSame(['eduksx.system'], array_column($groups['eduksx.system']['items'], 'id'));

        foreach ([['falsch', ['id' => 'a', 'label' => 'A']], ['system', ['label' => 'A']], ['system', ['id' => 'eduksx.a', 'label' => 'A']]] as [$group, $item]) {
            try {
                Navigation::add($group, $item);
                $this->fail('Eintrag angenommen');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_frame_entry_loses_its_link_when_only_a_child_is_visible(): void
    {
        Navigation::using(fn (): array => [['id' => 'g', 'label' => 'G', 'href' => '/g', 'count' => 3, 'ability' => 'system.read', 'items' => [
            ['id' => 'k', 'label' => 'K', 'href' => '/k', 'ability' => ['system.read', 'terms.read']],
        ]]]);
        $this->as('reader');
        $this->assertSame(['id' => 'g', 'label' => 'G', 'items' => [['id' => 'k', 'label' => 'K', 'href' => '/k']]], Navigation::groups(request())[0]);
    }

    public function test_nothing_changes_without_switch(): void
    {
        config(['eduksx.admin_pages' => ['middleware' => ['web'], 'pages' => ['system' => ['ability' => 'gibt.es_nicht'], 'access' => ['enabled' => 'true']]]]);
        $this->assertSame([], AdminPages::problems());
        $this->assertSame([], AdminPages::enabled());
        $this->as('admin');
        $this->assertSame([], $this->menu());
        $this->get('/admin/zustand')->assertNotFound();
        $this->assertAdminPagesConform();
    }

    public function test_incomplete_configuration_stops_the_start(): void
    {
        config(['eduksx.admin_pages' => ['middleware' => ['web', 'authentik'], 'pages' => [
            'system' => ['enabled' => true, 'ability' => 'system.read', 'path' => 'sitemap'], 'sitemap' => ['enabled' => true, 'view' => 'x'],
            'access' => ['enabled' => true, 'ability' => 'gibt.es_nicht', 'view' => 'x'], 'gibtsnicht' => [],
        ]]]);
        $problems = implode("\n", AdminPages::problems());
        foreach (['«gibtsnicht» gibt es nicht', 'prüft keine Anmeldung', '«sitemap»: Das Recht fehlt', '«gibt.es_nicht» fehlt im Manifest', 'zur ganzen Instanz', '«system»: Die Ansicht', 'dieselbe Adresse'] as $text) {
            $this->assertStringContainsString($text, $problems);
        }
        $this->expectException(LogicException::class);
        (new CoreServiceProvider($this->app))->boot();
    }

    public function test_right_with_second_factor_asks_only_people_who_have_it(): void
    {
        config(['eduksx.access.abilities' => [...config('eduksx.access.abilities'), 'system.read' => ['scope_action' => 'admin', 'label' => 'System', 'step_up' => true]]]);
        $this->as('reader')->get('/admin/zustand')->assertForbidden();
        $this->as('admin')->get('/admin/zustand')->assertRedirect(route('eduksx.step-up'));
        $this->withSession([StepUp::SESSION => now()->getTimestamp()]);
        $this->as('admin')->get('/admin/zustand')->assertOk();
    }

    public function test_sitemap_contains_only_pages_the_person_may_open(): void
    {
        Sitemap::page('begriffe.liste', '/begriffe/{term}/verlauf', 'Verlauf', Sitemap::FLOW, ability: 'system.read');
        $sitemap = $this->as('reader')->get('/sitemap')->assertOk()->json('sitemap');
        $this->assertSame(['begriffe.liste' => [['path' => '/begriffe/{id}', 'label' => 'Begriff', 'reach' => 'link', 'via' => 'Alle Begriffe']]], $sitemap['pages']);
        $this->assertSame(['begriffe', 'info', 'eduksx.administration'], array_column($sitemap['groups'], 'id'));
        $this->assertStringNotContainsString('ability', (string) json_encode($sitemap));

        $this->assertCount(2, $this->as('admin')->get('/sitemap')->json('sitemap.pages')['begriffe.liste']);
        $this->as();
        $this->assertSame([], Sitemap::toArray(request())['pages']);
        $this->expectException(InvalidArgumentException::class);
        Sitemap::page('begriffe', '/x', 'X', 'brieftaube');
    }

    public function test_conformance_finds_missing_pages(): void
    {
        $exceptions = ['/begriffe/export' => 'Download'];
        $this->assertAdminPagesConform();
        $this->assertSitemapComplete($exceptions);

        Route::get('neu/{id}', fn () => 'neu')->middleware('web');
        Route::getRoutes()->refreshNameLookups();
        $this->assertStringContainsString('«/neu/{id}» fehlt', $this->failure(fn () => $this->assertSitemapComplete($exceptions)));
        $this->assertStringContainsString('fehlt', $this->failure(fn () => $this->assertSitemapComplete([...$exceptions, '/neu/*' => ' '])));
        $this->assertSitemapComplete([...$exceptions, '/neu/*' => 'Weiterleitung']);

        Sitemap::page('fehlt', '/gibtsnicht', 'X');
        $text = $this->failure(fn () => $this->assertSitemapComplete([...$exceptions, '/neu/*' => 'Weiterleitung', '/alt' => 'Weiterleitung']));
        foreach (['Menüpunkt «fehlt»', '«/gibtsnicht» in der Sitemap hat keine Route', 'Ausnahme «/alt» trifft keine Route'] as $part) {
            $this->assertStringContainsString($part, $text);
        }

        config(['eduksx.admin_pages.middleware' => ['web', 'auth', 'eduksx.neu']]);
        $this->assertStringContainsString('prüft Anmeldung oder Recht nicht', $this->failure(fn () => $this->assertAdminPagesConform()));
    }

    private function failure(callable $check): string
    {
        try {
            $check();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        $this->fail('Kein Befund');
    }

    public function test_access_per_page_from_menu_routes_and_manifest(): void
    {
        PageAccess::countsUsing(fn (): array => ['reader' => 7]);
        $this->as('reader')->get('/admin/zugriff')->assertForbidden();
        $access = $this->as('admin')->get('/admin/zugriff')->assertOk()->json('access');
        $pages = array_column($access['pages'], null, 'path');

        $this->assertSame([['key' => 'terms.read', 'label' => 'Begriffe lesen']], $pages['/begriffe']['abilities']);
        $this->assertSame(['reader', 'editor', 'admin'], $pages['/begriffe']['roles']);
        $this->assertSame(['reader', 'editor', 'admin'], $pages['/begriffe/{id}']['roles']);
        $this->assertSame(['admin'], $pages['/admin/zustand']['roles']);
        $this->assertSame([['PDF', ['editor', 'admin']], ['/begriffe/export', ['editor', 'admin']]], array_map(fn (array $w): array => [$w['label'], $w['roles']], $pages['/begriffe']['also']));
        $this->assertTrue($pages['/info']['public']);
        $this->assertFalse($pages['/begriffe']['mismatch']);
        // Anzahlen verlangen das Recht der Benutzerverwaltung (ADS16)
        $this->assertFalse($access['counts']);
        $this->assertSame([null], array_values(array_unique(array_column($access['roles'], 'count'))));

        config(['eduksx.access.roles.reader' => [], 'eduksx.access.roles.admin' => ['editor', 'system.read', 'accounts.manage']]);
        Navigation::using(fn (): array => [['id' => 'b', 'label' => 'B', 'href' => '/begriffe', 'ability' => 'system.read']]);
        $access = $this->as('admin')->get('/admin/zugriff')->json('access');
        $page = array_column($access['pages'], null, 'path')['/begriffe'];
        $this->assertSame([], $page['roles']);   // geänderte Zuordnung erscheint
        $this->assertTrue($page['mismatch']);
        $this->assertSame(['reader' => 7, 'editor' => 0, 'admin' => 0], array_column($access['roles'], 'count', 'key'));
    }
}
