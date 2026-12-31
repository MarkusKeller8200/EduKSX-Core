<?php

namespace EduKSX\Core\Accounts;

/**
 * Wie die Kontoverwaltung eine Anfrage zu einem geschützten Konto geprüft hat (Architektur KONZEPT-ANMELDUNG ZF11; #626). Eine Mail, ein
 * Anruf, eine Sprachnachricht oder ein Videoanruf allein genügt nie: Stimme und Bild lassen sich fälschen.
 *
 * Feste Liste ohne Freitext; nur dieser Wert steht im Sicherheitsprotokoll, nie eine Nummer.
 *
 * @experimental
 */
enum RequestCheck: string
{
    /** Persönlich vor Ort. */
    case InPerson = 'in_person';

    /** Rückruf auf eine Nummer, die der Schule schon vorher bekannt war und in den letzten 7 Tagen nicht geändert wurde. */
    case CallBack = 'call_back';

    /** Text zur Auswahl auf der Seite. */
    public function label(): string
    {
        return (string) __('eduksx::auth.request_check_'.$this->value);
    }
}
