<?php

namespace EduKSX\Core\Tests\Unit\Werkzeuge;

use PHPUnit\Framework\TestCase;

/** bin/eduksx-msi (#99): Anteil erkannter Mutationen je Bereich aus dem JSON-Bericht von Infection. */
final class MsiScriptTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function file(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'msi-');
        file_put_contents($file, $content);

        return $this->files[] = $file;
    }

    /** @return array{0: int, 1: string} */
    private function msi(string $report, string $areas): array
    {
        $root = dirname(__DIR__, 3);
        exec('cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' bin/eduksx-msi '.escapeshellarg($report).' --bereiche='.escapeshellarg($areas).' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    private function report(): string
    {
        $root = dirname(__DIR__, 3);
        $m = fn (string $file): array => ['mutator' => ['originalFilePath' => $root.'/'.$file]];

        return $this->file((string) json_encode([
            'killed' => [$m('src/Auth/Totp.php'), $m('src/Auth/Totp.php'), $m('src/Auth/StepUp.php'), $m('src/Codes/Canton.php')],
            'timeouted' => [$m('src/Auth/Totp.php')],
            'escaped' => [$m('src/Auth/Totp.php'), $m('src/Codes/Canton.php')],
            'uncovered' => [$m('src/Codes/Canton.php')],
        ]));
    }

    public function test_reports_msi_per_area(): void
    {
        $areas = $this->file("<?php return ['Auth' => ['abdeckung' => 90, 'msi' => 80], 'Codes' => ['abdeckung' => 80, 'msi' => null]];");

        [$status, $output] = $this->msi($this->report(), $areas);

        $this->assertSame(0, $status, $output);
        $this->assertMatchesRegularExpression('/ok\s+Auth\s+80\.0 %\s+Grenze\s+80 %\s+\(4 von 5/', $output);
        $this->assertMatchesRegularExpression('/ok\s+Codes\s+33\.3 %/', $output);
    }

    public function test_fails_below_limit(): void
    {
        $areas = $this->file("<?php return ['Auth' => ['abdeckung' => 90, 'msi' => 90]];");

        [$status, $output] = $this->msi($this->report(), $areas);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('FEHLER Auth', $output);
    }

    public function test_missing_report_is_an_error(): void
    {
        [$status] = $this->msi('/nicht/vorhanden.json', 'tests/bausteine.php');

        $this->assertSame(2, $status);
    }
}
