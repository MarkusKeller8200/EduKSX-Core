<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Gerüst des Bausteins Federation (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §6 Etappe 1, #216): Tabelle
 * `identity_links` mit abschliessender Feldliste (Auflage P1), eigener Publish-Tag, ohne Schalter keine Wirkung.
 * Nur erfundene Werte (Auflage P9).
 */
final class IdentityLinksTableTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    private const TENANT = '0193a1b2-0000-7000-8000-00000000e001';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    /** @param  array<string, mixed>  $values */
    private function link(array $values = []): void
    {
        // eigene Teil-Transaktion: unter PostgreSQL bricht ein abgewiesener Eintrag sonst die Testtransaktion ab
        DB::transaction(fn () => DB::table(Federation::TABLE)->insert($values + [
            'id' => (string) Str::uuid7(),
            'issuer' => self::ISSUER,
            'subject' => 'sub-0001',
            'account_id' => '17',
            'tenant_id' => null,
            'object_id' => null,
            'linked_at' => now(),
        ]));
    }

    public function test_abschliessende_feldliste(): void
    {
        $columns = Schema::getColumnListing(Federation::TABLE);
        sort($columns);

        $this->assertSame(['account_id', 'id', 'issuer', 'linked_at', 'object_id', 'subject', 'tenant_id'], $columns);
        $this->assertSame($columns, array_values(array_intersect($columns, array_keys(DataClasses::CORE[Federation::TABLE]))));
        $this->assertArrayHasKey(Federation::TABLE, CoreDescriptions::TABLES);
        $this->assertSame(TableKind::Helper, TableKinds::of(Federation::TABLE));
        $this->assertSame([], TableKinds::problems(Federation::TABLE));
    }

    public function test_aussteller_und_subjekt_sind_zusammen_eindeutig(): void
    {
        $this->link();
        $this->link(['subject' => 'sub-0002', 'account_id' => '19']);
        $this->link(['issuer' => 'https://other.example.test']);

        $this->expectException(QueryException::class);
        $this->link(['account_id' => '18']);
    }

    public function test_tid_und_oid_nur_gemeinsam(): void
    {
        $entra = 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0';
        $this->link(['issuer' => $entra, 'tenant_id' => self::TENANT, 'object_id' => '0193a1b2-0000-7000-8000-00000000f001']);

        $this->expectException(QueryException::class);
        $this->link(['issuer' => $entra, 'subject' => 'sub-0003', 'tenant_id' => self::TENANT]);
    }

    public function test_tid_und_oid_nur_bei_entra(): void
    {
        $this->expectException(QueryException::class);
        $this->link(['tenant_id' => self::TENANT, 'object_id' => '0193a1b2-0000-7000-8000-00000000f001']);
    }

    public function test_aussteller_nur_https(): void
    {
        $this->expectException(QueryException::class);
        $this->link(['issuer' => 'http://id.example.test']);
    }

    public function test_leeres_subjekt_wird_abgewiesen(): void
    {
        $this->expectException(QueryException::class);
        $this->link(['subject' => '']);
    }

    public function test_migration_nur_mit_eigenem_publish_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(null, Federation::MIGRATIONS_TAG);

        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('database/migrations/federation', str_replace('\\', '/', (string) array_key_first($paths)));
        foreach (array_keys(ServiceProvider::pathsToPublish(null, 'eduksx-access-state-migrations')) as $path) {
            $this->assertStringNotContainsString('federation', $path);
        }
    }

    public function test_ohne_schalter_keine_routen_und_keine_anbieter(): void
    {
        $this->assertFalse(Federation::enabled());
        $this->assertSame([], Federation::providers());
        $this->assertNull(Federation::provider('entra'));
        $this->assertSame('anmelden/extern', Federation::prefix());
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertStringNotContainsString('anmelden/extern', $route->uri());
        }
    }

    public function test_anbieter_aus_der_konfiguration(): void
    {
        config([
            'eduksx.federation.routes' => true,
            'eduksx.federation.prefix' => '/login/sso/',
            'eduksx.federation.providers' => ['entra' => ['kind' => 'entra', 'tenant_id' => self::TENANT, 'client_id' => 'c']],
        ]);

        $this->assertTrue(Federation::enabled());
        $this->assertSame('login/sso', Federation::prefix());
        $this->assertInstanceOf(Provider::class, Federation::provider('entra'));
        $this->assertNull(Federation::provider('google'));
        $this->assertSame(['entra'], array_keys(Federation::providers()));

        config(['eduksx.federation.prefix' => '/']);
        $this->assertSame('anmelden/extern', Federation::prefix());
    }

    public function test_ungueltiger_anbieter_wird_gemeldet(): void
    {
        config(['eduksx.federation.providers' => ['entra' => 'falsch']]);

        $this->expectException(InvalidArgumentException::class);
        Federation::providers();
    }
}
