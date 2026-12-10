<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\TestCase;

/**
 * Kompakte Versionshinweise (#133): site/versionen.html fasst den CHANGELOG zusammen. Der Test hält sie vollständig:
 * Jede Version im CHANGELOG braucht dort einen Abschnitt id="vX.Y.Z", «Unveröffentlicht» mit Einträgen einen
 * Abschnitt id="unveroeffentlicht".
 */
final class VersionenSeiteTest extends TestCase
{
    public function test_jede_version_aus_dem_changelog_steht_auf_der_seite(): void
    {
        $root = dirname(__DIR__, 3);
        $changelog = (string) file_get_contents($root.'/CHANGELOG.md');
        $seite = (string) file_get_contents($root.'/site/versionen.html');

        preg_match_all('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $treffer);
        $this->assertNotEmpty($treffer[1]);

        foreach ($treffer[1] as $version) {
            $this->assertStringContainsString(
                'id="v'.$version.'"',
                $seite,
                "site/versionen.html: Abschnitt für {$version} fehlt (kompakte Fassung aus CHANGELOG.md ergänzen).",
            );
        }

        $offen = preg_match('/^## \[Unveröffentlicht\]\s*\n(.*?)(?=^## \[)/ms', $changelog, $teil) === 1
            && preg_match('/^- /m', $teil[1]) === 1;
        $this->assertSame(
            $offen,
            str_contains($seite, 'id="unveroeffentlicht"'),
            $offen
                ? 'site/versionen.html: Abschnitt «Kommt als Nächstes» (id="unveroeffentlicht") fehlt.'
                : 'site/versionen.html: «Kommt als Nächstes» entfernen, unter «Unveröffentlicht» steht nichts mehr.',
        );
    }
}
