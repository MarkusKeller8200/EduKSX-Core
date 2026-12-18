<?php

namespace EduKSX\Core\Accounts;

/**
 * Rechte der Kontoverwaltung, Teil Registrierung (#354, KONZEPT-ANMELDUNG §5). Beide gelten als privilegiert;
 * Freigeben ist eine heikle Aktion (frischer zweiter Faktor, Middleware `eduksx.step-up` an der Route des Moduls).
 * Das Modul nennt sie in seinem Berechtigungsmanifest; Core prüft sie über die Gates.
 *
 * @api
 */
final class AccountRights
{
    /** Per Mail einladen, eigene offene Einladungen widerrufen (RG1). */
    public const INVITE = 'accounts.invite';

    /** Selbstregistrierungen freigeben oder ablehnen, Einladungen mit Vier-Augen-Pflicht bestätigen (RG1, RG3). */
    public const APPROVE = 'accounts.approve';

    public const RIGHTS = [self::INVITE, self::APPROVE];
}
