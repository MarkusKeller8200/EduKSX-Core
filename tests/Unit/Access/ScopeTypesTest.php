<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\ScopeTypes;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Typen der Geltungsbereiche (docs/KONZEPT-ROLLEN.md «Geltungsbereiche und Bedingungen», E34, E35, E45; #148). */
final class ScopeTypesTest extends TestCase
{
    /** E34, F123: 16 Typen mit festen Schlüsseln; Standort (`site`) und Einheit (`unit`) sind getrennt. */
    public function test_types_of_the_concept(): void
    {
        $this->assertSame([
            'organization', 'site', 'unit', 'level', 'class', 'group', 'subject', 'course', 'module', 'pupil', 'relation',
            'self', 'transition', 'sending_organization', 'transition_class', 'transition_case',
        ], ScopeTypes::keys());
        $this->assertSame('Standort', ScopeTypes::label('site'));
        $this->assertFalse(ScopeTypes::has('campus'));
    }

    /** E34, R21: «enthält» wie in der Tabelle; alles andere sind eigene Dimensionen und enthalten nichts. */
    public function test_containment_follows_the_table(): void
    {
        $this->assertSame(['site', 'unit', 'class', 'group', 'course'], ScopeTypes::contained('organization'));
        $this->assertSame(['class', 'group', 'course'], ScopeTypes::contained('site'));
        $this->assertSame(['transition_class'], ScopeTypes::contained('transition'));
        $this->assertSame(['transition_class'], ScopeTypes::contained('sending_organization'));

        $this->assertTrue(ScopeTypes::contains('site', 'class'));
        $this->assertFalse(ScopeTypes::contains('class', 'site'), 'Ein Geltungsbereich weitet nie nach oben aus (R17).');
        $this->assertFalse(ScopeTypes::contains('site', 'site'));
        $this->assertFalse(ScopeTypes::contains('site', 'unit'));
        $this->assertFalse(ScopeTypes::contains('organization', 'transition_class'), 'Eine abgebende Gemeinde ist kein Standort der eigenen Schule.');
        foreach (['unit', 'level', 'class', 'group', 'subject', 'course', 'module', 'pupil', 'relation', 'self', 'transition_class', 'transition_case'] as $type) {
            $this->assertSame([], ScopeTypes::contained($type), $type);
        }
        foreach (['level', 'subject', 'module', 'pupil', 'relation', 'self'] as $dimension) {
            $this->assertFalse(ScopeTypes::contains('organization', $dimension), $dimension);
        }
    }

    /** E35: Klassen, Gruppen und Kurse gelten je Schuljahr. */
    public function test_school_year_types(): void
    {
        foreach (ScopeTypes::keys() as $type) {
            $this->assertSame(in_array($type, ['class', 'group', 'course'], true), ScopeTypes::perSchoolYear($type), $type);
        }
    }

    /** E45: `pupil` und `relation` stehen nie im Token. */
    public function test_pupil_and_relation_never_in_token(): void
    {
        foreach (ScopeTypes::keys() as $type) {
            $this->assertSame(! in_array($type, ['pupil', 'relation'], true), ScopeTypes::allowedInToken($type), $type);
        }
    }

    /** F123: Der einzelne Schulwechsel steht im Token, aber auf keiner Seite, und kein anderer Bereich schliesst ihn ein. */
    public function test_transition_case_is_hidden_and_stands_alone(): void
    {
        $this->assertTrue(ScopeTypes::allowedInToken('transition_case'));
        $this->assertSame(['pupil', 'relation', 'transition_case'], ScopeTypes::HIDDEN);
        foreach (ScopeTypes::keys() as $type) {
            $this->assertFalse(ScopeTypes::contains($type, 'transition_case'), $type);
        }
    }

    /** R34: Unbekannte Typen werden abgewiesen, nie stillschweigend als «enthält nichts» behandelt. */
    public function test_unknown_types_throw(): void
    {
        foreach ([
            fn () => ScopeTypes::label('campus'),
            fn () => ScopeTypes::contains('campus', 'class'),
            fn () => ScopeTypes::contains('site', 'campus'),
            fn () => ScopeTypes::contained('campus'),
            fn () => ScopeTypes::perSchoolYear('campus'),
            fn () => ScopeTypes::allowedInToken('campus'),
        ] as $call) {
            try {
                $call();
                $this->fail('Unbekannter Geltungsbereich hätte abgelehnt werden müssen.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
