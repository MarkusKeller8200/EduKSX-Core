<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Entscheidet, ob eine Identität mit einem Konto verknüpft werden darf (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 2, 3
 * und 8; #219). Eine gleiche E-Mail-Adresse allein verknüpft nie: Core sieht die E-Mail-Adresse gar nicht (Auflage P2),
 * verknüpft wird nur nach Bestätigung mit dem lokalen Passwort, bei Verwaltungsrechten zusätzlich mit dem zweiten
 * Faktor.
 *
 * @experimental
 */
final class LinkPolicy
{
    /** Bcrypt-Wert ohne Bedeutung: gleiche Rechenzeit bei unbekanntem Konto. */
    private const BLIND_HASH = '$2y$12$WtbeFceA7GiSFuFsKkmfVOVwpn8ogFF1dWZcL2ZzfHGEKygiTaYr.';

    /**
     * Prüft die Bestätigung; gibt das Konto zurück oder wirft `link_refused`. Unbekanntes Konto, falsches Passwort,
     * fehlender zweiter Faktor und gesperrtes Konto ergeben dieselbe Antwort (Auflage P7).
     */
    public static function confirm(AccountResolver $accounts, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): Authenticatable
    {
        $account = $login !== '' ? $accounts->findByLogin($login) : null;
        $passwordOk = $account !== null && $accounts->verifyPassword($account, $password);
        if ($account === null) {
            // gleiche Arbeit wie bei einem bekannten Konto, damit die Antwortzeit nichts verrät
            password_verify($password, self::BLIND_HASH);
        }
        if ($account === null || ! $passwordOk || $accounts->isLocked($account)) {
            throw FederationFailed::because('link_refused');
        }
        if ($accounts->isPrivileged($account) && ($code === null || $code === '' || ! $accounts->verifySecondFactor($account, $code))) {
            throw FederationFailed::because('link_refused');
        }

        return $account;
    }
}
