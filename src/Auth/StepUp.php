<?php

namespace EduKSX\Core\Auth;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;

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
 * - Eine Bestätigung beim Anbieter (z. B. Ident) gilt ab Werk auch hier. Mit `eduksx.step_up.own_factor` verlangt das
 *   Modul zusätzlich den eigenen Faktor, wenn das Konto einen hat (#427).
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

    /** Zeitpunkt einer Bestätigung beim Anbieter, nach der noch der eigene Faktor fehlt (#427, #396). */
    public const SESSION_PROVIDER = 'eduksx.step_up_provider_at';

    public const MAX_MINUTES = 10;

    /** @var (Closure(Authenticatable, string): bool)|null */
    private static ?Closure $verifier = null;

    /** @var (Closure(Authenticatable): bool)|null */
    private static ?Closure $ownFactor = null;

    /** Eigene Prüfung des Codes (z. B. Ablage des Geheimnisses, Testmodus); null = Standard mit Totp. */
    public static function verifyUsing(?Closure $verifier): void
    {
        self::$verifier = $verifier;
    }

    /**
     * Eigene Antwort, ob das Konto im Modul einen zweiten Faktor hat; null = Standard ({@see hasOwnFactor()}). Nötig mit
     * `eduksx.step_up.own_factor`, sobald das Modul {@see verifyUsing()} setzt.
     */
    public static function ownFactorUsing(?Closure $check): void
    {
        self::$ownFactor = $check;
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
        $request->session()->forget(self::SESSION_PROVIDER);
        if ($passkey) {
            $request->session()->put(self::SESSION_PASSKEY, $now);
        } else {
            $request->session()->forget(self::SESSION_PASSKEY);
        }
    }

    /**
     * Bestätigung beim Anbieter merken. Mit `eduksx.step_up.own_factor` zählt sie nicht für ein Konto mit eigenem Faktor:
     * Es bestätigt danach auf der Seite des Moduls (#427). Eine frische eigene Bestätigung bleibt gültig.
     *
     * @return bool Gilt sie auch als Bestätigung im Modul?
     */
    public static function confirmedByProvider(Request $request, Authenticatable $user, bool $passkey = false): bool
    {
        if (filter_var(config('eduksx.step_up.own_factor', false), FILTER_VALIDATE_BOOL) && self::hasOwnFactor($user)) {
            $now = now()->getTimestamp();
            $request->session()->put(self::SESSION_PROVIDER, $now);
            if ($passkey) {
                $request->session()->put(self::SESSION_PASSKEY, $now);
            }

            return false;
        }
        self::confirmed($request, $passkey);

        return true;
    }

    /** Eben beim Anbieter bestätigt, es fehlt nur noch der eigene Faktor? Dann nimmt die Seite des Moduls den Code an (#396). */
    public static function awaitsOwnFactor(Request $request): bool
    {
        return self::recent($request, self::SESSION_PROVIDER);
    }

    /** Der Code ergänzt die Bestätigung beim Anbieter: ein dort geprüfter Passkey zählt weiter. */
    public static function confirmedByCode(Request $request): void
    {
        self::confirmed($request, self::awaitsOwnFactor($request) && self::recent($request, self::SESSION_PASSKEY));
    }

    /** Hat das Konto im Modul einen eigenen zweiten Faktor: bestätigtes TOTP-Geheimnis oder Passkey? */
    public static function hasOwnFactor(Authenticatable $user): bool
    {
        if (self::$ownFactor !== null) {
            return (bool) (self::$ownFactor)($user);
        }
        if (self::$verifier !== null) {
            // der Core kennt die Ablage nicht: nie still annehmen, es gebe keinen Faktor
            throw new LogicException('StepUp: Mit verifyUsing() und eduksx.step_up.own_factor braucht es StepUp::ownFactorUsing().');
        }
        $secret = $user->two_factor_secret ?? null;

        return (is_string($secret) && $secret !== '' && ! self::unconfirmed($user))
            || (Passkeys::available() && Passkeys::count((string) $user->getAuthIdentifier()) > 0);
    }

    /** Bestätigung verwerfen (z. B. nach Abmelden oder Wechsel des zweiten Faktors). */
    public static function forget(Request $request): void
    {
        $request->session()->forget([self::SESSION, self::SESSION_PASSKEY, self::SESSION_PROVIDER]);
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
