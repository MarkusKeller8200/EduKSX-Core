<?php

namespace EduKSX\Core\Auth;

use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Begrenzt die Versuche beim zweiten Faktor (#594): 5 Fehlversuche je Konto und Adresse in 5 Minuten, dazu 10 je Konto in
 * 15 Minuten, egal von welcher Adresse. Wer so weit kommt, kennt schon das Passwort; darum sperrt das niemand Fremdes aus.
 *
 * Ein Versuch zählt schon vor der Prüfung: Viele gleichzeitige Anfragen kommen so nicht an der Grenze vorbei. Die Schlüssel im
 * Cache sind pseudonym wie bei {@see LoginThrottle}.
 *
 * @experimental
 */
final class TwoFactorThrottle
{
    public const PER_ADDRESS = 5;

    public const ADDRESS_SECONDS = 300;

    public const PER_ACCOUNT = 10;

    public const ACCOUNT_SECONDS = 900;

    /** Sekunden bis zum nächsten Versuch, 0 = erlaubt. */
    public static function blockedFor(string $accountId, ?string $address): int
    {
        $wait = 0;
        foreach (self::limits($accountId, $address) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }

    /** Versuch anmelden, vor der Prüfung des Codes. Sekunden Wartezeit, 0 = der Code darf geprüft werden. */
    public static function attempt(string $accountId, ?string $address): int
    {
        $wait = self::blockedFor($accountId, $address);
        if ($wait > 0) {
            return $wait;
        }
        foreach (self::limits($accountId, $address) as [$key, $max, $seconds]) {
            if (RateLimiter::hit($key, $seconds) > $max) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        return $wait;
    }

    /** Der Code war richtig: Dieser Versuch zählt nicht. Frühere Fehlversuche des Kontos von anderen Adressen bleiben stehen. */
    public static function succeeded(string $accountId, ?string $address): void
    {
        [[$address], [$account, , $seconds]] = self::limits($accountId, $address);
        RateLimiter::clear($address);
        RateLimiter::decrement($account, $seconds);
    }

    /** @return array{0: array{0: string, 1: int, 2: int}, 1: array{0: string, 1: int, 2: int}} */
    private static function limits(string $accountId, ?string $address): array
    {
        $account = strtolower($accountId);

        return [
            ['eduksx-2fa:'.PseudonymousKey::of('eduksx-two-factor', $account.'|'.$address), self::PER_ADDRESS, self::ADDRESS_SECONDS],
            ['eduksx-2fa-account:'.PseudonymousKey::of('eduksx-two-factor-account', $account), self::PER_ACCOUNT, self::ACCOUNT_SECONDS],
        ];
    }
}
