<?php

namespace EduKSX\Core\Tests\Unit\Werkzeuge;

use PHPUnit\Framework\TestCase;

/** bin/eduksx-msi (#99, #370): Anteil erkannter Mutationen je Bereich aus Berichten von Infection, Gruppen des Nachtlaufs. */
final class MsiScriptTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
            if (str_contains(basename(dirname($file)), 'msi-')) {
                @rmdir(dirname($file));
            }
        }
    }

    private function file(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'msi-');
        file_put_contents($file, $content);

        return $this->files[] = $file;
    }

    /**
     * @param  list<string>  $extra
     * @return array{0: int, 1: string}
     */
    private function msi(string $report, string $areas, array $extra = []): array
    {
        $root = dirname(__DIR__, 3);
        $args = implode(' ', array_map('escapeshellarg', [...explode(' ', $report), '--bereiche='.$areas, ...$extra]));
        exec('cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' bin/eduksx-msi '.$args.' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /**
     * @param  list<string>  $args
     * @return array{0: int, 1: string, 2: string}
     */
    private function matrix(array $args = []): array
    {
        $root = dirname(__DIR__, 3);
        $stderr = (string) tempnam(sys_get_temp_dir(), 'msi-');
        $this->files[] = $stderr;
        exec('cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' bin/eduksx-msi gruppen '.implode(' ', array_map('escapeshellarg', $args)).' 2>'.escapeshellarg($stderr), $output, $status);

        return [$status, implode("\n", $output), (string) file_get_contents($stderr)];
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

    /** Zweiter Teilbericht: eine weitere entkommene Mutation in Auth */
    private function secondReport(): string
    {
        $root = dirname(__DIR__, 3);

        return $this->file((string) json_encode(['escaped' => [['mutator' => ['originalFilePath' => $root.'/src/Auth/Domains.php']]]]));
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

    public function test_adds_up_several_partial_reports(): void
    {
        $areas = $this->file("<?php return ['Auth' => ['abdeckung' => 90, 'msi' => 60]];");

        [$status, $output] = $this->msi($this->report().' '.$this->secondReport(), $areas);

        $this->assertSame(0, $status, $output);
        $this->assertMatchesRegularExpression('/ok\s+Auth\s+66\.7 %.*\(4 von 6/', $output);
    }

    public function test_checks_only_listed_areas(): void
    {
        $areas = $this->file("<?php return ['Auth' => ['abdeckung' => 90, 'msi' => 90], 'Codes' => ['abdeckung' => 80, 'msi' => 10]];");

        [$status, $output] = $this->msi($this->report(), $areas, ['--pruefen=Codes']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('teil   Auth', $output);
        $this->assertStringContainsString('ok     Codes', $output);

        [$status, $output] = $this->msi($this->report(), $areas, ['--pruefen=']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('teil   Codes', $output);
    }

    public function test_complete_report_needs_every_area_with_limit(): void
    {
        $areas = $this->file("<?php return ['Auth' => ['abdeckung' => 90, 'msi' => 50], 'Mail' => ['abdeckung' => 90, 'msi' => 60], 'Spam' => ['abdeckung' => 90, 'msi' => null], 'Werkzeuge' => ['pfade' => ['bin/'], 'abdeckung' => null, 'msi' => 10]];");

        [$status, $output] = $this->msi($this->report(), $areas);
        $this->assertSame(0, $status, $output);

        [$status, $output] = $this->msi($this->report(), $areas, ['--vollstaendig']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('FEHLT  Mail', $output);
        $this->assertStringNotContainsString('Spam', $output);
        $this->assertStringNotContainsString('Werkzeuge', $output);
    }

    public function test_groups_cover_every_source_file_exactly_once(): void
    {
        [$status, $json, $overview] = $this->matrix(['--teile=12']);

        $this->assertSame(0, $status, $overview);
        $matrix = json_decode($json, true);
        $this->assertIsArray($matrix);
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen($root) + 1)] = 0;
            }
        }
        foreach ($matrix['include'] as $group) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $group['kennung']);
            foreach (explode(',', $group['filter']) as $filter) {
                // Infection vergleicht den Filter als Teilstück des Pfads
                foreach (array_keys($files) as $file) {
                    $files[$file] += str_contains('/'.$file, '/'.$filter) ? 1 : 0;
                }
            }
        }
        $this->assertSame([], array_filter($files, fn (int $n): bool => $n !== 1), 'Jede Datei unter src/ gehört genau einer Gruppe');
        $this->assertSame(count($matrix['include']), count(array_unique(array_column($matrix['include'], 'kennung'))));
    }

    public function test_large_area_is_split_and_not_checked_in_its_parts(): void
    {
        [$status, $json] = $this->matrix(['--teile=16']);

        $this->assertSame(0, $status);
        $parts = array_values(array_filter(json_decode($json, true)['include'], fn (array $g): bool => str_starts_with($g['gruppe'], 'Access ')));
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $part) {
            $this->assertSame('', $part['pruefen']);
        }
        $checked = array_merge(...array_map(fn (array $g): array => array_filter(explode(',', $g['pruefen'])), json_decode($json, true)['include']));
        $this->assertNotContains('Access', $checked);
        $this->assertContains('Codes', $checked);
    }

    public function test_weights_come_from_test_time_over_covered_lines(): void
    {
        $dir = sys_get_temp_dir().'/msi-abdeckung-'.bin2hex(random_bytes(4));
        mkdir($dir.'/coverage-xml/Spam', 0777, true);
        file_put_contents($dir.'/junit.xml', '<testsuites><testsuite name="x">'
            .'<testcase name="test_a" class="T\\ATest" time="5.0"/>'
            .'<testcase name="test_b with data set #0" class="T\\BTest" time="1.0"/>'
            .'<testcase name="test_b with data set #1" class="T\\BTest" time="3.0"/>'
            .'</testsuite></testsuites>');
        file_put_contents($dir.'/coverage-xml/Spam/SpamGuard.php.xml', '<phpunit><file><coverage>'
            .'<line nr="3"><covered by="T\\ATest::test_a"/><covered by="T\\BTest::test_b#0"/></line>'
            .'<line nr="4"><covered by="T\\Unbekannt::x"/></line>'
            .'</coverage></file></phpunit>');

        try {
            [$status, $json, $overview] = $this->matrix(['--teile=2', '--abdeckung='.$dir]);
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }

        $this->assertSame(0, $status, $overview);
        $spam = array_values(array_filter(json_decode($json, true)['include'], fn (array $g): bool => $g['gruppe'] === 'Spam'));
        // 5 s (test_a) + 2 s (Mittel der Datensätze von test_b) + 3,5 s (unbekannt = Mittel aller Tests)
        $this->assertCount(1, $spam, $overview);
        $this->assertSame(10.5, (float) $spam[0]['gewicht']);
        $this->assertSame('Spam', $spam[0]['pruefen'], 'Eine einzelne Datei lässt sich nicht teilen und prüft ihre Grenze selbst');
    }

    public function test_unchanged_areas_are_taken_from_the_store(): void
    {
        $dir = sys_get_temp_dir().'/msi-speicher-'.bin2hex(random_bytes(4));

        try {
            [$status, $json] = $this->matrix(['--teile=12', '--ausgabe='.$dir, '--extra=infection test']);
            $this->assertSame(0, $status);
            $this->assertNotSame([], json_decode($json, true)['include'], 'Ohne Speicher wird alles mutiert');
            $keys = json_decode((string) file_get_contents($dir.'/schluessel.json'), true);
            $this->assertArrayHasKey('Access', $keys);
            $this->assertArrayHasKey('Kern', $keys);
            $this->assertArrayNotHasKey('Werkzeuge', $keys, 'bin/ wird nicht mutiert');

            // Speicher mit allen Schlüsseln ausser Spam: nur Spam wird neu mutiert
            $store = [];
            foreach ($keys as $area => $key) {
                $store[$area] = ['schluessel' => $area === 'Spam' ? 'alt' : $key, 'erkannt' => 1, 'gesamt' => 2];
            }
            file_put_contents($dir.'/alt.json', (string) json_encode(['version' => 1, 'bereiche' => $store]));
            [$status, $json, $overview] = $this->matrix(['--teile=12', '--ausgabe='.$dir, '--extra=infection test', '--speicher='.$dir.'/alt.json']);
            $this->assertSame(0, $status, $overview);
            $this->assertSame(['Spam'], array_column(json_decode($json, true)['include'], 'bereiche'));
            $this->assertArrayNotHasKey('Spam', json_decode((string) file_get_contents($dir.'/wiederverwendet.json'), true));

            // Andere Version von Infection: neuer Schlüssel für alle Bereiche
            [, $json] = $this->matrix(['--teile=12', '--ausgabe='.$dir, '--extra=infection anders', '--speicher='.$dir.'/alt.json']);
            $this->assertGreaterThan(1, count(json_decode($json, true)['include']));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function test_final_report_counts_reused_areas_and_writes_the_store(): void
    {
        $dir = sys_get_temp_dir().'/msi-schluss-'.bin2hex(random_bytes(4));
        mkdir($dir.'/mutation-teil-a-1', 0777, true);
        $report = $dir.'/mutation-teil-a-1/infection.json';
        copy($this->report(), $report);
        file_put_contents($dir.'/gruppen.json', (string) json_encode(['include' => [['kennung' => 'a-1', 'bereiche' => 'Auth'], ['kennung' => 'b-1', 'bereiche' => 'Mail']]]));
        file_put_contents($dir.'/schluessel.json', (string) json_encode(['Auth' => 'k1', 'Mail' => 'k2', 'Spam' => 'k3']));
        file_put_contents($dir.'/wiederverwendet.json', (string) json_encode(['Spam' => ['schluessel' => 'k3', 'erkannt' => 9, 'gesamt' => 10]]));
        $areas = $this->file("<?php return ['Auth' => ['msi' => 50], 'Mail' => ['msi' => 50], 'Spam' => ['msi' => 80]];");

        try {
            [$status, $output] = $this->msi($report, $areas, ['--vollstaendig', '--dazu='.$dir.'/wiederverwendet.json',
                '--matrix='.$dir.'/gruppen.json', '--schluessel='.$dir.'/schluessel.json', '--speichern='.$dir.'/neu/msi.json']);
            $store = json_decode((string) file_get_contents($dir.'/neu/msi.json'), true)['bereiche'];
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }

        $this->assertSame(1, $status, 'Mail fehlt (Teil b-1 ohne Bericht)');
        $this->assertMatchesRegularExpression('/ok\s+Spam\s+90\.0 %.*übernommen/', $output);
        $this->assertStringContainsString('FEHLT  Mail', $output);
        $this->assertSame(['Auth' => ['schluessel' => 'k1', 'erkannt' => 4, 'gesamt' => 5], 'Spam' => ['schluessel' => 'k3', 'erkannt' => 9, 'gesamt' => 10]], $store);
    }

    public function test_measured_seconds_replace_the_estimate_and_split_a_heavy_file_by_mutators(): void
    {
        $file = 'src/CoreServiceProvider.php';
        $seconds = $this->file((string) json_encode(['version' => 1, 'dateien' => [
            $file => ['MethodCallRemoval' => 1500.0, 'ArrayItem' => 1400.0, 'TrueValue' => 300.0, 'FalseValue' => 200.0],
            'src/Module.php' => ['TrueValue' => 40.0],
        ]]));

        [$status, $output, $overview] = $this->matrix(['--dauer='.$seconds, '--sekunden=1800']);

        $this->assertSame(0, $status, $overview);
        $this->assertStringContainsString('gemessene Sekunden', $overview);
        $groups = json_decode($output, true)['include'];
        $parts = array_values(array_filter($groups, fn (array $g): bool => $g['filter'] === $file));
        $this->assertCount(2, $parts);
        // Der eine Teil nennt seine Mutatoren, der andere nimmt alle übrigen: zusammen lückenlos und ohne Überschneidung
        $this->assertSame('FalseValue,MethodCallRemoval', $parts[0]['mutatoren']);
        $this->assertSame('', $parts[0]['ohne']);
        $this->assertSame('', $parts[1]['mutatoren']);
        $this->assertSame($parts[0]['mutatoren'], $parts[1]['ohne']);
        $this->assertSame([1700.0, 1700.0], array_map(fn (array $g): float => (float) $g['gewicht'], $parts));
        $this->assertSame(['Kern', 'Kern'], array_column($parts, 'bereiche'));
        $this->assertSame(['', ''], array_column($parts, 'pruefen'));
        // Die übrigen Dateien des Bereichs bleiben in einer eigenen Gruppe, jede Kennung ist eindeutig
        $rest = array_values(array_filter($groups, fn (array $g): bool => $g['bereiche'] === 'Kern' && $g['filter'] !== $file));
        $this->assertCount(1, $rest);
        $this->assertStringContainsString('src/Module.php', $rest[0]['filter']);
        $this->assertSame(count($groups), count(array_unique(array_column($groups, 'kennung'))));
    }

    public function test_heavy_file_with_a_single_mutator_stays_whole(): void
    {
        $seconds = $this->file((string) json_encode(['dateien' => ['src/CoreServiceProvider.php' => ['ArrayItem' => 9000.0]]]));

        [$status, $output] = $this->matrix(['--dauer='.$seconds, '--sekunden=1800']);

        $this->assertSame(0, $status);
        foreach (json_decode($output, true)['include'] as $group) {
            $this->assertSame('', $group['mutatoren'].$group['ohne']);
        }
        $this->assertStringContainsString('src/CoreServiceProvider.php', $output);
    }

    public function test_final_report_stores_measured_seconds_and_keeps_earlier_ones(): void
    {
        $root = dirname(__DIR__, 3);
        $m = fn (string $file, string $mutator, string $output = ''): array => ['mutator' => ['originalFilePath' => $root.'/'.$file, 'mutatorName' => $mutator], 'processOutput' => $output];
        $report = $this->file((string) json_encode([
            'killed' => [$m('src/Auth/Totp.php', 'Plus', "E\n\nTime: 00:01.200, Memory: 50.50 MB\n"), $m('src/Auth/Totp.php', 'Plus', 'Time: 01:01:02.000, Memory: 1 MB')],
            'timeouted' => [$m('src/Auth/Totp.php', 'Minus')],
            'uncovered' => [$m('src/Auth/StepUp.php', 'Plus')],
        ]));
        $old = $this->file((string) json_encode(['dateien' => [
            'src/Auth/Totp.php' => ['Plus' => 5.0, 'TrueValue' => 7.0],
            'src/Module.php' => ['TrueValue' => 4.0],
            'src/Geloescht.php' => ['TrueValue' => 4.0],
        ]]));
        $new = $this->file('');

        [$status, $output] = $this->msi($report, 'tests/bausteine.php', ['--dauer='.$old, '--dauer-speichern='.$new, '--pruefen=']);

        $this->assertSame(0, $status, $output);
        $this->assertEquals([
            'src/Auth/Totp.php' => ['Minus' => 30.0, 'Plus' => 3663.8, 'TrueValue' => 7.0],
            'src/Module.php' => ['TrueValue' => 4.0],
        ], json_decode((string) file_get_contents($new), true)['dateien']);
    }

    public function test_measured_seconds_are_scaled_to_the_real_time_of_the_part(): void
    {
        $dir = sys_get_temp_dir().'/msi-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $file = dirname(__DIR__, 3).'/src/Auth/Totp.php';
        $m = fn (string $mutator, string $time): array => ['mutator' => ['originalFilePath' => $file, 'mutatorName' => $mutator], 'processOutput' => "Time: {$time}, Memory: 1 MB"];
        file_put_contents($this->files[] = $dir.'/infection.json', (string) json_encode(['killed' => [$m('Plus', '00:00.700'), $m('Minus', '00:02.700')]]));
        file_put_contents($this->files[] = $dir.'/laufzeit.txt', "12\n");
        $new = $this->file('');

        [$status, $output] = $this->msi($dir.'/infection.json', 'tests/bausteine.php', ['--dauer-speichern='.$new, '--pruefen=']);

        $this->assertSame(0, $status, $output);
        $this->assertEquals(['Minus' => 9.0, 'Plus' => 3.0], json_decode((string) file_get_contents($new), true)['dateien']['src/Auth/Totp.php']);
    }

    public function test_configuration_switches_off_the_named_mutators(): void
    {
        $root = dirname(__DIR__, 3);
        $run = function (string $without) use ($root): array {
            $output = [];
            exec('cd '.escapeshellarg($root).' && '.escapeshellarg(PHP_BINARY).' bin/eduksx-msi konfiguration '.escapeshellarg('--ohne='.$without).' 2>/dev/null', $output, $status);

            return [$status, implode("\n", $output)];
        };

        [$status, $output] = $run('ArrayItem,Plus');

        $this->assertSame(0, $status);
        $this->assertStringContainsString('"@default": true, "ArrayItem": false, "Plus": false', $output);
        $this->assertSame(2, $run('')[0]);
        $this->assertSame(2, $run('Array"Item')[0]);
    }

    public function test_file_without_area_stops_the_groups(): void
    {
        $areas = $this->file("<?php return ['Codes' => ['schicht' => 'basis', 'suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null]];");

        [$status, , $overview] = $this->matrix(['--bereiche='.$areas]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Ohne Bereich', $overview);
        $this->assertStringContainsString('src/Access/', $overview);
    }
}
