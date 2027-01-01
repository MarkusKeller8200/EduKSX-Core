<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;

/** Ausgeschaltet bleibt die Antwort, wie das Modul sie liefert (#656). */
final class NoStoreOffTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.security_headers.no_store_when_authenticated', false);
    }

    public function test_ausgeschaltet(): void
    {
        Route::middleware('web')->get('seite', fn () => 'ok');
        $this->actingAs(new GenericUser(['id' => 7]));
        $this->assertSame('no-cache, private', $this->get('/seite')->headers->get('Cache-Control'));
    }
}
