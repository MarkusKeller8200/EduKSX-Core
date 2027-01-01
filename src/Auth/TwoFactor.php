<?php

namespace EduKSX\Core\Auth;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Ablauf des zweiten Faktors für lokale Konten (#594, KONZEPT-ANMELDUNG §3): einrichten, bestätigen, prüfen, Wiederherstellungscodes
 * erneuern, ausschalten. Seiten und Texte bleiben im Modul.
 *
 *     ['secret' => $s, 'uri' => $uri] = TwoFactor::begin($request, $user);      // QR-Code zeigen
 *     $codes = TwoFactor::confirm($request, $user, $code);                     // Codes einmal zeigen
 *     $method = TwoFactor::challenge($request, $user, $code);                  // nach dem Passwort, vor dem Anmelden
 *     $codes = TwoFactor::renewRecoveryCodes($request, $user);
 *     TwoFactor::disable($request, $user, required: $privilegiert);
 *
 * - Das Konto ist ein Eloquent-Modell mit den Feldern aus {@see FIELDS}. `two_factor_secret` ist verschlüsselt (Cast `encrypted`),
 *   `two_factor_recovery_codes` eine Liste von Hashes (Cast `array` oder `encrypted:array`), `two_factor_last_step` eine Zahl.
 * - Ein neues Geheimnis liegt bis zur Bestätigung nur verschlüsselt in der Sitzung, höchstens {@see SETUP_MINUTES} Minuten.
 * - Jeder Code gilt einmal: Geprüft und verbraucht wird mit gesperrter Zeile, auch bei gleichzeitigen Anfragen.
 * - Fehlversuche begrenzt {@see TwoFactorThrottle}, für Code und Wiederherstellungscode gemeinsam.
 * - Hat das Konto schon einen zweiten Faktor, verlangen Einrichten, Erneuern und Ausschalten eine frische Bestätigung ({@see StepUp}).
 * - Einträge im Sicherheitsprotokoll ohne Code und Geheimnis: `mfa.enabled`, `mfa.recovery_codes_renewed`, `mfa.disabled`,
 *   `login.succeeded`, `login.failed` und `login.locked` mit `step: second_factor`. Das Modul schreibt dafür keinen eigenen.
 *
 * **Pflichten des Moduls:** {@see challenge()} nur nach richtigem Passwort und vor dem Anmelden aufrufen, danach die Sitzungs-ID erneuern.
 * Unter der Passkey-Pflicht `Accounts\PasskeyRequirement::afterPassword()` mit `$method === TwoFactor::CODE` fragen; dort öffnet ein
 * Wiederherstellungscode keine Sitzung, und {@see begin()} ist ohne zweiten Faktor nicht anzubieten.
 *
 * Fehler kommen als ValidationException am Feld `code`, in der Sprache der Person.
 *
 * @experimental
 */
final class TwoFactor
{
    public const SESSION = 'eduksx.two_factor.setup';

    public const SETUP_MINUTES = 15;

    public const CODE = 'totp';

    public const RECOVERY_CODE = 'recovery_code';

    public const FIELDS = ['two_factor_secret', 'two_factor_confirmed_at', 'two_factor_last_step', 'two_factor_recovery_codes'];

    /**
     * Einrichten beginnen. Der bisherige Faktor gilt weiter, bis der neue bestätigt ist.
     *
     * @return array{secret: string, uri: string} nur für die Person selbst anzeigen, nie protokollieren
     */
    public static function begin(Request $request, Authenticatable $user, string $accountName): array
    {
        $model = self::model($user);
        self::assertFresh($request, $model);
        $secret = Totp::secret();
        $request->session()->put(self::SESSION, Crypt::encryptString((string) json_encode(['account' => self::id($model), 'secret' => $secret, 'at' => now()->getTimestamp()])));

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $accountName)];
    }

    /**
     * Ersten Code prüfen und den Faktor speichern. Alte Wiederherstellungscodes gelten nicht mehr.
     *
     * @return list<string> neue Wiederherstellungscodes, nur jetzt im Klartext
     */
    public static function confirm(Request $request, Authenticatable $user, #[\SensitiveParameter] string $code): array
    {
        $model = self::model($user);
        self::assertFresh($request, $model);
        $secret = self::pending($request, $model) ?? self::fail('two_factor_setup_expired');
        self::attempt($request, $model, 'setup');
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            StepUp::log('login.failed', $model, ['step' => 'setup', 'method' => self::CODE]);
            self::fail('step_up_wrong_code');
        }
        $codes = RecoveryCodes::generate();
        self::locked($model, function (Model $row) use ($secret, $step, $codes): bool {
            $row->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step, 'two_factor_recovery_codes' => $codes['hashes']])->save();
            StepUp::log('mfa.enabled', self::model($row), ['step' => 'setup', 'method' => self::CODE]);

            return true;
        });
        TwoFactorThrottle::succeeded(self::id($model), $request->ip());
        $request->session()->forget(self::SESSION);
        StepUp::confirmed($request, accountId: self::id($model));

        return $codes['plain'];
    }

    /** Hat das Konto einen bestätigten Einmalcode? */
    public static function enabled(Authenticatable $user): bool
    {
        $model = self::model($user);

        return is_string($model->getAttribute('two_factor_secret')) && $model->getAttribute('two_factor_secret') !== '' && $model->getAttribute('two_factor_confirmed_at') !== null;
    }

    /** Wie viele Wiederherstellungscodes sind übrig? */
    public static function recoveryCodesLeft(Authenticatable $user): int
    {
        return count(self::hashes(self::model($user)));
    }

    /**
     * Zweiten Faktor bei der Anmeldung prüfen, nach dem richtigen Passwort. Nimmt den Code der App oder einen Wiederherstellungscode.
     *
     * @return self::CODE|self::RECOVERY_CODE
     */
    public static function challenge(Request $request, Authenticatable $user, #[\SensitiveParameter] string $code): string
    {
        $model = self::model($user);
        self::attempt($request, $model, 'second_factor');
        $method = self::consume($model, $code) ? self::CODE : (self::consumeRecoveryCode($model, $code) ? self::RECOVERY_CODE : null);
        if ($method === null) {
            StepUp::log('login.failed', $model, ['step' => 'second_factor']);
            self::fail('step_up_wrong_code');
        }
        TwoFactorThrottle::succeeded(self::id($model), $request->ip());
        StepUp::log('login.succeeded', $model, ['step' => 'second_factor', 'method' => $method, 'factors' => 2]);
        SignInEnvironment::succeeded($request, self::id($model));
        StepUp::confirmed($request, accountId: self::id($model));

        return $method;
    }

    /**
     * Neue Wiederherstellungscodes; die alten gelten nicht mehr.
     *
     * @return list<string>
     */
    public static function renewRecoveryCodes(Request $request, Authenticatable $user): array
    {
        $model = self::model($user);
        if (! self::enabled($model)) {
            self::fail('two_factor_missing');
        }
        self::assertFresh($request, $model);
        $codes = RecoveryCodes::generate();
        self::locked($model, function (Model $row) use ($codes): bool {
            $row->forceFill(['two_factor_recovery_codes' => $codes['hashes']])->save();
            StepUp::log('mfa.recovery_codes_renewed', self::model($row), ['step' => 'setup']);

            return true;
        });

        return $codes['plain'];
    }

    /** Ausschalten. `$required`: Das Konto muss einen zweiten Faktor haben (Verwaltungsrechte); dann geht es nur mit einem Passkey als Ersatz. */
    public static function disable(Request $request, Authenticatable $user, bool $required): void
    {
        $model = self::model($user);
        if (! self::enabled($model)) {
            return;
        }
        self::assertFresh($request, $model);
        if ($required && ! (Passkeys::available() && Passkeys::countUsable(self::id($model)) > 0)) {
            self::fail('two_factor_required');
        }
        self::locked($model, function (Model $row): bool {
            $row->forceFill(array_fill_keys(self::FIELDS, null))->save();
            StepUp::log('mfa.disabled', self::model($row), ['step' => 'setup', 'method' => self::CODE]);

            return true;
        });
        StepUp::forget($request);
    }

    /**
     * Code der App prüfen und verbrauchen, ohne Begrenzung und ohne Eintrag.
     *
     * @internal für {@see StepUp::verify()}
     */
    public static function consume(Model $account, #[\SensitiveParameter] string $code): bool
    {
        return self::locked($account, function (Model $row) use ($code): bool {
            $secret = $row->getAttribute('two_factor_secret');
            if (! is_string($secret) || $secret === '' || (array_key_exists('two_factor_confirmed_at', $row->getAttributes()) && $row->getAttribute('two_factor_confirmed_at') === null)) {
                return false;
            }
            $last = $row->getAttribute('two_factor_last_step');
            $step = Totp::verify($secret, $code, is_numeric($last) ? (int) $last : null);
            if ($step === null) {
                return false;
            }
            $row->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        });
    }

    private static function consumeRecoveryCode(Model $account, #[\SensitiveParameter] string $code): bool
    {
        return self::locked($account, function (Model $row) use ($code): bool {
            $rest = self::enabled(self::model($row)) ? RecoveryCodes::use($code, self::hashes($row)) : null;
            if ($rest === null) {
                return false;
            }
            $row->forceFill(['two_factor_recovery_codes' => $rest])->save();

            return true;
        });
    }

    /**
     * Schritt mit frisch gelesener, gesperrter Zeile; das übergebene Modell erhält danach ihren Stand.
     *
     * @param  Closure(Model): bool  $step
     */
    private static function locked(Model $account, Closure $step): bool
    {
        return $account->getConnection()->transaction(function () use ($account, $step): bool {
            $row = $account->newQueryWithoutScopes()->whereKey($account->getKey())->lockForUpdate()->first();
            if (! $row instanceof Model || ! $step($row)) {
                return false;
            }
            foreach (self::FIELDS as $field) {
                if (array_key_exists($field, $row->getAttributes())) {
                    $account->setRawAttributes([$field => $row->getAttributes()[$field]] + $account->getAttributes());
                    $account->syncOriginalAttribute($field);
                }
            }

            return true;
        });
    }

    private static function attempt(Request $request, Model&Authenticatable $account, string $step): void
    {
        $wait = TwoFactorThrottle::attempt(self::id($account), $request->ip());
        if ($wait > 0) {
            StepUp::log('login.locked', $account, ['step' => $step]);
            self::fail('step_up_locked', ['seconds' => $wait]);
        }
    }

    /** Ein gestohlenes Passwort oder eine offene Sitzung genügt nie, um einen bestehenden Faktor zu ersetzen. */
    private static function assertFresh(Request $request, Authenticatable $user): void
    {
        $hasFactor = self::enabled($user) || (Passkeys::available() && Passkeys::count((string) $user->getAuthIdentifier()) > 0);
        if ($hasFactor && ! StepUp::isFresh($request)) {
            self::fail('two_factor_confirm_first');
        }
    }

    private static function pending(Request $request, Model $account): ?string
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $request->session()->get(self::SESSION, '')), true);
        } catch (DecryptException) {
            return null;
        }
        $valid = is_array($data) && ($data['account'] ?? null) === self::id($account) && is_string($data['secret'] ?? null)
            && now()->getTimestamp() - (int) ($data['at'] ?? 0) <= self::SETUP_MINUTES * 60;
        if (! $valid) {
            $request->session()->forget(self::SESSION);

            return null;
        }

        return $data['secret'];
    }

    /** @return list<string> */
    private static function hashes(Model $account): array
    {
        $hashes = $account->getAttribute('two_factor_recovery_codes');

        return array_values(array_filter(is_iterable($hashes) ? [...$hashes] : [], is_string(...)));
    }

    private static function id(Model $account): string
    {
        return (string) $account->getKey();
    }

    /** Fehler des Moduls sofort zeigen: Ein Geheimnis im Klartext fiele sonst niemandem auf. */
    private static function model(Authenticatable|Model $user): Model&Authenticatable
    {
        if (! $user instanceof Model || ! $user instanceof Authenticatable || ! $user->exists) {
            throw new LogicException('TwoFactor braucht ein gespeichertes Konto als Eloquent-Modell.');
        }
        $cast = (string) ($user->getCasts()['two_factor_secret'] ?? '');
        if (! str_starts_with($cast, 'encrypted') && ! class_exists(explode(':', $cast)[0])) {
            throw new LogicException('two_factor_secret braucht den Cast «encrypted».');
        }

        return $user;
    }

    /** @param  array<string, int>  $values */
    private static function fail(string $key, array $values = []): never
    {
        throw ValidationException::withMessages(['code' => (string) __('eduksx::auth.'.$key, $values)]);
    }
}
