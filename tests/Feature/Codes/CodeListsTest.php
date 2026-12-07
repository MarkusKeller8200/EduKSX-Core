<?php

namespace EduKSX\Core\Tests\Feature\Codes;

use EduKSX\Core\Codes\Canton;
use EduKSX\Core\Codes\CodeLists;
use EduKSX\Core\Codes\Languages;
use EduKSX\Core\Codes\SchoolCycle;
use EduKSX\Core\Codes\SchoolLevel;
use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/** Codelisten in Core (DB-Standard E4, DB-E17; #62). */
final class CodeListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_languages(): void
    {
        $this->assertCount(184, Languages::ALL);
        $this->assertSame('Deutsch', Languages::label('de'));
        $this->assertSame('Rätoromanisch', Languages::label('rm'));
        $this->assertTrue(Languages::valid('fr'));
        $this->assertFalse(Languages::valid('gsw'));
        $this->assertSame(['de', 'fr', 'it', 'en'], Languages::PLATFORM);
        foreach (Languages::ALL as $code => $label) {
            $this->assertMatchesRegularExpression('/^[a-z]{2}$/', $code);
            $this->assertStringNotContainsString('ß', $label);
        }
        $this->assertTrue(Validator::make(['l' => 'es'], ['l' => Languages::rule()])->passes());
        $this->assertFalse(Validator::make(['l' => 'es'], ['l' => Languages::rule(platformOnly: true)])->passes());
    }

    public function test_edulog_values(): void
    {
        $this->assertSame(['primary', 'secondary1', 'secondary2', 'tertiary'], SchoolLevel::values());
        $this->assertSame(['0', '1', '2', '3'], SchoolCycle::values());
        $this->assertSame('Sekundarstufe I', SchoolLevel::Secondary1->label());
        $this->assertSame('3. Zyklus', SchoolCycle::from('3')->label());
        $this->assertSame([SchoolLevel::Primary, SchoolLevel::Secondary1], CodeLists::parseMulti(SchoolLevel::class, 'primary##secondary1'));
        $this->assertSame([SchoolCycle::Second, SchoolCycle::Third], CodeLists::parseMulti(SchoolCycle::class, ['2', '3##2', 'x', '']));
        $this->assertSame([], CodeLists::parseMulti(SchoolLevel::class, null));
    }

    public function test_cantons(): void
    {
        $this->assertCount(26, Canton::cases());
        $this->assertSame('Zürich', Canton::ZH->label());
        $this->assertSame('Zürich', Canton::options()['ZH']);
        $this->assertFalse(Validator::make(['c' => 'XX'], ['c' => Canton::rule()])->passes());
    }

    public function test_every_list_has_german_labels(): void
    {
        foreach (CodeLists::LISTS as $class) {
            $options = $class === Languages::class ? Languages::ALL : $class::options();
            $this->assertNotEmpty($options);
            foreach ($options as $value => $label) {
                $this->assertNotSame('', $label, "{$class}: {$value}");
            }
        }
    }

    public function test_check_rule_in_database(): void
    {
        Schema::create('code_demo', function (Blueprint $t) {
            $t->id();
            $t->string('canton', 2);
            $t->string('level', 16);
        });
        StrictSchema::harden('code_demo', [
            'code_demo_canton_check' => Canton::check('canton'),
            'code_demo_level_check' => SchoolLevel::check('level'),
        ]);

        DB::table('code_demo')->insert(['canton' => 'ZH', 'level' => 'primary']);
        $this->assertSame(1, DB::table('code_demo')->count());

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('code_demo')->insert(['canton' => 'XX', 'level' => 'primary']));
    }

    public function test_check_rejects_bad_column_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Canton::check('canton; drop table x');
    }
}
