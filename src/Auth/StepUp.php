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
 * - Eine Bestätigung gilt nur für das Konto, das sie abgegeben hat (#435): Der Core merkt sich das Konto dazu und
 *   verwirft sie beim Abmelden und beim Anmelden einer anderen Person. Module brauchen dafür nichts zu tun.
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

    /** Konto je Bestätigung: Sitzungsschlüssel → `[Konto-ID, Zeitpunkt]` (#435). */
    private const BOUND = 'eduksx.step_up_accounts';

    /** Merkmal der Anfrage: Hier wurde eben bestätigt, die Anmeldung folgt noch. */
    private const PENDING = 'eduksx.step_up_pending';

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
     * Passkey selbst geprüft wurde, `$accountId`, wenn das Konto feststeht, aber noch nicht angemeldet ist.
     */
    public static function confirmed(Request $request, bool $passkey = false, ?string $accountId = null): void
    {
        $now = now()->getTimestamp();
        $request->session()->put(self::SESSION, $now);
        $request->session()->forget(self::SESSION_PROVIDER);
        if ($passkey) {
            $request->session()->put(self::SESSION_PASSKEY, $now);
        } else {
            $request->session()->forget(self::SESSION_PASSKEY);
        }
        self::bind($request, $accountId ?? self::accountOf($request), $now);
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
            self::bind($request, (string) $user->getAuthIdentifier(), $now);

            return false;
        }
        self::confirmed($request, $passkey, (string) $user->getAuthIdentifier());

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
        $request->session()->forget([self::SESSION, self::SESSION_PASSKEY, self::SESSION_PROVIDER, self::BOUND]);
        $request->attributes->remove(self::PENDING);
    }

    /**
     * Anmeldung eines Kontos in dieser Sitzung: Was ein anderes Konto bestätigt hat, gilt nicht weiter. Eine Bestätigung
     * aus derselben Anfrage ohne Konto gehört zu dieser Anmeldung.
     *
     * @internal `CoreServiceProvider`
     */
    public static function loggedIn(Request $request, string $accountId): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $pending = $request->attributes->get(self::PENDING);
        foreach ([self::SESSION, self::SESSION_PASSKEY, self::SESSION_PROVIDER] as $key) {
            $at = (int) $request->session()->get($key, 0);
            if ($at < 1 || self::boundTo($request, $key, $at) === $accountId) {
                continue;
            }
            if (self::boundTo($request, $key, $at) === null && $pending === $at) {
                self::bind($request, $accountId, $at);
            } else {
                $request->session()->forget($key);
            }
        }
        $request->attributes->remove(self::PENDING);
    }

    /** Konto zu den Bestätigungen mit diesem Zeitpunkt merken; ohne Konto folgt es mit der Anmeldung in dieser Anfrage. */
    private static function bind(Request $request, ?string $accountId, int $at): void
    {
        if ($accountId === null) {
            $request->attributes->set(self::PENDING, $at);
            request()->attributes->set(self::PENDING, $at);   // $request kann eine Kopie sein (FormRequest)
        }
        $bound = [];
        foreach ([self::SESSION, self::SESSION_PASSKEY, self::SESSION_PROVIDER] as $key) {
            $value = (int) $request->session()->get($key, 0);
            $account = $value === $at ? $accountId : self::boundTo($request, $key, $value);
            if ($value > 0 && $account !== null) {
                $bound[$key] = [$account, $value];
            }
        }
        $request->session()->put(self::BOUND, $bound);
    }

    /** Konto dieser Bestätigung; null, wenn das Modul den Zeitpunkt selbst gesetzt hat oder das Konto noch fehlt. */
    private static function boundTo(Request $request, string $key, int $at): ?string
    {
        $entry = ((array) $request->session()->get(self::BOUND, []))[$key] ?? null;

        return is_array($entry) && is_string($entry[0] ?? null) && ($entry[1] ?? null) === $at ? $entry[0] : null;
    }

    private static function accountOf(Request $request): ?string
    {
        $user = $request->user();

        return $user instanceof Authenticatable ? (string) $user->getAuthIdentifier() : null;
    }

    private static function recent(Request $request, string $key): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $at = (int) $request->session()->get($key, 0);

        if ($at < 1 || now()->getTimestamp() - $at > self::minutes() * 60) {
            return false;
        }
        $account = self::accountOf($request);
        $bound = self::boundTo($request, $key, $at);
        if ($account === null || $bound !== null) {
            return $account === null || $bound === $account;
        }
        self::bind($request, $account, $at);   // vom Modul selbst gesetzt: Ab jetzt gilt sie nur noch für dieses Konto

        return true;
    }

    /** Code prüfen: eigene Prüfung des Moduls oder TOTP gegen `two_factor_secret` (Wiederverwendung gesperrt). */
    public static function verify(Authenticatable $user, string $code): bool
    {
        if (self::$verifier !== null) {
            return (bool) (self::$verifier)($user, $code);
        }
        if ($user instanceof Model && $user->exists) {
            return TwoFactor::consume($user, $code);   // mit gesperrter Zeile: Derselbe Code gilt auch bei gleichzeitigen Anfragen nur einmal (#594)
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
