<?php

namespace EduKSX\Core;

use Composer\InstalledVersions;
use InvalidArgumentException;

/**
 * Modulschlüssel nach dem Modulregister (DB-Standard E1, API-Standard G2): englisch, nur Kleinbuchstaben a–z,
 * ohne Bindestrich. Aus ihm leiten sich die Präfixe für Fehlertypen, Tokens, Ereignisse und MCP-Werkzeuge ab.
 *
 * @api
 */
final class Module
{
    /** Versionen von DB- und API-Standard, die Core umsetzt (Core C9, auch in composer.json extra.eduksx). */
    public const STANDARDS = ['db' => '1.5', 'api' => '1.1.1'];

    /**
     * Versionen für Module, die keine angeben (Stand bis Core 0.5). Eine neue Version gilt für ein Modul erst, wenn
     * es sie in eduksx.manifest.standards übernommen hat (DB-Standard E5, W6); Steckbrief und Prüfungen richten sich
     * danach.
     */
    public const BASELINE = ['db' => '1.2.1', 'api' => '1.1.1'];

    /** Version eines Standards, nach der das Modul arbeitet (`db` oder `api`). */
    public static function standard(string $name): string
    {
        $declared = config('eduksx.manifest.standards.'.$name);

        return is_string($declared) && $declared !== '' ? $declared : (self::BASELINE[$name] ?? '0');
    }

    public static function key(): string
    {
        $key = config('eduksx.module');
        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('EDUKSX_MODULE ist nicht gesetzt (Modulschlüssel aus dem Modulregister).');
        }
        self::assertValid($key);

        return $key;
    }

    public static function assertValid(string $key): void
    {
        // Teilmenge des Musters in spec/v1 (^[a-z][a-z0-9]{1,15}$): Register erlaubt nur Buchstaben
        if (preg_match('/^[a-z]{2,16}$/', $key) !== 1) {
            throw new InvalidArgumentException("Ungültiger Modulschlüssel «{$key}»: nur Kleinbuchstaben a–z, 2–16 Zeichen.");
        }
    }

    /**
     * Version des Moduls (SemVer) für Steckbrief, /health und Historie: EDUKSX_VERSION bzw. eduksx.version, sonst
     * die Datei VERSION im Modul (Blueprint), sonst 0.0.0.
     */
    public static function version(): string
    {
        $version = config('eduksx.version');
        if (! is_string($version) || $version === '') {
            $file = base_path('VERSION');
            $version = is_file($file) ? trim((string) file_get_contents($file)) : '';
        }

        return $version !== '' ? ltrim($version, 'v') : '0.0.0';
    }

    /**
     * Installierte Version von eduksx/core (ohne «v», z. B. 0.7.0) für `standards.core` im Steckbrief (#140); null,
     * wenn Composer sie nicht kennt.
     */
    public static function coreVersion(): ?string
    {
        if (! InstalledVersions::isInstalled('eduksx/core')) {
            return null;
        }
        $version = InstalledVersions::getPrettyVersion('eduksx/core');

        return is_string($version) && $version !== '' ? ltrim($version, 'v') : null;
    }

    /**
     * Läuft das Modul im Betrieb? `production` und `prod` gelten überall gleich (#463); jede Prüfung im Core fragt hier.
     * Im Zweifel gilt Betrieb: Es genügt, wenn `APP_ENV` oder `app.env` es sagt.
     */
    public static function isProduction(): bool
    {
        $names = [app()->bound('env') ? app()->environment() : null, app()->bound('config') ? config('app.env') : null];

        return array_intersect($names, ['production', 'prod']) !== [];
    }

    /** Präfix für Tokens: `<modul>_<art>_` (API-Standard C1). */
    public static function tokenPrefix(string $kind): string
    {
        return self::key().'_'.$kind.'_';
    }

    /** Ereignisname `<modul>.<objekt>.<verb>` (API-Standard B7). */
    public static function event(string $object, string $verb): string
    {
        return self::key().'.'.$object.'.'.$verb;
    }
}
