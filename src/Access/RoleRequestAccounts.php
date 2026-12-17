<?php

namespace EduKSX\Core\Access;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Brücke zu den Konten des Moduls für die Vier-Augen-Vergabe (#49). Core kennt keine Konten (Nichtziel: keine
 * Stammdaten); das Modul bindet eine Umsetzung im ServiceProvider:
 *
 *     $this->app->bind(RoleRequestAccounts::class, UserRoleRequestAccounts::class);
 *
 * @experimental
 */
interface RoleRequestAccounts
{
    /** Konto zur ID, für die Bestätigung gesperrt (lockForUpdate), oder null. */
    public function find(string $id, bool $lock = false): ?Authenticatable;

    /** Aktuelle Rolle des Kontos (die Rolle, die der Antrag ablöst). */
    public function role(Authenticatable $account): string;

    /** Konto aktiv (nicht gesperrt, nicht gelöscht)? */
    public function isActive(Authenticatable $account): bool;

    /** Rolle setzen (in der Transaktion der Bestätigung); das Modul merkt sich auch den Zeitpunkt (roleChangedAt). */
    public function assignRole(Authenticatable $account, string $role): void;

    /** Seit wann hat das Konto seine Rolle? null = unbekannt bzw. seit Anlage. */
    public function roleChangedAt(Authenticatable $account): ?DateTimeInterface;

    /** Wer hat das Konto angelegt (ID)? null = unbekannt. */
    public function createdBy(Authenticatable $account): ?string;

    /** Organisation des Kontos (UUID) oder null. */
    public function organizationId(Authenticatable $account): ?string;
}
