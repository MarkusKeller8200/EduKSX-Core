<?php

namespace EduKSX\Core\Federation;

use InvalidArgumentException;

/**
 * Bezeichnung des Ident-Kontos vor dem Verknüpfen (#455): Die Person sieht, mit welchem Konto sie verknüpft, bevor sie
 * bestätigt. Ab Werk aus; mit `eduksx.federation.link_label` = `email` fordert Core dafür die bestätigte E-Mail-Adresse
 * an, nur beim Anbieter der Art `ident` und nur beim Verknüpfen ({@see Federation::startLink()} und `start(…, linkLabel: true)`),
 * nie bei jeder Anmeldung. Unabhängig von {@see ProfileClaims}.
 *
 * Bis zur Bestätigung liegt sie im verschlüsselten Sitzungseintrag der offenen Verknüpfung, lesbar höchstens 10 Minuten
 * ({@see FederatedLogin::pendingLabel()}); nie in einer Tabelle des Core, im Protokoll, in einer Ausnahme oder im
 * Claim-Zustand. Der Chiffretext liegt, wo das Modul seine Sitzungen hält, bis zum nächsten Zugriff oder Ende der Sitzung. Fehlt sie
 * oder ist sie nicht bestätigt, bleibt die Bezeichnung leer, und der Ablauf geht weiter.
 *
 * @internal
 */
final class LinkLabel
{
    /** Erlaubte Angaben; der Scope heisst gleich wie der Claim. */
    public const ALLOWED = ['email'];

    /** Eingestellte Angabe oder null; wirft bei einer unbekannten. */
    public static function configured(): ?string
    {
        $claim = config('eduksx.federation.link_label');
        if ($claim === null || $claim === '' || $claim === false) {
            return null;
        }
        if (! is_string($claim) || ! in_array($claim, self::ALLOWED, true)) {
            throw new InvalidArgumentException('eduksx.federation.link_label: erlaubt ist nur '.implode(', ', self::ALLOWED).' oder leer.');
        }

        return $claim;
    }

    /** Scope für dieses Verknüpfen; null ohne Einstellung, bei ungültiger Einstellung und bei anderen Anbietern. */
    public static function scope(Provider $provider): ?string
    {
        if (! $provider->isIdent() || $provider->key !== config('eduksx.federation.ident_provider')) {
            return null;
        }
        try {
            return self::configured();
        } catch (InvalidArgumentException) {
            return null;   // `eduksx:anmeldung-pruefen` nennt den Fehler; die Anzeige hält das Verknüpfen nie auf
        }
    }

    /**
     * Bezeichnung aus den geprüften Claims; null ohne bestätigte Angabe.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function from(Provider $provider, #[\SensitiveParameter] array $claims): ?string
    {
        if (self::scope($provider) === null || ($claims['email_verified'] ?? null) !== true) {
            return null;
        }
        $email = $claims['email'] ?? null;

        return is_string($email) && mb_strlen($email) <= 255 && preg_match('/^[^\s\p{C}@]+@[^\s\p{C}@]+$/u', $email) === 1 ? $email : null;
    }
}
