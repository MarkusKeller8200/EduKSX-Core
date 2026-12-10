<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Codes\SchoolLevel;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Module;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedTest;

/** Deutsche Beschreibungen (DB-Standard A8, DB-E13; #62) und Versionsbindung der Standards (E5). */
final class DescriptionsTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['eduksx.manifest.standards' => ['db' => '1.5', 'api' => '1.1.1']]);
        Descriptions::reset();
        Schema::create('classes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('name');
            $t->integer('student_count');
            $t->string('level', 20);
            $t->string('status', 20);
            $t->timestamps();
        });
        StrictSchema::harden('classes');
        Descriptions::define([
            'classes' => [
                'table' => ['Klasse eines Schuljahrs', 'Organisation', 'erfasst in «Klassen»'],
                'columns' => [
                    'name' => 'Klassenname',
                    'student_count' => ['Schülerzahl', 'Eingabe in «Klassen», für Klassengrösse'],
                    'level' => ['Stufe', 'aus Edulog', SchoolLevel::class],
                    'status' => ['Status', '', ['draft' => 'Entwurf', 'submitted' => 'eingereicht']],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Descriptions::reset();
        parent::tearDown();
    }

    public function test_core_tables_are_fully_described(): void
    {
        foreach (DataClasses::CORE as $table => $columns) {
            $this->assertArrayHasKey($table, CoreDescriptions::TABLES, $table);
            $this->assertSame([], Descriptions::problems($table, array_keys($columns)), $table);
        }
        $this->assertSame([], array_diff(array_keys(CoreDescriptions::COLUMNS), array_keys(DataClasses::CORE)), 'Beschreibung ohne Tabelle');
    }

    public function test_module_description_passes(): void
    {
        $this->assertDescriptionsComplete();
        $this->assertSame('Schülerzahl – Eingabe in «Klassen», für Klassengrösse', Descriptions::comment('classes', 'student_count'));
        $this->assertSame('Organisation – Verweis auf die Organisation (Plattform-ID, B1)', Descriptions::comment('classes', 'organization_id'));
        $this->assertSame('Klasse eines Schuljahrs – Organisation – erfasst in «Klassen»', Descriptions::comment('classes'));
        $this->assertSame('Sekundarstufe I', Descriptions::column('classes', 'level')['values']['secondary1']);
    }

    public function test_reports_missing_descriptions(): void
    {
        Schema::create('rooms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('label');
        });
        Descriptions::define(['classes' => ['columns' => ['status' => ['Status', '', ['draft' => '']]]]]);

        $this->assertFailsWith('«rooms»: deutsche Beschreibung fehlt', fn () => $this->assertDescriptionsComplete());
        $this->assertFailsWith('«rooms.label»: deutscher Begriff fehlt', fn () => $this->assertDescriptionsComplete());
        $this->assertFailsWith('Wert «draft» von «classes.status»: deutsches Label fehlt', fn () => $this->assertDescriptionsComplete());
    }

    public function test_usage_needed_at_column_or_table(): void
    {
        Descriptions::define(['classes' => ['table' => ['Klasse', 'Organisation']]]);

        $this->assertSame(['Spalte «classes.name»: Herkunft bzw. Verwendung fehlt (bei Spalte oder Tabelle, A8).'],
            array_values(array_filter(Descriptions::problems('classes', ['name', 'student_count', 'id']))));
    }

    public function test_term_is_required(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Descriptions::define(['classes' => ['columns' => ['name' => ['', 'x']]]]);
    }

    public function test_binding_to_declared_standard(): void
    {
        config(['eduksx.manifest.standards' => null]);
        $this->assertSame('1.2.1', Module::standard('db'));
        $this->assertSame('1.5', Module::STANDARDS['db']);
        $this->assertSame(['db' => '1.2.1', 'api' => '1.1.1', 'core' => Module::coreVersion()], $this->get('/.well-known/eduksx-module.json')->json('standards'));

        Schema::create('rooms', fn (Blueprint $t) => $t->id());
        try {
            $this->assertDescriptionsComplete();
            $this->fail('Prüfung hätte übersprungen werden müssen.');
        } catch (SkippedTest $e) {
            $this->assertStringContainsString('DB-Standard 1.2.1', $e->getMessage());
        }
    }

    public function test_comment_on_postgresql(): void
    {
        StrictSchema::comment('classes');
        if (DB::getDriverName() !== 'pgsql') {
            $this->addToAssertionCount(1);   // SQLite: keine Kommentare

            return;
        }
        $this->assertSame('Klasse eines Schuljahrs – Organisation – erfasst in «Klassen»',
            DB::scalar("select obj_description('classes'::regclass, 'pg_class')"));
        $this->assertSame('Schülerzahl – Eingabe in «Klassen», für Klassengrösse',
            DB::scalar("select col_description('classes'::regclass, (select attnum from pg_attribute where attrelid = 'classes'::regclass and attname = 'student_count'))"));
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
