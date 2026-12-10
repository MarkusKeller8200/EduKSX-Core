<?php

namespace EduKSX\Core\Tests\Vertrag\Kern;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pflicht je Baustein (#99): Jeder Bereich unter src/ steht in tests/bausteine.php und hat in jeder Pflicht-Suite
 * mindestens eine Testdatei. Ein neuer Baustein ohne Tests lässt die CI scheitern.
 */
final class BausteinMatrixTest extends TestCase
{
    public const SUITEN = ['unit' => 'Unit', 'feature' => 'Feature', 'vertrag' => 'Vertrag', 'integration' => 'Integration', 'extern' => 'Extern'];

    /** @return array<string, array{schicht: string|null, kurz?: string, suiten: list<string>, pfade?: list<string>, abdeckung: int|null, msi: int|null}> */
    public static function matrix(): array
    {
        return require self::root().'/tests/bausteine.php';
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private static function paths(string $area): array
    {
        return self::matrix()[$area]['pfade'] ?? ['src/'.$area.'/'];
    }

    public function test_every_source_belongs_to_an_area(): void
    {
        $covered = array_merge(...array_map(self::paths(...), array_keys(self::matrix())));
        $missing = [];
        foreach (glob(self::root().'/src/*') ?: [] as $entry) {
            $relative = 'src/'.basename($entry).(is_dir($entry) ? '/' : '');
            if (! in_array($relative, $covered, true)) {
                $missing[] = $relative;
            }
        }

        $this->assertSame([], $missing, 'Nicht in tests/bausteine.php eingetragen: '.implode(', ', $missing));
    }

    public function test_every_area_points_to_existing_sources(): void
    {
        foreach (array_keys(self::matrix()) as $area) {
            foreach (self::paths($area) as $path) {
                $this->assertFileExists(self::root().'/'.$path, "Bereich {$area}");
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function requiredSuites(): iterable
    {
        foreach (self::matrix() as $area => $entry) {
            foreach ($entry['suiten'] as $suite) {
                yield "{$area} {$suite}" => [$area, $suite];
            }
        }
    }

    #[DataProvider('requiredSuites')]
    public function test_area_has_tests_in_required_suite(string $area, string $suite): void
    {
        $this->assertArrayHasKey($suite, self::SUITEN, "Unbekannte Suite «{$suite}» bei {$area}");
        $files = glob(self::root().'/tests/'.self::SUITEN[$suite].'/'.$area.'/*Test.php') ?: [];

        $this->assertNotSame([], $files, "Bereich {$area}: keine Tests in tests/".self::SUITEN[$suite]."/{$area}/");
    }

    public function test_test_folders_match_areas(): void
    {
        $unknown = [];
        foreach (self::SUITEN as $folder) {
            foreach (glob(self::root().'/tests/'.$folder.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (! array_key_exists(basename($dir), self::matrix())) {
                    $unknown[] = 'tests/'.$folder.'/'.basename($dir);
                }
            }
        }

        $this->assertSame([], $unknown, 'Testordner ohne Bereich in tests/bausteine.php: '.implode(', ', $unknown));
    }

    public function test_limits_are_percentages(): void
    {
        foreach (self::matrix() as $area => $entry) {
            foreach (['abdeckung', 'msi'] as $key) {
                $value = $entry[$key];
                $this->assertTrue($value === null || ($value >= 0 && $value <= 100), "{$area}: {$key}");
            }
        }
    }
}
