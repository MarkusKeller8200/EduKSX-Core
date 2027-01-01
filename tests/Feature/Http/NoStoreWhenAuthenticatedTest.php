<?php

namespace EduKSX\Core\Tests\Feature\Http;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;

/** Angemeldete Seiten nicht im Browser aufbewahren (#656). */
final class NoStoreWhenAuthenticatedTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/guest-access');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.guest_access.enabled', true);
        $app['config']->set('eduksx.guest_access.hash_key', str_repeat('k', 40));
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->group(function (): void {
            Route::get('seite', fn () => 'ok');
            Route::get('bild', fn () => response('x')->header('Cache-Control', 'private, max-age=600'));
            Route::get('zeugnis.pdf', fn () => response()->file(__FILE__));
            Route::get('zeugnis-laden.pdf', fn () => response()->download(__FILE__));
            Route::get('karte.xml', fn () => response('x')->header('Cache-Control', 'public, max-age=60'));
            Route::get('fehler', fn () => abort(403));
            Route::get('abmelden', function () {
                Auth::logout();

                return 'tschüss';
            });
            Route::get('gast/{sid}', fn (string $sid) => GuestAccess::session($sid) === null ? 'nein' : 'ja');
        });
        Route::get('ohne-gruppe', fn () => 'ok');
    }

    private function cache(string $path): string
    {
        return (string) $this->get($path)->headers->get('Cache-Control');
    }

    private function signIn(): void
    {
        $this->actingAs(new GenericUser(['id' => '0193a1b2-0000-7000-8000-00000000a001', 'remember_token' => '']));
    }

    public function test_mit_anmeldung_bewahrt_der_browser_nichts_auf(): void
    {
        $this->signIn();

        $this->assertSame('no-store, private', $this->cache('/seite'));
        $this->assertSame('no-store, private', $this->cache('/bild'));
        $this->assertSame('no-store, private', $this->cache('/fehler'));
        $this->assertSame('max-age=60, public', $this->cache('/karte.xml'), 'ausdrücklich öffentlich');
        foreach (['/zeugnis.pdf', '/zeugnis-laden.pdf'] as $path) {
            $this->assertSame('no-store, private', $this->cache($path), 'Symfony setzt bei Dateien von selbst «public»');
        }
        $this->assertSame('no-cache, private', $this->cache('/ohne-gruppe'), 'nur die Gruppe web');
    }

    public function test_ohne_anmeldung_unveraendert(): void
    {
        $this->assertSame('no-cache, private', $this->cache('/seite'));
        $this->assertSame('max-age=600, private', $this->cache('/bild'));

        $this->signIn();
        $this->assertSame('no-cache, private', $this->cache('/abmelden'));
    }

    /** Die Anmeldung steht nur in der Sitzung, die Seite fragt nie nach der Person; auch mit einem weiteren Guard. */
    public function test_anmeldung_in_der_sitzung_genuegt(): void
    {
        $this->withSession(['login_lernende_'.sha1('x') => 7]);
        $this->assertSame('no-store, private', $this->cache('/seite'));
        $this->flushSession();
        $this->withSession(['login_hinweis' => 7]);
        $this->assertSame('no-cache, private', $this->cache('/seite'));
    }

    public function test_sitzung_ohne_konto_zaehlt_wie_eine_anmeldung(): void
    {
        $access = GuestAccess::issue(self::ORG, 'transition.teacher', 'transition.teacher', ['transition' => 't-2027', 'transition_class' => 'tc-6a'],
            CarbonImmutable::now('UTC')->addDays(30), 'uebertritt-2027', GuestAccess::MAIL, false, false);
        $session = GuestAccess::redeem($access['token'], (string) GuestAccess::code(self::ORG, $access['id'], GuestAccess::SMS));
        $this->assertNotNull($session);
        request()->attributes->remove(GuestAccess::ACTIVE);

        $this->assertSame('no-store, private', $this->cache('/gast/'.$session->id));
        $this->assertSame('no-cache, private', $this->cache('/gast/0193a1b2-0000-7000-8000-00000000ffff'));
    }

    public function test_konformitaetstest_prueft_die_kopfzeile(): void
    {
        $this->signIn();
        $this->assertAuthenticatedPagesNotStored(['/seite', '/bild']);

        foreach (['/karte.xml' => 'aufbewahren', '/fehler' => 'nicht erreichbar'] as $path => $message) {
            try {
                $this->assertAuthenticatedPagesNotStored([$path]);
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString($message, $e->getMessage());

                continue;
            }
            $this->fail("«{$path}» müsste auffallen.");
        }
    }
}
