<?php

namespace EduKSX\Core\Accounts;

use EduKSX\Core\Auth\Passkeys;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ergänzung der Brücke für die Passkey-Pflicht der Lernenden (#424, KONZEPT-ANMELDUNG §3e). Ein Modul mit Konten von Lernenden setzt
 * sie statt {@see PasskeyAccounts} um und bindet sie gleich; ohne sie gilt für Lernende nie eine Pflicht.
 *
 * Gruppen sind jene, die die führende Quelle schon liefert (z. B. Klassen), nie eine Selbstangabe (PL1). Pflichten ausserhalb
 * dieser Schnittstelle:
 *
 * - {@see Passkeys::registrationOptions()} lässt unter der Pflicht nur gerätegebundene Passkeys zu (PL5) und weist den ersten ohne
 *   Bestätigung der Lehrperson mit `confirmation_required` ab (PL10); das prüft der Core.
 * - Im Konto der lernenden Person {@see StudentPasskeys::resets()} dauerhaft anzeigen (PL9).
 * - Lehrpersonen zeigen nur, was {@see StudentPasskeys::classOverview()} liefert: ja oder nein (PL12).
 * - Die Rechte `accounts.student_passkey_duty` und `accounts.student_passkey_confirm` im Manifest als privilegiert nennen; das zweite
 *   nie Lernenden, Eltern oder Erziehungsberechtigten geben (PL8, PL9).
 * - Für {@see StudentPasswords} ebenso `accounts.student_password_switch` und `accounts.student_password_confirm`; `setPassword()` prüft die
 *   Länge nicht selbst, und im Konto steht {@see StudentPasswords::resets()} dauerhaft.
 * - Nach {@see forgetPassword()} ist {@see verifyPassword()} immer false, mit gleicher Antwortzeit.
 *
 * @experimental
 */
interface StudentPasskeyAccounts extends PasskeyAccounts
{
    /** Gibt es diese Gruppe in dieser Organisation? */
    public function hasGroup(?string $organizationId, string $groupId): bool;

    /** @return list<string> Gruppen der lernenden Person */
    public function studentGroups(string $accountId): array;

    /** @return list<string> Gruppen, denen diese Lehrperson heute zugeordnet ist */
    public function taughtGroups(Authenticatable $teacher): array;

    /** @return iterable<PasskeyAccount> Konten der Lernenden dieser Gruppe */
    public function groupStudents(string $groupId): iterable;

    /** Hash des Passworts löschen (PL2); Sitzungen und Passkeys bleiben. */
    public function forgetPassword(string $accountId): void;

    /** Funktionsadresse der Schule für die tägliche Zusammenfassung (PL9), nie eine persönliche Adresse. */
    public function studentPasskeyContact(?string $organizationId): ?string;
}
