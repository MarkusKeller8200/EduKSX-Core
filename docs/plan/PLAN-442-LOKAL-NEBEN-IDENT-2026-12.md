# Plan: Lokale Zuweisungen und Zuweisungen aus Ident nebeneinander (#442)

Grundlage: EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8h (RO25, MX1–MX20) und `docs/KONZEPT-ANMELDUNG.md` AN15,
freigegeben am 22.12.2026. Freigabe der Umsetzung: Projektverantwortliche:r, 22.12.2026 (Kachel «325, danach 442»).
Version: 0.12.0, Merge erst nach der fertigen 0.11.0. Status je Punkt: Offen, In Arbeit, Im Test, Erledigt 🟢.

## Grundsatz

Alles hängt an einem eigenen Schalter `eduksx.access_state.local_with_ident` (ab Werk aus). Ohne ihn bleibt es beim
bisherigen Verhalten: Mit einer Adresse von Ident führt Ident allein. Ein Update schaltet also nie von selbst lokale
Rechte ein. Ausserhalb von Entwicklung und Test verweigert der Core den lokalen Teil neben Ident, bis Teil 2 umgesetzt ist, und meldet es im
Zustandsbefehl.

## Festlegungen

| Nr. | Punkt | Festlegung | Konzept |
| --- | --- | --- | --- |
| L1 | Quelle am Claim | `RoleClaim` und `PlatformClaim` tragen `source` (`local`, `ident`), bestimmt aus dem Aussteller des geprüften Tokens, nie vom Modul | MX2, MX16 |
| L2 | Quelle der Sitzung | `Access\AccessSession` bestimmt sie allein aus der Sitzung auf dem Server (Anbieter der Anmeldung). `AccessCheck` verweigert einen Claim, dessen Quelle nicht zur Sitzung passt. Kein Rückfall | MX3, MX4 |
| L3 | Stand je Quelle | Spalte `source` in `access_states` und `access_state_entries`. Rollen-, Zuweisungs- und Versionsstand je Quelle; Sperren von Konto und Modul in der Organisation gelten aus beiden Quellen, das Konto über die Verknüpfung zugeordnet | MX13 |
| L4 | Wer lokal Rollen nutzt | `Access\LocalStanding`: nicht verknüpft und nach dem Anmeldemodus lokal zugelassen; in `mixed` und `federated` nie über Entra ID oder Google. Notfallkonten nur Plattformrollen, sie vergeben und überprüfen nichts | MX5, MX7, MX8, MX10 |
| L5 | Ruhen | Spalten `dormant_at`, `dormant_reason` an beiden Zuweisungstabellen. Beim Verknüpfen in derselben Transaktion gesetzt, beim Lösen nie zurückgenommen. Zurück nur mit `reinstate()`: neue Vergabe nach den geltenden Regeln durch eine andere Person; die ruhende Zeile endet. Ende spätestens nach 12 Monaten | MX6 |
| L6 | Von Ident geführt | Tabelle `access_ident_transitions`: je Organisation (Null-UUID für die Installation) der Beginn. Keine neuen lokalen Zuweisungen; sensible, privilegierte und besonders geschützte wirken ab sofort nicht mehr, die übrigen 30 Tage und nur bei aktuellem Stand. Plattformrollen ohne fachliche Kennzeichnung ruhen 30 Tage nach dem Beginn, in `mixed` und `federated` sofort | MX7, MX8, MX9 |
| L7 | Selbst gegründete Organisation | bleibt lokal, bis das Modul sie von Hand zuordnet (`IdentTransitions::lead()`), nie über den Namen, keine Meldung an Ident | SG8 |
| L12 | Vor der Zuordnung | `IdentTransitions::withoutIdent()` nennt Konten mit Rolle ohne Verknüpfung; `lead()` verlangt ihre Anzahl als Bestätigung und protokolliert nur sie | MX19 |
| L8 | Vergabe fachlicher Plattformrollen | neben Ident nur aus einer Sitzung über Ident, deren Token das Recht der Rechteverwaltung gibt; der Core liest es selbst aus dem Claim der Anfrage | MX8, MX11, FP3 |
| L9 | Lokale Anmeldung Externer | `AuthMode::allowsLocal()` lässt in `mixed` Externe mit Verwaltungsrechten nur zu, wenn das Modul (`ExternalPrivileges`) und der Core bestätigen, dass es nur gekennzeichnete fachliche Rollen sind. Zweiter Faktor bei jeder Anmeldung, 30 Minuten Leerlauf | MX8 |
| L10 | Protokoll | `source` an Zugriffen und Rechteverwaltung, sobald Ident angeschlossen ist; eigene Einträge für Ruhen, Rückweg, Ablauf und lokale Anmeldung eines verknüpften Kontos, ohne Kennung aus Ident | MX16 |
| L11 | Prüfungen ohne Sitzung | Benachrichtigungen, Besetzung, Überprüfung und Inspektor zählen nur, was nach denselben Regeln wirkt; ein verknüpftes Konto gilt für Module als privilegiert (`LocalStanding::countsAsPrivileged()`) | MX14 |

