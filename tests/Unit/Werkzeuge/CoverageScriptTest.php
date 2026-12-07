<?php

namespace EduKSX\Core\Tests\Unit\Werkzeuge;

use PHPUnit\Framework\TestCase;

/** bin/eduksx-coverage (#61, KONZEPT-QUALITAET QZ3): Grenze je Pfad aus dem Clover-Bericht. */
final class CoverageScriptTest extends TestCase
{
    private string $report;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->report = (string) tempnam(sys_get_temp_dir(), 'clover-');
        file_put_contents($this->report, <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage><project>
              <file name="{$root}/app/Services/Billing.php"><metrics statements="100" coveredstatements="90"/></file>
              <file name="{$root}/app/Policies/TermPolicy.php"><metrics statements="20" coveredstatements="10"/></file>
              <file name="{$root}/app/Http/Controller.php"><metrics statements="100" coveredstatements="0"/></file>
            </project></coverage>
            XML);
    }

    protected function tearDown(): void
    {
        @unlink($this->report);
    }

    /** @return array{0: int, 1: string} */
    private function coverage(string ...$args): array
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 3).'/bin/eduksx-coverage').' '.implode(' ', array_map('escapeshellarg', $args));
        exec('cd '.escapeshellarg(dirname(__DIR__, 3)).' && '.$command.' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function test_counts_only_given_paths(): void
    {
        [$status, $output] = $this->coverage($this->report, '--min=80', '--path=app/Services', '--path=app/Policies');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('Testabdeckung 83.3 % (100 von 120 Zeilen), Grenze 80 %.', $output);
    }

    public function test_fails_below_minimum(): void
    {
        [$status, $output] = $this->coverage($this->report, '--min=80', '--path=app');

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Testabdeckung 45.5 %', $output);
        $this->assertStringContainsString('app/Http/Controller.php', $output);
    }

    public function test_checks_limit_per_area(): void
    {
        $areas = (string) tempnam(sys_get_temp_dir(), 'bereiche-');
        file_put_contents($areas, "<?php return ['Services' => ['pfade' => ['app/Services/'], 'abdeckung' => 85], "
            ."'Policies' => ['pfade' => ['app/Policies/TermPolicy.php'], 'abdeckung' => 50], 'Http' => ['pfade' => ['app/Http/'], 'abdeckung' => null]];");
        try {
            [$status, $output] = $this->coverage($this->report, '--min=40', '--path=app', '--bereiche='.$areas);
            $this->assertSame(0, $status, $output);
            $this->assertMatchesRegularExpression('/ok\s+Services\s+90\.0 %\s+Grenze\s+85 %/', $output);
            $this->assertStringNotContainsString(' Http ', $output);

            file_put_contents($areas, "<?php return ['Policies' => ['pfade' => ['app/Policies/'], 'abdeckung' => 80]];");
            [$status, $output] = $this->coverage($this->report, '--min=40', '--path=app', '--bereiche='.$areas);
            $this->assertSame(1, $status, $output);
            $this->assertMatchesRegularExpression('/FEHLER Policies\s+50\.0 %/', $output);
        } finally {
            @unlink($areas);
        }
    }

    public function test_missing_report_fails_only_in_ci(): void
    {
        putenv('CI');
        [$status] = $this->coverage('/nicht/vorhanden.xml');
        $this->assertSame(0, $status);

        putenv('CI=true');
        try {
            [$status, $output] = $this->coverage('/nicht/vorhanden.xml');
        } finally {
            putenv('CI');
        }
        $this->assertSame(1, $status);
        $this->assertStringContainsString('pcov oder Xdebug fehlt', $output);
    }
}
