<?php

namespace EduKSX\Core\Federation;

/**
 * Optionale Ergänzung zu {@see AccountReconciliation}: Zugehörigkeiten, für die ein Austritt in Ident nicht zählt (EduKSX-Architektur
 * KONZEPT-BESTANDSABGLEICH BA19; Core #484), zum Beispiel Konten einer Partner-Organisation oder solange Ident die Organisation nicht
 * führt. Der Abgleich fragt sie weiterhin mit an, dort wirkt aber nur `unknown` (BA6). `removed` und `unassigned` bleiben ohne Folge: kein
 * Vermerk, kein Eintrag im Sicherheitsprotokoll, kein Beitrag zur Notbremse. Ein früherer Vermerk dazu fällt mit dem nächsten Lauf weg.
 *
 * **Der Abgleich bemerkt dort auch einen echten Austritt nicht.** Das Modul beendet solche Zugehörigkeiten selbst. Die Systemprüfung nennt
 * darum die Anzahl gekennzeichneter Konten. Ohne Wirkung im Abgleich je Konto (BA17): Dort nennt die Anfrage keine Organisation.
 *
 * Verbindlich: keine Personendaten in Ausnahmetexten, kurz halten.
 *
 * @experimental
 */
interface IgnoresDepartures extends AccountReconciliation
{
    /**
     * Organisationen je Konto-ID, für die nur `unknown` zählt; im Zweifel nicht nennen. Beachtet werden nur Zugehörigkeiten aus
     * `memberships()` und jene aus {@see WakesMemberships::lockedMemberships()} mit offenem Vermerk.
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return array<string, list<string>> Konto-ID → Organisations-IDs (UUID)
     */
    public function onlyUnknownCounts(array $accountIds): array;
}
