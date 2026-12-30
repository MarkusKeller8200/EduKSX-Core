<?php

namespace EduKSX\Core\System;

/**
 * Welche Skripte der Browser auf Seiten eines Moduls ausführt (#530): nur eigene Dateien, solche mit dem Einmalwert (Nonce) der
 * Antwort und die unter `eduksx.security_headers.script_src` genannten Quellen. Ab Werk meldet der Browser Verstösse nur in
 * seiner Konsole ({@see REPORT}); das Modul schaltet das Blockieren ein ({@see ENFORCE}), sobald seine Seiten ohne Meldung
 * laufen. Es gibt bewusst keine Adresse, an die der Browser Verstösse sendet: Solche Meldungen enthielten besuchte Seiten.
 *
 * @internal
 */
final class ScriptPolicy
{
    public const OFF = 'off';

    public const REPORT = 'report';

    public const ENFORCE = 'enforce';

    public const MODES = [self::OFF, self::REPORT, self::ENFORCE];

    /** Eingestellter Modus; ein ungültiger Wert gilt als «nur melden». */
    public static function mode(): string
    {
        return self::validMode() ? (string) config('eduksx.security_headers.script_policy') : self::REPORT;
    }

    public static function validMode(): bool
    {
        return in_array(config('eduksx.security_headers.script_policy'), self::MODES, true);
    }

    /**
     * Regel für die Kopfzeile.
     *
     * @param  list<string>  $sources  Quellen eingeschalteter Bausteine, z. B. Turnstile
     */
    public static function directive(?string $nonce, array $sources = []): string
    {
        $own = $nonce !== null && preg_match('~^[A-Za-z0-9+/_-]{16,}={0,2}$~D', $nonce) === 1 ? ["'nonce-{$nonce}'"] : [];

        return 'script-src '.implode(' ', array_unique(["'self'", ...$own, ...$sources, ...self::sources()]));
    }

    /**
     * Gültige zusätzliche Quellen des Moduls: https-Adressen ohne Platzhalter und SHA-Prüfsummen einzelner Skripte.
     *
     * @return list<string>
     */
    public static function sources(): array
    {
        return array_values(array_unique(array_filter(self::configured(), self::valid(...))));
    }

    /**
     * Einträge, die nichts erlauben, weil sie ungültig sind (für die Systemprüfung).
     *
     * @return list<string>
     */
    public static function invalid(): array
    {
        return array_values(array_map(fn (mixed $source): string => is_string($source) && $source !== '' ? mb_substr($source, 0, 100) : '(leer)',
            array_filter(self::configured(), fn (mixed $source): bool => ! self::valid($source))));
    }

    /** @return array<array-key, mixed> */
    private static function configured(): array
    {
        return (array) config('eduksx.security_headers.script_src', []);
    }

    /** @phpstan-assert-if-true =string $source */
    private static function valid(mixed $source): bool
    {
        return is_string($source) && preg_match('~^(?:https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d{1,5})?(?:/[A-Za-z0-9._/-]*)?|\'sha(?:256|384|512)-[A-Za-z0-9+/]+={0,2}\')$~D', $source) === 1;
    }
}
