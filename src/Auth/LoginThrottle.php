<?php

namespace EduKSX\Core\Auth;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\AlertCounter;
use EduKSX\Core\Security\Alerts;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Begrenzung der Anmeldeversuche je Konto und Adresse (KONZEPT-ANMELDUNG §3, Vorbild Glossary LoginController):
 * 5 Fehlversuche je Konto und Adresse, 20 je Adresse in 60 Sekunden. Fehlertexte bleiben generisch.
 *
 * Die Schlüssel im Cache sind HMAC-SHA-256 mit dem App-Schlüssel (#305, § 7 IDG): Wer den Cache liest, kann bekannte
 * Konten und Adressen nicht durchprobieren. Nach einem Wechsel des App-Schlüssels beginnt die Zählung neu (höchstens
 * 60 Sekunden Sperre gehen verloren).
 *
 * Kontosperre (#385, docs/KONZEPT-ROLLEN.md F140 h): Nach 10 Fehlversuchen in 15 Minuten nimmt das Modul für diese Eingabe
 * 15 Minuten lang kein Passwort an, egal von welcher Adresse (`eduksx.auth.lock`). Sie endet von selbst. Sie gilt auch für Eingaben ohne Konto,
 * damit niemand daraus schliesst, welche Konten bestehen. Nur vor der Prüfung eines Passworts fragen: Passkey und
 * EduKSX-Ident bleiben offen, damit niemand eine andere Person aussperrt. Notfallkonten sind ausgenommen.
 *
 *     if ($wait = LoginThrottle::blockedFor($email, $request->ip())) { … «in $wait Sekunden nochmals» … }
 *     $ok ? LoginThrottle::clear($email, $ip) : LoginThrottle::hit($email, $ip, $user?->id);   // Konto-ID, wenn das Konto besteht
 *
 * @api
 */
final class LoginThrottle
{
    public const PER_ACCOUNT = 5;

    public const PER_ADDRESS = 20;

    public const DECAY = 60;

    /** Fehlversuche je Konto bis zur Sperre, Zeitfenster und Dauer der Sperre in Minuten; vorläufig bis zur Beurteilung (EduKSX-Architektur #22). */
    public const LOCK = ['failures' => 10, 'window' => 15, 'minutes' => 15];

    /** Anmeldenamen der Notfallkonten vergibt der Core unter dieser nicht zustellbaren Domain (KONZEPT-ANMELDUNG NK2). */
    private const EMERGENCY = '@notfall.invalid';

    /** Sekunden bis zum nächsten Versuch, 0 = erlaubt. */
    public static function blockedFor(string $account, ?string $address): int
    {
        foreach ([[self::accountKey($account, $address), self::PER_ACCOUNT], [self::addressKey($address), self::PER_ADDRESS]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return AlertCounter::remaining(self::owner($account), 'lock');
    }

    /** @param  string|null  $accountId  ID des Kontos, wenn es besteht: für Protokoll und Mail an die Person, nie für die Antwort */
    public static function hit(string $account, ?string $address, ?string $accountId = null): void
    {
        RateLimiter::hit(self::accountKey($account, $address), self::DECAY);
        RateLimiter::hit(self::addressKey($address), self::DECAY);
        Alerts::guarded(fn () => self::count($account, $accountId));
        Alerts::signInFailed(self::normal($account), $address, $accountId);
    }

    public static function clear(string $account, ?string $address): void
    {
        RateLimiter::clear(self::accountKey($account, $address));
    }

    private static function count(string $account, ?string $accountId): void
    {
        $limit = self::lock('failures');
        $owner = self::owner($account);
        if ($accountId !== null) {
            self::later(fn () => AlertCounter::link(strtolower($accountId), $owner));   // die Löschung des Kontos findet auch diese Zähler
        }
        if ($limit === 0 || str_ends_with(self::normal($account), self::EMERGENCY)
            || AlertCounter::add($owner, 'failures', self::lock('window')) < $limit || AlertCounter::remaining($owner, 'lock') > 0) {
            return;
        }
        $minutes = self::lock('minutes');
        AlertCounter::until($owner, 'lock', now()->getTimestamp() + $minutes * 60);
        AlertCounter::drop($owner, 'failures');   // nach der Sperre beginnt die Zählung neu
        if ($accountId === null) {
            return;   // Eingabe ohne Konto: nichts zu protokollieren, die Eingabe könnte eine Personenangabe sein
        }
        Alerts::guarded(fn () => SignInNotices::locked($accountId, $minutes));
        self::later(fn () => SecurityLog::installed()
            ? SecurityLog::step('login.locked', ['type' => 'account', 'id' => $accountId], 'denied', null, ['failures' => $limit, 'minutes' => $minutes], null, Actor::system()) : null);
    }

    /**
     * Was nur bei einem bestehenden Konto geschieht, erst nach der Antwort: Ihre Dauer verrät sonst, ob es das Konto gibt.
     *
     * @param  Closure(): mixed  $step
     */
    private static function later(Closure $step): void
    {
        $done = false;   // je Vorgang einmal, auch wenn die Anwendung weitere Anfragen beantwortet
        $step = function () use ($step, &$done): void {
            if (! $done) {
                $done = true;
                Alerts::guarded($step);
            }
        };
        app()->bound('request') && request()->route() !== null ? app()->terminating($step) : $step();
    }

    /** Wert aus `eduksx.auth.lock`; 0 Fehlversuche schalten die Sperre aus. */
    private static function lock(string $name): int
    {
        $value = config('eduksx.auth.lock.'.$name, self::LOCK[$name]);
        $value = is_int($value) && $value >= 0 ? $value : self::LOCK[$name];

        return $name === 'failures' ? $value : max(1, min(1440, $value));
    }

    private static function owner(string $account): string
    {
        return 'login:'.self::normal($account);
    }

    private static function normal(string $account): string
    {
        return Str::lower(trim($account));
    }

    private static function accountKey(string $account, ?string $address): string
    {
        return 'eduksx-login:'.self::mac(self::normal($account).'|'.$address);
    }

    private static function addressKey(?string $address): string
    {
        return 'eduksx-login-ip:'.self::mac((string) $address);
    }

    private static function mac(string $value): string
    {
        return PseudonymousKey::of('eduksx-login-throttle', $value);
    }
}
