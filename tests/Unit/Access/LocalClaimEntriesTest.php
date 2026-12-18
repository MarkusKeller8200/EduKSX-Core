<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\LocalClaim;
use PHPUnit\Framework\TestCase;

/**
 * Einträge des lokalen Claims aus einer Zuweisung (docs/KONZEPT-ROLLEN.md «Mit und ohne Ident»; R2, R27, E45).
 * Jeder Test nennt die Regel, die er belegt (R35).
 */
final class LocalClaimEntriesTest extends TestCase
{
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const ID = '0193a1b2-0000-7000-8000-0000000000b1';

    private const MAPPING = ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher', 'reader']];

    /**
     * @param  array<string, string>  $scopes
     */
    private static function person(string $role, array $scopes = ['class' => 'class-3a'], ?DateTimeImmutable $until = null): Assignment
    {
        return new Assignment('person', 'konto-17', self::ORG, $role, [], $scopes, new DateTimeImmutable('2026-08-17T00:00:00Z'), $until);
    }

    /** R2, R27: Die Modulrollen der zugewiesenen Rolle gelten direkt, die der Elternrollen als geerbt, je mit ihrer Quellrolle. */
    public function test_direct_and_inherited_roles(): void
    {
        $entries = LocalClaim::entries(self::ID, self::person('pedagogy.class_teacher'), ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher']]);

        $this->assertSame([
            ['role' => 'class_teacher', 'scopes' => ['class' => 'class-3a'], 'inherited' => false, 'assignment' => self::ID, 'source_role' => 'pedagogy.class_teacher'],
            ['role' => 'reader', 'scopes' => ['class' => 'class-3a'], 'inherited' => true, 'assignment' => self::ID, 'source_role' => 'pedagogy.teacher'],
        ], $entries);
    }

    /** R27: Steht dieselbe Modulrolle direkt und geerbt in der Zuordnung, zählt der direkte Weg. */
    public function test_direct_role_wins_over_inherited(): void
    {
        $entries = LocalClaim::entries(self::ID, self::person('pedagogy.class_teacher'), self::MAPPING);

        $this->assertCount(2, $entries);
        $this->assertSame(['class_teacher', 'reader'], array_column($entries, 'role'));
        $this->assertSame([false, false], array_column($entries, 'inherited'));
    }

    /** R9: Der Ablauf der Zuweisung steht im Eintrag, in UTC. */
    public function test_expiry_is_carried(): void
    {
        $entries = LocalClaim::entries(self::ID, self::person('pedagogy.teacher', ['site' => 'site-nord'], new DateTimeImmutable('2027-08-01T02:00:00+02:00')), self::MAPPING);

        $this->assertSame('2027-08-01T00:00:00Z', $entries[0]['valid_until']);
    }

    /** R34: Ohne Zuordnung, mit einer eigenen Rolle der Schule oder mit unlesbarer Zuordnung entsteht kein Eintrag. */
    public function test_no_mapping_no_entry(): void
    {
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('administration.clerk'), self::MAPPING));
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('org.pedagogy.library_lead'), self::MAPPING));
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('pedagogy.teacher'), ['pedagogy.teacher' => 'reader']));
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('pedagogy.teacher'), ['pedagogy.teacher' => [17]]));
    }

    /** E45: Zuweisungen auf einzelne Lernende oder Beziehungen stehen nie im Token; lokal geben sie noch nichts frei. */
    public function test_reference_scopes_are_not_issued(): void
    {
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('pedagogy.teacher', ['pupil' => 'p-1']), self::MAPPING));
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('pedagogy.teacher', ['class' => 'class-3a', 'relation' => 'r-1']), self::MAPPING));
        $this->assertSame([], LocalClaim::entries(self::ID, self::person('pedagogy.teacher', ['unbekannt' => 'x']), self::MAPPING));
    }

    /** E36: Ein Servicekonto erhält lokal noch keinen Claim. */
    public function test_service_accounts_are_not_issued(): void
    {
        $service = new Assignment('service', 'dienst-export', self::ORG, null, ['reader'], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-08-01T00:00:00Z'), 'Auftrag 2026-031');

        $this->assertSame([], LocalClaim::entries(self::ID, $service, self::MAPPING));
    }

    /** R36: Ein Eintrag aus einer Delegation trägt das Kennzeichen und die Quellzuweisung, damit nur delegierbare Rechte gelten. */
    public function test_delegation_is_marked(): void
    {
        $source = '0193A1B2-0000-7000-8000-0000000000A9';
        $delegation = new Assignment('person', 'konto-19', self::ORG, 'pedagogy.teacher', [], ['class' => 'class-3a'],
            new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2027-02-01T00:00:00Z'), null, null, $source);

        $entries = LocalClaim::entries(self::ID, $delegation, self::MAPPING);

        $this->assertCount(1, $entries);
        $this->assertTrue($entries[0]['delegated']);
        $this->assertSame(strtolower($source), $entries[0]['delegated_from']);
        $this->assertFalse(isset(LocalClaim::entries(self::ID, self::person('pedagogy.teacher'), self::MAPPING)[0]['delegated']));
    }
}
