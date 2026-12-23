<?php

namespace EduKSX\Core\Security;

use LogicException;

/**
 * Pseudonyme Schlüssel für Zähler im Cache (Drosselung, #305, #309; § 7 IDG): HMAC-SHA-256 mit einem je Zweck vom
 * App-Schlüssel abgeleiteten Teilschlüssel. Wer den Cache liest, kann bekannte E-Mail- oder IP-Adressen nicht
 * durchprobieren; der Zweck trennt die Schlüssel von der Verschlüsselung mit demselben `APP_KEY`. Ein Wechsel des
 * App-Schlüssels setzt die Zähler zurück. Ohne `APP_KEY` bricht die Bildung mit `LogicException` ab.
 *
 *     Limit::perMinute(60)->by('ip:'.PseudonymousKey::of('eduksx-api', (string) $request->ip()));
 *
 * @experimental
 */
final class PseudonymousKey
{
    public static function of(string $purpose, string $value): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('Pseudonyme Schlüssel brauchen den App-Schlüssel (APP_KEY).');
        }

        return self::with($key, $purpose, $value);
    }

    /**
     * Schlüssel mit dem heutigen und den früheren App-Schlüsseln (`APP_PREVIOUS_KEYS`), zum Suchen gespeicherter Schlüssel, die
     * einen Wechsel überdauern müssen (#497).
     *
     * @return non-empty-list<string>
     */
    public static function all(string $purpose, string $value): array
    {
        $keys = [self::of($purpose, $value)];
        foreach ((array) config('app.previous_keys', []) as $previous) {
            if (is_string($previous) && $previous !== '') {
                $keys[] = self::with($previous, $purpose, $value);
            }
        }

        return array_values(array_unique($keys));
    }

    private static function with(#[\SensitiveParameter] string $key, string $purpose, string $value): string
    {
        return hash_hmac('sha256', $value, hash_hmac('sha256', $purpose, $key, true));
    }
}
