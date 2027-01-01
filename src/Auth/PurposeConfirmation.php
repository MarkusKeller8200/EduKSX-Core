<?php

namespace EduKSX\Core\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bestätigung für genau einen Abruf (#594), z. B. einen Export oder das Anzeigen eines geschützten Feldes. Anders als bei
 * {@see StepUp} öffnet sie nichts anderes: Sie gilt für einen Zweck und ein Ziel, für das Konto, das sie abgab, einmal und höchstens
 * {@see SECONDS} Sekunden.
 *
 *     PurposeConfirmation::confirmed($request, 'students.export', $exportId);          // gleich nach geprüftem Code oder Passkey
 *     abort_unless(PurposeConfirmation::take($request, 'students.export', $exportId), 423);   // beim Abruf
 *
 * {@see confirmed()} nur in der Anfrage aufrufen, die den Faktor eben geprüft hat ({@see StepUp::verify()} oder
 * {@see Passkeys::confirmStepUp()}), nie allein auf Grund einer noch frischen Bestätigung.
 *
 * @experimental
 */
final class PurposeConfirmation
{
    public const SESSION = 'eduksx.purpose_confirmations';

    public const SECONDS = 120;

    /** So viele Bestätigungen warten höchstens; die älteste entfällt. */
    private const MAX = 10;

    /** @param  string  $target  Kennung des Abrufs, nie eine Personenangabe im Klartext */
    public static function confirmed(Request $request, string $purpose, string $target): void
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            throw new InvalidArgumentException('Eine Bestätigung braucht ein angemeldetes Konto.');
        }
        $now = now()->getTimestamp();
        $open = array_filter(self::open($request), fn (array $entry): bool => $entry['until'] >= $now);
        $open[self::key($user, $purpose, $target)] = ['until' => $now + self::SECONDS, 'nonce' => (string) Str::uuid()];
        $request->session()->put(self::SESSION, array_slice($open, -self::MAX, preserve_keys: true));
        StepUp::log('mfa.purpose_confirmed', $user, ['step' => 'purpose', 'purpose' => $purpose]);
    }

    /** Bestätigung einlösen; danach ist sie verbraucht, auch bei zwei gleichzeitigen Anfragen. */
    public static function take(Request $request, string $purpose, string $target): bool
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return false;
        }
        $open = self::open($request);
        $key = self::key($user, $purpose, $target);
        $entry = $open[$key] ?? null;
        unset($open[$key]);
        $request->session()->put(self::SESSION, $open);

        return $entry !== null && $entry['until'] >= now()->getTimestamp()
            && Cache::add('eduksx.purpose_confirmation.'.$entry['nonce'], true, self::SECONDS * 2);   // die Sitzung allein schützt nicht vor gleichzeitigen Anfragen
    }

    /** @return array<string, array{until: int, nonce: string}> */
    private static function open(Request $request): array
    {
        $open = $request->hasSession() ? $request->session()->get(self::SESSION, []) : [];

        return array_filter(is_array($open) ? $open : [], fn (mixed $entry): bool => is_array($entry) && is_int($entry['until'] ?? null) && is_string($entry['nonce'] ?? null));
    }

    private static function key(Authenticatable $user, string $purpose, string $target): string
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,79}$/', $purpose) !== 1 || $target === '') {
            throw new InvalidArgumentException('Der Zweck ist ein Schlüssel in Kleinbuchstaben, das Ziel darf nicht leer sein.');
        }

        return hash('sha256', (string) json_encode([(string) $user->getAuthIdentifier(), $purpose, $target]));
    }
}
