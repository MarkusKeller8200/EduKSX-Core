<?php

namespace EduKSX\Core\Tests\Vertrag\Platform;

use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Platform\Manifest;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;

/**
 * Berechtigungsmanifest im Steckbrief (#344, E24, E32; spec/v1/module-manifest `access`): Ident liest es aus dem
 * Steckbrief. Nur ein gültiges Manifest nach Schema 2 erscheint, sonst keines.
 */
final class ManifestAccessTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => false, 'scope_types' => ['organization', 'site'],
            'label' => 'Begriffe lesen',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function access(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['terms.read' => self::ability()],
            'roles' => ['reader' => ['terms.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $response = $this->get('/.well-known/eduksx-module.json')->assertOk();
        $json = json_decode((string) $response->getContent());
        $this->assertSame([], Schemas::errors('module-manifest', $json), 'Steckbrief besteht das Schema');
        $this->assertSame([], Manifest::errors());

        return (array) json_decode((string) $response->getContent(), true);
    }

    public function test_schema_2_steht_als_access_im_steckbrief(): void
    {
        config(['eduksx.access' => self::access()]);

        $manifest = $this->manifest();
        $this->assertSame(self::access(), $manifest['access']);
        $this->assertSame(['reader'], $manifest['roles']);
        $this->assertArrayNotHasKey('abilities', $manifest, 'die alte Liste gehört zum bisherigen Modell');
    }

    public function test_leere_zuordnung_bleibt_objekt(): void
    {
        $access = self::access();
        $access['function_roles'] = [];
        config(['eduksx.access' => $access]);

        $this->manifest();
        $this->assertStringContainsString('"function_roles":{}', (string) $this->get('/.well-known/eduksx-module.json')->getContent());
    }

    public function test_minimales_manifest_besteht_das_schema(): void
    {
        config(['eduksx.access' => ['schema' => 2, 'mode' => 'platform']]);

        $manifest = $this->manifest();
        $this->assertSame(['schema' => 2, 'mode' => 'platform', 'abilities' => [], 'roles' => []], $manifest['access']);
        $this->assertSame([], $manifest['roles']);
    }

    public function test_bisheriges_modell_ohne_access(): void
    {
        config(['eduksx.access' => [
            'abilities' => ['terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen']],
            'roles' => ['reader' => ['terms.read']],
        ]]);

        $manifest = $this->manifest();
        $this->assertArrayNotHasKey('access', $manifest);
        $this->assertSame([['name' => 'terms.read', 'scope_action' => 'read']], $manifest['abilities']);
    }

    public function test_ungueltiges_manifest_ohne_access(): void
    {
        $access = self::access();
        $access['abilities']['terms.read']['protection'] = 'unbekannt';
        config(['eduksx.access' => $access]);
        $this->assertArrayNotHasKey('access', $this->manifest());

        $this->assertSame([], $this->manifest()['roles'], 'Rollen nur aus einem gültigen Manifest');

        config(['eduksx.access' => [...self::access(), 'schema' => 3]]);
        $this->assertArrayNotHasKey('access', $this->manifest());
    }

    /** Keine Personendaten: nur Rechte, Rollen und Zuordnungen, so wie das Modul sie konfiguriert. */
    public function test_nur_angaben_aus_der_konfiguration(): void
    {
        config(['eduksx.access' => self::access()]);

        $this->assertSame(['schema', 'mode', 'abilities', 'roles', 'function_roles'], array_keys($this->manifest()['access']));
    }

    public function test_beispiel_mit_access_besteht_auch_den_baustein(): void
    {
        // das JSON-Schema prüft `access` nur in der Form; Ident liest es mit AccessManifest::problems (Ident #36)
        $path = dirname(__DIR__, 3).'/resources/spec/v1/examples/module-manifest/valid/mit-berechtigungsmanifest.json';
        $example = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($example);
        $this->assertSame([], Schemas::errors('module-manifest', $example));
        $this->assertSame([], AccessManifest::problems($example['access']));
    }
}
