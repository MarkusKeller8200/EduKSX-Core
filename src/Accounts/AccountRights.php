<?php

namespace EduKSX\Core\Accounts;

/**
 * Rechte der Kontoverwaltung: Registrierung (#354) und Benutzerverwaltung (#95), KONZEPT-ANMELDUNG §5. Alle gelten als
 * privilegiert; Freigeben, Sperren und Zurücksetzen sind heikle Aktionen (frischer zweiter Faktor, Middleware `eduksx.step-up` an der Route des Moduls).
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

    /** Konten der eigenen Organisation ansehen, feste Feldliste (#95). */
    public const VIEW = 'accounts.view';

    /** Konten sperren und entsperren (#95). */
    public const LOCK = 'accounts.lock';

    /** Zweiten Faktor zurücksetzen und als zweite Person bestätigen (#95, AN10). */
    public const RESET_FACTOR = 'accounts.reset_factor';

    /** Befristete Ausnahme von der Passkey-Pflicht erteilen und beenden, {@see PasskeyExceptions} (#424, PP7). */
    public const PASSKEY_EXCEPTION = 'accounts.passkey_exception';

    /** Passkey-Pflicht für Lernende ein- und ausschalten, {@see StudentPasskeys} (#424, PL1). */
    public const STUDENT_PASSKEY_DUTY = 'accounts.student_passkey_duty';

    /** Als Lehrperson Passkeys der eigenen Klassen bestätigen, {@see StudentPasskeys} (#424, PL9). */
    public const STUDENT_PASSKEY_CONFIRM = 'accounts.student_passkey_confirm';

    /** Freigabe vergessener Passwörter je Klasse ein- und ausschalten, {@see StudentPasswords} (#677, PL-O4). */
    public const STUDENT_PASSWORD_SWITCH = 'accounts.student_password_switch';

    /** Als Lehrperson das Zurücksetzen eines Passworts in den eigenen Klassen freigeben, {@see StudentPasswords} (#677, PL-O4). */
    public const STUDENT_PASSWORD_CONFIRM = 'accounts.student_password_confirm';

    /** Rechte der Benutzerverwaltung ({@see AccountManagement}). */
    public const MANAGEMENT = [self::VIEW, self::LOCK, self::RESET_FACTOR];
}
