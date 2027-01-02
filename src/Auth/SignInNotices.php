<?php

namespace EduKSX\Core\Auth;

use Closure;
use EduKSX\Core\Security\AlertCounter;
use EduKSX\Core\Security\Alerts;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Mails an die Person selbst (#385): Anmeldung aus einer ungewohnten Umgebung und Kontosperre nach vielen Fehlanmeldungen. Der Text
 * nennt nur Zeitpunkt und Modul und sagt, was zu tun ist; nie Gerät, Land oder Adresse. Verwaltung und Schule erhalten nichts.
 * Die Mailadresse nennt das Kontomodell des Moduls:
 *
 *     SignInNotices::addressUsing(fn (string $accountId): ?string => User::find($accountId)?->email);   // im ServiceProvider
 *
 * Nur mit `eduksx.alerts.enabled`; ohne Adresse unterbleibt die Mail.
 *
 * @experimental
 */
final class SignInNotices
{
    /** @var (Closure(string): ?string)|null */
    private static ?Closure $address = null;

    /** @param  (Closure(string): ?string)|null  $address  erhält die ID des Kontos; null, wenn es keine Adresse hat (z. B. Notfallkonto) */
    public static function addressUsing(?Closure $address): void
    {
        self::$address = $address;
    }

    /** @var (Closure(string): bool)|null */
    private static ?Closure $usable = null;

    /**
     * @internal ob die Adresse des Kontos noch gilt (#686); setzt der Core beim Start
     *
     * @param  (Closure(string): bool)|null  $usable
     */
    public static function usableUsing(?Closure $usable): void
    {
        self::$usable = $usable;
    }

    public static function configured(): bool
    {
        return self::$address !== null;
    }

    /** @internal höchstens eine Mail je Tag und Konto */
    public static function unfamiliar(string $accountId): void
    {
        self::send($accountId, 'unfamiliar', 86400);
    }

    /** @internal höchstens eine Mail je Stunde und Konto */
    public static function locked(string $accountId, int $minutes): void
    {
        self::send($accountId, 'locked', 3600, $minutes);
    }

    private static function send(string $accountId, string $kind, int $seconds, int $minutes = 0): void
    {
        if (! Alerts::enabled() || self::$address === null) {
            return;
        }
        $at = now()->toIso8601String();
        $step = fn () => Alerts::guarded(function () use ($accountId, $kind, $seconds, $minutes, $at): void {
            $address = self::$address === null ? null : (self::$address)($accountId);
            if (! is_string($address) || (self::$usable !== null && ! (self::$usable)($accountId)) || filter_var($address, FILTER_VALIDATE_EMAIL) === false || ! AlertCounter::once(strtolower($accountId), 'mail.'.$kind, $seconds)) {
                return;
            }
            try {
                Mail::to($address)->queue(new SignInNoticeMail($kind, $at, $minutes));
            } catch (Throwable $e) {
                Log::warning('eduksx.alerts.notice_failed', ['pattern' => $kind, 'exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
            }
        });
        // erst nach der Antwort: Ihre Dauer verrät sonst, ob zur Eingabe ein Konto besteht
        app()->bound('request') && request()->route() !== null ? app()->terminating($step) : $step();
    }
}
