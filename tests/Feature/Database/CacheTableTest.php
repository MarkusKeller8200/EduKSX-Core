<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\CacheTable;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

/** Abgelaufene Zeilen der Tabelle `cache` (#525). */
final class CacheTableTest extends TestCase
{
    use RefreshDatabase;

    private function tables(bool $locks = true): void
    {
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->bigInteger('expiration');
        });
        if ($locks) {
            Schema::create('cache_locks', function (Blueprint $t): void {
                $t->string('key')->primary();
                $t->string('owner');
                $t->bigInteger('expiration');
            });
        }
        config(['cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'connection' => null]]);
    }

    public function test_entfernt_nur_abgelaufene_zeilen(): void
    {
        $this->tables();
        config(['cache.default' => 'database']);
        Cache::put('kurz', 1, 60);
        Cache::put('lang', 1, 3600);
        Cache::forever('immer', 1);
        Cache::lock('sperre', 60)->get();
        Cache::lock('sperre-lang', 3600)->get();
        $this->assertSame(0, CacheTable::prune());

        $this->travel(61)->seconds();
        $this->assertSame(2, CacheTable::prune());
        $this->assertSame(2, DB::table('cache')->count());
        $this->assertSame(1, DB::table('cache_locks')->count());
        $this->assertSame(1, Cache::get('lang'));
        $this->assertSame(1, Cache::get('immer'));
    }

    public function test_eigener_speicher_der_drosselung_ohne_tabelle_fuer_sperren(): void
    {
        $this->tables(locks: false);
        config(['cache.default' => 'array', 'cache.limiter' => 'database']);
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        RateLimiter::clearResolvedInstances();
        RateLimiter::hit('zaehler', 60);
        $this->assertGreaterThan(0, DB::table('cache')->count());

        $this->travel(61)->seconds();
        $this->assertGreaterThan(0, CacheTable::prune());
        $this->assertSame(0, DB::table('cache')->count());
    }

    public function test_ohne_datenbank_geschieht_nichts(): void
    {
        config(['cache.default' => 'array']);
        $this->assertSame(0, CacheTable::prune());
    }

    public function test_steht_taeglich_im_zeitplan(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())->first(fn ($event) => $event->description === 'eduksx-cache-prune');
        $this->assertNotNull($event);
        $this->assertSame('35 2 * * *', $event->expression);
    }
}
