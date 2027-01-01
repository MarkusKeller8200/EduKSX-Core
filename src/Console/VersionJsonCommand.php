<?php

namespace EduKSX\Core\Console;

use EduKSX\Core\Platform\AppVersion;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Laufende Version nach public/version.json schreiben (#593), beim Start des Containers.
 *
 * @internal
 */
final class VersionJsonCommand extends Command
{
    protected $signature = 'eduksx:version-json {--datei= : Datei (Vorgabe public/version.json)}';

    protected $description = 'Version, Stufe und Build nach public/version.json schreiben (Hinweis «Neue Version verfügbar»)';

    public function handle(): int
    {
        $option = $this->option('datei');
        $path = is_string($option) && $option !== '' ? $option : public_path('version.json');
        $path = str_starts_with($path, '/') ? $path : base_path($path);
        try {
            $written = AppVersion::write($path);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $current = AppVersion::current();
        $this->info($written
            ? 'Geschrieben: '.$current['version'].' ('.$current['stage'].')'
            : 'Die Version ist unbekannt (Datei VERSION oder EDUKSX_VERSION fehlt): keine version.json.');

        return self::SUCCESS;
    }
}
