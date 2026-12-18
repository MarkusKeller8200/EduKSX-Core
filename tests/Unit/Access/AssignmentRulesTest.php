<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRules;
use PHPUnit\Framework\TestCase;

/**
 * Regeln der lokalen Vergabe (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», Etappe 2b, #156). Jeder Test nennt die
 * Regel, die er belegt (R35). Nur erfundene Daten.
 */
final class AssignmentRulesTest extends TestCase
{
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    /**
     * @param  array<string, mixed>  $override
     */
    private static function assignment(array $override = []): Assignment
    {
        $values = [...[
            'actor' => 'person', 'subject' => 'konto-17', 'organizationId' => self::ORG, 'functionRole' => 'pedagogy.principal',
            'moduleRoles' => [], 'scopes' => ['site' => 'site-nord'], 'validFrom' => new DateTimeImmutable('2026-08-17T00:00:00Z'),
            'validUntil' => null, 'basis' => null, 'substituteFor' => null, 'delegatedFrom' => null,
        ], ...$override];

        return new Assignment(...$values);
    }

    /** R1, R9: Eine Funktionsrolle mit Geltungsbereich ohne Enddatum ist zulässig; sie wird zum Schuljahreswechsel überprüft. */
    public function test_plain_assignment_is_valid(): void
    {
        $this->assertSame([], AssignmentRules::problems(self::assignment()));
        $this->assertFalse(AssignmentRules::expiryRequired(self::assignment()));
    }

    /** Beginn inklusiv, Ende exklusiv: Eine befristete Zuweisung endet exakt zum Ablaufzeitpunkt. */
    public function test_validity_ends_exactly(): void
    {
        $assignment = self::assignment(['validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')]);

