# Plan: Lokale Zuweisungen und Zuweisungen aus Ident nebeneinander (#442)

Grundlage: EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8h (RO25, MX1–MX20) und `docs/KONZEPT-ANMELDUNG.md` AN15,
freigegeben am 22.12.2026. Freigabe der Umsetzung: Projektverantwortliche:r, 22.12.2026 (Kachel «325, danach 442»).
Version: 0.12.0, Merge nach der fertigen 0.11.0 und PR 423, freigegeben am 23.12.2026. Status je Punkt: Offen, In Arbeit, Im Test, Erledigt 🟢.

## Grundsatz

Alles hängt an einem eigenen Schalter `eduksx.access_state.local_with_ident` (ab Werk aus). Ohne ihn bleibt es beim
bisherigen Verhalten: Mit einer Adresse von Ident führt Ident allein. Ein Update schaltet also nie von selbst lokale
Rechte ein. Ausserhalb von Entwicklung und Test verweigert der Core den lokalen Teil neben Ident, bis alle Bedingungen
(M7, A5) erfüllt sind, und meldet es im Zustandsbefehl.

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
| 2 | Register für die Wiederherstellung und Sperre bis zum Pflichtlauf (MX6), feste Zuweisung der Notfallkonten per Befehl (MX10), Rechteverwaltung in der Organisation aus einer Sitzung über Ident (MX11, MX12), verantwortliche Person eines Servicekontos (MX15); Core-Konzept 1.46 | Im Test |

## Teil 2: Festlegungen (23.12.2026)

Vier Blöcke, jeder für sich vollständig und einzeln prüfbar. Der Schalter bleibt derselbe, ab Werk aus.

| Nr. | Punkt | Festlegung | Konzept | Status |
| --- | --- | --- | --- | --- |
| M1 | Register des Ruhens | Zweites Register ausserhalb der Datenbank, eigener Ordner, gleicher Bau wie das Löschregister (verschlüsselt, Hash-Kette, nur anhängend). Der Code der Kette wird aus `ErasureRegister` in eine gemeinsame interne Klasse gelöst; Format und Verhalten des Löschregisters bleiben gleich | MX6 | Im Test |
| M2 | Inhalt | Nur Art, ID, Zeitpunkt: `assignment` und `platform_assignment` (ID der Zuweisung, ruht), `linked` und `unlinked` (Konto-ID im Modul), `led` und `released` (Organisation). Nie die Kennung aus Ident, nie Rolle, Grund oder Name | MX6 | Im Test |
| M3 | Schreiben | In derselben Transaktion wie das Ruhen bzw. Verknüpfen, vor dem Abschluss. Lässt sich ein eingerichtetes Register nicht schreiben, scheitert der Schritt. Bricht die Transaktion danach ab, steht im Register höchstens ein Eintrag zu viel; er lässt ruhen und gibt nie Rechte | MX6 | Im Test |
| M4 | Anwenden | Nach dem Zurückspielen, nach dem Löschregister, vor der ersten Anfrage: genannte Zuweisungen ruhen; Konten, deren letzter Eintrag `linked` ist, ruhen ganz, auch wenn die Verknüpfung in der Sicherung fehlt; geführte Organisationen gelten wieder als geführt, mit dem alten Beginn. Ist die Sicherung älter als der Stichtag des Registers oder das Register nicht lesbar, ruhen alle lokalen Zuweisungen von Personen ausser den festen der Notfallkonten | MX6 | Im Test |
| M5 | Bis zum Pflichtlauf | Solange `IdentReconciliation::restorePending()` gilt, wirken lokale Zuweisungen von Personen nur für Notfallkonten. Das ist ein vorübergehendes Nein, kein Ruhen: Nach dem Lauf wirkt wieder, was nicht ruht. Es entstehen auch keine neuen | MX6 | Im Test |
| M6 | Aufbewahrung des Registers | Eine ruhende Zuweisung endet nach 12 Monaten. Monatsdateien, die älter sind als 12 Monate plus die längste Aufbewahrung einer Sicherung, fallen weg; davor hält eine Zusammenfassung fest, welche Konten verknüpft und welche Organisationen geführt sind. Mit dem Löschen eines Kontos verliert sein Eintrag die Wirkung und fällt mit derselben Regel weg | MX6 | Offen |
| M7 | Produktion | F108 j fällt weg, sobald alle drei Bedingungen gelten: Register eingerichtet und lesbar, Bestandsabgleich eingeschaltet und eingerichtet, Schalter ausdrücklich gesetzt. Fehlt eine, bleibt der lokale Teil ausserhalb von Entwicklung und Test aus; der Zustandsbefehl nennt, welche | MX6 | Im Test |
| M8 | Feste Rolle der Notfallkonten | Eigene Stufe `emergency` an der Plattformzuweisung, gesetzt und entfernt nur mit `eduksx:notfallkonto-rolle {konto} --auftrag=… [--entfernen]`. Die Rolle steht in `eduksx.access_platform.emergency_role`; ihre Rechte müssen in `emergency_abilities` stehen, und sie enthält weder Kontroll- noch Vergaberechte. Kein Ablauf und keine Überprüfung durch Personen («fest»); der Zustandsbefehl zeigt Anzahl und Alter | MX10 | Im Test |
| M9 | Nur diese Rolle | Neben Ident wirkt für ein Notfallkonto nur die Stufe `emergency`; frühere Zuweisungen anderer Stufen wirken nicht. Die Seite der Plattformrollen zeigt sie gekennzeichnet ohne Knöpfe, und `request()`, `grant()`, `approve()`, `revoke()`, `review()`, `reinstate()` weisen sie ab. Ein Notfallkonto lässt sich nicht verknüpfen | MX10 | Im Test |
| M10 | Rechteverwaltung über Ident | Für Schritte an Zuweisungen (`Assignments`, Überprüfung, zugehörige Seiten) zählen in einer Sitzung über Ident die Rechte aus dem geprüften Claim der Anfrage: gleiche Organisation, Person, nicht geerbt, nicht delegiert, Stand aktuell, Version passend. Lokale Rechte zählen dort weiter nicht. Eigene Rollen, Zuordnung, Freigaben des Manifests und Halte behalten ihre bisherigen Regeln | MX11 | Im Test |
| M11 | Grenzen | Alle Regeln der Vergabe gelten gleich: zweite Person, nie an sich selbst, Befristung. In einer Organisation, die Ident führt, entsteht auch so nichts Neues (MX9); möglich sind Überprüfen, Sperren und Entziehen im Übergang | MX9, MX11 | Im Test |
| M12 | Anzeige | Die Seiten «Rechte» zeigen in einer Sitzung über Ident nur die eigenen Rollen dieser Sitzung und verweisen sonst auf Ident. Das Modul speichert keinen Auszug | MX12 | Im Test |
| M13 | Verantwortliche Person | Täglicher Lauf über aktive Servicekonten: Fehlt das Konto der verantwortlichen Person oder ist es ein Notfallkonto, beginnt eine Frist (`responsible_lost_at`): 30 Tage, mit privilegierten Scopes 7 Tage; ist das Konto gesperrt, wird sofort gesperrt. Privilegiert sind die Scopes, die das Modul nennt; nennt es keine Liste, gelten alle als privilegiert | MX15 | Im Test |
| M14 | Wechsel und Meldung | `ServiceAccounts::assignResponsible()` setzt eine neue verantwortliche Person und beendet die Frist; ein gesperrtes Servicekonto entsperrt danach eine berechtigte Person von Hand. Ereignis zu Beginn der Frist und bei der Sperre, nur mit IDs; die Mail an die Rechteverwaltung ist Sache des Moduls | MX15 | Im Test |
| M15 | Geltung von M13 | Eigener Schalter `eduksx.service_accounts.check_responsible`, ab Werk aus, neben Ident Pflicht (Bedingung in M7). Der erste Lauf sperrt nie sofort wegen einer schon länger fehlenden Person, die Frist beginnt mit ihm; nur bei gesperrtem Konto sofort | MX15 | Im Test |

