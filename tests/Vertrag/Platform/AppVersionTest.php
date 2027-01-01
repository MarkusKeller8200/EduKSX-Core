<?php

namespace EduKSX\Core\Tests\Vertrag\Platform;

use EduKSX\Core\Platform\AppVersion;
use EduKSX\Core\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Laufende Version, Stufe und Build (#593, docs/GITHUB-ABLAUF.md › «Stufe in der Anwendung anzeigen»). */
final class AppVersionTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir().'/version-'.bin2hex(random_bytes(4)).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function configure(string $version, ?string $stage, ?string $next = null, ?string $commit = null): void
    {
        config(['eduksx.version' => $version, 'eduksx.release' => ['stage' => $stage, 'version' => $next, 'commit' => $commit]]);
    }

    /** @return array<string, array{string, string|null, string|null, string, string}> */
    public static function stages(): array
    {
        $next = '0.5.0-dev.312+20261214.0800';

        return [
            'dev zeigt die künftige Version' => ['0.4.0', 'dev', $next, '0.5.0-dev.312', 'dev'],
            'test zeigt beta' => ['0.4.0', 'beta', $next, '0.4.0', 'beta'],
            'test zeigt rc' => ['0.4.0', ' RC ', $next, '0.4.0', 'rc'],
            'prod zeigt stabil' => ['0.4.0', 'stabil', $next, '0.4.0', 'stabil'],
            'ohne Angabe dev' => ['0.4.0', null, null, '0.4.0', 'dev'],
            'leer dev' => ['0.4.0', '', $next, '0.5.0-dev.312', 'dev'],
            'unbekannte Stufe dev' => ['0.4.0', 'production', null, '0.4.0', 'dev'],
            'dev ohne gültige künftige Version' => ['0.4.0', 'dev', '0.5.0', '0.4.0', 'dev'],
            'Beta nie stabil' => ['0.5.0-beta.2', 'stabil', null, '0.5.0-beta.2', 'beta'],
            'RC nie als Beta' => ['0.5.0-rc.1', 'beta', null, '0.5.0-rc.1', 'rc'],
            'andere Vorabversion gilt als dev' => ['0.5.0-alpha.1', 'stabil', null, '0.5.0-alpha.1', 'dev'],
            'betatest ist keine Beta' => ['0.5.0-betatest', 'stabil', null, '0.5.0-betatest', 'dev'],
            'Build-Info ist keine Vorabversion' => ['0.5.0+7-a', 'stabil', null, '0.5.0+7-a', 'stabil'],
            'unbekannte Version nie stabil' => ['0.0.0', 'stabil', null, '0.0.0', 'dev'],
            'unlesbare Version' => ['<b>1</b>', 'stabil', null, '0.0.0', 'dev'],
        ];
    }

    #[DataProvider('stages')]
    public function test_version_and_stage(string $version, ?string $stage, ?string $next, string $shown, string $stamp): void
    {
        $this->configure($version, $stage, $next);

        $this->assertSame(['version' => $shown, 'stage' => $stamp, 'build' => null], AppVersion::current());
    }

    public function test_build_is_a_short_commit_or_missing(): void
    {
        foreach (['ABCDEF0123456789abcdef0123456789abcdef01' => 'abcdef0', 'abcdef0' => 'abcdef0', 'abc' => null, 'nicht-hex' => null, '' => null] as $commit => $build) {
            $this->configure('1.0.0', 'stabil', null, (string) $commit);
            $this->assertSame($build, AppVersion::current()['build']);
        }
    }

    public function test_command_writes_the_same_values(): void
    {
        $this->configure('1.2.0', 'stabil', null, 'abcdef0123');

        $this->artisan('eduksx:version-json', ['--datei' => $this->file])->expectsOutputToContain('1.2.0 (stabil)')->assertSuccessful();

        $this->assertSame(AppVersion::current(), json_decode((string) file_get_contents($this->file), true));
        $this->assertSame([], glob($this->file.'.*'));

        $this->configure('1.2.0', 'stabil');
        $this->assertTrue(AppVersion::write($this->file));
        $this->assertStringContainsString('"build":""', (string) file_get_contents($this->file));
    }

    public function test_unknown_version_removes_the_file(): void
    {
        file_put_contents($this->file, '{"version":"1.0.0"}');
        $this->configure('0.0.0', 'stabil');

        $this->artisan('eduksx:version-json', ['--datei' => $this->file])->expectsOutputToContain('unbekannt')->assertSuccessful();

        $this->assertFileDoesNotExist($this->file);
    }

    public function test_missing_folder_fails_without_a_path_in_the_message(): void
    {
        $this->configure('1.0.0', 'stabil');

        $this->artisan('eduksx:version-json', ['--datei' => $this->file.'/fehlt/version.json'])
            ->expectsOutput('version.json lässt sich nicht schreiben: Ordner fehlt oder ist schreibgeschützt.')->assertFailed();
    }

    public function test_configuration_reads_the_names_of_the_blueprint(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 3).'/config/eduksx.php');
        foreach (['APP_STUFE', 'APP_VERSION', 'APP_COMMIT'] as $name) {
            $this->assertStringContainsString("env('{$name}')", $config);
        }
    }
}
