<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Schalter aus der Umgebung (#512): «off» und «no» heissen aus; was sich nicht lesen lässt, gilt wie bisher als ein. */
final class ConfigSwitchesTest extends TestCase
{
    /** @return array<string, array{string|null, bool}> */
    public static function values(): array
    {
        return ['off' => ['off', false], 'no' => ['no', false], '0' => ['0', false], 'false' => ['false', false], 'leer' => ['', false], 'ohne' => [null, false],
            'on' => ['on', true], 'yes' => ['yes', true], '1' => ['1', true], 'true' => ['true', true], 'nicht lesbar' => ['ja', true]];
    }

    #[DataProvider('values')]
    public function test_switches(?string $value, bool $on): void
    {
        $file = __DIR__.'/../../../config/eduksx.php';
        preg_match_all("/filter_var\(env\('([A-Z_]+)', false\), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE\) \?\? true/", (string) file_get_contents($file), $m);
        $this->assertGreaterThan(15, count($m[1]));
        foreach ($m[1] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($value === null ? $name : $name.'='.$value);
        }
        try {
            $config = require $file;
            $this->assertSame($on, $config['service_accounts']['ident']['enabled']);
            $this->assertSame($on, $config['federation']['login_only']);
            $this->assertSame($on, $config['access_state']['enabled']);   // schon als Wahrheitswert, auch in der zwischengespeicherten Konfiguration
        } finally {
            foreach ($m[1] as $name) {
                putenv($name);
            }
        }
    }

    public function test_no_switch_is_cast(): void
    {
        $this->assertStringNotContainsString('(bool) env(', (string) file_get_contents(__DIR__.'/../../../config/eduksx.php'));
    }
}