Reihenfolge: M8 bis M9, M1 bis M7, M10 bis M12, M13 bis M15; danach Core-Konzept (F108 k aufgeteilt), Anleitung, DSFA
und Prüfung durch `reviewer` und `privacy-reviewer`.

### Auflagen aus der Datenschutzprüfung von Teil 2 (23.12.2026, «mit Auflagen»)

Sie gehen den Festlegungen M1 bis M15 vor.

| Nr. | Zu | Auflage | Status |
| --- | --- | --- | --- |
| A1 | M3 | Was schützt (`assignment`, `linked`, `led`), vor dem Abschluss der Transaktion ins Register schreiben; was lockert (`unlinked`, `released`), erst danach | Im Test |
| A2 | M2, M4 | Beim Anwenden den Zeitpunkt aus dem Register übernehmen, damit Fristen weiterlaufen; fester Grund «aus dem Register»; bei `led` die abweichende ID der Organisation in Ident mitführen | Im Test |
| A3 | M4 | Verknüpfungen mit Ident entfernen, deren Konto nach der Sicherung einen Eintrag `unlinked` hat; neu verknüpfen lassen, Zuweisungen ruhen trotzdem | Im Test |
| A4 | M4, M5 | Feste Reihenfolge Löschregister, Ruheregister, Pflichtlauf; Sperre unabhängig vom Schalter des Abgleichs; Registerstand in der Datenbank merken und bei Rückstand sperren (Umzug, Zurückspielen ohne den Befehl); unlesbares Register schon in der Vorprüfung abweisen, alles ruhen lassen nur auf ausdrücklichen Auftrag; «keine neuen» gilt auch für `reinstate()` und `resume()` | Im Test |
| A5 | M7 | Bedingungen für Produktion: Register, getrennte Ablage, Bestandsabgleich, Prüfung der verantwortlichen Personen (M15) und eigene Bestätigung `local_production`; Notfallkonten wirken auch bei ausgefallenem Register | Im Test |
| A6 | M8, M9 | Fachdaten, Notfallzugriff, Datensicherung, Halt, Vergabe und Kontrolle im Core fest ausschliessen; Stufe wirkt nur, solange das Konto Notfallkonto ist; Befehl weist andere und verknüpfte Konten ab, protokolliert Setzen und Entfernen; Entfernen steht im Sperrstand und im Register | Im Test |
| A7 | M13, M14 | Austritt und Verlust des wirksamen Zugangs lösen die Frist aus; Sperre sofort mit dem Ereignis; neue verantwortliche Person nur mit wirksamem Zugang und Rechten für die Scopes, nie sich selbst und nie ein Notfallkonto; beim Wechsel alte Tokens widerrufen; nach dem Zurückspielen vor der ersten Anfrage prüfen | Im Test |
| A8 | M6 | Kürzen erst, wenn das Verfahren steht (Zusammenfassung verschlüsselt und in der Kette, Aufbewahrung aller Sicherungen angegeben); ohne Angabe nie kürzen; gelöschte Konten nicht übernehmen | Offen |
| A9 | M10, M11 | Deckung nach `GrantAuthority::covers()`, zweiter Faktor und Kombinationsregeln gelten; Selbstvergabe und zweite Person über alle Kennungen der Person prüfen; Weg des Schulpräsidiums in Sitzungen über Ident ausgeschlossen; kein Entsperren in geführten Organisationen; Überprüfen verlängert die 30 Tage nie | Im Test |
| A10 | M12 | Wer verwalten darf, sieht lokale und ruhende Zuweisungen auch in einer Sitzung über Ident; ausgeblendet bleiben nur Zuweisungen aus Ident | Im Test |
| A11 | M1, M2 | Eigener Schlüssel, getrennt vom Löschregister; Eintrag in der DSFA: Konto-, Zuweisungs- und Organisations-ID mit Zeitpunkt, Zweck allein die Wiederherstellung | Im Test |

