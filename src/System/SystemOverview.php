<?php

namespace EduKSX\Core\System;

use EduKSX\Core\Module;

/**
 * Alles für die Seite «System» der Administration in einem Aufruf (#93): Modul und Version, Umgebung (dev, test,
 * prod), Prüfungen, Werte der Umgebung und Hinweis auf neuere Versionen. Die Seite gehört hinter ein Recht für
 * Administrator:innen; die Anzeige baut das Modul bzw. `@eduksx/ui`.
 *
 *     return Inertia::render('admin/system', ['system' => SystemOverview::page()]);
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
     * Alle Angaben, mit den Werten der Umgebung. Für die gemeinsame Seite «Systemzustand» gilt {@see page()}.
     *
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

    /**
     * Daten der gemeinsamen Seite «Systemzustand» (#603, KONZEPT-ADMINSEITEN S1, ADS8): ohne Werte der Umgebung und ohne Einzelheiten
     * zum Server. Ein Hinweis steht nur bei einer Warnung oder einem Fehler; er sagt, was zu tun ist, nie den eingestellten Wert.
     *
     * @return array{module: string, version: string, core_version: string|null, stage: string, has_errors: bool, checks: list<array{area: string, name: string, status: string, hint: string}>, update: array{enabled: bool, installed: string, latest: string|null, newer: bool, kind: string|null, url: string|null}}
     */
    public static function page(): array
    {
        $checks = SystemChecks::run();
        $values = self::serverValues();

        return [
            'module' => Module::key(),
            'version' => Module::version(),
            'core_version' => Module::coreVersion(),
            'stage' => self::stage(),
            'has_errors' => SystemChecks::hasErrors($checks),
            'checks' => array_map(fn (SystemCheck $c): array => [
                'area' => $c->area, 'name' => $c->name, 'status' => $c->status,
                'hint' => $c->status === SystemCheck::OK ? '' : str_replace($values, '•••', $c->publicHint ?? $c->hint),
            ], $checks),
            'update' => UpdateCheck::status(),
        ];
    }

    /**
     * Zweites Netz für Hinweise, auch aus Prüfungen des Moduls: Adressen, Pfade und Kennungen aus der Umgebung. Kurze Wörter wie
     * «database» bleiben stehen, sonst wären die festen Texte nicht mehr lesbar.
     *
     * @return list<string> längste zuerst
     */
    private static function serverValues(): array
    {
        $values = [base_path(), storage_path(), (string) parse_url((string) config('app.url'), PHP_URL_HOST)];
        foreach ([...getenv(), ...array_filter($_ENV, is_string(...))] as $name => $value) {
            if (EnvironmentOverview::isSecret((string) $name) || preg_match('/[.\/:@\\\\]|\d{4}/', $value) === 1) {
                array_push($values, $value, ...explode(',', $value));
            }
        }
        $values = array_values(array_unique(array_filter(array_map(trim(...), $values), fn (string $v): bool => strlen($v) >= 5)));
        usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $values;
    }
}
