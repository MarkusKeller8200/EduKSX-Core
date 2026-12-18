<?php

namespace EduKSX\Core\Auth;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use LogicException;

/**
 * Begrenzung der Anmeldeversuche je Konto und Adresse (KONZEPT-ANMELDUNG §3, Vorbild Glossary LoginController):
 * 5 Fehlversuche je Konto und Adresse, 20 je Adresse in 60 Sekunden. Fehlertexte bleiben generisch.
 *
 * Die Schlüssel im Cache sind HMAC-SHA-256 mit dem App-Schlüssel (#305, § 7 IDG): Wer den Cache liest, kann bekannte
 * Konten und Adressen nicht durchprobieren. Nach einem Wechsel des App-Schlüssels beginnt die Zählung neu (höchstens
 * 60 Sekunden Sperre gehen verloren).
 *
 *     if ($wait = LoginThrottle::blockedFor($email, $request->ip())) { … «in $wait Sekunden nochmals» … }
 *     $ok ? LoginThrottle::clear($email, $ip) : LoginThrottle::hit($email, $ip);
 *
 * @api
 */
final class LoginThrottle
{
    public const PER_ACCOUNT = 5;

    public const PER_ADDRESS = 20;

    public const DECAY = 60;

    /** Sekunden bis zum nächsten Versuch, 0 = erlaubt. */
    public static function blockedFor(string $account, ?string $address): int
    {
        foreach ([[self::accountKey($account, $address), self::PER_ACCOUNT], [self::addressKey($address), self::PER_ADDRESS]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return 0;
    }

    public static function hit(string $account, ?string $address): void
    {
        RateLimiter::hit(self::accountKey($account, $address), self::DECAY);
        RateLimiter::hit(self::addressKey($address), self::DECAY);
    }

    public static function clear(string $account, ?string $address): void
    {
        RateLimiter::clear(self::accountKey($account, $address));
    }

    private static function accountKey(string $account, ?string $address): string
    {
        return 'eduksx-login:'.self::mac(Str::lower(trim($account)).'|'.$address);
    }

    private static function addressKey(?string $address): string
    {
        return 'eduksx-login-ip:'.self::mac((string) $address);
    }

    private static function mac(string $value): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('Die Anmelde-Drosselung braucht den App-Schlüssel (APP_KEY).');
        }

        // eigener Teilschlüssel: trennt den Zweck von der Verschlüsselung mit demselben App-Schlüssel
        return hash_hmac('sha256', $value, hash_hmac('sha256', 'eduksx-login-throttle', $key, true));
    }
}
