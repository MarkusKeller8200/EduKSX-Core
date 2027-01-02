<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Module;
use EduKSX\Core\System\SystemOverview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seite «Laufzeit» (D4, E3-8; #680): Versionen, Treiber, Schalter und Migrationen, nur lesend und nie mit Werten der Umgebung. Von einer
 * Einstellung erscheint nur der Treiber, nie der Name einer Verbindung, eine Adresse oder ein Pfad.
 *
 * @internal
 */
final class RuntimePage extends PageContent
{
    /** Treiber, die beim Namen erscheinen; alles andere heisst «other», damit kein Wert der Umgebung durchrutscht. */
    private const DRIVERS = [
        'sqlite', 'pgsql', 'mysql', 'mariadb', 'sqlsrv', 'redis', 'memcached', 'database', 'file', 'array', 'null', 'sync', 'deferred', 'failover', 'sqs', 'beanstalkd', 'cookie', 'apc',
        'dynamodb', 'octane', 'session', 'local', 's3', 'ftp', 'sftp', 'scoped', 'smtp', 'log', 'sendmail', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend', 'roundrobin', 'single', 'daily', 'stack',
        'stderr', 'syslog', 'errorlog', 'monolog', 'custom', 'reverb', 'pusher', 'ably',
    ];

    public function data(Request $request): array
    {
        return ['runtime' => [
            'versions' => [
                'module' => ['key' => Module::key(), 'version' => Module::version()],
                'core' => Module::coreVersion(),
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'database' => self::databaseVersion(),
            ],
            'stage' => SystemOverview::stage(),
            'drivers' => [
                'database' => self::driver('database.connections', 'database.default'),
                'cache' => self::driver('cache.stores', 'cache.default'),
                'queue' => self::driver('queue.connections', 'queue.default'),
                'session' => self::known(config('session.driver')),
                'mail' => self::driver('mail.mailers', 'mail.default', 'transport'),
                'storage' => self::driver('filesystems.disks', 'filesystems.default'),
                'log' => self::driver('logging.channels', 'logging.default'),
            ],
            'switches' => [
                'debug' => config('app.debug') === true,
                'maintenance' => app()->isDownForMaintenance(),
                'config_cached' => app()->configurationIsCached(),
                'routes_cached' => app()->routesAreCached(),
                'events_cached' => app()->eventsAreCached(),
                'opcache' => filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL),
            ],
            'migrations' => self::migrations(),
        ]];
    }

    private static function driver(string $list, string $default, string $field = 'driver'): string
    {
        $name = config($default);
        $connections = config($list);

        return self::known(is_string($name) && is_array($connections) && is_array($connections[$name] ?? null) ? $connections[$name][$field] ?? null : null);
    }

    private static function known(mixed $driver): string
    {
        return in_array($driver, self::DRIVERS, true) ? $driver : 'other';
    }

    /** Nur die Nummer, ohne Angaben zum Betriebssystem des Servers. */
    private static function databaseVersion(): ?string
    {
        try {
            return preg_match('/\d+(\.\d+){0,3}/', (string) DB::connection()->getServerVersion(), $m) === 1 ? $m[0] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{applied: int, pending: list<string>, last: string|null}|null null: Die Tabelle der Migrationen fehlt */
    private static function migrations(): ?array
    {
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return null;
        }
        $ran = array_values($migrator->getRepository()->getRan());
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));

        return ['applied' => count($ran), 'pending' => array_values(array_diff($files, $ran)), 'last' => $ran === [] ? null : (string) end($ran)];
    }
}
