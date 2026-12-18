<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Purposes;
use EduKSX\Core\Tests\TestCase;
use InvalidArgumentException;

/** Rahmenliste der Datenklassen und Hilfen für Zwecke (#187). */
final class PurposesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Purposes::reset();
        DataClasses::reset();
    }

    protected function tearDown(): void
    {
        Purposes::reset();
        DataClasses::reset();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function purpose(array $tables): array
    {
        return [
            'purpose' => 'Zweck', 'basis' => 'Auftrag', 'scope' => 'global', 'subjects' => 'keine',
            'recipients' => 'öffentlich', 'retention' => 'dauerhaft', 'tables' => $tables, 'operations' => [],
        ];
    }

    public function test_framework_tables_listed(): void
    {
        $this->assertContains('sessions', DataClasses::FRAMEWORK);
        $this->assertContains('migrations', DataClasses::FRAMEWORK);
        $this->assertNotContains('data_changes', DataClasses::FRAMEWORK);
    }

    public function test_of_finds_the_purpose_of_a_table(): void
    {
        Purposes::define(['directory' => $this->purpose(['terms', 'categories'])]);

        $this->assertSame('directory', Purposes::of('terms'));
        $this->assertNull(Purposes::of('users'));
    }

    public function test_define_requires_all_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Purposes::define(['directory' => ['purpose' => 'x']]);
    }

    public function test_problems_report_missing_and_duplicate_tables(): void
    {
        Purposes::define([
            'a' => $this->purpose(['terms']),
            'b' => $this->purpose(['terms', 'users']),
        ]);

        $problems = Purposes::problems(['terms', 'users', 'orders', 'sessions', 'sqlite_sequence']);

        $this->assertSame(['orders'], $problems['missing']);
        $this->assertSame(['terms'], $problems['duplicate']);
    }

    public function test_highest_class_of_a_table(): void
    {
        DataClasses::define(['terms' => ['id' => DataClass::Internal, 'name' => DataClass::Public, 'owner' => DataClass::Personal]]);

        $this->assertSame(DataClass::Personal, Purposes::highestClass('terms'));
        $this->assertSame(DataClass::Public, Purposes::highestClass('unknown'));
    }
}
