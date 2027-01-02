<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Admin\AdminPages;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Daten und Schritte einer gemeinsamen Administrationsseite (KONZEPT-ADMINSEITEN §4.3, Etappen 2 bis 4). Recht der Seite, frische
 * Bestätigung und `no-store` prüft die Route ({@see AdminPages::CONTENT}); jede Klasse prüft zusätzlich die Regeln des Bausteins dahinter.
 *
 * @internal
 */
abstract class PageContent
{
    /** Hat die Seite ein zweites Recht für ihre Schritte (`manage_ability`)? */
    public const MANAGED = false;

    /** @return array<string, mixed> */
    abstract public function data(Request $request): array;

    /** @return list<string> Schritte, je einer als `POST <Adresse>/<Schritt>` */
    public static function steps(): array
    {
        return [];
    }

    /** @return list<string> Schritte, die nur lesen und darum keine frische Bestätigung verlangen */
    public static function reading(): array
    {
        return [];
    }

    /** Eigene Prüfung des Rechts, wo es nicht im Manifest steht; null = das Gate entscheidet. */
    public static function allowed(Request $request): ?bool
    {
        return null;
    }

    /**
     * Was an der Konfiguration dieser Seite fehlt.
     *
     * @return list<string>
     */
    public static function problems(string $ability): array
    {
        return [];
    }

    /**
     * Schritt ausführen. Rückgabe: null = nichts zu zeigen; eine Liste steht nur in dieser Antwort; eine Antwort ist z. B. eine Datei.
     *
     * @return array<string, mixed>|Response|null
     */
    public function step(Request $request, string $step): array|Response|null
    {
        abort(404);
    }

    protected static function account(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();
        abort_unless((is_string($id) && $id !== '') || is_int($id), 403);

        return (string) $id;
    }

    /**
     * Die Rechte gelten für die laufende Organisation. Nennt das Modul für das Konto eine andere, zeigt die Seite nichts.
     */
    protected static function assertCurrent(?string $organization): void
    {
        $current = AdminPages::organization();
        abort_if($current !== null && ! self::same($current, $organization), 403);
    }

    /** Konto der eigenen Organisation für die Anzeige, wenn das Modul die Benutzerverwaltung des Core angeschlossen hat. */
    protected static function member(string $id, ?string $organization): ?ManagedAccount
    {
        $account = app()->bound(ManagedAccounts::class) ? app(ManagedAccounts::class)->account($id, $organization) : null;

        return $account?->organizationId === $organization ? $account : null;   // auch wenn das Modul zu viel liefert
    }

    protected static function same(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && strtolower($a) === strtolower($b);
    }

    /** Textfeld der Anfrage, getrimmt; fehlt es oder ist es zu lang, kommt eine Meldung statt eines Fehlers. */
    protected static function text(Request $request, string $field, int $max = 200): string
    {
        $value = $request->input($field);
        if (! is_string($value) || trim($value) === '' || Str::length($value) > $max) {
            self::deny($field, (string) __('eduksx::admin.not_possible'));
        }

        return trim($value);
    }

    protected static function number(Request $request, string $field): int
    {
        $value = filter_var($request->input($field), FILTER_VALIDATE_INT);
        if ($value === false) {
            self::deny($field, (string) __('eduksx::admin.not_possible'));
        }

        return $value;
    }

    protected static function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
