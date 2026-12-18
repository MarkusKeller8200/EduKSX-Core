<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** Helfer für Suchmaschinen ausgeschaltet (#209): keine Routen, aber ausserhalb der Produktion trotzdem noindex (S6). */
final class SearchIndexOffTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        Route::get('/', fn () => 'start');
    }

    public function test_ohne_helfer_keine_routen(): void
    {
        $this->assertFalse(config('eduksx.search_index.enabled'));
        $this->assertFalse(Route::has('eduksx.robots'));
        $this->assertFalse(Route::has('eduksx.sitemap'));
        $this->get('/sitemap.xml')->assertNotFound();
    }

    public function test_ausserhalb_der_produktion_immer_noindex(): void
    {
        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
