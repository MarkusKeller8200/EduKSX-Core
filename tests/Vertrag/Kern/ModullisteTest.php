<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\TestCase;

/**
 * Module mit Core (#140, #664): .github/module.json ist die Liste der Module. Die Seite site/module.html nennt alle,
 * der Nachtlauf (tests-nacht.yml) jene mit "nachtlauf": true; bin/module-versionen.php wertet die Versionen aus.
 */
final class ModullisteTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    /** @return list<string> */
    private function repos(bool $nurNachtlauf = false): array
    {
        $liste = json_decode((string) file_get_contents(self::ROOT.'/.github/module.json'), true);
        $this->assertIsArray($liste);

        $module = array_filter($liste['module'], fn (array $m) => ! $nurNachtlauf || $m['nachtlauf'] === true);

        return array_values(array_map(fn (array $m) => (string) $m['repo'], $module));
    }

    public function test_nachtlauf_prueft_die_markierten_module(): void
    {
        $workflow = (string) file_get_contents(self::ROOT.'/.github/workflows/tests-nacht.yml');
        $this->assertSame(1, preg_match('/^\s*modul: \[(.*)\]$/m', $workflow, $m), 'Matrix «modul» in tests-nacht.yml fehlt.');
        $matrix = array_map(fn (string $r) => 'MarkusKeller8200/'.trim($r), explode(',', $m[1]));

        $this->assertEqualsCanonicalizing($this->repos(nurNachtlauf: true), $matrix, 'tests-nacht.yml: Matrix «modul» passt nicht zu .github/module.json.');
    }

    public function test_seite_nennt_alle_module(): void
    {
        $seite = (string) file_get_contents(self::ROOT.'/site/module.html');
        preg_match_all('~<td><a href="https://github.com/([^"]+)"><b>~', $seite, $treffer);

        $this->assertEqualsCanonicalizing($this->repos(), $treffer[1], 'site/module.html: Tabelle passt nicht zu .github/module.json.');
    }

    public function test_uebersicht_zeigt_stand_je_modul(): void
    {
        $fixtures = self::ROOT.'/tests/Fixtures/module-versionen';
        exec(implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            self::ROOT.'/bin/module-versionen.php',
            '--module='.$fixtures.'/module.json',
            '--quelle='.$fixtures.'/{repo}/{datei}',
            '--neueste=0.7.0',
        ])).' 2>&1', $output, $status);
        $text = implode("\n", $output);

        $this->assertSame(0, $status, $text);
        $this->assertStringContainsString('Neueste Core-Version: **0.7.0**', $text);
        $this->assertStringContainsString('| `^0.4.0` | 0.4.0 | zurück (3 Minor) |', $text);
        $this->assertStringContainsString('[Neu](https://github.com/Beispiel/Neu) | `^0.7` | 0.7.0 | aktuell |', $text);
        $this->assertStringContainsString('[Kaputt](https://github.com/Beispiel/Kaputt) | unbekannt | unbekannt | unbekannt |', $text);
        $this->assertStringContainsString('[Fehlt](https://github.com/Beispiel/Fehlt) | unbekannt | unbekannt | unbekannt |', $text);
        $this->assertStringContainsString('[Vorab](https://github.com/Beispiel/Vorab) | `^0.6.0-beta.2` | 0.6.0-beta.2 | zurück (1 Minor) |', $text);
        $this->assertStringContainsString('[Beta](https://github.com/Beispiel/Beta) | `^0.7.0-beta.1` | 0.7.0-beta.1 | zurück |', $text);
        $this->assertStringContainsString('3 Modul(e) liegen zurück.', $text);
    }
}
