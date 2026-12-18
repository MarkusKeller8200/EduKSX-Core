<?php

namespace EduKSX\Core\Access;

/**
 * Quelle für die Übernahme bestehender Rollen (E83, #292): Das Modul liefert seine Konten mit den bisherigen Rollen.
 * Der Core kennt die Kontotabelle des Moduls nicht. Binden im Container, z. B. im AppServiceProvider:
 *
 *     $this->app->bind(RoleTakeoverSource::class, BisherigeRollen::class);
 *
 * @experimental
 */
interface RoleTakeoverSource
{
    /**
     * Je Konto und bisheriger Rolle ein Eintrag: stabile Referenz des Kontos (nie Name oder Adresse), Schlüssel der
     * bisherigen Rolle und die Organisation; bei Rollen der Plattform fehlt die Organisation.
     *
     * @return iterable<array{organization_id?: string|null, subject: string, role: string}>
     */
    public function accounts(): iterable;
}
