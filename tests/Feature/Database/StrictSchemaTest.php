<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class StrictSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('items');
        Schema::dropIfExists('tags');
        Schema::create('items', function (Blueprint $t) {
            $t->id();
            $t->string('status', 20);
            $t->integer('position');
            $t->boolean('active')->default(true);
            $t->index('status');
        });
        StrictSchema::harden('items', [
            'items_status_check' => "\"status\" in ('draft', 'published')",
            'items_active_check' => '"active" in (0, 1)',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('items');
        Schema::dropIfExists('tags');
        parent::tearDown();
    }

    public function test_check_rule_is_enforced(): void
    {
        DB::table('items')->insert(['status' => 'draft', 'position' => 1, 'active' => true]);

        $this->expectException(QueryException::class);
        DB::table('items')->insert(['status' => 'deleted', 'position' => 2, 'active' => true]);
    }

    public function test_sqlite_table_is_strict_and_keeps_indexes(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('nur SQLite');
        }
        $sql = (string) DB::scalar("select sql from sqlite_master where type = 'table' and name = 'items'");
        $this->assertStringEndsWith(') strict', strtolower($sql));
        $this->assertTrue(Schema::hasIndex('items', ['status']));

        $this->expectException(QueryException::class);
        DB::table('items')->insert(['status' => 'draft', 'position' => 'kein Text in Zahl', 'active' => true]);
    }

    public function test_harden_refuses_filled_table_on_sqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('nur SQLite');
        }
        DB::table('items')->insert(['status' => 'draft', 'position' => 1, 'active' => true]);

        $this->expectException(RuntimeException::class);
        StrictSchema::harden('items');
    }

    public function test_add_columns_with_check_and_reference(): void
    {
        Schema::create('tags', fn (Blueprint $t) => $t->id());
        StrictSchema::harden('tags');
        StrictSchema::addColumns(
            'items',
            fn (Blueprint $t) => $t->string('kind', 10)->nullable(),
            ['kind' => ['items_kind_check', "\"kind\" in ('a', 'b')"]],
        );
        StrictSchema::addColumns(
            'items',
            fn (Blueprint $t) => $t->unsignedBigInteger('tag_id')->nullable(),
            references: ['tag_id' => ['tags', 'set null']],
        );

        DB::table('items')->insert(['status' => 'draft', 'position' => 1, 'active' => true, 'kind' => 'a']);
        $this->expectException(QueryException::class);
        DB::table('items')->insert(['status' => 'draft', 'position' => 2, 'active' => true, 'kind' => 'x']);
    }

    public function test_add_columns_refuses_rebuild_on_sqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('nur SQLite');
        }
        $this->expectException(RuntimeException::class);
        StrictSchema::addColumns('items', fn (Blueprint $t) => $t->dropColumn('position'));
    }

    public function test_replace_checks_keeps_rows_and_indexes(): void
    {
        DB::table('items')->insert(['status' => 'draft', 'position' => 1, 'active' => true]);
        StrictSchema::addColumns('items', fn (Blueprint $t) => $t->string('kind', 10)->default('a'), ['kind' => ['items_kind_check', "\"kind\" in ('a', 'b')"]]);
        StrictSchema::replaceChecks('items', [
            'items_status_check' => "\"status\" in ('draft', 'published', 'archived') and (\"kind\" = 'b' or \"status\" <> 'archived')",
            'items_position_check' => '"position" > 0',
        ]);

        $this->assertSame(1, DB::table('items')->count());
        $this->assertTrue(Schema::hasIndex('items', ['status']));
        DB::table('items')->insert(['status' => 'archived', 'position' => 2, 'active' => true, 'kind' => 'b']);   // neue Regel erlaubt es
        foreach ([['status' => 'archived', 'position' => 3, 'kind' => 'a'], ['status' => 'draft', 'position' => 0, 'kind' => 'a'], ['status' => 'draft', 'position' => 4, 'kind' => 'x']] as $row) {
            try {
                DB::table('items')->insert([...$row, 'active' => true]);
                $this->fail('Erwartet: abgewiesen.');
            } catch (QueryException) {
                $this->assertSame(2, DB::table('items')->count());
            }
        }
        if (DB::getDriverName() === 'sqlite') {
            $this->assertStringEndsWith(') strict', strtolower((string) DB::scalar("select sql from sqlite_master where type = 'table' and name = 'items'")));
        }
    }

    public function test_replace_checks_leaves_table_when_a_row_breaks_the_rule(): void
    {
        DB::table('items')->insert(['status' => 'draft', 'position' => 0, 'active' => true]);
        try {
            StrictSchema::replaceChecks('items', ['items_position_check' => '"position" > 0']);
            $this->fail('Erwartet: abgewiesen.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('items')->count());
            $this->assertTrue(Schema::hasTable('items'));
        }
    }

    public function test_replace_checks_refuses_trigger_and_reference_on_sqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('nur SQLite');
        }
        Schema::create('tags', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->nullable()->constrained('items');
        });
        try {
            StrictSchema::replaceChecks('items', ['items_position_check' => '"position" > 0']);
            $this->fail('Erwartet: abgewiesen.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('verweist', $e->getMessage());
        }
        Schema::drop('tags');
        DB::statement('create trigger "items_touch" after insert on "items" begin select 1; end');

        $this->expectException(RuntimeException::class);
        StrictSchema::replaceChecks('items', ['items_position_check' => '"position" > 0']);
    }
}