## Auflagen aus der Datenschutzprüfung des Plans (22.12.2026, «mit Auflagen»)

| Nr. | Auflage | Status |
| --- | --- | --- |
| 1 | Ruhen wird gespeichert und überall ausgeschlossen, auch bei ausgeschaltetem Schalter | Im Test |
| 2 | Sperren aus Ident bleiben beim Lösen der Verknüpfung; Sperren unklarer Herkunft gelten für beide Quellen | Im Test |
| 3 | Quelle aus der Anmeldung auf dem Server; unklar heisst Grundrechte | Im Test |
| 4 | Prüfungen ohne Sitzung (MX14) als eigene Festlegung (L11) | Im Test |
| 5 | Rechte zur Freigabe ruhen sofort; Rückweg nur ohne Verknüpfung und ohne Führung durch Ident, mit Grund und Datum | Im Test |
| 6 | In Produktion gesperrt bis Teil 2, mit Meldung | Im Test |
| 7 | Hinweis vor dem Verknüpfen und in der lokalen Sitzung; Ruhendes in der Auskunft; Ende bei Ablauf, Austritt und Löschung | Im Test |
| 8 | Nennt ein Token eine nicht zugeordnete Organisation, führt Ident sie; fehlt der Beginn, wird verweigert; die 30 Tage starten nie neu | Im Test |
| 9 | Der Core sagt, wann der zweite Faktor nötig ist, das Modul verlangt ihn bei der Anmeldung; Leerlaufzeit im Core | Im Test |
| 10 | Tests zu Verknüpfen, Lösen und Ausschalten | Im Test |

## Befunde aus der Prüfung des Codes (22.12.2026)

`privacy-reviewer`: «mit Auflagen», `reviewer`: drei blockierende Befunde. Alle eingearbeitet, mit Tests.

| Befund | Status |
| --- | --- |
| Rechteverwaltung nutzt lokale Rollen nur in lokalen Sitzungen, an allen Stellen (`Assignments::own()`) | Im Test |
| Fehlende Migration scheitert laut statt still, auch auf SQLite; der Zustandsbefehl meldet sie | Im Test |
| Kopien von Sperren aus Ident fallen mit der Aufhebung durch Ident weg (`kept_from`); Befehl `eduksx:sperre-aufheben` | Im Test |
| Nur bekannte Entwicklungs- und Testumgebungen; jede andere zählt als Produktion | Im Test |
| Organisationen mit Stand aus Ident ohne Beginn: verweigern, dann mit dem Abgleich nachtragen | Im Test |
| Sperren, Rückweg und Frist hängen nicht am Anschluss an Ident | Im Test |
| Zweiter Faktor auch, wenn das Modul die Rolle nicht als privilegiert meldet | Im Test |
| Delegation folgt ihrer Quelle; Ruhen zählt als Entzug (F100); Austritt beendet Ruhendes; Quelle und Datum überall | Im Test |
| Nachprüfung: Kopie neben der eigenen Sperre und je Kennung, Lösen nach dem Ausschalten, Delegation nur aus lokaler Sitzung, `release()` protokolliert, gelöschte Konten und Organisationen in Ident wecken nichts | Im Test |
| Abweichende Organisations-ID gilt auch für Sperren von Konto und Modul | Im Test |

## Teile

| Teil | Inhalt | Status |
| --- | --- | --- |
| 1 | L1 bis L10, Tests, Core-Konzept (1.45, E108, F108) | Im Test |
| 2 | Register für die Wiederherstellung und Sperre bis zum Pflichtlauf (MX6), feste Zuweisung der Notfallkonten per Befehl (MX10), Rechteverwaltung in der Organisation aus einer Sitzung über Ident (MX11, MX12), verantwortliche Person eines Servicekontos (MX15) | Offen |

## Umstellung

Neue Migrationen in `access-state` und `access-assignments`. Bestehende Zeilen des Sperrstands erhalten die Quelle, die
beim Migrieren gilt: mit Adresse von Ident `ident`, sonst `local`.
