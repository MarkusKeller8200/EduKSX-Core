<?php

namespace EduKSX\Core\Federation;

/**
 * Optionale Ergänzung zum `AccountResolver` (KONZEPT-ANMELDUNG §4a, VK4 a; #500): Die Kontoverwaltung hat für eine Person ausdrücklich ein
 * neues Konto freigegeben. Ohne diese Schnittstelle weist `Access\LinkManagement::allowNewAccount()` ab.
 *
 * @experimental
 */
interface RetiresAccounts
{
    /**
     * Das neue Konto ist angelegt: Das bisherige sperren, seine Sitzungen beenden und es in die Prüfung und Löschung nach dem
     * Löschkonzept des Moduls geben. Rechte und Zuweisungen gehen nie auf das neue Konto über. Aufruf in der Transaktion, die das neue
     * Konto anlegt; wirft die Methode, entsteht es nicht. Eine eindeutige Adresse gibt das Modul schon beim Anlegen frei
     * ({@see IdentityLinks::replacedAccount()}).
     */
    public function retireAccount(string $accountId): void;
}
