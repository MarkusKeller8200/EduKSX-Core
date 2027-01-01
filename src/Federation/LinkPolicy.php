<?php

namespace EduKSX\Core\Federation;

use Closure;
use EduKSX\Core\Auth\PasskeyFailed;
use EduKSX\Core\Auth\Passkeys;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Entscheidet, ob eine Identität mit einem Konto verknüpft werden darf (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 2, 3
 * und 8; #219). Eine gleiche E-Mail-Adresse allein verknüpft nie: Core sieht die E-Mail-Adresse gar nicht (Auflage P2),
 * verknüpft wird nur nach Bestätigung mit dem lokalen Passwort, bei Verwaltungsrechten zusätzlich mit dem zweiten
 * Faktor. Ein Konto unter der Passkey-Pflicht bestätigt mit dem Passkey statt mit dem Passwort (KONZEPT-ANMELDUNG §3d PP8, #424).
 *
 * @experimental
 */
final class LinkPolicy
{
    /** Bcrypt-Wert ohne Bedeutung: gleiche Rechenzeit bei unbekanntem Konto. */
    private const BLIND_HASH = '$2y$12$WtbeFceA7GiSFuFsKkmfVOVwpn8ogFF1dWZcL2ZzfHGEKygiTaYr.';

    /** @var (Closure(string, ?string): ?bool)|null */
    private static ?Closure $passwordLinks = null;

    /**
     * Genügt bei diesem Konto das Passwort? Erhält Konto-ID und Code; true = ja, auch der Code ist geprüft, false = nur mit Passkey,
     * null = keine Pflicht, es gilt die bisherige Regel.
     *
     * @internal `CoreServiceProvider`, `Accounts\PasskeyRequirement`
     *
     * @param  (Closure(string, ?string): ?bool)|null  $check
     */
    public static function passwordLinksUsing(?Closure $check): void
    {
        self::$passwordLinks = $check;
    }

    /** Konto zum bestätigten Passkey; er zählt als beide Faktoren. Gesperrt oder gelöscht: dieselbe Antwort wie bei {@see confirm()}. */
    public static function confirmWithPasskey(AccountResolver $accounts, Request $request, string $response): Authenticatable
    {
        try {
            $account = $accounts->find(Passkeys::confirmLink($request, $response));
        } catch (PasskeyFailed) {
            $account = null;
        }
        if ($account === null || $accounts->isLocked($account)) {
            throw FederationFailed::because('link_refused');
        }

        return $account;
    }

    /**
     * Prüft die Bestätigung; gibt das Konto zurück oder wirft `link_refused`. Unbekanntes Konto, falsches Passwort,
     * fehlender zweiter Faktor und gesperrtes Konto ergeben dieselbe Antwort (Auflage P7).
     */
    public static function confirm(AccountResolver $accounts, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): Authenticatable
    {
        $account = $login !== '' ? $accounts->findByLogin($login) : null;
        // ohne Konto gleiche Arbeit wie bei einem bekannten Konto, damit die Antwortzeit nichts verrät
        $passwordOk = $account !== null ? $accounts->verifyPassword($account, $password) : self::blindCheck($password);
        if ($account === null || ! $passwordOk || $accounts->isLocked($account)) {
            throw FederationFailed::because('link_refused');
        }
        $enough = self::$passwordLinks !== null ? (self::$passwordLinks)((string) $account->getAuthIdentifier(), $code) : null;
        if ($enough === false) {
            throw FederationFailed::because('link_refused');   // dieselbe Antwort: Sie verrät nicht, dass das Passwort stimmt
        }
        if ($enough === null && $accounts->isPrivileged($account) && ($code === null || $code === '' || ! $accounts->verifySecondFactor($account, $code))) {
            throw FederationFailed::because('link_refused');
        }

        return $account;
    }

    /** @internal Gleiche Arbeit wie bei einem bekannten Konto; kein Passwort passt. */
    public static function blindCheck(#[\SensitiveParameter] string $password): bool
    {
        return password_verify($password, self::BLIND_HASH);
    }
}
