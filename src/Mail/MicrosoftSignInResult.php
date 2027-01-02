<?php

namespace EduKSX\Core\Mail;

/**
 * Ergebnis von «Mit Microsoft anmelden» (#695): fester Code für die Seite des Moduls (`?mail_sign_in=`) mit Text für die Administration.
 *
 * @experimental
 */
enum MicrosoftSignInResult: string
{
    case Connected = 'connected';

    /** Zustimmung erteilt; es folgt gleich die Anmeldung mit dem Versandkonto. */
    case Consented = 'consented';

    case AdminConsentRequired = 'admin_consent_required';

    case Denied = 'denied';

    case WrongAccount = 'wrong_account';

    case Expired = 'expired';

    case Unavailable = 'unavailable';

    case Failed = 'failed';

    public function text(): string
    {
        return match ($this) {
            self::Connected => 'Das Versandkonto ist angemeldet. Jetzt eine Testmail senden.',
            self::Consented => 'Die Zustimmung ist erteilt. Jetzt mit dem Versandkonto anmelden.',
            self::AdminConsentRequired => 'Microsoft 365 verlangt die Zustimmung eines Admins. Bitte «Als Microsoft-Admin zustimmen» wählen.',
            self::Denied => 'Die Anmeldung oder die Zustimmung wurde abgebrochen.',
            self::WrongAccount => 'Angemeldet hat sich ein anderes Konto als der Absender. Es wurde nichts gespeichert. Hat das Versandkonto einen anderen Anmeldenamen als seine Adresse, zuerst den Mandanten eintragen.',
            self::Expired => 'Die Anmeldung dauerte zu lange oder wurde schon verwendet. Bitte nochmals beginnen.',
            self::Unavailable => 'Microsoft ist nicht erreichbar oder gestört. Bitte später nochmals versuchen.',
            self::Failed => 'Die Anmeldung ist gescheitert. Bitte Mandant, App-Registrierung und Client-Secret prüfen.',
        };
    }
}
