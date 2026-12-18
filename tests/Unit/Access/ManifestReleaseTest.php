<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\ManifestRelease;
use PHPUnit\Framework\TestCase;

/**
 * Lebenszyklus eines Moduls als reine Regeln (docs/KONZEPT-ROLLEN.md «Lebenszyklus eines Moduls»). Jeder Test nennt
 * die Regel, die er belegt (R35).
 */
final class ManifestReleaseTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $flags
     * @return array<string, mixed>
     */
    private static function ability(array $flags = []): array
    {
        return [...['protection' => 'normal', 'sensitive' => false, 'approval' => false, 'actors' => ['person'], 'step_up' => false, 'label' => 'Recht'], ...$flags];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return [
            'abilities' => [
                'pupils.read' => self::ability(),
                'pupils.contact' => self::ability(),
                'reports.read' => self::ability(['sensitive' => true]),
                'settings.update' => self::ability(['protection' => 'privileged']),
                'guests.info' => self::ability(['actors' => ['person', 'guest']]),
                'export.run' => self::ability(['actors' => ['service']]),
                'grades.sign' => self::ability(['approval' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact']],
        ];
    }

    /** R29: Ein Recht, das ein Update einer schon zugewiesenen Modulrolle gibt, wirkt erst nach der Freigabe. */
    public function test_new_right_in_a_role_waits(): void
    {
        $released = ManifestRelease::snapshot(self::manifest());
        $update = self::manifest();
        $update['roles']['reader'] = ['pupils.read', 'reports.read'];
        $update['roles']['manager'] = ['settings.update'];

        $this->assertSame([], ManifestRelease::pending(self::manifest(), $released));
        $this->assertSame(['manager' => ['settings.update'], 'reader' => ['reports.read']], ManifestRelease::pending($update, $released));
        $this->assertSame(['contact' => ['pupils.contact'], 'manager' => [], 'reader' => ['pupils.read']], ManifestRelease::filter($update, $released)['roles']);
        $this->assertSame($update['roles'], ['reader' => ['pupils.read', 'reports.read'], 'contact' => ['pupils.contact'], 'manager' => ['settings.update']]);
    }

    /** R29, R28: Entfernte Rechte und Modulrollen sind sofort weg; ohne freigegebenen Stand gibt keine Modulrolle ein Recht. */
    public function test_removed_rights_are_gone_at_once(): void
    {
        $released = ManifestRelease::snapshot(self::manifest());
        $update = self::manifest();
        $update['roles'] = ['reader' => []];

        $this->assertSame(['reader' => []], ManifestRelease::filter($update, $released)['roles']);
        $this->assertSame([], ManifestRelease::pending($update, $released));
        $this->assertSame(['contact' => [], 'reader' => []], ManifestRelease::filter(self::manifest(), [])['roles']);
    }

    /** R29: Ein Recht mit geänderten Eigenschaften wartet wie ein neues; die Bezeichnung zählt nicht. */
    public function test_changed_right_waits_but_label_does_not_count(): void
    {
        $released = ManifestRelease::snapshot(self::manifest());
        $renamed = self::manifest();
        $renamed['abilities']['pupils.read']['label'] = 'Lernende ansehen';
        $changed = self::manifest();
        $changed['abilities']['pupils.read']['actors'] = ['person', 'guest'];

        $this->assertSame([], ManifestRelease::pending($renamed, $released));
        $this->assertSame(['reader' => ['pupils.read']], ManifestRelease::pending($changed, $released));
        $this->assertSame([], ManifestRelease::filter($changed, $released)['roles']['reader']);
    }

    /** R29, E39, E46: Von selbst wirksam werden nur normale Rechte ohne `sensitive` und `approval`, nie für Gäste und Servicekonten. */
    public function test_only_plain_rights_for_persons_are_released_automatically(): void
    {
        $manifest = self::manifest();

        $this->assertTrue(ManifestRelease::autoEligible($manifest, 'pupils.read'));
        foreach (['reports.read', 'settings.update', 'guests.info', 'export.run', 'grades.sign', 'gibt.es.nicht'] as $ability) {
            $this->assertFalse(ManifestRelease::autoEligible($manifest, $ability), $ability);
        }

        $released = ManifestRelease::snapshot($manifest);
        $manifest['roles']['reader'] = ['pupils.read', 'pupils.contact', 'reports.read', 'guests.info'];
        $next = ManifestRelease::withAutoReleased($manifest, $released);

        $this->assertSame(['reader' => ['guests.info', 'reports.read']], ManifestRelease::pending($manifest, $next));
        $this->assertSame(['pupils.contact', 'pupils.read'], ManifestRelease::filter($manifest, $next)['roles']['reader']);
    }
}
