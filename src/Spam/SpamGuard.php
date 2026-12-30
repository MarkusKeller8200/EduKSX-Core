<?php

namespace EduKSX\Core\Spam;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Spam-Schutz für öffentliche Formulare (#97): Registrierung, Kontakt, Vorschläge. Das Modul ruft den Schutz nur in
 * den Formularen auf, die ihn brauchen; welcher Anbieter gilt, steht in `eduksx.spam.provider`:
 *
 * - `honeypot` (Vorgabe): ohne externen Dienst. Ein verstecktes Feld muss leer bleiben, und zwischen Anzeige und
 *   Absenden müssen mindestens `min_seconds` und höchstens `max_seconds` liegen (Zeitpunkt verschlüsselt im Formular).
 *   Keine Cookies, keine Daten an Dritte.
 * - `turnstile`: Cloudflare Turnstile, nur mit `site_key` und `secret`. Der Server sendet nur das Prüf-Token, keine
 *   IP-Adresse; das Widget im Browser verbindet sich aber direkt mit Cloudflare (IP-Adresse und Browserangaben der
 *   Person). Bei Ausfall wird abgewiesen. Bearbeiten im Auftrag durch einen US-Anbieter: nur nach Freigabe je Instanz
 *   und mit Hinweis in der Datenschutzerklärung des Moduls.
 *
 * Der Zeitpunkt beim Honeypot ist nicht einmalig: Er hält einfache Bots ab, nicht gezielte Angriffe. Dafür zusätzlich
 * ein Abruflimit auf die Route setzen.
 * - `none`: aus (z. B. hinter der Anmeldung oder in Tests).
 *
 *     return view('kontakt', ['spam' => SpamGuard::fields()]);   // Anzeige
 *     SpamGuard::check($request);                                 // Absenden, wirft ValidationException
 *
 * @experimental
 */
final class SpamGuard
{
    public const PROVIDERS = ['honeypot', 'turnstile', 'none'];

    /** Verstecktes Feld (muss leer bleiben) und Feld mit dem verschlüsselten Zeitpunkt der Anzeige. */
    public const HONEYPOT_FIELD = 'eduksx_website';

    public const TIME_FIELD = 'eduksx_form_time';

    /** Feld, in das das Turnstile-Widget sein Token schreibt. */
    public const TURNSTILE_FIELD = 'cf-turnstile-response';

    public const TURNSTILE_FRAME = 'https://challenges.cloudflare.com';

    public const TURNSTILE_VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function provider(): string
    {
        $provider = (string) config('eduksx.spam.provider') ?: 'honeypot';
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException("Unbekannter Spam-Schutz «{$provider}». Erlaubt: ".implode(', ', self::PROVIDERS));
        }

        return $provider;
    }

    /** Turnstile gilt nur mit beiden Schlüsseln; ohne sie fällt der Schutz auf `honeypot` zurück. */
    public static function active(): string
    {
        $provider = self::provider();
        if ($provider === 'turnstile' && ! self::turnstileConfigured()) {
            return 'honeypot';
        }

        return $provider;
    }

    /**
     * Daten für das Formular. `honeypot`: Feldnamen und verschlüsselter Zeitpunkt (beide Felder versteckt mitsenden,
     * das erste leer und für Screenreader mit `aria-hidden` und `tabindex="-1"`). `turnstile`: Site-Key fürs Widget.
     *
     * @return array{provider: string, honeypot_field?: string, time_field?: string, time?: string, site_key?: string, token_field?: string}
     */
    public static function fields(): array
    {
        return match (self::active()) {
            'honeypot' => [
                'provider' => 'honeypot',
                'honeypot_field' => self::HONEYPOT_FIELD,
                'time_field' => self::TIME_FIELD,
                'time' => Crypt::encryptString((string) now()->getTimestamp()),
            ],
            'turnstile' => [
                'provider' => 'turnstile',
                'site_key' => (string) config('eduksx.spam.turnstile.site_key'),
                'token_field' => self::TURNSTILE_FIELD,
            ],
            default => ['provider' => 'none'],
        };
    }

    public static function passes(Request $request): bool
    {
        return match (self::active()) {
            'honeypot' => self::honeypot($request),
            'turnstile' => self::turnstile($request->input(self::TURNSTILE_FIELD)),
            default => true,
        };
    }

    /** Wirft eine ValidationException am Feld `form` mit festem Text, wenn die Prüfung misslingt. */
    public static function check(Request $request): void
    {
        if (! self::passes($request)) {
            throw ValidationException::withMessages(['form' => __('eduksx::spam.failed')]);
        }
    }

    /**
     * Quellen, die die Sicherheitskopfzeilen für `frame-src` und `script-src` ergänzen (nur bei aktivem Turnstile). Wirft nie, auch
     * nicht bei falscher Konfiguration: die Kopfzeilen gelten für jede Antwort.
     *
     * @return list<string>
     */
    public static function frameSources(): array
    {
        return config('eduksx.spam.provider') === 'turnstile' && self::turnstileConfigured() ? [self::TURNSTILE_FRAME] : [];
    }

    private static function turnstileConfigured(): bool
    {
        return (string) config('eduksx.spam.turnstile.site_key') !== '' && (string) config('eduksx.spam.turnstile.secret') !== '';
    }

    private static function honeypot(Request $request): bool
    {
        // Laravel macht aus dem leeren Feld null (ConvertEmptyStringsToNull); nur ein gefülltes Feld ist eine Falle (#380).
        if (! in_array($request->input(self::HONEYPOT_FIELD), [null, ''], true)) {
            return false;
        }
        $encrypted = $request->input(self::TIME_FIELD);
        if (! is_string($encrypted) || $encrypted === '' || strlen($encrypted) > 1000) {
            return false;
        }
        try {
            $shown = (int) Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return false;
        }
        $elapsed = now()->getTimestamp() - $shown;

        return $elapsed >= (int) config('eduksx.spam.min_seconds', 3) && $elapsed <= (int) config('eduksx.spam.max_seconds', 7200);
    }

    private static function turnstile(mixed $token): bool
    {
        if (! is_string($token) || $token === '' || strlen($token) > 4000) {
            return false;
        }
        try {
            $response = Http::asForm()->timeout(10)->post(self::TURNSTILE_VERIFY, [
                'secret' => (string) config('eduksx.spam.turnstile.secret'),
                'response' => $token,
            ]);

            return $response->ok() && $response->json('success') === true;
        } catch (Throwable $e) {
            Log::warning('eduksx.spam.turnstile_unreachable', ['exception' => $e::class]);

            return false;
        }
    }
}
