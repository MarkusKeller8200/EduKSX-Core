<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\ReviewCycle;
use PHPUnit\Framework\TestCase;

/**
 * Fristen der Überprüfung zum Schuljahreswechsel (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang»; R9, E28, E48).
 * Jeder Test nennt die Regel, die er belegt (R35).
 */
final class ReviewCycleTest extends TestCase
{
    private static function cycle(string $now): ReviewCycle
    {
        return ReviewCycle::at(new DateTimeImmutable($now), new DateTimeZone('Europe/Zurich'));
    }

    private static function zurich(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Zurich'));
    }

    /** E28, E48: Erinnerung ab 1. Juni, Sperre 30 Tage nach Schuljahresbeginn (1. August), Ausnahme 30 weitere Tage. */
    public function test_dates_follow_the_school_year(): void
    {
        $cycle = self::cycle('2027-07-10T09:00:00Z');

        $this->assertEquals(self::zurich('2027-06-01 00:00:00'), $cycle->opens);
        $this->assertEquals(self::zurich('2027-08-01 00:00:00'), $cycle->start);
        $this->assertEquals(self::zurich('2027-08-31 00:00:00'), $cycle->deadline);
        $this->assertEquals(self::zurich('2027-09-30 00:00:00'), $cycle->graceEnd);
    }

    /** R9: Vor dem 1. Juni gilt noch der Durchgang des Vorjahrs; die Grenze liegt auf Mitternacht in Zürich. */
    public function test_cycle_changes_on_the_first_of_june(): void
    {
        $this->assertEquals(self::zurich('2026-06-01 00:00:00'), self::cycle('2027-03-01T12:00:00Z')->opens);
        $this->assertEquals(self::zurich('2026-06-01 00:00:00'), self::cycle('2027-05-31T21:59:59Z')->opens);
        $this->assertEquals(self::zurich('2027-06-01 00:00:00'), self::cycle('2027-05-31T22:00:00Z')->opens);
    }

    /** E28: Bestätigt ist, was seit dem 1. Juni bestätigt, genehmigt oder erfasst wurde; Älteres zählt nicht. */
    public function test_confirmation_counts_from_the_first_of_june(): void
    {
        $cycle = self::cycle('2027-08-15T09:00:00Z');

        $this->assertFalse($cycle->confirmed(null, null, self::zurich('2026-09-01 08:00:00')));
        $this->assertFalse($cycle->confirmed(self::zurich('2027-05-31 23:59:59')));
        $this->assertTrue($cycle->confirmed(self::zurich('2027-06-01 00:00:00'), null));
        $this->assertTrue($cycle->confirmed(null, self::zurich('2027-08-10 08:00:00'), self::zurich('2026-09-01 08:00:00')));
        $this->assertFalse($cycle->confirmed());
    }

    /** E28, E48: fällig bis zur Frist, danach überfällig, nach 30 weiteren Tagen über die Ausnahme hinaus. */
    public function test_stage_follows_the_dates(): void
    {
        $cycle = self::cycle('2027-06-15T09:00:00Z');

        $this->assertSame(ReviewCycle::DUE, $cycle->stage(self::zurich('2027-06-15 09:00:00')));
        $this->assertSame(ReviewCycle::DUE, $cycle->stage(self::zurich('2027-08-30 23:59:59')));
        $this->assertSame(ReviewCycle::OVERDUE, $cycle->stage(self::zurich('2027-08-31 00:00:00')));
        $this->assertSame(ReviewCycle::OVERDUE, $cycle->stage(self::zurich('2027-09-29 23:59:59')));
        $this->assertSame(ReviewCycle::ESCALATED, $cycle->stage(self::zurich('2027-09-30 00:00:00')));
        $this->assertSame(ReviewCycle::ESCALATED, self::cycle('2028-03-01T09:00:00Z')->stage(self::zurich('2028-03-01 09:00:00')));
    }

    /** F125: Ein Beginn im Durchgang gibt mindestens 30 Tage; früher als für alle anderen endet die Frist nie. */
    public function test_later_beginning_moves_the_deadline(): void
    {
        $cycle = self::cycle('2027-10-15T09:00:00Z');

        $this->assertSame($cycle, $cycle->forBeginning(self::zurich('2026-08-17 00:00:00')));
        $this->assertSame($cycle, $cycle->forBeginning(self::zurich('2027-08-01 09:00:00')));
        $late = $cycle->forBeginning(self::zurich('2027-10-01 09:00:00'));
        $this->assertEquals(self::zurich('2027-10-31 00:00:00'), $late->deadline);
        $this->assertEquals(self::zurich('2027-11-30 00:00:00'), $late->graceEnd);
        $this->assertEquals($cycle->opens, $late->opens);
        $this->assertSame(ReviewCycle::DUE, $late->stage(self::zurich('2027-10-30 23:59:59')));
        $this->assertSame(ReviewCycle::OVERDUE, $late->stage(self::zurich('2027-10-31 00:00:00')));
    }

    /** E26: Genehmigende Stellen sind genau die Rollen, die in der Vorlage genehmigen dürfen. */
    public function test_approving_roles_match_the_template(): void
    {
        $approving = array_values(array_filter(AccessAdministration::roles(),
            fn (string $role): bool => AccessAdministration::grants($role, AccessAdministration::APPROVALS_APPROVE)));

        $this->assertEqualsCanonicalizing($approving, ReviewCycle::APPROVING_ROLES);
    }
}
