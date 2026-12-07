<?php

namespace EduKSX\Core\Tests\Feature\Console;

use EduKSX\Core\Console\ModuleInitCommand;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;

/** eduksx:module-init (#63, Modulvorlage 4.2): legt nur Fehlendes an, meldet Abweichungen, wiederholbar. */
final class ModuleInitTest extends TestCase
{
    private string $dir;

    private string $originalBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/eduksx-module-init-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir.'/composer.json', json_encode([
            'name' => 'eduksx/demo',
            'scripts' => ['test' => '@php vendor/bin/phpunit'],
        ], JSON_PRETTY_PRINT));
        $this->originalBase = $this->app->basePath();
        $this->app->setBasePath($this->dir);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_creates_module_files(): void
    {
        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('angelegt: docs/NACHWEIS-ISMS.md')
            ->expectsOutputToContain('angelegt: openapi/demo-v1.json')
            ->assertSuccessful();

        foreach (['docs/NACHWEIS-ISMS.md', 'docs/DATENSCHUTZ-VERZEICHNIS.md', 'docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md',
            'openapi/demo-v1.json', 'tests/Feature/ConformanceTest.php', '.spectral.yaml', 'phpstan.neon'] as $file) {
            $this->assertFileExists($this->dir.'/'.$file);
            $this->assertStringNotContainsString('{{', (string) file_get_contents($this->dir.'/'.$file), $file);
        }
        $this->assertFileDoesNotExist($this->dir.'/SOURCE.json');
        $this->assertStringContainsString('Modul `demo`', (string) file_get_contents($this->dir.'/docs/NACHWEIS-ISMS.md'));

        $spec = json_decode((string) file_get_contents($this->dir.'/openapi/demo-v1.json'), true);
        $this->assertSame('demo', $spec['info']['x-eduksx-module']);
        $this->assertSame('1.1', $spec['info']['x-eduksx-api-standard']);

        $composer = json_decode((string) file_get_contents($this->dir.'/composer.json'), true);
        $this->assertSame('@php vendor/bin/phpunit', $composer['scripts']['test'], 'bestehendes Skript bleibt');
        $this->assertSame(ModuleInitCommand::SCRIPTS['ci:check'], $composer['scripts']['ci:check']);
        $this->assertArrayHasKey('analyse', $composer['scripts']);
    }

    public function test_keeps_existing_files_and_reports_deviations(): void
    {
        mkdir($this->dir.'/docs');
        file_put_contents($this->dir.'/docs/NACHWEIS-ISMS.md', "# Eigener Nachweis\n");

        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('weicht von der Vorlage ab (bleibt): docs/NACHWEIS-ISMS.md')
            ->expectsOutputToContain('composer.json: Skript «test» weicht von der Vorlage ab')
            ->assertSuccessful();

        $this->assertSame("# Eigener Nachweis\n", file_get_contents($this->dir.'/docs/NACHWEIS-ISMS.md'));
    }

    public function test_is_repeatable(): void
    {
        $this->artisan('eduksx:module-init')->assertSuccessful();
        $before = file_get_contents($this->dir.'/composer.json');

        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('unverändert: phpstan.neon')
            ->doesntExpectOutputToContain('angelegt:')
            ->assertSuccessful();
        $this->assertSame($before, file_get_contents($this->dir.'/composer.json'));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $before = file_get_contents($this->dir.'/composer.json');

        $this->artisan('eduksx:module-init', ['--dry-run' => true])
            ->expectsOutputToContain('würde anlegen: docs/NACHWEIS-ISMS.md')
            ->expectsOutputToContain('würde ergänzen: composer.json Skripte lint, analyse, test:coverage, ci:check')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->dir.'/docs/NACHWEIS-ISMS.md');
        $this->assertSame($before, file_get_contents($this->dir.'/composer.json'));
    }

    public function test_generated_openapi_passes_conformance_shape(): void
    {
        $this->artisan('eduksx:module-init')->assertSuccessful();
        $spec = json_decode((string) file_get_contents($this->dir.'/openapi/demo-v1.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame([], $spec['paths']);
        $this->assertSame('Demo-API', $spec['info']['title']);
    }

    public function test_coverage_paths_follow_module_folders(): void
    {
        $this->assertStringEndsWith('--min=80 --path=app', ModuleInitCommand::scripts($this->dir)['test:coverage']);

        mkdir($this->dir.'/app/Services', recursive: true);
        $this->assertStringEndsWith('--min=80 --path=app/Services', ModuleInitCommand::scripts($this->dir)['test:coverage']);

        mkdir($this->dir.'/app/Policies');
        $this->assertSame(ModuleInitCommand::SCRIPTS['test:coverage'], ModuleInitCommand::scripts($this->dir)['test:coverage']);

        $this->artisan('eduksx:module-init')->assertSuccessful();
        $composer = json_decode((string) file_get_contents($this->dir.'/composer.json'), true);
        $this->assertSame(ModuleInitCommand::SCRIPTS['test:coverage'], $composer['scripts']['test:coverage']);
    }

    public function test_reports_ci_check_without_analysis_and_coverage(): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode([
            'name' => 'eduksx/demo',
            'scripts' => ['ci:check' => ['@lint', '@test']],
        ], JSON_PRETTY_PRINT));

        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('«ci:check» ruft «analyse» und «test:coverage» nicht auf')
            ->assertSuccessful();
    }
}
