<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\AccessAudit;
use PHPUnit\Framework\TestCase;

/**
 * Protokollpflicht nach E33 (docs/KONZEPT-ROLLEN.md «Sicherheitsprotokoll», E68; #148). Jeder Test nennt die Regel,
 * die er belegt (R35).
 */
final class AccessAuditTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function manifest(array $override = [], string $mode = 'organization'): array
    {
        return ['schema' => 2, 'mode' => $mode, 'abilities' => [
            'pupils.read' => [...['protection' => 'normal', 'sensitive' => false, 'audit' => false], ...$override],
            'access.roles.read' => ['protection' => 'normal', 'sensitive' => false, 'audit' => false],
        ]];
    }

    /** E33: Übrige erlaubte Zugriffe von Personen werden nicht einzeln protokolliert. */
    public function test_plain_access_of_a_person_is_not_audited(): void
    {
        $this->assertFalse(AccessAudit::required(self::manifest(), 'pupils.read', 'person', true));
    }

    /** E33: Jede Ablehnung ist protokollpflichtig. */
    public function test_every_denial_is_audited(): void
    {
        $this->assertTrue(AccessAudit::required(self::manifest(), 'pupils.read', 'person', false));
    }

    /** E33: Privilegierte und besonders schützenswerte Rechte und Rechte mit `audit` sind protokollpflichtig. */
    public function test_protected_sensitive_and_audit_abilities_are_audited(): void
    {
        foreach ([['protection' => 'privileged'], ['sensitive' => true], ['audit' => true]] as $override) {
            $this->assertTrue(AccessAudit::required(self::manifest($override), 'pupils.read', 'person', true), (string) json_encode($override));
        }
    }

    /** E33: Alle Zugriffe von Gästen und Servicekonten und alle Vorgänge der Rechteverwaltung sind protokollpflichtig. */
    public function test_guests_services_and_access_management_are_audited(): void
    {
        $this->assertTrue(AccessAudit::required(self::manifest(), 'pupils.read', 'guest', true));
        $this->assertTrue(AccessAudit::required(self::manifest(), 'pupils.read', 'service', true));
        $this->assertTrue(AccessAudit::required(self::manifest(), 'access.roles.read', 'person', true));
    }

    /** E65, R34: Im Plattformkontext, bei unbekanntem Recht und bei unlesbarem Manifest gilt die Protokollpflicht. */
    public function test_platform_and_unknown_are_audited(): void
    {
        $this->assertTrue(AccessAudit::required(self::manifest([], 'platform'), 'pupils.read', 'person', true));
        $this->assertTrue(AccessAudit::required(self::manifest(), 'pupils.delete', 'person', true));
        $this->assertTrue(AccessAudit::required([], 'pupils.read', 'person', true));
        $this->assertTrue(AccessAudit::required(self::manifest(['audit' => 'nein']), 'pupils.read', 'person', true));
    }
}
