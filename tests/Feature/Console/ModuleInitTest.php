<?php

namespace EduKSX\Core\Tests\Feature\Console;

use App\Providers\EduksxServiceProvider;
use EduKSX\Core\Console\ModuleInitCommand;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Module;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;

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

    /** Dateien, wie Laravel sie in einem neuen Projekt anlegt (tests/Fixtures/laravel-neu). */
    private function newLaravelProject(): void
    {
        $source = dirname(__DIR__, 2).'/Fixtures/laravel-neu';
        $files = new Filesystem;
        foreach ($files->allFiles($source) as $file) {
            $target = $this->dir.'/'.substr($file->getRelativePathname(), 0, -strlen('.stub'));
            $files->ensureDirectoryExists(dirname($target));
            $files->copy($file->getPathname(), $target);
        }
        file_put_contents($this->dir.'/composer.json', json_encode(['name' => 'laravel/laravel',
            'scripts' => ['test' => ['@php artisan config:clear --ansi @no_additional_args', '@php artisan test']]], JSON_PRETTY_PRINT));
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->dir.'/'.$file);
    }

    /** #567: In einem neuen Projekt ist nichts von Hand nötig; ein zweiter Lauf ändert nichts. */
    public function test_new_laravel_project_needs_no_manual_work(): void
    {
        $this->newLaravelProject();
        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('angepasst: bootstrap/app.php')
            ->expectsOutputToContain('Modulvorlage vollständig.')
            ->expectsOutputToContain('php artisan eduksx:rollen-rechte')
            ->doesntExpectOutputToContain('von Hand ergänzen')
            ->assertSuccessful();

        $this->assertStringContainsString('Problem::register($exceptions);', $this->read('bootstrap/app.php'));
        $this->assertStringContainsString("'tap' => [UseEduksxFormat::class]", $this->read('config/logging.php'));
        $this->assertStringContainsString("StrictSchema::harden('users');", $this->read('database/migrations/0001_01_01_000000_create_users_table.php'));
        $this->assertStringContainsString('use HasFactory, HasUuids, Notifiable;', $this->read('app/Models/User.php'));
        $this->assertStringContainsString('EduksxServiceProvider::class,', $this->read('bootstrap/providers.php'));
        $config = require $this->dir.'/config/eduksx.php';
        $this->assertSame(['demo', 'confidential', Module::STANDARDS], [$config['module'], $config['manifest']['classification'], $config['manifest']['standards']]);
        $this->assertStringContainsString('# Rollen und Rechte – demo', $this->read('docs/ROLLEN-RECHTE.md'));

        $before = [];
        foreach ((new Filesystem)->allFiles($this->dir) as $file) {
            $before[$file->getRelativePathname()] = $file->getContents();
            if ($file->getExtension() === 'php') {
                token_get_all($file->getContents(), TOKEN_PARSE);   // wirft bei fehlerhaftem PHP
            }
        }
        $this->artisan('eduksx:module-init')->doesntExpectOutputToContain('angepasst:')->assertSuccessful();
        foreach ($before as $name => $content) {
            $this->assertSame($content, $this->read($name), $name);
        }
    }

    /** #567: Die Migration und die Angaben für `users` passen zum Konformitätstest. */
    public function test_prepared_users_table_conforms(): void
    {
        $this->newLaravelProject();
        $this->artisan('eduksx:module-init')->assertSuccessful();
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
        (require $this->dir.'/database/migrations/0001_01_01_000000_create_users_table.php')->up();
        require_once $this->dir.'/app/Providers/EduksxServiceProvider.php';
        try {
            (new EduksxServiceProvider($this->app))->boot();
            $columns = Schema::getColumnListing('users');
            $this->assertSame([], TableKinds::problems('users'));
            $this->assertSame([], Descriptions::problems('users', $columns));
            $this->assertSame([], array_values(array_filter($columns, fn (string $c): bool => ! DataClasses::has('users', $c))));
            $this->assertSame('confidential', DataClasses::highestLevel(['users'])->value);
        } finally {
            TableKinds::reset();
            Descriptions::reset();
            DataClasses::reset();
        }
    }

    /** #567: Ein Modul mit eigenen Tabellen behält `users`; was sich nicht anpassen lässt, wird genannt. */
    public function test_existing_module_keeps_users_and_names_manual_steps(): void
    {
        $this->newLaravelProject();
        file_put_contents($this->dir.'/database/migrations/2026_01_01_000000_create_terms_table.php', '<?php');
        file_put_contents($this->dir.'/bootstrap/app.php', "<?php\n\nreturn 'eigener Aufbau';\n");
        $users = $this->read('database/migrations/0001_01_01_000000_create_users_table.php');

        $this->artisan('eduksx:module-init')
            ->expectsOutputToContain('von Hand ergänzen: bootstrap/app.php')
            ->expectsOutputToContain('angepasst: config/logging.php')
            ->doesntExpectOutputToContain('migrate:fresh')
            ->assertSuccessful();

        $this->assertSame($users, $this->read('database/migrations/0001_01_01_000000_create_users_table.php'));
        $this->assertSame("<?php\n\nreturn 'eigener Aufbau';\n", $this->read('bootstrap/app.php'));
        $this->assertFileDoesNotExist($this->dir.'/config/eduksx.php');
        $this->assertFileDoesNotExist($this->dir.'/app/Providers/EduksxServiceProvider.php');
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
