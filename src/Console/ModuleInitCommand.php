<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Module;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use JsonException;

/**
 * Grundgerüst eines Moduls nach der Modulvorlage 4.2 (EduKSX-Architektur, KONZEPT-MODULVORLAGE): schreibt nur
 * Dateien, die es noch nicht gibt, meldet Abweichungen bei bestehenden und ist wiederholbar. Teile aus dem
 * Blueprint (.github, Dockerfile) und das Erzeugen der Rollen-Rechte-Matrix (eduksx:rollen-rechte) gehören nicht dazu.
 *
 * @internal
 */
final class ModuleInitCommand extends Command
{
    protected $signature = 'eduksx:module-init
        {--dry-run : nur anzeigen, nichts schreiben}';

    protected $description = 'Modul-Grundgerüst anlegen (Datenschutz-Vorlagen, NACHWEIS-ISMS, OpenAPI, Konformitätstest, ci:check)';

    /**
     * Skripte in composer.json (KONZEPT-STACK §5, KONZEPT-QUALITAET QZ3). Bestehende bleiben unverändert.
     * Die Pfade von «test:coverage» passt scripts() an die Ordner des Moduls an.
     */
    public const SCRIPTS = [
        'lint' => '@php vendor/bin/pint --test',
        'analyse' => '@php vendor/bin/phpstan analyse --no-progress --memory-limit=1G',
        'test' => '@php artisan test',
        'test:coverage' => '@php vendor/bin/eduksx-coverage --run --min=80 --path=app/Services --path=app/Policies',
        'ci:check' => ['@lint', '@analyse', '@test:coverage'],
    ];

    public function handle(Filesystem $files): int
    {
        $module = Module::key();
        $dry = (bool) $this->option('dry-run');
        $stubs = self::stubPath();
        $replace = ['{{module}}' => $module, '{{Module}}' => ucfirst($module), '{{api_standard}}' => self::minor(Module::STANDARDS['api'])];
        $deviations = 0;

        foreach ($files->allFiles($stubs, true) as $stub) {
            $relative = str_replace('\\', '/', $stub->getRelativePathname());
            if ($relative === 'SOURCE.json') {
                continue;
            }
            $target = strtr((string) preg_replace('/\.stub$/', '', $relative), $replace);
            $content = strtr($stub->getContents(), $replace);
            $path = base_path($target);

            if (! $files->exists($path)) {
                if (! $dry) {
                    $files->ensureDirectoryExists(dirname($path));
                    $files->put($path, $content);
                }
                $this->line(($dry ? 'würde anlegen: ' : 'angelegt: ').$target);
            } elseif ($files->get($path) === $content) {
                $this->line('unverändert: '.$target);
            } else {
                $deviations++;
                $this->warn('weicht von der Vorlage ab (bleibt): '.$target);
            }
        }

        $deviations += $this->composerScripts($files, $dry);

        $this->info($deviations === 0 ? 'Modulvorlage vollständig.' : "{$deviations} Abweichung(en) von der Vorlage – bitte prüfen.");

        return self::SUCCESS;
    }

    /**
     * Skripte für dieses Modul: Die Abdeckung gilt für app/Services und app/Policies (QZ3); fehlen beide,
     * für ganz app/ – sonst fände eduksx-coverage keine Zeilen und die CI schlüge fehl.
     *
     * @return array<string, string|list<string>>
     */
    public static function scripts(string $basePath): array
    {
        $paths = array_values(array_filter(['app/Services', 'app/Policies'], fn (string $p): bool => is_dir($basePath.'/'.$p)));
        if ($paths === []) {
            $paths = ['app'];
        }
        $scripts = self::SCRIPTS;
        $scripts['test:coverage'] = '@php vendor/bin/eduksx-coverage --run --min=80'
            .implode('', array_map(fn (string $p): string => ' --path='.$p, $paths));

        return $scripts;
    }

    public static function stubPath(): string
    {
        return dirname(__DIR__, 2).'/resources/stubs/module';
    }

    /** Fehlende Skripte in composer.json ergänzen; abweichende melden. Gibt die Zahl der Abweichungen zurück. */
    private function composerScripts(Filesystem $files, bool $dry): int
    {
        $path = base_path('composer.json');
        if (! $files->exists($path)) {
            $this->warn('composer.json fehlt – Skripte nicht ergänzt.');

            return 1;
        }
        try {
            /** @var array<string, mixed> $composer */
            $composer = json_decode($files->get($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('composer.json ist kein gültiges JSON.');

            return 1;
        }

        /** @var array<string, mixed> $scripts */
        $scripts = (array) ($composer['scripts'] ?? []);
        $added = [];
        $deviations = 0;
        foreach (self::scripts(base_path()) as $name => $command) {
            if (! array_key_exists($name, $scripts)) {
                $scripts[$name] = $command;
                $added[] = $name;
            } elseif ($scripts[$name] !== $command) {
                $deviations++;
                $this->warn("composer.json: Skript «{$name}» weicht von der Vorlage ab (bleibt).");
            }
        }
        $check = (array) ($scripts['ci:check'] ?? []);
        $missing = array_values(array_diff(['@analyse', '@test:coverage'], $check));
        if ($missing !== [] && ! in_array('ci:check', $added, true)) {
            $this->warn('composer.json: «ci:check» ruft '.implode(' und ', array_map(fn (string $s): string => '«'.ltrim($s, '@').'»', $missing))
                .' nicht auf – von Hand ergänzen (KONZEPT-QUALITAET QZ3).');
        }
        if ($added !== []) {
            if (! $dry) {
                $composer['scripts'] = $scripts;
                $files->put($path, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            }
            $this->line(($dry ? 'würde ergänzen' : 'ergänzt').': composer.json Skripte '.implode(', ', $added));
        }
        if (! array_key_exists('larastan/larastan', (array) ($composer['require-dev'] ?? []))) {
            $this->line('Hinweis: composer require --dev larastan/larastan (für «analyse»), pcov für die Abdeckung.');
        }

        return $deviations;
    }

    /** «1.1.1» → «1.1» (Angabe im OpenAPI wie im Beispiel). */
    private static function minor(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }
}
