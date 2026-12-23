<?php

namespace EduKSX\Core\Http;

use Closure;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Module;
use EduKSX\Core\Settings\Settings;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * Suchmaschinen: `robots.txt`, `sitemap.xml` und `X-Robots-Tag` nach EduKSX-Architektur#177, KONZEPT-MODULVORLAGE
 * §4.5 S5/S6 (#209). Herkunft: Registry (`App\Support\SearchIndex`, #238).
 *
 * - S5: In `sitemap.xml` und als «erlaubt» in `robots.txt` stehen nur die öffentlichen Seiten aus
 *   `eduksx.search_index.public_paths` (Startseite, Info-, Hilfe-, Rechtsseiten). Adressen mit Platzhaltern oder
 *   Parametern, Anmeldung, Demo, API und die Seiten von Core selbst weist der Helfer ab.
 * - S6: Indexiert wird nur in der Produktion. Sonst sperrt `robots.txt` alles, `sitemap.xml` antwortet 404 und jede
 *   Antwort trägt `X-Robots-Tag: noindex, nofollow`. Die Adressen kommen aus `APP_URL` der Instanz.
 * - Abschalten je Instanz: Einstellung `eduksx.search_index.setting` (Wahr/Falsch) oder eine Bedingung des Moduls
 *   über {@see self::when()}, z. B. für eine Demo. Ist eine Einstellung nicht lesbar, bleibt alles gesperrt.
 *
 * @experimental
 */
final class SearchIndex
{
    public const HEADER = 'X-Robots-Tag';

    public const NOINDEX = 'noindex, nofollow';

    /**
     * Erste Pfadteile, die nie in die Sitemap gehören (S5), zusätzlich zu den Seiten von Core. Nur ein Sicherheitsnetz:
     * massgebend ist die Liste `public_paths` des Moduls.
     */
    private const FORBIDDEN = [
        'anmelden', 'login', 'logout', 'abmelden', 'register', 'registrieren', 'passwort', 'password', 'forgot-password',
        'reset-password', 'two-factor-challenge', 'zugang', 'code', 'token', 'einladung', 'eltern-zugang', 'demo', 'api',
        'admin', 'verwaltung', 'konto', 'profil', 'download', 'downloads', 'export', 'livewire', 'storage', 'sitemap',
    ];

    private const CONDITION = 'eduksx.search_index.when';

    /** Ist der Helfer eingeschaltet (Routen und Kopfzeile)? */
    public static function active(): bool
    {
        return config('eduksx.search_index.enabled', false) === true;
    }

    /**
     * Zusätzliche Bedingung des Moduls, z. B. `SearchIndex::when(fn () => ! DemoMode::enabled())`. Gibt sie falsch
     * zurück oder wirft sie, wird nichts indexiert. `null` entfernt sie.
     */
    public static function when(?Closure $allowed): void
    {
        if ($allowed === null) {
            app()->forgetInstance(self::CONDITION);

            return;
        }
        app()->instance(self::CONDITION, $allowed);
    }

    /** Indexieren erlaubt: eingeschaltet, Produktion, Einstellung an, Bedingung des Moduls erfüllt (S6). */
    public static function enabled(): bool
    {
        if (! self::active() || ! Module::isProduction() || ! self::publicUrl()) {
            return false;
        }
        try {
            $setting = config('eduksx.search_index.setting');
            // enabled() verlangt eine Einstellung vom Typ Wahr/Falsch; jede andere wirft und sperrt
            if (is_string($setting) && $setting !== '') {
                $settings = app(Settings::class);
                if (! $settings->isReadable($setting) || ! $settings->enabled($setting)) {   // sonst gälte bei einer Störung die Vorgabe (#521)
                    return false;
                }
            }
            $condition = app()->bound(self::CONDITION) ? app(self::CONDITION) : null;

            return ! $condition instanceof Closure || $condition() === true;
        } catch (Throwable) {
            return false;   // sicherer Zustand
        }
    }

    /**
     * Öffentliche Seiten aus der Konfiguration, geprüft nach S5.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException bei einem Pfad, der nie öffentlich sein darf
     */
    public static function paths(): array
    {
        $paths = [];
        foreach ((array) config('eduksx.search_index.public_paths', []) as $path) {
            $path = is_string($path) ? $path : '';
            self::assertPublic($path);
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /** Darf diese Antwort in den Suchindex? Nur GET ohne Parameter auf eine der öffentlichen Seiten, sonst `noindex`. */
    public static function allows(Request $request): bool
    {
        return ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && ($request->getQueryString() ?? '') === ''
            && self::enabled()
            && in_array('/'.ltrim($request->path(), '/'), self::checkedPaths(), true);
    }

    /**
     * Konfiguration prüfen (beim Start, wenn eingeschaltet): ein falscher Pfad fällt in jeder Umgebung sofort auf und
     * nicht erst in der Produktion.
     *
     * @throws InvalidArgumentException
     */
    public static function assertConfigured(): void
    {
        self::paths();
        self::assetPaths();
    }

    /**
     * Ordner mit Stilen und Skripten der öffentlichen Seiten (z. B. `/build/`), damit Suchmaschinen sie darstellen
     * können; nur als `Allow` in `robots.txt`, nie in der Sitemap.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public static function assetPaths(): array
    {
        $paths = [];
        foreach ((array) config('eduksx.search_index.asset_paths', []) as $path) {
            $path = is_string($path) ? $path : '';
            if (preg_match('#^(/[a-z0-9][a-z0-9_.-]*)+/$#D', $path) !== 1) {
                throw new InvalidArgumentException("eduksx.search_index.asset_paths: «{$path}» ist kein Ordner wie «/build/».");
            }
            self::assertAllowed(rtrim($path, '/'), 'asset_paths');
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * Pfade, bei falscher Konfiguration keine (sicherer Zustand statt Fehler auf jeder Seite).
     *
     * @return list<string>
     */
    private static function checkedPaths(): array
    {
        try {
            return self::paths();
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /** Wert für `<meta name="robots">` in der Vorlage des Moduls. */
    public static function meta(Request $request): string
    {
        return self::allows($request) ? 'index, follow' : self::NOINDEX;
    }

    public static function robots(): string
    {
        $paths = self::enabled() ? self::checkedPaths() : [];
        $assets = [];
        try {
            $assets = $paths === [] ? [] : self::assetPaths();
        } catch (InvalidArgumentException) {
            $paths = [];
        }
        if ($paths === []) {
            return "User-agent: *\nDisallow: /\n";
        }
        $lines = ['User-agent: *'];
        foreach ($paths as $path) {
            $lines[] = 'Allow: '.$path.'$';
        }
        foreach ($assets as $path) {
            $lines[] = 'Allow: '.$path;
        }
        $lines[] = 'Disallow: /';
        $lines[] = '';
        $lines[] = 'Sitemap: '.self::url('/sitemap.xml');

        return implode("\n", $lines)."\n";
    }

    /** Inhalt von `sitemap.xml`, `null` wenn es keine gibt (404). */
    public static function sitemapXml(): ?string
    {
        $paths = self::enabled() ? self::checkedPaths() : [];
        if ($paths === []) {
            return null;
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($paths as $path) {
            $xml .= '  <url><loc>'.htmlspecialchars(self::url($path), ENT_XML1).'</loc></url>'."\n";
        }

        return $xml.'</urlset>'."\n";
    }

    private static function assertPublic(string $path): void
    {
        if ($path === '/') {
            return;
        }
        // nur einfache Pfade: keine Platzhalter, Parameter, Anker, Muster oder Dateiendungen von Downloads
        if (preg_match('#^(/[a-z0-9][a-z0-9_-]*)+$#D', $path) !== 1) {
            throw new InvalidArgumentException("eduksx.search_index.public_paths: «{$path}» ist kein einfacher öffentlicher Pfad (S5).");
        }
        self::assertAllowed($path, 'public_paths');
    }

    private static function assertAllowed(string $path, string $key): void
    {
        $relative = ltrim($path, '/');
        foreach ([...self::FORBIDDEN, ...self::corePaths()] as $forbidden) {
            if ($forbidden !== '' && str_starts_with($relative.'/', $forbidden.'/')) {
                throw new InvalidArgumentException("eduksx.search_index.{$key}: «{$path}» darf nie in robots.txt oder die Sitemap (S5).");
            }
        }
    }

    /** In der Produktion nur eine Adresse mit https und Host (S6), nie leer, localhost oder http. */
    private static function publicUrl(): bool
    {
        $url = (string) config('app.url');
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && $host !== '' && $host !== 'localhost' && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * Seiten von Core: Anmeldung, Rechteverwaltung, Bestätigung, Mail, Sicherungen, Dienste.
     *
     * @return list<string>
     */
    private static function corePaths(): array
    {
        return array_map(fn ($path): string => trim((string) $path, '/'), [
            Federation::prefix(),
            config('eduksx.access_admin.path', 'rechte'),
            config('eduksx.step_up.path', 'bestaetigen'),
            config('eduksx.mail.path', 'admin/mail-connections'),
            config('eduksx.backups.route_path', 'admin/sicherungen'),
            config('eduksx.events.path', 'api/v1/platform-events'),
            'health', 'metrics', 'up', '.well-known',
        ]);
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
