<?php

namespace EduKSX\Core\Federation\Events;

/**
 * Nach der Übergangsfrist deaktivierte Konten (KONZEPT-ANMELDUNG §2 Punkt 4): das Modul benachrichtigt die Admin.
 *
 * @experimental
 */
final class UnlinkedAccountsDeactivated
{
    /** @param  list<string>  $accountIds */
    public function __construct(public readonly array $accountIds) {}
}
