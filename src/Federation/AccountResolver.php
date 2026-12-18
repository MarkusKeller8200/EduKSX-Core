<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brücke zum Kontomodell des Moduls (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Entscheid D): Core führt keine Konten. Das
 * Modul bindet seine Umsetzung mit `Federation::accountsUsing(new MeineKonten)` ein.
 *
 * Pflicht beim Löschen eines Kontos: `IdentityLinks::forgetAccount($id)` aufrufen (Auflage P5), auch für Sicherungen
 * nach dem Löschkonzept des Moduls.
 *
 * @experimental
 */
interface AccountResolver
{
    /** Konto nach seiner ID (Verweis in `identity_links.account_id`); null, wenn es nicht mehr besteht. */
    public function find(string $accountId): ?Authenticatable;

    /** Konto nach der lokalen Anmeldekennung (z. B. E-Mail-Adresse) für die einmalige Bestätigung; null = unbekannt. */
    public function findByLogin(string $login): ?Authenticatable;

    /** Gesperrte oder deaktivierte Konten melden sich nie an. */
    public function isLocked(Authenticatable $account): bool;

    /** Hat das Konto Verwaltungsrechte? Dann bestätigt es die Verknüpfung zusätzlich mit dem zweiten Faktor (Plan §3 Regel 8). */
    public function isPrivileged(Authenticatable $account): bool;

    /** Lokales Passwort prüfen (einmalige Bestätigung, KONZEPT-ANMELDUNG §2). */
    public function verifyPassword(Authenticatable $account, #[\SensitiveParameter] string $password): bool;

    /** Zweiten Faktor prüfen (TOTP o. ä.); false, wenn das Konto keinen hat. */
    public function verifySecondFactor(Authenticatable $account, #[\SensitiveParameter] string $code): bool;

    /**
     * Neues Konto für eine Identität ohne Verknüpfung, nur wenn das Modul eine Zuweisung kennt (Plan §3 Regel 9, Auflage
     * D2): ohne Zuweisung null, dann entsteht kein Datensatz. Verbindlich: nur ein eben neu angelegtes Konto zurückgeben,
     * nie ein bestehendes und nie eines, das über die E-Mail-Adresse gefunden wurde (Regeln 2 und 3); bestehende Konten
     * bestätigen immer selbst. Beim Anbieter für Ident nennt `$identity->organizationId` die Zielorganisation des Tokens
     * (`eduksx_roles`, #184 F1); ob eine Zuweisung zum Modul besteht, prüft das Modul über den Rollenbaustein.
     */
    public function provision(Identity $identity): ?Authenticatable;

    /** Anmelden und Antwort liefern (Weiterleitung ins Modul). Die Sitzungs-ID hat Core schon erneuert. */
    public function login(Request $request, Authenticatable $account, Identity $identity): Response;
}
