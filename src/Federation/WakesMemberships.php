<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;

/**
 * Optionale Ergänzung zu {@see AccountReconciliation} für Module, die ein Konto nach dem Ende der Zugehörigkeit sperren und bis zur
 * Prüfung aufbewahren, statt es nach einer Frist zu löschen (EduKSX-Architektur KONZEPT-ROLLEN GR11, KONZEPT-BESTANDSABGLEICH §2;
 * Core #502). Der Abgleich fragt diese Konten mit an und weckt sie, sobald Ident sie wieder als `active` meldet. Bei `removed` und
 * `unassigned` bleibt alles, wie es ist: kein Vermerk, kein zweiter Schritt 2, kein Beitrag zur Notbremse. `unknown` wirkt wie bei
 * jedem Konto (BA6): Die Person ist in Ident gelöscht.
 *
 * Ohne Wirkung im Abgleich je Konto; dort gilt {@see RestsAccounts::wakeResting()}.
 *
 * Verbindlich: idempotent, keine Personendaten in Ausnahmetexten, kurz halten.
 *
 * @experimental
 */
interface WakesMemberships extends AccountReconciliation
{
    /**
     * Organisationen, deren Zugehörigkeit nach einer Meldung von Ident endete (Ereignis oder Schritt 2) und derentwegen das Konto
     * gesperrt ist, je Konto-ID. Schritt 1 (`suspend()`) genügt nicht: Solange der Core dazu einen Vermerk führt, behandelt er sie wie eine
     * aus `memberships()`. Sonst zählt bei einer Angabe an beiden Orten diese. Nicht hierher gehören Konten, deren Prüfung abgeschlossen ist oder deren Löschung verlangt ist.
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return array<string, list<string>> Konto-ID → Organisations-IDs (UUID)
     */
    public function lockedMemberships(array $accountIds): array;

    /**
     * Von diesen Konten jene wecken, deren Sperre auf einer Meldung von Ident zu dieser Organisation beruht und die seit `$before`
     * keinen neuen Anlass dafür hatten; Antwort: die geweckten. Aufgehoben wird nur dieser Grund, nie eine Sperre durch die
     * Kontoverwaltung, ein Halt, die Sperre nach 12 Monaten ohne Anmeldung oder eine verlangte Löschung, und nichts nach dem Abschluss der Prüfung. Rechte entstehen erst mit dem
     * nächsten Token (MX2). Das Modul benachrichtigt die Person.
     *
     * Das Modul prüft und weckt in einem Schritt (ein `UPDATE` mit allen Bedingungen) und hält dafür je Anlass den Zeitpunkt fest, auch
     * wenn das Konto schon gesperrt ist: Trifft während des Laufs ein neues Ereignis ein, ist die Auskunft überholt.
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return list<string>
     */
    public function wakeMemberships(string $organizationId, array $accountIds, CarbonImmutable $before): array;
}
