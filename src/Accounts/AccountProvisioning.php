<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Brücke zum Kontomodell des Moduls für Einladung und Registrierung (#354). Core führt keine Konten; das Modul bindet
 * eine Umsetzung im ServiceProvider:
 *
 *     $this->app->bind(AccountProvisioning::class, UserProvisioning::class);
 *
 * @experimental
 */
interface AccountProvisioning
{
    /** Organisation, in der die handelnde Person einlädt oder freigibt (UUID); null = Plattform (R10). */
    public function organizationId(Authenticatable $actor): ?string;

    /** Handelnde Person aktiv (nicht gesperrt, nicht gelöscht)? */
    public function isActive(Authenticatable $actor): bool;

    /**
     * Hat diese Adresse in dieser Organisation schon ein Konto? Core fragt nur innerhalb der Organisation der
     * einladenden Person (RG9) und im Hintergrund der Registrierung; die Antwort geht nie an eine anfragende Person.
     */
    public function exists(string $email, ?string $organizationId): bool;

    /**
     * Rollen, die bei Einladung oder Freigabe in dieser Organisation vergeben werden dürfen; ohne Organisation nur
     * Plattformrollen (R10).
     *
     * @return list<string>
     */
    public function assignableRoles(?string $organizationId): array;

    /**
     * Nimmt diese Organisation Selbstregistrierungen an (besteht sie, hat sie die Registrierung eingeschaltet)? null =
     * Plattform. Core fragt im Hintergrund und verwirft sonst still (RG7, RG9).
     */
    public function acceptsRegistration(?string $organizationId): bool;

    /** Tiefste, nicht privilegierte Rolle für die Stufe `open` (RG4). */
    public function lowestRole(?string $organizationId): string;

    /**
     * Konto aus der angenommenen Anfrage anlegen, in der Transaktion der Annahme, mit Rolle und Version des
     * Datenschutzhinweises (RG8). null, wenn das Konto nicht entstehen kann (z. B. Adresse inzwischen vergeben): Die
     * Anfrage endet dann ohne Konto. Kein Passwort: das setzt das Modul danach im Rückruf von accept() (RG4).
     */
    public function create(NewAccount $account): ?Authenticatable;
}
