<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Konto erst nach einem Hinweis anlegen (KONZEPT-ANMELDUNG FA8, KONZEPT-ROLLEN GR5/GR6, #489). Nötig, sobald
 * `eduksx.federation.profile_claims` gesetzt ist und der Anbieter der Art `ident` die Scopes `profile` und `email` nicht bei
 * jeder Anmeldung verlangt. Core zeigt dann die Hinweisseite, fordert Name und Adresse erst nach der Bestätigung in einer
 * zweiten Anfrage an und ruft {@see ProvisionsWithProfile::provisionWithProfile()} mit diesen Angaben auf.
 *
 * @experimental
 */
interface OffersAccount extends ProvisionsWithProfile
{
    /**
     * Darf für diese Person ein Konto entstehen? Null, wenn nicht, z. B. weil die Installation die Organisation nicht führt
     * oder sie gesperrt ist (GR5). Core fragt vor der Hinweisseite und nochmals vor dem Anlegen. Legt nichts an und speichert
     * nichts. Eine Zuweisung in einer Organisation liegt immer vor.
     */
    public function accountNotice(Identity $identity, ModuleAssignment $assignment): ?AccountNotice;

    /**
     * Beim Konto gespeicherte Angaben für die Seite nach dem Anlegen, je Schlüssel aus `eduksx.federation.profile_claims`;
     * aus dem Konto gelesen, nie aus dem Token. Fehlende Angaben als null.
     *
     * @return array<string, ?string>
     */
    public function accountProfile(Authenticatable $account): array;
}
