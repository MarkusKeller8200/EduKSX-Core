<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\RoleMapping;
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

    /** R11, R29: Eine neue Zuordnung der Vorlage wartet auf die Freigabe und wird nie von selbst wirksam; eine entfernte ist sofort weg. */
    public function test_new_template_mapping_waits(): void
    {
        $manifest = [...self::manifest(), 'function_roles' => ['pedagogy.teacher' => ['reader']]];
        $released = ManifestRelease::snapshot($manifest);
        $update = $manifest;
        $update['function_roles'] = ['pedagogy.teacher' => ['reader', 'contact'], 'pedagogy.principal' => ['contact']];

        $this->assertSame([ManifestRelease::TEMPLATE => ['pedagogy.principal/contact', 'pedagogy.teacher/contact']], ManifestRelease::pending($update, $released));
        $this->assertSame(['pedagogy.teacher' => ['reader'], 'pedagogy.principal' => []], ManifestRelease::filter($update, $released)['function_roles']);
        $this->assertSame($released[ManifestRelease::TEMPLATE], ManifestRelease::withAutoReleased($update, $released)[ManifestRelease::TEMPLATE]);

        $removed = $manifest;
        $removed['function_roles'] = [];
        $this->assertSame([], ManifestRelease::pending($removed, $released));
        $this->assertSame([], ManifestRelease::filter($removed, $released)['function_roles']);
    }

    /** R11: Ändert ein Update die Elternrolle einer Grundrolle, erbt sie nichts darüber hinaus, bis die Schule den Stand freigibt. */
    public function test_changed_parent_waits(): void
    {
        $manifest = [...self::manifest(), 'function_roles' => ['pedagogy.teacher' => ['reader']]];
        $manifest['abilities']['pupils.read']['inheritable'] = true;
        $released = ManifestRelease::snapshot($manifest);
        $released[ManifestRelease::PARENTS]['pedagogy.class_teacher'] = 'pedagogy';   // vor dem Update hing die Rolle direkt am Bereich

        $this->assertSame([ManifestRelease::PARENTS => ['pedagogy.class_teacher']], ManifestRelease::pending($manifest, $released));
        $held = [...ManifestRelease::filter($manifest, $released), CustomRole::CUT_KEY => ManifestRelease::heldParents($released)];
        $this->assertSame(['pedagogy.class_teacher'], CustomRole::cut($held));
        $this->assertSame(['pedagogy.class_teacher'], CustomRole::sources('pedagogy.class_teacher', [], CustomRole::cut($held)));
        $this->assertSame([], RoleMapping::abilities($held, $held['function_roles'], 'pedagogy.class_teacher'));
        $this->assertSame(['pupils.read'], RoleMapping::abilities($held, $held['function_roles'], 'pedagogy.teacher'));   // andere Rollen bleiben

        $after = ManifestRelease::filter($manifest, ManifestRelease::snapshot($manifest));
        $this->assertSame([], ManifestRelease::heldParents(ManifestRelease::snapshot($manifest)));
        $this->assertSame(['pupils.read'], RoleMapping::abilities($after, $after['function_roles'], 'pedagogy.class_teacher'));
    }

    /** R11: Ein Stand aus der Zeit vor dieser Regel hält nichts zurück und zeigt nichts als wartend; der nächste Stand hält Vorlage und Katalog fest. */
    public function test_older_snapshot_is_not_gated(): void
    {
        $manifest = [...self::manifest(), 'function_roles' => ['pedagogy.teacher' => ['reader']]];
        $older = ManifestRelease::snapshot($manifest);
        unset($older[ManifestRelease::TEMPLATE], $older[ManifestRelease::PARENTS]);

        $this->assertSame([], ManifestRelease::pending($manifest, $older));
        $this->assertSame(['pedagogy.teacher' => ['reader']], ManifestRelease::filter($manifest, $older)['function_roles']);
        $this->assertSame([], ManifestRelease::heldParents($older));
        $this->assertSame(ManifestRelease::snapshot($manifest), ManifestRelease::withAutoReleased($manifest, $older));
    }
}
