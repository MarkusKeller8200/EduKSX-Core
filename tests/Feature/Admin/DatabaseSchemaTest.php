<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\DatabaseSchema;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «Datenbankschema» (#605, KONZEPT-ADMINSEITEN D2, ADS5, ADS12) mit SQLite und PostgreSQL. */
final class DatabaseSchemaTest extends TestCase
{
    private const TABLES = ['demo_terms', 'demo_categories', 'demo_users', 'demo_neu'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', ['abilities' => ['developer.read' => ['scope_action' => 'admin', 'label' => 'Entwickler']], 'roles' => ['reader' => [], 'editor' => [], 'admin' => ['developer.read']]]);
        $app['config']->set('eduksx.admin_pages', ['middleware' => ['web', 'auth'], 'single_organization' => true, 'pages' => ['schema' => [
            'enabled' => true, 'ability' => 'developer.read', 'view' => 'schema', 'public_path' => '/datenmodell', 'public_tables' => ['demo_terms', 'demo_categories'],
        ]]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Abilities::registerGates(fn (mixed $user): array => (array) $user->roles);
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
        $this->drop();
        Schema::create('demo_categories', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80)->unique();
        });
        Schema::create('demo_users', fn (Blueprint $t) => $t->id());
        Schema::create('demo_terms', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('category_id')->nullable()->constrained('demo_categories')->cascadeOnDelete();
            $t->foreignId('owner_id')->nullable()->constrained('demo_users')->nullOnDelete();
            $t->string('state')->default('entwurf');
            $t->string('note')->default('Rückfragen an Anna Muster');
            $t->integer('sort')->default(5);
            $t->boolean('visible')->default(true);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['category_id', 'sort'], 'demo_terms_sort');
        });
        Descriptions::define(['demo_terms' => ['table' => ['Begriff', 'Instanz', 'Redaktion'], 'columns' => ['state' => ['Stand', 'Redaktion', ['entwurf' => 'Entwurf']]]]]);
        DB::table('demo_categories')->insert(['name' => 'Inhalt-geheim']);
    }

    protected function tearDown(): void
    {
        AdminPages::renderUsing(null);
        Descriptions::reset();
        $this->drop();
        parent::tearDown();
    }

    private function drop(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function test_only_with_developer_right_unless_published(): void
    {
        $this->actingAs(new GenericUser(['id' => 'a', 'roles' => ['editor']]))->get('/admin/datenbankschema')->assertForbidden();
        $page = $this->actingAs(new GenericUser(['id' => 'a', 'roles' => ['admin']]))->get('/admin/datenbankschema')->assertOk()->json();
        $this->assertFalse($page['public']);
        $tables = array_column($page['schema']['tables'], null, 'name');
        $this->assertArrayHasKey('demo_users', $tables);
        $columns = array_column($tables['demo_terms']['columns'], null, 'name');
        $this->assertSame('demo_users.id', $columns['owner_id']['references']);
        $this->assertSame(['PK', 'FK', null], [$columns['id']['key'], $columns['category_id']['key'], $columns['sort']['key']]);
        $this->assertSame('Begriff – Instanz – Redaktion', $tables['demo_terms']['description']);
        $this->assertSame('Stand – Redaktion', $columns['state']['description']);
        $this->assertSame('UK', array_column($tables['demo_categories']['columns'], 'key', 'name')['name']);

        // nie Inhalte, keine Anzahl; Vorgaben nur, wenn sie nichts verraten
        $body = (string) json_encode($page, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Inhalt-geheim', $body);
        $this->assertStringNotContainsString('Anna Muster', $body);
        $this->assertSame(["'entwurf'", null, true, null, false], [$columns['state']['default'], $columns['note']['default'], $columns['note']['default_hidden'], $columns['id']['default'], $columns['id']['default_hidden']]);
        $this->assertSame('5', trim((string) $columns['sort']['default'], "'"));

        config(['eduksx.admin_pages.pages.schema.public_path' => null]);
        $this->assertNull(AdminPages::publicSchemaPath());
    }

    public function test_public_version_shows_only_released_tables(): void
    {
        Schema::create('demo_neu', fn (Blueprint $t) => $t->id());
        $page = $this->get('/datenmodell')->assertOk()->json();
        $this->assertTrue($page['public']);
        $this->assertSame(['demo_categories', 'demo_terms'], array_column($page['schema']['tables'], 'name'));
        $columns = array_column($page['schema']['tables'][1]['columns'], null, 'name');
        $this->assertSame([null, null], [$columns['owner_id']['references'], $columns['owner_id']['key']]);
        $this->assertStringNotContainsString('demo_users', (string) json_encode($page));
        $this->assertStringNotContainsString('demo_neu', (string) json_encode($page));
    }

    public function test_reserved_tables_cannot_be_published(): void
    {
        $reserved = ['demo_users', 'role_permissions', 'api_tokens', 'security_events', 'migrations', 'access_states', 'login_attempts', 'term_audit', 'settings'];
        config(['eduksx.admin_pages.pages.schema.public_tables' => [...$reserved, 'demo_terms']]);
        $this->assertCount(count($reserved), DatabaseSchema::problems());
        $this->assertSame(['demo_terms'], DatabaseSchema::published());
        $this->assertCount(count($reserved), AdminPages::problems());
    }

    public function test_diagram_and_script_match_the_migrations(): void
    {
        $before = array_values(array_filter(DatabaseSchema::tables(), fn (array $t): bool => in_array($t['name'], self::TABLES, true)));
        $schema = DatabaseSchema::toArray(public: true);
        $this->assertStringContainsString('demo_categories ||--o{ demo_terms : "category_id"', $schema['mermaid']);
        $this->assertStringContainsString(' category_id FK', $schema['mermaid']);

        config(['eduksx.admin_pages.pages.schema.public_tables' => []]);
        $sql = DatabaseSchema::toArray()['sql'];
        $this->assertStringContainsString('Vorgabe verborgen', $sql);
        $this->drop();
        DB::unprepared(implode("\n", array_filter(explode("\n\n", $sql), fn (string $part): bool => str_contains($part, 'demo_'))));
        $after = array_values(array_filter(DatabaseSchema::tables(), fn (array $t): bool => in_array($t['name'], self::TABLES, true)));
        $plain = fn (array $tables): array => array_map(function (array $table): array {
            $table['columns'] = array_map(fn (array $c): array => array_diff_key($c, ['default_hidden' => 1, 'default' => 1]), $table['columns']);

            return $table;
        }, $tables);
        $this->assertSame($plain($before), $plain($after));
    }

    public function test_only_own_schema_is_read(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Mehrere Schemas gibt es nur mit PostgreSQL.');
        }
        DB::statement('create schema if not exists fremd');
        DB::statement('create table if not exists fremd.demo_fremd (id bigint)');
        try {
            $this->assertNotContains('demo_fremd', array_column(DatabaseSchema::tables(), 'name'));
        } finally {
            DB::statement('drop schema fremd cascade');
        }
    }
}
