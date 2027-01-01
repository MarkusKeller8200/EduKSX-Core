<?php

namespace EduKSX\Core\System;

use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Spam\SpamGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Inhaltsregeln (Content Security Policy) für alle Seiten eines Moduls (#530, #659): Der Browser lädt nur, was vom Modul selbst stammt,
 * den Einmalwert (Nonce) der Antwort trägt oder unter `eduksx.security_headers.<regel>` genannt ist. Quellen eingeschalteter Bausteine
 * kommen von selbst dazu: Turnstile, in `form-action` die Anbieter der Anmeldung.
 *
 * Ab Werk meldet der Browser Verstösse nur in seiner Konsole ({@see REPORT}); das Modul schaltet das Blockieren ein ({@see ENFORCE}),
 * sobald seine Seiten ohne Meldung laufen. Trusted Types haben einen eigenen Schalter. Es gibt bewusst keine Adresse, an die der
 * Browser Verstösse sendet: Solche Meldungen enthielten besuchte Seiten (entschieden am 01.01.2027).
 *
 * Unabhängig vom Schalter gelten `frame-ancestors`, `frame-src`, `object-src` und `base-uri`.
 *
 * @internal
 */
final class ContentPolicy
{
    public const OFF = 'off';

    public const REPORT = 'report';

    public const ENFORCE = 'enforce';

    public const MODES = [self::OFF, self::REPORT, self::ENFORCE];

    /** Beide Schalter: Einstellung => Variable der Umgebung. */
    public const SWITCHES = ['content_policy' => 'EDUKSX_CONTENT_POLICY', 'trusted_types' => 'EDUKSX_TRUSTED_TYPES'];

    /** Regel => [Einstellung mit zusätzlichen Quellen, immer erlaubt, zusätzlich erlaubte Schlüsselwörter]. */
    private const DIRECTIVES = [
        'script-src' => ['script_src', ["'self'"], []],
        'style-src' => ['style_src', ["'self'"], []],
        'img-src' => ['img_src', ["'self'", 'data:', 'blob:'], []],
        'font-src' => ['font_src', ["'self'", 'data:'], []],
        'connect-src' => ['connect_src', ["'self'"], []],
        'media-src' => ['media_src', ["'self'"], ['blob:']],
        'worker-src' => ['worker_src', ["'self'"], ['blob:']],
        'manifest-src' => ['manifest_src', ["'self'"], []],
        'form-action' => ['form_action', ["'self'"], []],
    ];

    /** Schlüsselwörter für `frame_src`: Diese Liste ersetzt die Vorgabe, darum gehört `'self'` dazu. */
    private const FRAME_WORDS = ["'self'", "'none'", 'blob:'];

    /** Nur hier sind Prüfsummen sinnvoll. */
    private const HASHED = ['script_src', 'style_src'];

    private const ORIGIN = 'https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d{1,5})?';

    /** Eingestellter Modus; ein ungültiger Wert gilt als «nur melden». */
    public static function mode(string $switch = 'content_policy'): string
    {
        return self::validMode($switch) ? (string) config('eduksx.security_headers.'.$switch) : self::REPORT;
    }

    public static function validMode(string $switch = 'content_policy'): bool
    {
        return in_array(config('eduksx.security_headers.'.$switch), self::MODES, true);
    }

    /**
     * Regeln, die immer gelten.
     *
     * @return list<string>
     */
    public static function fixed(Request $request): array
    {
        return ['frame-ancestors '.implode(' ', ["'self'", ...self::embedders($request)]), self::frames(), "object-src 'none'", "base-uri 'self'"];
    }

    /** Erlaubte Rahmen; auch in der nur meldenden Kopfzeile, sonst gälte dort `default-src`. */
    public static function frames(): string
    {
        $frames = array_values(array_unique([...self::sources('frame_src'), ...SpamGuard::frameSources()]));
        $frames = count($frames) > 1 ? array_values(array_diff($frames, ["'none'"])) : $frames;   // «'none'» gilt nur allein

        return 'frame-src '.($frames === [] ? "'none'" : implode(' ', $frames));
    }

    /** Hat das Modul fremde Skripte unter dem früheren Schalter schon blockiert? Das bleibt so, bis es `content_policy` auf `enforce` stellt. */
    public static function keepsScriptRule(): bool
    {
        return self::mode() === self::REPORT && config('eduksx.security_headers.script_policy') === self::ENFORCE;
    }

    /**
     * Regeln des Schalters `content_policy`.
     *
     * @return list<string>
     */
    public static function content(?string $nonce): array
    {
        $nonce = $nonce !== null && preg_match('~^[A-Za-z0-9+/_-]{16,}={0,2}$~D', $nonce) === 1 ? ["'nonce-{$nonce}'"] : [];
        $own = [
            'script-src' => [...$nonce, ...SpamGuard::frameSources()],
            'style-src' => $nonce,
            'connect-src' => SpamGuard::frameSources(),
            'form-action' => Federation::formTargets(),
        ];
        $out = ["default-src 'self'"];
        foreach (self::DIRECTIVES as $directive => [$setting, $always]) {
            $out[] = $directive.' '.implode(' ', array_unique([...$always, ...$own[$directive] ?? [], ...self::sources($setting)]));
            if ($directive === 'style-src' && self::styleAttributes()) {
                $out[] = "style-src-attr 'unsafe-inline'";
            }
        }

        return $out;
    }

    /**
     * Regeln des Schalters `trusted_types`: Text wird nur über eine genannte Regel zu HTML oder Skript.
     *
     * @return list<string>
     */
    public static function trustedTypes(): array
    {
        $policies = self::sources('trusted_type_policies');

        return ["require-trusted-types-for 'script'", 'trusted-types '.($policies === [] ? "'none'" : implode(' ', $policies))];
    }

    /** Darf HTML `style="…"` enthalten? Skripte laufen damit nicht. */
    public static function styleAttributes(): bool
    {
        return config('eduksx.security_headers.style_attributes') === true;
    }

    /**
     * Fremde Websites, die diese Seite einbetten dürfen; leer: keine.
     *
     * @return list<string>
     */
    public static function embedders(Request $request): array
    {
        $pages = self::embeddable();
        if ($pages === [] || ! $request->isMethodSafe()) {
            return [];
        }
        $route = $request->route();

        return $pages[BrowserPermissions::normalize($request->path())] ?? ($route instanceof Route ? $pages[BrowserPermissions::normalize($route->uri())] ?? [] : []);
    }

    /**
     * Einbettbare Seiten mit den erlaubten Websites, nur gültige Angaben.
     *
     * @return array<string, list<string>>
     */
    public static function embeddable(): array
    {
        $out = [];
        foreach ((array) config('eduksx.security_headers.embeddable_paths', []) as $page => $sites) {
            $valid = array_values(array_unique(array_filter(is_array($sites) ? $sites : [], self::validSite(...))));
            if (BrowserPermissions::valid($page) && $valid !== []) {
                $out[BrowserPermissions::normalize($page)] = $valid;
            }
        }

        return $out;
    }

    /**
     * Gültige Angaben einer Einstellung.
     *
     * @return list<string>
     */
    public static function sources(string $setting): array
    {
        return array_values(array_unique(array_filter(self::configured($setting), fn (mixed $source): bool => self::valid($setting, $source))));
    }

    /** @return list<string> Einstellungen mit zusätzlichen Quellen */
    public static function settings(): array
    {
        return [...array_column(self::DIRECTIVES, 0), 'frame_src', 'trusted_type_policies'];
    }

    /**
     * Angaben, die nichts erlauben, weil sie ungültig sind, als «Einstellung: Angabe» (für die Systemprüfung).
     *
     * @return list<string>
     */
    public static function invalid(): array
    {
        $out = [];
        $name = fn (string $setting, mixed $value): string => $setting.': '.(is_string($value) && $value !== '' ? mb_substr($value, 0, 100) : '(leer)');
        foreach (self::settings() as $setting) {
            foreach (self::configured($setting) as $source) {
                if (! self::valid($setting, $source)) {
                    $out[] = $name($setting, $source);
                }
            }
        }
        foreach ((array) config('eduksx.security_headers.embeddable_paths', []) as $page => $sites) {
            if (! BrowserPermissions::valid($page) || ! is_array($sites) || $sites === []) {
                $out[] = $name('embeddable_paths', is_string($page) ? $page : $sites);

                continue;
            }
            foreach ($sites as $site) {
                if (! self::validSite($site)) {
                    $out[] = $name('embeddable_paths', $site);
                }
            }
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    private static function configured(string $setting): array
    {
        return (array) config('eduksx.security_headers.'.$setting, $setting === 'frame_src' ? ["'self'"] : []);
    }

    /** @phpstan-assert-if-true =string $site */
    private static function validSite(mixed $site): bool
    {
        return is_string($site) && preg_match('~^'.self::ORIGIN.'$~D', $site) === 1;
    }

    /**
     * https-Adressen ohne Platzhalter, bei Skripten und Stilen auch Prüfsummen, sonst die Schlüsselwörter der Regel.
     *
     * @phpstan-assert-if-true =string $source
     */
    private static function valid(string $setting, mixed $source): bool
    {
        if (! is_string($source)) {
            return false;
        }
        if ($setting === 'trusted_type_policies') {
            return $source === "'allow-duplicates'" || preg_match('~^[A-Za-z0-9#=_/@.%-]{1,60}$~D', $source) === 1;
        }
        $words = $setting === 'frame_src' ? self::FRAME_WORDS : (array_column(self::DIRECTIVES, 2, 0)[$setting] ?? []);

        return in_array($source, $words, true)
            || preg_match('~^'.self::ORIGIN.'(?:/[A-Za-z0-9._/-]*)?$~D', $source) === 1
            || ($setting === 'connect_src' && preg_match('~^wss'.substr(self::ORIGIN, 5).'(?:/[A-Za-z0-9._/-]*)?$~D', $source) === 1)
            || (in_array($setting, self::HASHED, true) && preg_match('~^\'sha(?:256|384|512)-[A-Za-z0-9+/]+={0,2}\'$~D', $source) === 1);
    }
}
