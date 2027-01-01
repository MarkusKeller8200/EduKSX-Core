<?php

namespace EduKSX\Core\Platform;

use EduKSX\Core\Module;
use RuntimeException;

/**
 * Laufende Version für die Anzeige (#593, docs/GITHUB-ABLAUF.md › «Stufe in der Anwendung anzeigen»), in allen Modulen gleich.
 *
 * - Stufe je Umgebung aus `APP_STUFE` (dev, beta, rc, stabil). Fehlt sie oder ist sie unbekannt, gilt `dev`.
 * - Auf `dev` die künftige Version aus dem Build (`APP_VERSION`, ohne den Teil nach «+»), sonst die Datei `VERSION`.
 * - Eine Vorabversion oder eine unbekannte Version läuft nie als `stabil`: kein solcher Stand ohne Stempel.
 * - Build: kurzer Commit aus `APP_COMMIT`, sonst `null`.
 *
 * Dieselben Werte schreibt `eduksx:version-json` nach `public/version.json` (Hinweis «Neue Version verfügbar» in `@eduksx/ui`).
 * Keine Personendaten. Die Umgebung für Prüfungen ({@see Module::isProduction()}) ist davon unabhängig.
 *
 *     'version' => AppVersion::current(),          // Inertia: geteilte Angabe für Fusszeile und Hinweis
 *
 * @api
 */
final class AppVersion
{
    public const STAGES = ['dev', 'beta', 'rc', 'stabil'];

    private const UNKNOWN = '0.0.0';

    /** @return array{version: string, stage: string, build: string|null} */
    public static function current(): array
    {
        $version = Module::version();
        $stage = strtolower(self::configured('stage'));
        $stage = in_array($stage, self::STAGES, true) ? $stage : 'dev';
        if (preg_match('/^\d+\.\d+\.\d+([-+][0-9A-Za-z.+-]+)?$/D', $version) !== 1) {
            $version = self::UNKNOWN;
        }

        if ($stage !== 'dev') {
            $stage = self::stamp($version, $stage);
        }
        if ($stage === 'dev') {
            $next = explode('+', self::configured('version'), 2)[0];
            $version = preg_match('/^\d+\.\d+\.\d+-dev\.\d+$/D', $next) === 1 ? $next : $version;
        }
        $build = strtolower(self::configured('commit'));

        return [
            'version' => $version,
            'stage' => $stage,
            'build' => preg_match('/^[0-9a-f]{7,64}$/D', $build) === 1 ? substr($build, 0, 7) : null,
        ];
    }

    /**
     * Inhalt von `version.json` wie ihn `@eduksx/ui` erwartet: dieselben Werte, ohne Build eine leere Angabe.
     */
    public static function json(): string
    {
        $current = self::current();

        return json_encode([...$current, 'build' => $current['build'] ?? ''], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * Schreibt `version.json` in einem Schritt, damit nie eine halbe Datei ausgeliefert wird. Ist die Version unbekannt, entsteht
     * keine Datei und eine alte verschwindet: Die Oberfläche zeigt dann keinen Hinweis.
     *
     * @return bool geschrieben?
     */
    public static function write(string $path): bool
    {
        if (self::current()['version'] === self::UNKNOWN) {
            if (is_file($path)) {
                unlink($path);
            }

            return false;
        }
        $temporary = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (! is_dir(dirname($path)) || ! is_writable(dirname($path)) || file_put_contents($temporary, self::json()) === false) {
            throw new RuntimeException('version.json lässt sich nicht schreiben: Ordner fehlt oder ist schreibgeschützt.');
        }
        chmod($temporary, 0644);
        rename($temporary, $path);

        return true;
    }

    /** Eine Vorabversion bekommt ihren eigenen Stempel, nie «Beta» auf einer RC. */
    private static function stamp(string $version, string $stage): string
    {
        if ($version === self::UNKNOWN) {
            return 'dev';
        }
        if (! str_contains(explode('+', $version, 2)[0], '-')) {
            return $stage;
        }

        return preg_match('/^\d+\.\d+\.\d+-(beta|rc)(\.|\+|$)/D', $version, $m) === 1 ? $m[1] : 'dev';
    }

    private static function configured(string $name): string
    {
        $value = config('eduksx.release.'.$name);

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
