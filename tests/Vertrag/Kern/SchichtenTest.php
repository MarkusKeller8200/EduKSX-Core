<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\TestCase;

/**
 * Schichten der Bereiche (#127): Jeder Bereich verweist nur auf gleiche oder tiefere Schichten und nie im Kreis
 * (`schicht` in tests/bausteine.php). Das Schichtenbild der Kurzanleitung liest site/bereiche.json; der Test hält es
 * aktuell, damit das Bild nie veraltet.
 */
final class SchichtenTest extends TestCase
{
    /** @return array{0: int, 1: string} */
    private function bereiche(string $command): array
    {
        $root = dirname(__DIR__, 3);
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/bin/bereiche.php').' '.$command.' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function test_keine_verweise_nach_oben_und_keine_kreise(): void
    {
        [$status, $output] = $this->bereiche('check');

        $this->assertSame(0, $status, $output);
    }

    public function test_daten_fuer_das_schichtenbild_sind_aktuell(): void
    {
        [$status, $output] = $this->bereiche('json');
        $this->assertSame(0, $status, $output);

        $file = dirname(__DIR__, 3).'/site/bereiche.json';
        $this->assertFileExists($file);
        $this->assertSame(
            trim($output),
            trim((string) file_get_contents($file)),
            'site/bereiche.json ist veraltet – neu erzeugen mit: composer bereiche',
        );
    }
}
