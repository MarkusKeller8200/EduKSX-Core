<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optionale Ergänzung zum `AccountResolver` für Module, die ein neues Konto nur mit Profilangaben vollständig anlegen
 * können (#414, Plan OIDC §3 Regel 9). Setzt der Resolver sie um, ruft Core diese Methode statt
 * `AccountResolver::provision()` auf, und nur mit einer Zuweisung zum Modul: ohne sie entsteht kein Datensatz
 * (KONZEPT-ANMELDUNG §4). Resolver ohne diese Ergänzung laufen unverändert weiter.
 *
 * Mit {@see OffersAccount} zeigt Core vorher einen Hinweis und fordert die Angaben erst danach an (#489).
 *
 * Eine Zuweisung gibt es nur beim Anbieter der Art `ident`; bei allen anderen legt Core über diesen Weg kein Konto an.
 *
 * @experimental
 */
interface ProvisionsWithProfile
{
    /**
     * Neues Konto anlegen oder null. Verbindlich wie bei `AccountResolver::provision()`: nur ein eben neu angelegtes
     * Konto zurückgeben, nie ein bestehendes und nie eines, das über die E-Mail-Adresse gefunden wurde. Gibt es die
     * Adresse schon, null zurückgeben: Dann bestätigt die Person ihr bisheriges Konto selbst mit dem Passwort.
     *
     * @param  array<string, ?string>  $profile  nur die in `eduksx.federation.profile_claims` freigegebenen Angaben,
     *                                           fehlende als null; der Schlüssel `email` fehlt ganz, wenn Ident die Adresse
     *                                           nicht als bestätigt nennt (`email_verified`). Nie protokollieren
     */
    public function provisionWithProfile(Identity $identity, #[\SensitiveParameter] array $profile, ModuleAssignment $assignment): ?Authenticatable;
}
