<?php

namespace EduKSX\Core\System;

use EduKSX\Core\Module;

/**
 * Alles für die Seite «System» der Administration in einem Aufruf (#93): Modul und Version, Umgebung (dev, test,
 * prod), Prüfungen, Werte der Umgebung und Hinweis auf neuere Versionen. Die Seite gehört hinter ein Recht für
 * Administrator:innen; die Anzeige baut das Modul bzw. `@eduksx/ui`.
 *
 *     return Inertia::render('admin/system', SystemOverview::toArray());
 *
 * @experimental
 */
final class SystemOverview
{
    /** Umgebung aus APP_ENV: production → prod, test/testing/staging → test, sonst dev. */
    public static function stage(): string
    {
        if (Module::isProduction()) {
            return 'prod';
        }

        return match ((string) config('app.env')) {
            'test', 'testing', 'staging' => 'test',
            default => 'dev',
        };
    }

    /**
     * @return array{module: string, version: string, core_version: string|null, php: string, stage: string, has_errors: bool, checks: list<array{area: string, name: string, status: string, hint: string}>, environment: list<array<string, mixed>>, update: array<string, mixed>}
     */
    public static function toArray(): array
    {
        $checks = SystemChecks::run();

        return [
            'module' => Module::key(),
            'version' => Module::version(),
            'core_version' => Module::coreVersion(),
            'php' => PHP_VERSION,
            'stage' => self::stage(),
            'has_errors' => SystemChecks::hasErrors($checks),
            'checks' => array_map(fn (SystemCheck $c): array => $c->toArray(), $checks),
            'environment' => EnvironmentOverview::items(),
            'update' => UpdateCheck::status(),
        ];
    }
}
