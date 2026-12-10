<?php

namespace EduKSX\Core\Tests\Unit\Werkzeuge;

use PHPUnit\Framework\TestCase;

/** bin/bereiche.php (#127): erkennt Verweise auf höhere Schichten und Kreise zwischen Bereichen. */
final class BereicheScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/bereiche-'.bin2hex(random_bytes(4));
        foreach (['Basis', 'Dienst', 'Fach'] as $area) {
            mkdir($this->dir.'/src/'.$area, 0777, true);
        }
        file_put_contents($this->dir.'/matrix.php', "<?php return [
            'Basis' => ['schicht' => 'basis', 'kurz' => 'unten'],
            'Dienst' => ['schicht' => 'dienste'],
            'Fach' => ['schicht' => 'fach'],
        ];");
        $this->write('Basis/A.php', 'namespace EduKSX\Core\Basis; class A {}');
        $this->write('Dienst/B.php', 'namespace EduKSX\Core\Dienst; use EduKSX\Core\Basis\A; class B {}');
        $this->write('Fach/C.php', 'namespace EduKSX\Core\Fach; use EduKSX\Core\Dienst\B; class C {}');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function write(string $file, string $code): void
    {
        file_put_contents($this->dir.'/src/'.$file, "<?php\n".$code."\n");
    }

    /** @return array{0: int, 1: string} */
    private function bereiche(string $command): array
    {
        $script = dirname(__DIR__, 3).'/bin/bereiche.php';
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.$command.' --root='.escapeshellarg($this->dir)
            .' --matrix='.escapeshellarg($this->dir.'/matrix.php').' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function test_saubere_schichten(): void
    {
        [$status, $output] = $this->bereiche('check');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('3 Bereiche, 2 Abhängigkeiten', $output);
    }

    public function test_verweis_nach_oben_und_kreis_werden_gemeldet(): void
    {
        $this->write('Basis/A.php', 'namespace EduKSX\Core\Basis; use EduKSX\Core\Fach\C; class A {}');

        [$status, $output] = $this->bereiche('check');

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Basis → Fach: verweist auf eine höhere Schicht (basis → fach)', $output);
        $this->assertStringContainsString('Kreis: Basis → Fach → Dienst → Basis', $output);
    }

    public function test_json_fuer_das_bild(): void
    {
        $this->write('Dienst/D.php', 'namespace EduKSX\Core\Dienst; use EduKSX\Core\Fach\C; class D {}');

        [$status, $output] = $this->bereiche('json');
        $data = json_decode($output, true);

        $this->assertSame(0, $status);
        $this->assertSame(['basis', 'dienste', 'fach', 'einstieg'], $data['schichten']);
        $this->assertSame(['schicht' => 'basis', 'kurz' => 'unten'], $data['bereiche']['Basis']);
        $this->assertContains(['von' => 'Dienst', 'nach' => 'Fach', 'rueckbezug' => true], $data['abhaengigkeiten']);
        $this->assertContains(['von' => 'Fach', 'nach' => 'Dienst', 'rueckbezug' => true], $data['abhaengigkeiten']);
        $this->assertContains(['von' => 'Dienst', 'nach' => 'Basis', 'rueckbezug' => false], $data['abhaengigkeiten']);
        $this->assertNotSame([], $data['verstoesse']);
    }
}
