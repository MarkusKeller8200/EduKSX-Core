<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Profilabgleich bei der Anmeldung (Core #184, F2, K4, Auflage Q2): optionale Ergänzung zum `AccountResolver`. Nur ein
 * Resolver, der sie umsetzt, erhält die Angaben, und nur mit einer Freigabeliste in `eduksx.federation.profile_claims`.
 *
 * Wird nur bei einer Anmeldung über eine bestehende Verknüpfung oder eine Neuanlage aufgerufen. Nach der einmaligen
 * Bestätigung einer Verknüpfung (Passwort) folgt der Abgleich erst bei der nächsten Anmeldung, weil die Angaben nie in
 * die Sitzung gelangen dürfen; das Modul schliesst die Lücke nicht über die Sitzung.
 *
 * @experimental
 */
interface ProfileSync
{
    /**
     * Nur die freigegebenen Felder, fehlende als null (Berichtigung oder Entfernung übernehmen). Nur übernehmen, was das
     * Modul fachlich braucht; nie protokollieren.
     *
     * @param  array<string, ?string>  $profile
     */
    public function syncProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void;
}
