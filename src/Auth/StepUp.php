<?php

namespace EduKSX\Core\Auth;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Frische Bestätigung mit TOTP vor heiklen Aktionen (Step-up, #50, KONZEPT-ADMIN AD8; Vorbild Registry
 * `EnsureRecentTwoFactor`, `StepUpController`). Optionaler Baustein: Das Modul entscheidet, welche Aktionen geschützt
 * sind (Middleware `eduksx.step-up` an diesen Routen).
 *
 * - Frisch ist eine Bestätigung höchstens `eduksx.auth.step_up_minutes` alt (Vorgabe und Höchstwert 10 Minuten).
 * - Nach der Anmeldung mit zweitem Faktor ruft das Modul `StepUp::confirmed($request)` auf; die Anmeldung zählt dann
 *   als erste Bestätigung.
 * - Geprüft wird der Code mit `Auth\Totp` gegen `two_factor_secret` und `two_factor_last_step` der Person
 *   (Glossary/Registry); andere Ablage oder zusätzliche Wege (z. B. Testmodus) über `StepUp::verifyUsing()`.
 * - Bestätigung, Fehlversuche und Sperre stehen im Sicherheitsprotokoll (`mfa.step_up`, `login.failed`,
 *   `login.locked` mit `step: step_up`), sofern die Tabelle angelegt ist.
 *
 * @experimental
 */
final class StepUp
{
    public const SESSION = 'eduksx.step_up_at';

    /** Zeitpunkt der letzten Bestätigung, wenn sie mit einem Passkey geschah (#396); sonst nicht gesetzt. */
    public const SESSION_PASSKEY = 'eduksx.step_up_passkey_at';

    public const MAX_MINUTES = 10;

    /** @var (Closure(Authenticatable, string): bool)|null */
    private static ?Closure $verifier = null;

    /** Eigene Prüfung des Codes (z. B. Ablage des Geheimnisses, Testmodus); null = Standard mit Totp. */
    public static function verifyUsing(?Closure $verifier): void
    {
        self::$verifier = $verifier;
    }

    public static function minutes(): int
    {
        return max(1, min(self::MAX_MINUTES, (int) config('eduksx.auth.step_up_minutes', self::MAX_MINUTES)));
    }

    /** Liegt die letzte Bestätigung (Anmeldung mit zweitem Faktor oder Step-up) höchstens minutes() zurück? */
    public static function isFresh(Request $request): bool
    {
        return self::recent($request, self::SESSION);
    }

    /**
     * Frisch und mit Passkey bestätigt (KONZEPT-ANMELDUNG §3d PM6)? Wahr nach {@see Passkeys} mit Benutzerverifikation
     * oder nach einer Bestätigung über den Anbieter mit Passkey-Beleg; ein Code genügt nicht.
     */
    public static function isFreshWithPasskey(Request $request): bool
    {
        return self::isFresh($request) && self::recent($request, self::SESSION_PASSKEY);
    }

    /**
     * Bestätigung jetzt merken (nach Anmeldung mit zweitem Faktor oder richtigem Code). `$passkey` nur setzen, wenn der
     * Passkey selbst geprüft wurde.
     */
    public static function confirmed(Request $request, bool $passkey = false): void
    {
        $now = now()->getTimestamp();
        $request->session()->put(self::SESSION, $now);
        if ($passkey) {
            $request->session()->put(self::SESSION_PASSKEY, $now);
        } else {
            $request->session()->forget(self::SESSION_PASSKEY);
        }
    }

    /** Bestätigung verwerfen (z. B. nach Abmelden oder Wechsel des zweiten Faktors). */
    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION, self::SESSION_PASSKEY]);
    }

    private static function recent(Request $request, string $key): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $at = (int) $request->session()->get($key, 0);

        return $at > 0 && now()->getTimestamp() - $at <= self::minutes() * 60;
    }

    /** Code prüfen: eigene Prüfung des Moduls oder TOTP gegen `two_factor_secret` (Wiederverwendung gesperrt). */
    public static function verify(Authenticatable $user, string $code): bool
    {
        if (self::$verifier !== null) {
            return (bool) (self::$verifier)($user, $code);
        }
        $secret = $user->two_factor_secret ?? null;
        if (! is_string($secret) || $secret === '' || self::unconfirmed($user)) {
            return false;
        }
        $last = $user->two_factor_last_step ?? null;
        $step = Totp::verify($secret, $code, is_numeric($last) ? (int) $last : null);
        if ($step === null) {
            return false;
        }
        if (method_exists($user, 'forceFill') && method_exists($user, 'save')) {
            $user->forceFill(['two_factor_last_step' => $step])->save();
        }

        return true;
    }

    /**
     * Eintrag ins Sicherheitsprotokoll, falls angelegt.
     *
     * @param  array<string, mixed>  $details
     */
    public static function log(string $action, Authenticatable $user, array $details = []): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        $id = (string) $user->getAuthIdentifier();
        $organization = $user->organization_id ?? null;
        LocalLogin::log($action, is_string($organization) && Str::isUuid($organization) ? $organization : null,
            new Actor('user', Str::isUuid($id) ? $id : null), $details + ['step' => 'step_up']);
    }

    /** Zweiter Faktor angelegt, aber nicht bestätigt: Spalte `two_factor_confirmed_at` vorhanden und leer. */
    private static function unconfirmed(Authenticatable $user): bool
    {
        return $user instanceof Model
            && array_key_exists('two_factor_confirmed_at', $user->getAttributes())
            && $user->getAttribute('two_factor_confirmed_at') === null;
    }
}
