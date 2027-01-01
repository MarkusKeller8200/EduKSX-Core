<?php

namespace EduKSX\Core\Auth;

use RuntimeException;

/**
 * Passkey abgewiesen (#351). Der Grund ist ein fester Code für Protokoll und Tests, nie ein Text der Bibliothek; die
 * Meldung an die Person bleibt generisch (`eduksx::auth.passkey_failed`, PK6).
 *
 * @experimental
 */
final class PasskeyFailed extends RuntimeException
{
    /**
     * - `unavailable`: Bibliothek oder Tabelle fehlt
     * - `no_challenge`: keine, abgelaufene oder schon verwendete Aufgabe in der Sitzung (PK6)
     * - `invalid_response`: Antwort des Browsers ungültig (Signatur, Herkunft, Challenge, Zähler, Kennung)
     * - `attestation`: anderes Format als `none` (PK2)
     * - `unknown_passkey`: Passkey nicht gespeichert bzw. nicht von diesem Konto
     * - `user_verification`: Benutzerverifikation verlangt, aber nicht erfolgt (PK1)
     * - `synced_not_allowed`: synchronisierbarer Passkey, wo nur gerätegebundene zugelassen sind (NK3, PK5)
     * - `already_registered`: Passkey schon gespeichert
     * - `label`: Bezeichnung leer, zu lang oder mit Steuerzeichen (PK4)
     * - `last_factor`: letzter Faktor eines Kontos mit Pflicht zum zweiten Faktor (PK7)
     * - `confirmation_required`: erster Passkey einer lernenden Person unter der Pflicht, nur über `Accounts\StudentPasskeys` (PL10)
     * - `inactive`: Passkey gültig, aber das Konto darf sich nicht anmelden (laut Modul)
     */
    public const REASONS = [
        'unavailable', 'no_challenge', 'invalid_response', 'attestation', 'unknown_passkey', 'user_verification',
        'synced_not_allowed', 'already_registered', 'label', 'last_factor', 'inactive', 'confirmation_required',
    ];

    private function __construct(public readonly string $reason)
    {
        parent::__construct('Passkey abgewiesen: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'invalid_response');
    }
}
