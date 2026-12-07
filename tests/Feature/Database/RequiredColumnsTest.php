<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedTest;

/** Pflichtspalten je Tabellenart (DB-Standard A3a, DB-E14; #62). */
final class RequiredColumnsTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['eduksx.manifest.standards.db' => '1.5']);
        TableKinds::reset();

        Schema::create('terms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('name');
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 64)->nullable();
            $t->integer('lock_version')->default(0);
            $t->timestamp('deleted_at')->nullable();
            $t->string('deleted_by_id', 64)->nullable();
            $t->index('organization_id');
        });
        StrictSchema::harden('terms');
        Schema::create('tags', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 64)->nullable();
        });
        StrictSchema::harden('tags');
        Schema::create('term_tag', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('term_id')->constrained();
            $t->foreignUuid('tag_id')->index()->constrained();
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
            $t->unique(['term_id', 'tag_id']);
        });
        StrictSchema::harden('term_tag');
        Schema::create('term_translations', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('term_id')->constrained();
            $t->string('locale', 2);
            $t->string('name');
            $t->string('translation_status', 20);
            $t->string('reviewed_by_id', 64)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['term_id', 'locale']);
        });
        StrictSchema::harden('term_translations');
        Schema::create('term_events', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id')->unique();
            $t->timestamp('occurred_at');
            $t->string('action', 20);
        });
        StrictSchema::harden('term_events');

        TableKinds::define([
            'terms' => TableKind::Organization,
            'tags' => ['kind' => 'main', 'immutable' => true],
            'term_tag' => TableKind::Link,
            'term_translations' => TableKind::Translation,
            'term_events' => TableKind::Log,
        ]);
    }

    protected function tearDown(): void
    {
        TableKinds::reset();
        parent::tearDown();
    }

    public function test_conforming_tables_pass(): void
    {
        $this->assertRequiredColumnsConform();
    }

    public function test_missing_kind_is_reported(): void
    {
        Schema::create('notes', fn (Blueprint $t) => $t->id());

        $this->assertFailsWith('«notes»: Tabellenart fehlt', fn () => $this->assertRequiredColumnsConform());
        $this->assertRequiredColumnsConform(['notes']);
    }

    public function test_main_object_rules(): void
    {
        Schema::create('notes', function (Blueprint $t) {
            $t->id();
            $t->uuid('organization_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        TableKinds::define(['notes' => TableKind::Organization]);

        $problems = implode("\n", TableKinds::problems('notes'));
        foreach (['«created_by_id» fehlt', '«updated_by_id» fehlt', '«lock_version» fehlt', '«deleted_by_id» fehlt',
            '«id» muss eine UUID sein', '«organization_id» muss NOT NULL sein'] as $needle) {
            $this->assertStringContainsString($needle, $problems);
        }
    }

    public function test_personal_needs_user_id(): void
    {
        TableKinds::define(['tags' => ['kind' => TableKind::Personal, 'immutable' => true]]);

        $this->assertSame(['Tabelle «tags» (Hauptobjekt (persönlich)): Pflichtspalte «user_id» fehlt (A3a).'], TableKinds::problems('tags'));
    }

    public function test_link_needs_unique_pair(): void
    {
        Schema::create('note_tag', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('term_id')->index()->constrained();
            $t->foreignUuid('tag_id')->index()->constrained();
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
        });
        TableKinds::define(['note_tag' => TableKind::Link]);

        $this->assertStringContainsString('ohne UNIQUE über das Paar', implode("\n", TableKinds::problems('note_tag')));
    }

    public function test_translation_rules(): void
    {
        Schema::create('tag_translations', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('tag_id')->index()->constrained();
            $t->string('locale', 2);
            $t->timestamps();
        });
        TableKinds::define(['tag_translations' => TableKind::Translation]);

        $problems = implode("\n", TableKinds::problems('tag_translations'));
        $this->assertStringContainsString('«translation_status» fehlt', $problems);
        $this->assertStringContainsString('UNIQUE (tag_id, locale) fehlt', $problems);
    }

    public function test_log_must_not_have_updated_at(): void
    {
        Schema::create('note_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestamps();
        });
        TableKinds::define(['note_events' => TableKind::Log]);

        $problems = implode("\n", TableKinds::problems('note_events'));
        $this->assertStringContainsString('«event_id» fehlt', $problems);
        $this->assertStringContainsString('Protokolle sind unveränderlich', $problems);
        $this->assertStringContainsString('als fortlaufende Zahl erwartet', $problems);
    }

    public function test_helper_has_no_rules(): void
    {
        Schema::create('import_cache', fn (Blueprint $t) => $t->string('key')->primary());
        TableKinds::define(['import_cache' => TableKind::Helper]);

        $this->assertSame([], TableKinds::problems('import_cache'));
    }

    public function test_skipped_before_standard_1_4(): void
    {
        config(['eduksx.manifest.standards.db' => '1.3']);
        Schema::create('notes', fn (Blueprint $t) => $t->id());

        try {
            $this->assertRequiredColumnsConform();
        } catch (SkippedTest $e) {
            $this->assertStringContainsString('DB-Standard 1.3', $e->getMessage());

            return;
        }
        $this->fail('Prüfung hätte übersprungen werden müssen.');
    }

    public function test_core_tables_are_exempt(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->artisan('migrate')->run();

        $this->assertTrue(Schema::hasTable('security_events'));
        $this->assertRequiredColumnsConform();
    }

    private function assertFailsWith(string $needle, callable $check): void
    {
        try {
            $check();
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString($needle, $e->getMessage());

            return;
        }
        $this->fail("Konformitätstest hätte «{$needle}» melden müssen.");
    }
}
