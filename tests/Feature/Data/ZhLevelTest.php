<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\ZhLevel;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;

/** Stufen Kanton Zürich zu den Datenklassen (DB-Standard B2, DB-E19; #62). */
final class ZhLevelTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    protected function tearDown(): void
    {
        DataClasses::reset();
        parent::tearDown();
    }

    public function test_mapping_of_data_classes(): void
    {
        $this->assertSame(ZhLevel::Public, DataClass::Public->zhLevel());
        $this->assertSame(ZhLevel::Internal, DataClass::Internal->zhLevel());
        $this->assertSame(ZhLevel::Internal, DataClass::Personal->zhLevel());
        $this->assertSame(ZhLevel::Confidential, DataClass::Sensitive->zhLevel());
        $this->assertSame(ZhLevel::Confidential, DataClass::Secret->zhLevel());
        $this->assertSame('vertraulich', ZhLevel::Confidential->label());
        $this->assertSame(ZhLevel::Confidential, ZhLevel::fromClassification('highly_sensitive'));
        $this->assertNull(ZhLevel::fromClassification(null));
    }

    public function test_highest_level_of_tables(): void
    {
        DataClasses::define([
            'terms' => ['id' => DataClass::Internal, 'name' => DataClass::Public],
            'reviews' => ['id' => DataClass::Internal, 'note' => DataClass::Sensitive],
        ]);

        $this->assertSame(ZhLevel::Internal, DataClasses::highestLevel(['terms']));
        $this->assertSame(ZhLevel::Confidential, DataClasses::highestLevel(['terms', 'reviews']));
        $this->assertSame(ZhLevel::Public, DataClasses::highestLevel([]));
    }

    public function test_classification_in_manifest_is_checked(): void
    {
        Schema::create('terms', function (Blueprint $t) {
            $t->id();
            $t->string('author_name');
        });
        DataClasses::define(['terms' => ['id' => DataClass::Internal, 'author_name' => DataClass::Personal]]);

        config(['eduksx.manifest.classification' => null]);
        $this->assertFailsWith('classification im Steckbrief fehlt', fn () => $this->assertClassificationConforms());

        config(['eduksx.manifest.classification' => 'public']);
        $this->assertFailsWith('tiefer als die höchste Stufe der Felder «internal»', fn () => $this->assertClassificationConforms());

        config(['eduksx.manifest.classification' => 'internal']);
        $this->assertClassificationConforms();
        config(['eduksx.manifest.classification' => 'confidential']);
        $this->assertClassificationConforms();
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
