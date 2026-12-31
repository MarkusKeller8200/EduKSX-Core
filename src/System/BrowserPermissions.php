<?php

namespace EduKSX\Core\System;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Mikrofon und Standort für einzeln genannte Seiten eines Moduls (#531, #562; KONZEPT-PLATTFORM 4.2). Ab Werk ist beides
 * überall gesperrt. Das Modul nennt unter `eduksx.security_headers.microphone_paths` bzw. `geolocation_paths` die Seiten,
 * auf denen der Browser die Person fragen darf: Pfad oder Adresse der Route, z. B. `/diktat` oder
 * `/sitzungen/{sitzung}/aufnahme`. Freigegeben wird nur für die eigene Herkunft (`self`), nie für eingebettete Seiten anderer.
 *
 * Kamera, Zahlung und USB lassen sich nicht öffnen. Platzhalter wie `*`, vollständige Adressen und Einträge, die mit einem
 * Parameter beginnen (und damit für alle Seiten gelten könnten), sind ungültig und öffnen nichts.
 *
 * @internal
 */
final class BrowserPermissions
{
    /** Funktion des Browsers => [Schlüssel der Einstellung, Bezeichnung]. */
    public const OPENABLE = [
        'microphone' => ['microphone_paths', 'Mikrofon'],
        'geolocation' => ['geolocation_paths', 'Standort'],
    ];

    /** Wert der Kopfzeile `Permissions-Policy` für diese Anfrage. */
    public static function header(Request $request): string
    {
        $open = fn (string $feature): string => self::opened($feature, $request) ? '(self)' : '()';

        return 'camera=(), microphone='.$open('microphone').', geolocation='.$open('geolocation').', payment=(), usb=()';
    }

    /**
     * Gültige Seiten je Funktion, ohne Doppel.
     *
     * @return list<string>
     */
    public static function pages(string $feature): array
    {
        return array_values(array_unique(array_map(self::normalize(...), array_filter(self::configured($feature), self::valid(...)))));
    }

    /**
     * Einträge, die nichts öffnen, weil sie ungültig sind (für die Systemprüfung).
     *
     * @return list<string>
     */
    public static function invalid(string $feature): array
    {
        return array_values(array_map(fn (mixed $page): string => is_string($page) && $page !== '' ? mb_substr($page, 0, 100) : '(leer)',
            array_filter(self::configured($feature), fn (mixed $page): bool => ! self::valid($page))));
    }

    private static function opened(string $feature, Request $request): bool
    {
        $pages = self::pages($feature);
        if ($pages === []) {
            return false;
        }
        $route = $request->route();
        $uri = $route instanceof Route ? self::normalize($route->uri()) : null;

        return in_array($uri, $pages, true) || in_array(self::normalize($request->path()), $pages, true);
    }

    /** @return array<array-key, mixed> */
    private static function configured(string $feature): array
    {
        return (array) config('eduksx.security_headers.'.self::OPENABLE[$feature][0], []);
    }

    /** @phpstan-assert-if-true =string $page */
    private static function valid(mixed $page): bool
    {
        return is_string($page) && preg_match('~^/(?!/|\{)[^\s*?#\\\\]*$~D', $page) === 1;
    }

    private static function normalize(string $page): string
    {
        return '/'.trim($page, '/');
    }
}
