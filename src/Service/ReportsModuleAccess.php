<?php

namespace EduKSX\Core\Service;

use EduKSX\Core\Federation\AccountResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optionale Ergänzung zum {@see AccountResolver} für Module, in denen Zugang auch ohne Zuweisung im Core entsteht, etwa
 * für Admins allein aus der Mitgliedschaft (#545). {@see ServiceResponsibles} fragt sie erst, wenn der Core selbst keinen
 * Zugang kennt. Eine gesperrte Person und ein Notfallkonto gelten trotz Meldung nicht als vorhanden.
 *
 * Verbindlich: nur den heutigen, wirksamen Zugang melden, nie einen früheren oder beantragten; keine Personendaten in
 * Ausnahmetexten.
 *
 * @experimental
 */
interface ReportsModuleAccess
{
    /**
     * Hat das Konto im Modul jetzt wirksamen Zugang in dieser Organisation? Null = Servicekonto ohne Organisation: Es
     * genügt Zugang in irgendeiner.
     */
    public function hasModuleAccess(Authenticatable $account, ?string $organizationId): bool;
}
