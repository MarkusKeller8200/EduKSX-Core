<?php

namespace EduKSX\Core\Tests\Vertrag\Spec;

use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemasTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool, string}> */
    public static function examples(): iterable
    {
        foreach (Schemas::VERSIONS as $version => $names) {
            foreach ($names as $name) {
                foreach (['valid' => true, 'invalid' => false] as $dir => $expected) {
                    foreach (glob(Schemas::directory()."/{$version}/examples/{$name}/{$dir}/*.json") ?: [] as $file) {
                        yield "{$version}/{$name}/{$dir}/".basename($file) => [$name, $file, $expected, $version];
                    }
                }
            }
        }
    }

    /** Die Beispiele aus dem Architektur-Repo ergeben in PHP dasselbe Urteil wie dort in Python. */
    #[DataProvider('examples')]
    public function test_examples_from_architecture_repo(string $name, string $file, bool $expected, string $version): void
    {
        $data = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);   // Objekte bleiben Objekte
        $errors = Schemas::errors($name, $data, $version);

        $this->assertSame($expected, $errors === [], basename($file).': '.implode('; ', $errors));
    }

    public function test_copy_matches_source_checksums(): void
    {
        $source = json_decode((string) file_get_contents(Schemas::directory().'/SOURCE.json'), true);
        $this->assertNotEmpty($source['files']);
        foreach ($source['files'] as $path => $hash) {
            $this->assertSame($hash, hash_file('sha256', Schemas::directory().'/'.$path), $path);
        }
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', Schemas::source()['commit']);
    }

    public function test_assert_valid_throws_with_errors(): void
    {
        try {
            Schemas::assertValid('health', ['status' => 'ok']);
            $this->fail('keine Ausnahme');
        } catch (InvalidSchemaData $e) {
            $this->assertSame('health', $e->schema);
            $this->assertNotEmpty($e->errors);
        }
    }

    public function test_unknown_schema_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Schemas::errors('unbekannt', []);
    }

    /** Jede Version hat je Schema gültige und ungültige Beispiele; `v2` kennt die Verträge des Rollenkonzepts (E52, E53). */
    public function test_every_schema_has_examples(): void
    {
        $this->assertSame(['access-assignment', 'access-proposals', 'access-proposals-request', 'access-staffing', 'access-staffing-request', 'access-state', 'account-status', 'account-status-request', 'event', 'oidc-claims'], Schemas::VERSIONS['v2']);
        foreach (Schemas::VERSIONS as $version => $names) {
            foreach ($names as $name) {
                $this->assertFileExists(Schemas::path($name, $version));
                foreach (['valid', 'invalid'] as $dir) {
                    $this->assertNotEmpty(glob(Schemas::directory()."/{$version}/examples/{$name}/{$dir}/*.json"), "{$version}/{$name}/{$dir}");
                }
            }
        }
    }

    public function test_schema_of_another_version_is_rejected(): void
    {
        foreach ([['health', 'v2'], ['access-state', 'v1'], ['event', 'v3']] as [$name, $version]) {
            try {
                Schemas::errors($name, [], $version);
                $this->fail("{$version}/{$name} hätte abgelehnt werden müssen.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