### Abweichungen bei der Umsetzung

| Zu | Abweichung | Status |
| --- | --- | --- |
| M3 | Eine abgebrochene Transaktion hinterlässt keinen überzähligen Eintrag mehr: Er wird im Register für ungültig erklärt | Im Test |
| M4 | Fehlt das Register oder passt es nicht, ruht nichts von selbst; bis zum ausdrücklichen Auftrag (`--alles-ruhen`) wirken nur Notfallkonten (A4) | Im Test |
| M8 | Statt einer Liste `emergency_abilities` schliesst der Core Rechte fest aus (A6) | Im Test |
| M14 | Zwei Schritte statt `assignResponsible()`: vorschlagen, dann nimmt die neue Person in ihrer Sitzung an. Der Core kann ihre Rechte für die Scopes nur dort prüfen, weil sie in der Sitzung über Ident aus dem Token kommen | Im Test |
| M15 | Nach dem Zurückspielen sperrt der erste Lauf ohne Frist, wenn deren Beginn nicht bekannt ist (A7) | Im Test |

### Prüfung des Codes von Teil 2 (23.12.2026)

Erste Prüfung: `privacy-reviewer` «nicht freigeben», `reviewer` «nicht bereit». Zweite und dritte Runde: «mit Auflagen» bzw.
«nicht bereit». Die Befunde aller drei Runden sind eingearbeitet, mit Tests.

| Befund | Status |
| --- | --- |
| Gleichzeitige und abgebrochene Schritte bringen Register und Datenbank nicht auseinander; Test auf PostgreSQL in der CI, gleichzeitige Prozesse durch den `reviewer` | Im Test |
| Zurückspielen bei ausgeschaltetem Ident oder ohne Schlüssel weckt nichts | Im Test |
| Register beginnt nur ausdrücklich; fehlt der Kopf, entsteht kein neuer | Im Test |
| `--alles-ruhen` bei verlorenem, beschädigtem oder fremdem Register: feste Rollen enden, Warnung, Bekanntes geht ins neue Register über | Im Test |
| Gelöste Verknüpfung kommt auch ohne eingetragenen Anbieter nicht zurück | Im Test |
| Servicekonten arbeiten während der Sperre weiter; ohne zurückgespielte Sicherung gilt nach der Freigabe die normale Frist | Im Test |
| Rechteverwaltung über Ident nur mit zweitem Faktor | Im Test |
| Abstimmung mit #453: eine gelöste Identität kommt auch nach einer neuen Verknüpfung nicht zurück; Sperren aus Ident bleiben | Im Test |
| Schlussprüfung: Zeitpunkte der Verknüpfung in der Zeitzone des Moduls vergleichen, Sperren nur für bestehende Konten und nur für spätere Lösungen | Im Test |
| Ohne Schlüssel scheitert der schützende Schritt, statt ohne Eintrag zu gelten | Im Test |

## Umstellung

Neue Migrationen in `access-state` und `access-assignments`. Bestehende Zeilen des Sperrstands erhalten die Quelle, die
beim Migrieren gilt: mit Adresse von Ident `ident`, sonst `local`.