        $this->assertFalse($assignment->validAt(new DateTimeImmutable('2026-08-16T23:59:59Z')));
        $this->assertTrue($assignment->validAt(new DateTimeImmutable('2026-08-17T00:00:00Z')));
        $this->assertTrue($assignment->validAt(new DateTimeImmutable('2027-07-31T23:59:59Z')));
        $this->assertFalse($assignment->validAt(new DateTimeImmutable('2027-08-01T00:00:00Z')));
    }

    /** R20, S2, S10: Nur zuweisbare Grundrollen und eigene Rollen mit gültigem Schlüssel; nie ein Bereich. */
    public function test_role_must_be_assignable(): void
    {
        foreach (['pedagogy', 'person', 'pedagogy.unbekannt', 'org.pedagogy', ''] as $role) {
            $this->assertNotSame([], AssignmentRules::problems(self::assignment(['functionRole' => $role])), $role);
        }
        $this->assertSame([], AssignmentRules::problems(self::assignment(['functionRole' => 'org.pedagogy.library_lead'])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['functionRole' => null])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['moduleRoles' => ['reader']])));
    }

    /** R17, R22, R34: Mindestens ein Geltungsbereich mit bekanntem Typ; «organization» nennt die Zielorganisation. */
    public function test_scopes_must_be_known_and_inside_the_organization(): void
    {
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['scopes' => []])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['scopes' => ['gebaeude' => 'x']])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['scopes' => ['site' => ' ']])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['scopes' => ['organization' => '0193a1b2-0000-7000-8000-00000000b002']])));
        $this->assertSame([], AssignmentRules::problems(self::assignment(['scopes' => ['organization' => self::ORG]])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['organizationId' => '00000000-0000-0000-0000-000000000000'])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['organizationId' => 'schule'])));
    }

    /** R9, E35: Enddatum Pflicht bei Vikariat, Praktikum, Zivildienst, Übertritt, Stellvertretung, Delegation und bei Klasse, Gruppe, Kurs. */
    public function test_expiry_is_required_for_temporary_assignments(): void
    {
        $cases = [
            ['functionRole' => 'pedagogy.short_term_substitute'], ['functionRole' => 'pedagogy.long_term_substitute'],
            ['functionRole' => 'pedagogy.intern'], ['functionRole' => 'pedagogy.civilian_service'],
            ['functionRole' => 'transition.teacher', 'basis' => 'Übertritt 2027'], ['functionRole' => 'org.transition.helper', 'basis' => 'Übertritt 2027'],
            ['substituteFor' => 'konto-9'], ['delegatedFrom' => 'a-4'], ['scopes' => ['class' => 'class-3a']],
            ['scopes' => ['site' => 'site-nord', 'course' => 'kurs-7']],
        ];
        foreach ($cases as $case) {
            $this->assertTrue(in_array('Diese Zuweisung braucht ein Enddatum (R9).', AssignmentRules::problems(self::assignment($case)), true), (string) json_encode($case));
            $this->assertSame([], AssignmentRules::problems(self::assignment([...$case, 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')])), (string) json_encode($case));
        }
    }

    /** Gültigkeit in UTC, Ende nach dem Beginn. */
    public function test_validity_must_be_utc_and_ordered(): void
    {
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['validUntil' => new DateTimeImmutable('2026-08-17T00:00:00Z')])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['validFrom' => new DateTimeImmutable('2026-08-17T00:00:00', new DateTimeZone('Europe/Zurich'))])));
    }

    /** E49: Zuweisungen in `provider`, `external`, `partner` und `transition` brauchen die Grundlage; auch eigene Rollen dieser Bereiche. */
    public function test_basis_is_required_in_four_areas(): void
    {
        $until = new DateTimeImmutable('2027-08-01T00:00:00Z');
        foreach (['provider.it_support', 'external.school_doctor', 'partner.private_school', 'transition.teacher', 'org.external.coach'] as $role) {
            $this->assertNotSame([], AssignmentRules::problems(self::assignment(['functionRole' => $role, 'validUntil' => $until])), $role);
            $this->assertNotSame([], AssignmentRules::problems(self::assignment(['functionRole' => $role, 'validUntil' => $until, 'basis' => '  '])), $role);
            $this->assertSame([], AssignmentRules::problems(self::assignment(['functionRole' => $role, 'validUntil' => $until, 'basis' => 'Vertrag V-2026-01'])), $role);
        }
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['basis' => str_repeat('x', 201)])));
    }

    /** Servicekonto: Modulrollen direkt, keine Funktionsrolle, immer befristet und mit Grundlage; nie Stellvertretung (E36). */
    public function test_service_account_gets_module_roles_with_expiry_and_basis(): void
    {
        $service = ['actor' => 'service', 'subject' => 'dienst-export', 'functionRole' => null, 'moduleRoles' => ['exporter'],
            'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z'), 'basis' => 'Auftrag A-12'];

        $this->assertSame([], AssignmentRules::problems(self::assignment($service)));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'validUntil' => null])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'basis' => null])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'functionRole' => 'pedagogy.teacher'])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'moduleRoles' => []])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'moduleRoles' => ['Export Rolle']])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'substituteFor' => 'konto-9'])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment([...$service, 'actor' => 'guest'])));
    }

    /** Datenminimierung: Die Referenz des Kontos ist nie eine Adresse; niemand vertritt sich selbst (E30). */
    public function test_subject_is_a_reference_and_nobody_substitutes_themselves(): void
    {
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['subject' => 'person@schule.example'])));
        $this->assertNotSame([], AssignmentRules::problems(self::assignment(['substituteFor' => 'konto-17', 'validUntil' => new DateTimeImmutable('2027-01-01T00:00:00Z')])));
    }

    /** R25, E47: Kontrolle und Verwaltung liegen nie bei derselben Person, in beiden Richtungen. */
    public function test_governance_never_with_org_admin_or_system_admin(): void
    {
        $this->assertNotSame([], AssignmentRules::combinationProblems(self::assignment(['functionRole' => 'governance.auditor']), ['org_admin']));
        $this->assertNotSame([], AssignmentRules::combinationProblems(self::assignment(['functionRole' => 'org_admin']), ['pedagogy.teacher', 'governance.data_owner']));
        $this->assertNotSame([], AssignmentRules::combinationProblems(self::assignment(['functionRole' => 'ict.system_admin']), ['org.governance.pruefstelle']));
        $this->assertSame([], AssignmentRules::combinationProblems(self::assignment(['functionRole' => 'org_admin']), ['pedagogy.principal']));
        $this->assertSame([], AssignmentRules::combinationProblems(self::assignment(['functionRole' => 'governance.data_owner']), ['administration.head']));
    }

    /** `governance.subject_access` nur zusätzlich zu einer Rolle der Schulverwaltung. */
    public function test_subject_access_needs_an_administration_role(): void
    {
        $assignment = self::assignment(['functionRole' => 'governance.subject_access']);

        $this->assertNotSame([], AssignmentRules::combinationProblems($assignment, []));
        $this->assertNotSame([], AssignmentRules::combinationProblems($assignment, ['pedagogy.teacher']));
        $this->assertSame([], AssignmentRules::combinationProblems($assignment, ['administration.clerk']));
    }

    /** R6, E36: Niemand gibt sich selbst eine Rolle ohne eine zweite Person, auch keine normale. */
    public function test_own_assignment_needs_a_second_person(): void
    {
        $this->assertNotSame([], AssignmentRules::grantProblems(self::assignment(), 'konto-17', null, false));
        $this->assertSame([], AssignmentRules::grantProblems(self::assignment(), 'konto-17', 'konto-3', false));
        $this->assertSame([], AssignmentRules::grantProblems(self::assignment(), 'konto-2', null, false));
    }

    /** E43, R32, E26: Sensible Zuweisungen brauchen eine unabhängige zweite Person; nie die antragstellende, begünstigte oder vertretene. */
    public function test_sensitive_assignment_needs_an_independent_approver(): void
    {
        $assignment = self::assignment(['substituteFor' => 'konto-9', 'validUntil' => new DateTimeImmutable('2027-01-01T00:00:00Z')]);

        $this->assertNotSame([], AssignmentRules::grantProblems($assignment, 'konto-2', null, true));
        foreach (['konto-2', 'konto-17', 'konto-9'] as $approver) {
            $this->assertNotSame([], AssignmentRules::grantProblems($assignment, 'konto-2', $approver, true), $approver);
        }
        $this->assertSame([], AssignmentRules::grantProblems($assignment, 'konto-2', 'konto-3', true));
    }
}
