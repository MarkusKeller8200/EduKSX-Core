<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\TestCase;

/**
 * Seite «Was Core mitbringt» (#613): Jeder Bereich hat in tests/bausteine.php ein vollständiges `angebot` oder gehört
 * mit `teil_von` zur Karte eines anderen. Karten mit Oberfläche haben eine Vorschau in site/bausteine.html. Dass
 * site/bereiche.json aktuell ist, prüft SchichtenTest.
 */
final class AngebotTest extends TestCase
{
    private const GRUPPEN = ['zugang', 'betrieb', 'nachweis', 'schnittstellen', 'hintergrund'];

    private const PFLICHT = ['pflicht', 'bedingt', 'freiwillig', 'automatisch'];

    private static function site(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/site/'.$file);
    }

    /** @return array<string, array<string, string>> Bereich → Angebot, leer wenn es fehlt */
    private static function angebote(): array
    {
        /** @var array{bereiche: array<string, array{angebot?: array<string, string>}>} $data */
        $data = json_decode(self::site('bereiche.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_map(fn (array $area): array => $area['angebot'] ?? [], $data['bereiche']);
    }

    public function test_jeder_bereich_hat_text_und_label(): void
    {
        $angebote = self::angebote();
        $this->assertNotEmpty($angebote);

        foreach ($angebote as $area => $angebot) {
            if (isset($angebot['teil_von'])) {
                $this->assertArrayHasKey('titel', $angebote[$angebot['teil_von']] ?? [], "{$area}: «teil_von» nennt keinen Bereich mit eigener Karte");

                continue;
            }
            foreach (['titel', 'text'] as $key) {
                $this->assertNotSame('', trim($angebot[$key] ?? ''), "{$area}: angebot.{$key} fehlt (tests/bausteine.php)");
            }
            $this->assertContains($angebot['gruppe'] ?? null, self::GRUPPEN, "{$area}: angebot.gruppe");
            $this->assertContains($angebot['pflicht'] ?? null, self::PFLICHT, "{$area}: angebot.pflicht");
            $this->assertSame($angebot['pflicht'] === 'bedingt', isset($angebot['wenn']), "{$area}: «wenn» gehört genau zu «bedingt»");
            if (in_array($angebot['pflicht'], ['pflicht', 'bedingt'], true)) {
                $this->assertNotSame('', trim($angebot['grundlage'] ?? ''), "{$area}: Pflicht ohne Fundstelle (angebot.grundlage)");
            }
        }
    }

    public function test_links_zur_test_ui(): void
    {
        $links = array_filter(array_map(fn (array $a): ?string => $a['test_ui'] ?? null, self::angebote()));
        $this->assertNotEmpty($links);

        foreach ($links as $area => $id) {
            $this->assertMatchesRegularExpression('/^core-[a-z]+$/', $id, "{$area}: angebot.test_ui ist die Kennung einer Seite in EduKSX-UI");
            $this->assertArrayHasKey('titel', self::angebote()[$area], "{$area}: test_ui braucht eine eigene Karte");
        }
        $this->assertStringContainsString("'https://markuskeller8200.github.io/EduKSX-UI/#/'", self::site('bausteine.js'));
    }

    public function test_karten_mit_oberflaeche_haben_eine_vorschau(): void
    {
        preg_match_all('/<template data-vorschau="(\w+)">/', self::site('bausteine.html'), $m);
        $erwartet = array_keys(array_filter(self::angebote(), fn (array $a): bool => isset($a['gruppe']) && $a['gruppe'] !== 'hintergrund'));
        sort($m[1]);
        sort($erwartet);

        $this->assertSame($erwartet, $m[1], 'Vorschauen in site/bausteine.html passen nicht zu tests/bausteine.php');
    }

    public function test_startseite_und_kurzanleitung_verlinken_die_seite(): void
    {
        foreach (['index.html', 'anleitung.html'] as $file) {
            $this->assertStringContainsString('href="bausteine.html"', self::site($file), $file);
        }
    }
}
