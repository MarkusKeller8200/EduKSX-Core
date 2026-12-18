<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Access\RoleMatrix;
use PHPUnit\Framework\TestCase;

/**
 * Rollen-Rechte-Matrix nach dem Manifest Schema 2 (docs/KONZEPT-ROLLEN.md R10). Jeder Test nennt die Regel, die
 * er belegt (R35).
 */
final class RoleMatrixTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $ability = fn (string $label, bool $inheritable, bool $sensitive = false): array => [
            'label' => $label, 'inheritable' => $inheritable, 'delegable' => false, 'protection' => 'normal',
            'sensitive' => $sensitive, 'approval' => $sensitive, 'step_up' => false,
        ];

        return [
            'schema' => 2,
            'abilities' => [
                'pupils.read' => $ability('Lernende lesen', true),
                'pupils.contact' => $ability('Erziehungsberechtigte kontaktieren', false),
                'reports.read' => $ability('Berichte lesen', false, true),
                'pupils.read_protected' => ['protection' => 'privileged', 'elevated' => true] + $ability('Lernende: Felder mit erhöhtem Schutz lesen', false),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact', 'pupils.read_protected'], 'counsellor' => ['reports.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader', 'contact'], 'org.pedagogy.cycle3_head' => ['counsellor']],
            CustomRole::MANIFEST_KEY => ['org.pedagogy.cycle3_head' => 'pedagogy.teacher'],
        ];
    }

    /** R10, R2: Die Matrix nennt je Funktionsrolle die Rechte, die gelten, und ob sie direkt oder geerbt sind. */
    public function test_rows_show_direct_and_inherited_rights(): void
    {
        $rows = array_column(RoleMatrix::rows(self::manifest(), ['org.pedagogy.cycle3_head' => ['counsellor']]), null, 'function_role');

        $this->assertSame(['pupils.contact' => 'direct', 'pupils.read' => 'direct', 'pupils.read_protected' => 'direct'], array_column($rows['pedagogy.teacher']['abilities'], 'origin', 'key'));
        $this->assertSame(RoleMapping::STANDARD, $rows['pedagogy.teacher']['state']);
        $this->assertSame(['pupils.read' => 'inherited'], array_column($rows['pedagogy.class_teacher']['abilities'], 'origin', 'key'));
        $head = $rows['org.pedagogy.cycle3_head'];
        $this->assertSame('pedagogy.teacher', $head['base']);
        $this->assertSame(RoleMapping::INDIVIDUAL, $head['state']);
        $this->assertSame(['pupils.read' => 'inherited', 'reports.read' => 'direct'], array_column($head['abilities'], 'origin', 'key'));
        $this->assertFalse(isset($rows['finance.accountant']));   // ohne Recht im Modul keine Zeile
    }

    /** R10: Als Tabelle steht je Funktionsrolle und Recht eine Zeile mit den Eigenschaften des Rechts. */
    public function test_table_has_one_line_per_role_and_right(): void
    {
        $table = RoleMatrix::table(RoleMatrix::rows(self::manifest(), ['org.pedagogy.cycle3_head' => ['counsellor']]));

        foreach ($table as $line) {
            $this->assertCount(count(RoleMatrix::HEADER), $line);
        }
        $this->assertTrue(in_array(
            ['org.pedagogy.cycle3_head', 'pedagogy.teacher', 'angepasst', 'counsellor', 'reports.read', 'Berichte lesen', 'direkt', 'normal', 'ja', 'nein', 'ja', 'nein'],
            $table,
            true,
        ));
    }

    /** E77 n, R10: Matrix und Export zeigen «erhöhter Schutz» als eigenes Merkmal, getrennt von «besonders schützenswert». */
    public function test_elevated_is_its_own_column(): void
    {
        $rows = array_column(RoleMatrix::rows(self::manifest()), null, 'function_role');
        $flags = array_column($rows['pedagogy.teacher']['abilities'], null, 'key');
        $this->assertTrue($flags['pupils.read_protected']['elevated']);
        $this->assertFalse($flags['pupils.read_protected']['sensitive']);
        $this->assertFalse($flags['pupils.read']['elevated']);

        $this->assertContains('Erhöhter Schutz', RoleMatrix::HEADER);
        $column = array_search('Erhöhter Schutz', RoleMatrix::HEADER, true);
        $lines = array_column(RoleMatrix::table([$rows['pedagogy.teacher']]), null, 4);
        $this->assertSame('ja', $lines['pupils.read_protected'][$column]);
        $this->assertSame('nein', $lines['pupils.read'][$column]);
    }
}
