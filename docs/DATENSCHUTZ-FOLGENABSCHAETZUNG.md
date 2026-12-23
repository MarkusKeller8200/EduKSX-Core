# Datenschutz-Folgenabschätzung – Rollen- und Berechtigungsmodell (Core)

Stand: 2026-12-18 · Grundlage: [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) Version 1.15 · Erstellt von: Claude (Entwurf, #176) ·
Geprüft durch Fachperson: **OFFEN** · Freigabe durch die verantwortliche Stelle: **OFFEN**

**Ergebnis in Kürze (Einschätzung, keine Rechtsberatung):** Die Folgenabschätzung ist nötig. Im Plattformbetrieb mit
Ident treffen mehrere Merkmale für besondere Risiken zu; eine **Vorabkontrolle ist dort voraussichtlich nötig**. Das
Restrisiko ist aus Sicht des Projekts erst tragbar, wenn die Massnahmen aller für ein Modul nötigen Etappen umgesetzt
und geprüft sind, der Sicherheitsnachweis vorliegt und die offenen Punkte O3, O4 und O7 geklärt sind (Abschnitt 6). Ob die Vorabkontrolle tatsächlich nötig ist, entscheidet die bzw. der Datenschutzbeauftragte; einreichen muss das
öffentliche Organ, das EduKSX einsetzt. Rechtliche Wertungen bleiben bei Projektverantwortliche:r und der bzw. dem
Datenschutzbeauftragten.

Aufbau nach der Vorlage aus EduKSX-Architektur
([Modulvorlage](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-MODULVORLAGE.md) 4.3,
DB-Standard B10), ergänzt um die Bestandteile aus dem Merkblatt «Datenschutz-Folgenabschätzung» der
Datenschutzbeauftragten des Kantons Zürich (V 2.1, Oktober 2025). Für die Einreichung gilt das Formular der
Datenschutzbeauftragten; dieses Dokument bereitet es vor und ersetzt es nicht. Nur erfundene Beispiele, keine
Personendaten.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. «Im Test» heisst: im Core umgesetzt und in der
Testphase, oder als Entwurf zur Prüfung vorgelegt. Rechtsverweise meinen das bisherige IDG; das totalrevidierte IDG
ist noch nicht in Kraft (O10).

## 1. Vorhaben

### 1.1 Umfang und Abgrenzung

Gegenstand ist das Rollen- und Berechtigungsmodell des Core (`src/Access`): Zuweisungen, Zuordnungen, Zugriffsprüfung,
Sperren und Entzug, Protokolle, Zugang ohne Konto, Servicekonten, Plattformrollen und Notfallzugriff. Der Core ist
eine Bibliothek und kein Dienst: Er bearbeitet Daten immer innerhalb eines Moduls oder in Ident.

| Gehört dazu | Gehört nicht dazu | Wo es steht |
| --- | --- | --- |
| Regeln, nach denen jemand Zugriff erhält oder verliert | Fachdaten der Module (z. B. Lernende, Förderung, Übertritt) | Folgenabschätzung des jeweiligen Moduls |
| Daten, die das Modell selbst erzeugt (Abschnitt 1.3) | Konten, Mitgliedschaften und Anmeldung über Ident | Folgenabschätzung von Ident |
| Anmeldung Stufe 2 im Core: Passkeys, offene Einladungen und Registrierungen, Notfallkonten, Zurücksetzen des zweiten Faktors (Nachtrag Abschnitt 7a) | Kontomodell des Moduls (Name, Adresse, Passwort) | Folgenabschätzung des jeweiligen Moduls |
| Zugang ohne Konto (Link und Einmalcode) | Stammdaten (Standorte, Klassen, Beziehungen) | connect bzw. Modul |
| Sicherheitsprotokoll der Zugriffe und der Rechteverwaltung | Betrieb, Hosting, Sicherung des Betriebs (restic, Litestream) | Betriebskonzept, Vertrag Bearbeiten im Auftrag |
| Datensicherung im Core: Löschregister, verschlüsselter Dump, Liste, Download, Wiederherstellen (Nachtrag #279, Risiken 24 bis 28) | Inhalt der Dumps (Fachdaten der Module) | Folgenabschätzung des jeweiligen Moduls |

### 1.2 Zweck und Vorgänge

- **Zweck:** Jede Person und jedes System erhält in einem Modul nur die Rechte, die für die Aufgabe nötig sind, nur im
  eigenen Geltungsbereich und nur so lange wie nötig; jede Vergabe und jeder heikle Zugriff ist nachvollziehbar.
- **Kette:** Zuweisung → Funktionsrolle → Modulrolle → Recht. Geprüft wird immer das einzelne Recht auf dem Server,
  im Kontext genau einer Organisation.
- **Betriebsarten:** mit Ident (Zuweisungen bei Ident, Rollen im Token, Sperrstand im Modul) oder lokal im Modul
  (dieselben Regeln, eigene Datenhaltung).
- **Vorgänge:** Rollen zuweisen, befristen, überprüfen, sperren und entziehen; Zuordnungen anpassen und freigeben;
  Zugriffe prüfen und erklären; Zugänge ohne Konto ausstellen; Protokoll führen, einsehen und löschen.

### 1.3 Daten, die das Modell selbst bearbeitet

| Datenbestand | Inhalt | Betroffene | Ort | Datenklasse (DB B2) | Aufbewahrung |
| --- | --- | --- | --- | --- | --- |
| Zuweisung | Konto, Funktionsrolle, Organisation, Geltungsbereiche, Beginn und Ende, Grundlage, Freigabe | Mitarbeitende, Behörden, Externe, später Eltern und Lernende | Ident, lokal im Modul | personenbezogen; mit Geltungsbereich `pupil` oder `relation` erhöhter Schutz (Abschnitt 3, Risiko 7) | bis Ende der Zuweisung, Historie 5 Jahre (E40) |
| Ruhende lokale Zuweisung neben Ident (E108, #442) | wie Zuweisung, dazu Zeitpunkt und Grund des Ruhens; Zweck ist allein der Rückweg | Mitarbeitende, Externe | lokal im Modul | personenbezogen | ruht höchstens 12 Monate, danach beendet; Historie 5 Jahre (E40); Frist ZU PRÜFEN (#22) |
| Von Ident geführte Organisation (E108, #442) | Organisations-ID im Modul und in Ident, Beginn und Ende; keine Personendaten | – | lokal im Modul | intern | bleibt, damit eine Frist nie neu startet |
| Ruheregister (F108 m, #442) | ID von Zuweisung, Konto oder Organisation, abweichende ID der Organisation in Ident, Art des Vorgangs, Zeitpunkt des Vorgangs und des Schreibens; nie Name, Rolle, Grund oder Kennung der Person aus Ident. Zweck ist allein, dass eine zurückgespielte Sicherung nichts Ruhendes oder Entzogenes weckt | Mitarbeitende, Externe | ausserhalb der Datenbank, verschlüsselt mit eigenem Schlüssel | personenbezogen | wird nicht gekürzt, auch nicht für gelöschte Konten; OFFEN (O35) |
| Sperre zum neuen Verknüpfen (#453) | Konto-ID, Aussteller, Zeitpunkt der Sperre, Ende der Freigabe, Vermerk «ungeklärt», Konto-IDs der Personen, die das Konto seither geändert haben (#477); nie die Kennung der Identität. Zweck ist allein, dass eine gelöste Verknüpfung nicht ohne Freigabe durch eine andere Person zurückkommt | Mitarbeitende, Externe, Lernende | lokal im Modul | personenbezogen | bis zur neuen Verknüpfung oder Löschung des Kontos, die ID einer ändernden Person auch bis zur Löschung ihres Kontos; Höchstfrist ZU PRÜFEN (#22) |
| Verantwortliche Person eines Servicekontos (F108 s, #442) | Konto, Beginn der Frist, vorgeschlagene Person mit Zeitpunkt | Mitarbeitende | lokal im Modul | personenbezogen | Vorschlag 14 Tage, sonst wie das Servicekonto |
| Antrag und Genehmigung (Vier-Augen) | antragstellende, begünstigte und genehmigende Person, Umfang, Entscheid | wie oben | Ident, lokal im Modul | personenbezogen | 5 Jahre (E40) |
| Claim im Token | technische IDs, Modulrollen, Geltungsbereiche ohne `pupil` und `relation`, Ablauf | angemeldete Personen, Gäste, Servicekonten | Token, höchstens 5 Minuten | personenbezogen | keine Ablage; Ausnahme nächste Zeile |
| Claim-Zustand bei Anmeldung über Ident (#221, PLAN-OIDC P3a) | geprüfte Claims des letzten ID-Tokens ohne `eduksx_orgs`, vom Faktor des Anbieters nur das Ergebnis (`amr` = `mfa`), nie die verwendeten Mittel (#402), Refresh-Token von Ident | angemeldete Personen | Cache des Moduls, verschlüsselt mit Schlüssel aus `APP_KEY` und Sitzungsgriff; in der Sitzung nur der Griff | personenbezogen (technische IDs) | höchstens Sitzungsdauer; gelöscht und beim Anbieter widerrufen bei Abmelden, Ablauf, Sperre, Löschung, gescheiterter Erneuerung (Auflagen P221); ein neues Refresh-Token auch nach gescheiterter Bestätigung oder Anmeldung widerrufen (#405) |
| Bezeichnung des Ident-Kontos beim Verknüpfen (#455, Plan OIDC AM18), ab Werk aus | bestätigte E-Mail-Adresse bei Ident, nur zur Anzeige für die Person selbst | Personen, die ihr Konto verknüpfen | verschlüsselt in der Sitzung, je nach Sitzungsspeicher in Datenbank oder Cache | personenbezogen | lesbar höchstens 10 Minuten, aus «Mein Konto» nur für das Konto, aus dem das Verknüpfen begann; Chiffretext spätestens mit der Sitzung weg, in Sicherungen nach deren Frist. Status: OFFEN |
| Sperr- und Sicherheitsversionsstand | technische IDs gesperrter Konten, Zuweisungen, Rollen und Sitzungen; Versionen | gesperrte Personen | Modul (`access_states`, `access_state_entries`) | personenbezogen (nur IDs) | bis nicht mehr nötig, täglicher Abgleich (E57) |
| Herkunft (Zwischenspeicher) | Geltungsbereiche einer Zuweisung | angemeldete Personen | Cache des Moduls | personenbezogen; mit `pupil` oder `relation` erhöhter Schutz | höchstens bis Tokenablauf (Schnittstelle E53, Festlegung der Etappe 2a) |
| Delegation und Stellvertretung | vertretene und vertretende Person, Quellzuweisung, Umfang, Ende | Mitarbeitende | Ident, lokal im Modul | personenbezogen | wie Zuweisung |
| Rollenvorschlag aus Edulog | vorgeschlagene Funktionsrolle je Konto, bis zur Bestätigung | Mitarbeitende | Ident | personenbezogen | bis Bestätigung oder Ablehnung (E29) |
| Bestätigung des ersten Organisations-Admins | Referenz des Auftrags, vorgesehene Person, bestätigende Stelle, Hash von Link und Code | Organisations-Admin, bestätigende Stelle | Ident, lokal im Modul | personenbezogen | Antrag 14 Tage, Protokoll 5 Jahre (E54, E40) |
| Rechte-Inspektor und Matrix | Einsicht in wirksame Rechte anderer Personen, Export der Matrix | alle Akteure | Modul, Ident | personenbezogen | keine eigene Ablage; Export bei der Organisation |
| Zugang ohne Konto | Hash von Link und Code, Funktionsrolle, Geltungsbereich, Grundlage, Frist, Fehlversuche, Sitzung | abgebende Lehrpersonen, Eltern; Lernende vorerst nicht (E80) | Modul (`guest_accesses`, `guest_access_codes`, `guest_access_sessions`) | personenbezogen; Geltungsbereich und Grundlage bis zur Klärung von O11 wie besonders schützenswert | Funktionsrolle, Geltungsbereich und Grundlage bis Frist oder Widerruf, höchstens 90 Tage (E44); leere Hülle und Sitzungen 30 Tage danach; Löschung auf Verlangen sofort |
| Servicekonto | technische Identität, Modulrollen, verwaltende Person | Verwaltende | Ident, lokal im Modul | intern, Geheimnis: geheim | bis Enddatum |
| Sicherheitsprotokoll | Zeitpunkt, Akteur, Organisation, Modul, Recht, Ergebnis und Grund, Referenzen; keine Inhalte | alle Akteure | Modul, Ident | personenbezogen | 12 Monate bzw. 5 Jahre je Kategorie (E40) |
| Anmeldungen über Ident im Sicherheitsprotokoll der Schule (#428) | Anmelden, Abmelden, Verknüpfen, Bestätigen: Zeitpunkt, Konto-ID, Organisation aus dem geprüften Token, Anbieter, Fehlercode, «Faktor vom Anbieter ja/nein»; nie Subjekt, `sid`, Token oder IP-Adresse | Mitarbeitende und andere Konten der Schule | Modul; Lesen nur mit `access.audit.read`, nie zur Leistungs- oder Verhaltenskontrolle | personenbezogen | 12 Monate (E40), unter einem Halt bis zu dessen Ende. Information der Mitarbeitenden und Personalrecht regelt die Schule (O5) |
| Zähler zusammengefasster Zugriffe und Ablehnungen (F81 d, E105, #379) | Kontokennung, Recht, Zuweisungen, Anzahl, Zeiten | Mitarbeitende, bei Ablehnungen alle Akteure | Cache des Moduls | personenbezogen | bis zum Abschluss des Fensters, höchstens 48 Stunden nach der letzten Zählung; Schutz des Cache **OFFEN** |
| Bekanntgaben im Sicherheitsprotokoll (`disclosure.made`, F89, #317) | Kanal, Recht, Modul, Typ und Verweis der Grundlage, Art der empfangenden Stelle, Referenzen der Datensätze oder Anzahl; nie Angaben zur empfangenden Person, kein Freitext | Lernende, Eltern, Mitarbeitende | Modul | personenbezogen; mit der Referenz eines Kindes und einer Stelle wie KESB oder Polizei Rückschluss auf besondere Personendaten, deshalb wie besonders schützenswert (O11); Lesen nur mit `access.audit.read` | 5 Jahre ab Ereignis (Kategorie `sensitive`, E40), Frist **ZU PRÜFEN** |
| Notfallzugriff | Anlass, Umfang, Beginn und Ende, Sichtung | Plattformbetrieb, mittelbar Betroffene der eingesehenen Daten | Modul | personenbezogen | 5 Jahre (E40) |
| Eingeschränkte Bearbeitung (E84, E93, F87, #318, #330) | je Einschränkung: Organisation, Ressource, technische ID des Datensatzes, Geschäftsnummer, Datum der Überprüfung, setzende und antragstellende Person, Antrag auf Aufhebung; im Protokoll (`access.processing.*`) zusätzlich Zweckkategorie der Einsicht. Kein Grund, kein Freitext | Personen mit bestrittenen oder eingeschränkten Angaben (meist Lernende, Eltern, Mitarbeitende); handelnde Mitarbeitende, Schulpräsidium | Modul (`processing_restrictions`); mit Ident zusätzlich die Abfrage der Besetzung als Stufe, ohne Kennungen (Architektur §8c) | personenbezogen; wie besonders schützenswert behandelt, weil die Tatsache auf ein strittiges Verfahren schliessen lässt | Zeile bis zur Aufhebung oder zum Löschen des Datensatzes; Protokoll gestuft 5 Jahre bzw. 12 Monate (E93 b, **ZU PRÜFEN**) |
| Sicherheitsprotokoll der Plattform (Einträge ohne Organisation; E95, #329, #333) | Anmeldungen über die Föderation ohne bekannte Organisation (#428: mit bekannter Organisation im Protokoll der Schule), Wechsel des Anmeldemodus, Notanmeldung, abgelaufene Sitzungen, Plattformrollen, Datensicherung, Löschläufe, Mailverbindung, abgelehnte Entscheide ohne gültige Organisation; Lesen, Auskunft und Export der Plattform. Konto-ID bzw. Kennung, keine IP-Adresse | Konten aller Schulen, soweit ein Vorgang keiner Organisation zugeordnet ist; Betriebspersonen; lesende Person | Modul; gelesen nur mit der Plattformrolle «Informationssicherheit der Plattform» | personenbezogen, schulübergreifend | je Kategorie (E40); **ZU PRÜFEN** |
| Plattformrollen (E82, F84) | begünstigtes Konto, Rolle, Beginn und Ende, beantragende und bestätigende Person, Auftragsreferenz, Überprüfung; im Protokoll nur die ID der Zuweisung und der Schritt | Betriebspersonen, Personen mit einer Plattformrolle | Modul (`access_platform_assignments`), mit Ident später dort | personenbezogen | bis Fristablauf nach dem Ende der Zuweisung; mindestens so lange wie die Protokolleinträge (E95 h) |

Das Modell speichert keine Fachinhalte. Es steuert aber den Zugang zu besonderen Personendaten in den Modulen.
**ZU PRÜFEN (O11, Status: Im Test; Haltung des Projekts seit 18.12.2026: dauerhaft wie besonders schützenswert, Architektur #235, im Core-Konzept E104 b):** ob Zuweisungen mit `pupil` oder `relation`, die Protokolleinträge zu Zugriffen auf
besonders schützenswerte Daten und das Feld «Grundlage» selbst als besondere Personendaten gelten. Bis zur Klärung
werden sie wie besonders schützenswert behandelt (DB B10, B11; Risiko 7).

### 1.4 Empfänger und Bekanntgaben

- Das Modul erhält von Ident nur die Einträge, die es selbst und die angefragte Organisation betreffen (E22, E23, E52).
- Kontrollrollen (Datenschutz, Informationssicherheit, Revision) lesen Protokolle und Matrix der eigenen Organisation,
  keine Fachdaten.
- Der Plattformbetrieb hat keine Rechte in einer Organisation; besonders schützenswerte Daten nur über den
  protokollierten Notfallzugriff (R8).
- Beim Übertritt arbeiten Personen einer anderen Schulgemeinde mit; Eigentümerin der Zuweisung ist die aufnehmende
  Organisation (R42).
- Föderierte Anmeldung über Google Workspace oder Microsoft Entra ID (optional, ab Werk aus): Bekanntgabe an den
  Anbieter siehe Abschnitt 7a, AS5 und AO3.
- Bekanntgaben ins Ausland sieht das Rollenmodell nicht vor. Anbieter und Standorte regelt
  [KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md).

### 1.5 Stand der Umsetzung

| Teil | Etappe | Status |
| --- | --- | --- |
| Katalog, Manifest, Claim, Sperrstand, Zugriffsprüfung, Herkunft, Protokollpflicht | 2a (#148, #159) | Im Test |
| Lokale Zuweisungen, Vergabe, Sperren, Vier-Augen | 2b (#156) | Im Test |
| Zuordnung, Veröffentlichung, Sicherheitsprotokoll, Aufbewahrung | 2c (#157) | In Arbeit (Zuordnung und Veröffentlichung im Test; Sicherheitsprotokoll #188 und Aufbewahrung offen) |
| Zuweisungen und Gegenstellen in Ident | 3 (Ident #36) | Offen |
| Externe Schulgemeinden (Übertritt) | 4 (Ident #37) | Offen |
| Zugang ohne Konto | 5 (#149) | Im Test |
| Rechte-Inspektor, Lebenszyklus, gemeinsame Rechteverwaltung | 8–10 (#152, #153, #154) | Im Test (lokaler Betrieb; Gegenstellen mit Ident offen) |

Stand der Tabelle: 18.12.2026, nach `docs/UEBERGABE.md`. Der Status je Risiko in Abschnitt 3 und der Satz zum heutigen
Stand in Abschnitt 6 stammen vom Stand «nur 2a» und sind noch nicht nachgeführt (Status: Offen).

Die Abschätzung beurteilt das beschlossene Konzept. Wo eine Massnahme noch nicht gebaut ist, steht das im Status. Vor
dem Produktivbetrieb wird sie gegen den dann gebauten Stand nachgeführt.

## 2. Notwendigkeit und Verhältnismässigkeit

| Frage | Antwort | Status |
| --- | --- | --- |
| Ist jede Datenkategorie für den Zweck nötig? Was wurde weggelassen? | Ja. Token, Meldungen und Sperrstand tragen nur technische IDs, keine Namen und keine Fachdaten (E52). Protokolle enthalten keine Inhalte, Codes, Tokens oder Geheimnisse. Geltungsbereiche auf ein einzelnes Kind stehen nie im Token (E45). Vom Zugang ohne Konto werden nur Hashes gespeichert. Der Zwischenspeicher hält nur Geltungsbereiche, nie die ganze Herkunft. | Im Test (Token, Sperrstand, Zwischenspeicher), Offen (Protokoll 2c, Zugang ohne Konto #149) |
| Gibt es eine mildere Lösung? | Geprüft und verworfen: Rollen ohne Geltungsbereich (zu weite Zugriffe), ein lückenloses Protokoll aller Zugriffe (Verhaltenskontrolle der Mitarbeitenden, E33), dauerhafte Konten für Eltern und Lernende (mehr Daten als nötig; stattdessen befristeter Zugang ohne Konto), lange gültige Tokens (Entzug würde zu spät wirken). | Erledigt 🟢 |
| Wie lange werden die Daten aufbewahrt, und warum so lange? | Zugriffsentscheide 12 Monate (auch mit erhöhtem Schutz ausser Exporten, E77 l); Zugriffe mit besonders schützenswerten Rechten, Rechteverwaltung, Freigaben, Bekanntgaben und Notfallzugriff 5 Jahre (E40, E81), damit Vergaben und heikle Zugriffe über mehrere Schuljahre nachvollziehbar bleiben. Die Werte sind Vorgaben ab Werk; jede Organisation legt ihre Fristen vor dem Produktivbetrieb fest. Der Core löscht nach Ablauf von selbst. | Offen (Bestätigung der Fristen, Abschnitt 7) |
| Werden Daten Minderjähriger bearbeitet? Welche Schutzmassnahmen gelten? | Ja, sobald Lernende einen Zugang ohne Konto oder später ein Konto erhalten. Vorerst erhalten sie keinen Zugang ohne Konto (E80, im Core umgesetzt mit #314; Zugänge aus der Zeit davor widerruft der tägliche Lauf und entfernt die Angaben zum Kind). Bei einer späteren Freigabe gilt: Rolle `pupil.student` nur mit dem Geltungsbereich «Selbst» (Rollenkatalog); Zugang immer befristet, nie privilegierte oder besonders schützenswerte Rechte, jeder Zugriff protokolliert (E44). Konten für Lernende weist Ident heute ab; ihre Einführung braucht ein eigenes Issue und eine Nachführung dieser Abschätzung. | Offen |
| Ist die Bearbeitung für die Betroffenen durchschaubar? | Jede Entscheidung ist erklärbar (R19); die Rollen-Rechte-Matrix zeigt je Organisation, welche Rolle was darf. Die Information der Betroffenen (Mitarbeitende, Eltern) ist Sache der Organisation. | Offen (Inspektor und Matrix: Etappen 8, 10) |

## 3. Risiken für die Betroffenen

Eintrittswahrscheinlichkeit (W) und Schwere (S): tief / mittel / hoch, bewertet ohne Massnahmen. Das Restrisiko ist das
angestrebte Restrisiko mit allen genannten Massnahmen; solange der Status «Offen» nennt, ist es nicht erreicht. Der Status nennt den Stand der Massnahmen im Core. Die Bewertung ist ein Vorschlag des
Projekts und wird von der Fachperson geprüft.

| Nr. | Risiko | Betroffene | W | S | Massnahmen | Restrisiko | Status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Zugriff über die Grenze der Organisation hinweg | alle | mittel | hoch | Jede Prüfung im Kontext genau einer Organisation (R22); ein Token je Modul und Organisation (E22, E23); externe Personen nur mit bestätigter Zuweisung in der Zielorganisation (R42); Tests mit zwei Organisationen | tief | Im Test |
| 2 | Zu weite Rechte durch Vererbung, Zuordnung oder Modul-Update | Lernende, Eltern, Mitarbeitende | mittel | hoch | Vererbung nur additiv und nie für besonders schützenswerte Rechte (R2, R5, E43); neue Rechte erst nach Vorschau und Freigabe (R29, R31, E39, E46); kein Ausweiten über Geltungsbereiche (R17, R21); ohne Recht kein Zugriff (R14, R34) | tief | Im Test (Prüfung), Offen (Freigabe, 2c; mit Ident #468) |
| 3 | Jemand verschafft sich oder Nahestehenden selbst Rechte | alle | mittel | hoch | Verwalten ist nicht Sehen (R6); keine Zuweisung an die eigene Person, keine Selbstgenehmigung (R32, E36); Vier-Augen bei sensiblen Rollen (E37, E43); Kontrolle und Vergabe nie bei derselben Person (E47); alles protokolliert (R10) | tief | Offen (2b, 3) |
| 4 | Rechte bleiben bestehen, obwohl die Aufgabe geendet hat | Lernende, Eltern | hoch | mittel | Enddatum oder jährliche Überprüfung, Sperre bei versäumter Überprüfung (R9, E28); Klassen, Gruppen und Kurse enden mit dem Schuljahr (E35); Sperren wirken ab Eingang der Meldung, spätestens nach dem nächsten Abgleich, reguläre Entzüge nach höchstens 5 Minuten (R18, R38) | tief | Im Test (Sperrstand), Offen (Überprüfung, 2b, 3) |
| 5 | Zugriff mit gestohlenem Konto oder Token | alle | mittel | hoch | Tokens höchstens 5 Minuten; zweiter Faktor, höchstens 15 Minuten alt, bei privilegierten Vergaben und wo das Recht ihn verlangt (R7); Kontosperre wirkt ab Eingang der Meldung (R18, R37), eine gesperrte Gastsitzung gilt nie (E56); Anmeldung und zweiter Faktor liegen bei Ident | mittel | Im Test (Core), Offen (Anmeldung, Ident, 3) |
| 6 | Link und Code eines Zugangs ohne Konto geraten in falsche Hände | Eltern, abgebende Lehrpersonen; Lernende als Kinder, auf die sich ein Zugang bezieht (eigener Zugang vorerst nicht, E80) | mittel | mittel | Link und Code über getrennte Kanäle; über denselben Kanal nur ein Einmalcode, der erst in der laufenden Anmeldung entsteht und höchstens 10 Minuten gilt (E70, je Zugang wählbar: wer das Postfach hat, hat dann beides; wer nur den Link hat, kann begrenzt viele Nachrichten auslösen und einen früheren Code verdrängen, Module begrenzen Anfragen je Adresse); Zugangscode nur per Brief oder persönlich, 12 Zeichen, gilt mehrfach bis zur Frist, aber nie allein: jede Sitzung braucht zusätzlich einen Einmalcode über einen zweiten Kanal, nie per Brief, höchstens 10 Minuten, gebunden an die Anmeldung, in der der Zugangscode eingegeben wurde (E71, E103: wer nur den Brief oder nur das Postfach hat, kommt nicht hinein; wer Brief, Link und zweiten Kanal hat, kommt bis zur Frist hinein; zweiter Kanal E-Mail oder SMS, je Zugang eine Adresse nur im Modul, gelöscht mit dem Ende des Zugangs (E103 e); Eltern ohne E-Mail und SMS erhalten den Einmalcode von der Verwaltung persönlich oder am Telefon, nur zusammen mit dem Zugangscode gültig (E103 f, Restrisiko: wer sich am Telefon als Elternteil ausgibt und den Brief hat, kommt hinein), Core #391; Ersatz und Widerruf durch die Verwaltung; Fehlversuche zählen nach jeder erfolgreichen Anmeldung neu; Link und Zugangscode nie in derselben Sendung; bei Verdacht wird der Zugangscode vor dem Entsperren ersetzt); nur Hashes gespeichert; Sperre nach Fehlversuchen; Einmalcode einmal verwendbar; höchstens 90 Tage; gebunden an Organisation, Zweck und eine Klasse bzw. ein Kind; nie privilegierte oder besonders schützenswerte Rechte; jeder Zugriff protokolliert (R13, E38, E44) | mittel | Offen (#149) |
| 7 | Aus einer Zuweisung lässt sich auf besondere Personendaten schliessen (z. B. Therapie oder Sonderschulung eines Kindes) | Lernende | mittel | hoch | Geltungsbereiche `pupil` und `relation` nie im Token, nur als Verweis auf dem Server (E45); Zwischenspeicher getrennt je Akteur und nur bis Tokenablauf (E53); Zuweisungen sieht nur, wer das Recht dazu hat, nur in der eigenen Organisation; Grundlage als Pflichtfeld bei Externen (E49) | mittel | Im Test (Token, Zwischenspeicher), Offen (Verwaltung, 2b, 3) |
| 8 | Missbrauch des Notfallzugriffs durch den Plattformbetrieb | alle, vor allem Lernende | mittel | hoch | Dokumentierter Anlass, begrenzter Umfang, zweiter Faktor, höchstens 60 Minuten (Konzept, Abschnitt «Administration», R8); Meldung an Organisations-Admins, Informationssicherheit und Datenschutz; Sichtung innert 5 Arbeitstagen, sonst Meldung an das Schulpräsidium (E42); keine vorgängige Zweitfreigabe (O7). Umsetzung #316 (`Access\EmergencyGrants`, F90): nur einzelne Rechte mit `sensitive`/`elevated`, nie Exporte; Anlass aus festem Satz und Auftragsreferenz ohne Leerzeichen; keine Verlängerung, ein laufender Zugriff je Konto und Organisation, mehr als drei Starts in 24 Stunden gemeldet; jede Nutzung mit Recht und Referenzen der Datensätze im Protokoll, ohne Eintrag kein Zugriff; Sperre oder Entzug der Startrolle beendet sofort; Sichtung durch ISV oder Datenschutz, nie durch das auslösende Konto, Ergebnis aus festem Satz, Bedenken gehen ans Präsidium mit Hinweis auf einen Halt | mittel | In Arbeit (#316; «Im Test» erst nach der Datenschutzprüfung des Codes) |
| 9 | Protokolle werden zur Leistungs- oder Verhaltenskontrolle der Mitarbeitenden | Mitarbeitende | mittel | mittel | Begrenzter Protokollumfang, kein lückenloses Protokoll erlaubter Zugriffe (E33), gleiche erlaubte Zugriffe mit fachlichen Plattformrechten je Stunde zusammengefasst (E105); Zweckbindung; eigene Leserechte, getrennt von der Verwaltung (R43, E47); feste Fristen und selbsttätige Löschung (E40); erlaubte Zugriffe mit besonders schützenswerten Rechten bleiben 5 Jahre (E81), deshalb informiert die Organisation die Mitarbeitenden darüber und bestätigt die Frist (O4) | tief | Offen (2c) |
| 10 | Ein heikler Zugriff lässt sich nicht nachvollziehen, weil das Protokoll fehlt oder verändert wurde | alle | tief | hoch | Ohne angeschlossenes Protokoll wird ein protokollpflichtiger Zugriff verweigert (E68); Integritätsschutz und restriktive Löschung (R43); ein Modul kann die Protokollierung nicht abschalten | tief | Im Test (Verweigern), Offen (Protokoll, 2c) |
| 11 | Externe, Partnerschulen und Dienstleister erhalten Daten ohne Grundlage oder über das Auftragsende hinaus | Lernende, Mitarbeitende | mittel | hoch | Grundlage bzw. Vertragsreferenz als Pflichtfeld (E49); immer befristet und von der Zielorganisation bestätigt (R42); Dienstleister mit Adminrechten nur mit Freigabe der ADV; Dienstleister-Zugriffe protokolliert; Zuweisungen im Übertritt enden mit dem Abschluss | mittel | Offen (2b, 3, 4) |
| 12 | Ein Servicekonto wird als Umweg zu Fachdaten benutzt | alle | tief | hoch | Fachrechte nur nach Freigabe der ADV des Moduls (E36); Geheimnis nur einmal angezeigt, Wechsel und Zugriffe protokolliert (E47); nur Rechte, die für Servicekonten zugelassen sind; Enddatum | tief | Offen (2b, 3) |
| 13 | Ident ist nicht erreichbar: Sperren kommen verspätet an, oder berechtigte Zugriffe sind blockiert | alle | mittel | mittel | Lokaler Sperrstand mit Abgleich jede Minute (E52); bei veraltetem Stand werden privilegierte und besonders schützenswerte Rechte verweigert, übrige höchstens bis Tokenablauf (R38, E66); für bekannte Sperren nie ein veraltetes «erlaubt» | tief | Im Test |
| 14 | Übergangszeit: Module laufen noch mit dem bisherigen Modell, oder ein Modul geht mit halb umgesetztem Modell in Betrieb | alle | mittel | mittel | Altes und neues Modell mischen sich nie (E32, F8); kein Modul stellt produktiv um, bevor die nötigen Prüfungen gebaut sind; Registry dokumentiert Restrisiko und Ersatzmassnahmen bis zur Umstellung (E50) | mittel | Im Test (F8), Offen (E50) |
| 15 | Die Schule konfiguriert falsch: zu grosser Geltungsbereich, falsche Zuordnung | Lernende, Eltern | hoch | mittel | Vorschau vor jeder Änderung (R31); der Geltungsbereich «ganze Organisation» wird nie aus einer leeren Angabe abgeleitet, auch nicht bei Vorschlägen aus Edulog (E29); Rechte-Inspektor und Matrix; jährliche Überprüfung; Anleitung der Organisations-Admins | mittel | Offen (2b, 2c, 8, 10) |
| 16 | Plattformrollen wirken in eine Organisation hinein | alle | tief | hoch | Getrennte Kontexte, eine Plattformrolle gibt nie Fachrechte einer Organisation (R45, E61, E62); Vergabe mit zweiter Person, zweitem Faktor und Befristung (E41, E65); Gäste ausgeschlossen (E64) | tief | Im Test (Core), Offen (Vergabe und Gegenstellen bei Ident, 3) |
| 17 | Betroffenenrechte lassen sich nicht erfüllen (Auskunft, Löschung) | alle | mittel | mittel | Eigene Rolle für Auskünfte mit Vier-Augen (`governance.subject_access`, Rollenkatalog), Ergänzungen werden ausgewiesen (E50); Sperrstand wird bei gelöschtem Konto bereinigt (E57); Fristen und Löschung je Kategorie (E40). Nach einer Kontolöschung bleibt in der Rechteverwaltung und im Sicherheitsprotokoll nur eine nicht rückführbare Referenz; die Fristen laufen weiter (E104, F104, Core #397). Die Einträge der gelöschten Person bleiben untereinander verknüpfbar (nötig für die Prüfregeln der zweiten Person), sind aber keiner Person mehr zuzuordnen. Weitere Core-Tabellen mit Kontokennung folgen in Core #398. Offen: physische Löschung in Sicherungen und Replikaten nach deren Fristen (F104 c) | mittel | Im Test (Core #397) |
| 18 | Falsche oder veraltete Stammdaten bzw. Beziehungen geben Zugriff (z. B. ein nicht mehr berechtigter Elternteil, falsche Klassenzuteilung) | Lernende, Eltern | mittel | hoch | Rechte als Eltern hängen an der aktuellen Beziehung, nicht an der Rolle (R17); Geltungsbereiche werden im Zielmandanten gegen die angemeldete Quelle geprüft, ohne Quelle wird verweigert (E35, R34); Klassen enden mit dem Schuljahr. Die Richtigkeit der Stammdaten liegt bei der Organisation bzw. connect | mittel | Im Test (Prüfung), Offen (Quelle, 2b, 7) |
| 19 | Die Bestätigung des ersten Organisations-Admins wird abgefangen oder erschlichen | alle einer Organisation | tief | hoch | Schriftlicher Auftrag der Schule; Link und Code über getrennte Kanäle, 14 Tage, einmal verwendbar, nur als Hash; bestätigende Stelle und vorgesehene Person nie dieselbe; `org_admin` hat keine Fachrechte (E25, E54, R6) | tief | Offen (3, 5) |
| 20 | Delegation oder Stellvertretung weitet Rechte aus oder überdauert die Quelle | Lernende, Mitarbeitende | mittel | mittel | Nur delegierbare, wirksame Rechte im eigenen Umfang und in der eigenen Laufzeit; endet mit der Quellzuweisung; besonders schützenswerte Rechte nie delegierbar; bei sensiblen Rollen zweite Person (R7, R12, R36, E30, E38, E43) | tief | Im Test (Filter am Recht), Offen (Vergabe, 2b, 3) |
| 21 | Daten fliessen über Listen, Exporte, Berichte, Matrix oder Inspektor ab | alle | mittel | hoch | Autorisierung gilt auch für Abfragen, Suche, Berichte, Exporte, Dateien und Hintergrundprozesse (R41); Exporte und Bekanntgaben werden protokolliert (E33); Matrix und Inspektor nur mit eigenem Recht und nur für die eigene Organisation | mittel | Im Test (Abfrageeinschränkung), Offen (2c, 8, 10 und je Modul) |
| 22 | Berechtigungsdaten gehen verloren oder werden verfälscht; ein Rücksetzen hebt Sperren auf | alle | tief | hoch | Versionierte, atomare Veröffentlichung; ein Rücksetzen hebt keine Sperre und keinen Entzug auf (R30, R39, R40); der Sperrstand geht nie zurück; Sicherung und Wiederherstellung nach Betriebskonzept (DB C2) | tief | Im Test (Sperrstand), Offen (Veröffentlichung, 2c) |
| 23 | Die Ausnahme für den letzten Organisations-Admin lässt eine nicht überprüfte Zuweisung weiterlaufen | alle einer Organisation | tief | mittel | Höchstens 30 weitere Tage; Meldung an Schulpräsidium, Informationssicherheit und Datenschutz; danach Verfahren nach E25 (E37, E48); `org_admin` hat keine Fachrechte | tief | Offen (2b, 3) |
| 24 | Ein Dump oder eine heruntergeladene Kopie gerät in falsche Hände; ein Dump enthält die Daten aller Organisationen eines Moduls (Nachtrag #279) | alle | mittel | hoch | Nur verschlüsselt mit dem öffentlichen Schlüssel des Betriebs, der private Schlüssel nie dauerhaft auf dem Server, keine unverschlüsselte Rückfallstufe (SI3, SI4); Download ab Werk aus, nur für den Umzug einer Instanz, nur Plattformkontext mit zweitem Faktor (höchstens 10 Minuten), Pflichtgrund, einmaligem Link, Obergrenze und Alarm (SI10–SI12, E78); Regel für heruntergeladene Kopien (Ablage, höchstens 30 Tage, Vernichtungsnachweis, SI20); Zwischenstände im Klartext nur 0700/0600 und gelöscht auch im Fehlerfall | tief | Im Test (Dump, #278), Offen (Download #280, Regel beim Betrieb) |
| 25 | Ein Zurückspielen belebt gelöschte Personen wieder | alle | mittel | hoch | Löschregister ausserhalb der Datenbank, nur anhängend, verschlüsselt und verkettet; vor der ersten Anfrage angewendet, ohne Register kein Zurückspielen (B3, SI16); eigenes Volume mit eigenen Ständen, nie zusammen mit der Datenbank zurück (MarKusSX-Operation #211). Restrisiko: Die Kette erkennt fehlende letzte Zeilen nicht; davor schützt nur die getrennte Ablage | tief | Im Test (#276, #281), Offen (Ablage #211, Objektsperre) |
| 26 | Ein Zurückspielen hebt Sperren auf oder löscht Protokolleinträge | alle | tief | hoch | Sicherheitsprotokoll, Halte und Sperrstand gehen im laufenden System nie zurück, nur beim ausdrücklichen Umzug in ein leeres System (SI15); nur bei gleichem Migrationsstand (SI17); danach Löschregister und die Schritte des Moduls (Löschlauf, Abgleich des Sperrstands mit Ident, Pflicht je Modul), erst dann Anfragen; scheitert ein Schritt danach, bleibt der Wartungsmodus an; Wiederherstellen nur per Befehl auf dem Server, nie über die Oberfläche | tief | Offen (#281) |
| 27 | Echte Personendaten gelangen in Entwicklung oder Test | alle | mittel | hoch | Erlaubnisliste der Umgebungen; ein nicht anonymisierter Dump aus `prod` wird auf `dev` und `test` abgewiesen, ebenso ein Dump ohne Vermerk zu Herkunft und Anonymisierung (SI18, B12) | tief | Offen (#281) |
| 28 | Gelöschte Daten bleiben in Snapshots länger erhalten | alle | hoch | mittel | Snapshots des Core höchstens 30 Tage, Manifest einer gelöschten Sicherung 1 Jahr ohne Inhalt (SI14); die Sicherung des Betriebs hat eigene Fristen (heute 7/4/6, also bis 6 Monate, Betriebskonzept); Austritt einer Organisation: Snapshots bis zum Ablauf, Kopien nach SI20 (SI21); Hinweis im Vertrag über das Bearbeiten im Auftrag und in der Information der Organisationen. Ob 30 Tage genügen, beurteilt die Fachperson (O13) | mittel | Im Test (Fristen, #277), Offen (O13) |
| 29 | Wer einen Eintrag nicht sehen darf, erkennt an der Antwort, dass es ihn gibt und dass die Bearbeitung eingeschränkt ist | Personen mit eingeschränkten Angaben | mittel | mittel | Mandant und Leserecht vor der Antwort `processing_restricted` (E93 a, DB-Standard B13 EB7); Listen und Exporte nach EB4; Konformitätstest «ohne Lese- und Schreibrecht» mit Status, Inhalt und Kopfzeilen (F101). Ein Konto nur mit Schreibrecht (Import, Servicekonto) erhält `processing_restricted` (E101 a, entschieden am 18.12.2026) und kann an gesendeten IDs ablesen, welche Einträge eingeschränkt sind; dagegen wirken das Protokoll der abgewiesenen Versuche (E101 c, Core #373) und die Abruflimits | tief; für Konten nur mit Schreibrecht tief bis mittel, bis #373 umgesetzt ist | Im Test (Core #338, #346); Protokoll Offen (Core #373) |
| 30 | Eine Einschränkung wird zu Unrecht aufgehoben: Absprache, zwei Konten derselben Person oder der Weg über das Schulpräsidium | Personen mit eingeschränkten Angaben | tief | hoch | zweite Person, nie der eigene Antrag, frischer zweiter Faktor aus Sitzung oder Token (E84 d, F87 a); Schulpräsidium nur ohne andere Person mit dem Recht und nicht nach einem Entzug in 30 Tagen (E84 h, F87 b); weitere Entzugswege nach #340: abgelöste Manifest-Freigaben, auch bei der Bestätigung eines veralteten Antrags, Modul-Update, Wechsel von `eduksx.access_mappings.enabled`, Ablauf über `valid_until`; Wechsel täglich und bei jeder Bestätigung beobachtet (F100); mit Ident Stufe aus Ident (E93 c) | tief bis mittel (zwei Konten derselben Person hängen an der Vergabe; ein Hin- und Zurückschalten zwischen zwei Beobachtungen bleibt unerkannt) | Im Test (lokal, #340); mit Ident Offen (Core #339) |
| 31 | Eine Einschränkung bleibt zu Unrecht bestehen; nötige Angaben fehlen im Alltag, etwa ein Notfallkontakt | Personen mit eingeschränkten Angaben | mittel | hoch | Datum der Überprüfung mit Meldung und zweiter Meldung nach 30 Tagen (E84 c); Notfallzugriff (E79); mit Ident bis zur Umsetzung von E93 c kein Weg über das Schulpräsidium; der Weg über das Schulpräsidium wird im Zweifel gesperrt, auch bei fehlender Beobachtung (F100), Ausweg: eine zweite Person mit dem Recht | mittel | Im Test; **ZU PRÜFEN** (Prüfauftrag Frage 17) |
| 32 | Die Einsicht dient als Umweg zu ausgeblendeten Angaben | Personen mit eingeschränkten Angaben | mittel | hoch | Einsicht nur mit dem Recht, auf ausdrückliche Anfrage, mit fester Zweckkategorie und Eintrag im Protokoll; nie weiter als die eigenen Leserechte (E84 e) | tief | Im Test (Core #318) |
| 33 | Protokoll und Geschäftsnummer lassen auf ein strittiges Verfahren schliessen, auch nach dem Löschen des Datensatzes | Personen mit eingeschränkten Angaben, handelnde Mitarbeitende | mittel | mittel | gestufte Fristen; Eintrag zum Entfernen ohne Datensatz-Referenz (E93 b); kein Grund und kein Freitext im Protokoll (E84 g) | tief bis mittel | Offen (Core #338); Fristen **ZU PRÜFEN** (Frage 19) |
| 34 | Mit Ident: Aus dem Zeitpunkt der Abfrage lässt sich schliessen, dass in einem Modul eine Aufhebung über das Schulpräsidium läuft; die Stufe «eine» ist an kleinen Schulen einer Person zuzuordnen | Mitarbeitende mit dem Recht | tief | mittel | Abfrage ohne Kennung, Ressource, Datensatz und Geschäftsnummer; Protokoll in Ident höchstens 12 Monate, ohne Auswertung; nur eigene Modulrollen (Architektur §8c EA8) | tief | Offen (EduKSX-Ident #102) |
| 35 | Aus Einträgen ohne Organisation entsteht ein schulübergreifendes Bild von Anmeldungen und Sperren einzelner Konten | Konten aller Schulen | mittel | hoch | eigenes Recht mit Zweckkategorie und Geschäftsnummer, Liste ohne Suche nach Personen, nur Einträge ohne Organisation (E95 a, b); Grundlage im Vertrag vor dem Einsatz (PP12) | mittel | Im Test (Core #343, F96; ab Werk ausgeschaltet); **ZU PRÜFEN** (Frage 21) |
| 36 | Das Protokoll der Plattform dient der Verhaltenskontrolle der Betriebspersonen | Betriebspersonen | mittel | mittel | Zweckbindung (E95 b); Information der Mitarbeitenden (O5) | tief bis mittel | Offen |
| 37 | Die lesende Person wird nicht kontrolliert: Ihre Zugriffe sieht nur sie selbst | Konten aller Schulen | mittel | hoch | Meldung jedes Exports und jeder Auskunft an Betrieb und auftraggebende Stelle; Sichtung bei der halbjährlichen Überprüfung (E95 c, f) | tief bis mittel | Im Test (Core #343, F96); Empfänger der Meldung **ZU PRÜFEN** |
| 38 | Der Betrieb sichtet seine eigenen Vergaben (kleine Betreiber, Karenz zu kurz) | Schulen, Betroffene von Plattformrollen | hoch | mittel | Trennung bei Vergabe und Zugriff, Karenz 12 Monate, ohne dritte Person nur Auskunft zu zweit (E95 d, e); mit Ident bei der Vergabe (E95 i) | mittel | Im Test (Core #343, F96); mit Ident Offen |
| 39 | Eine Exportdatei des Protokolls der Plattform gelangt aus dem System | Konten aller Schulen | mittel | hoch | eigenes Recht, frischer zweiter Faktor, Begründung, Meldung; Frist und Löschung der Datei (E95 a, f, k) | mittel | Offen |
| 40 | Die Auskunft ist unvollständig oder nennt Dritte: Einträge zu Plattformrollen fehlen, oder die Zeile der Zuweisung ist schon gelöscht | Personen mit einer Plattformrolle | tief | mittel | Abgleich über die Zuweisungen, Angabe der Vollständigkeit, nie Kennungen Dritter (E95 h) | tief | Im Test (Core #343, F96) |
| 41 | Ident erfährt bei der Abfrage der Besetzung, dass in einer Organisation gerade ein Halt oder die Aufhebung einer Einschränkung durch das Schulpräsidium bestätigt werden soll | Personen mit dem Recht, betroffene Personen indirekt | mittel | tief | Abfrage nur für das Schulpräsidium und nur, wenn der Core keine zweite Person kennt; nur Organisation, Einmalwert und Rolle bzw. Recht, nie Kennung, Ressource, Datensatz oder Geschäftsnummer; Antwort nur als Stufe, nie gespeichert (IA8, E102 d, e) | tief | Im Test (Core #320, #339); Abweichung beschlossen (IA8), Beurteilung Offen (O29) |
| 42 | Im Betrieb mit Ident bestätigt eine falsche Person, oder ein Halt erfasst Einträge einer anderen Person, weil Kennungen ohne Unterschied der Schreibweise verglichen werden | Personen im Sicherheitsprotokoll | tief | hoch | Kennung `sub` zeichengenau in Antrag, Entscheid, Auswahl und Vergessen; Recht nur aus dem geprüften Claim der Anfrage mit aktuellem Sperrstand (E102 a, b) | tief | Im Test (Core #320) |
| 43 | Nach der Löschung eines Kontos in Ident bleiben seine Kennung in Anträgen, Einschränkungen oder im Sicherheitsprotokoll des Moduls, weil das lokale Konto nie verknüpft war | Personen mit gelöschtem Konto | mittel | mittel | Vergessen mit der Kennung aus Ident zeichengenau vor jeder Prüfung der Verknüpfung (F102). Der Bestandsabgleich erfasst nur verknüpfte Konten; ohne Verknüpfung hängt das Vergessen am Ereignis `ident.user.deleted` | mittel | Im Test (Core #320); Lücke ohne Verknüpfung Offen (O30) |

**Höchste Restrisiken:** 5 bis 8, 11, 14, 15, 17, 18 und 21 bleiben «mittel». Bei 6, 11 und 15 hängt das Restrisiko stark von
der Organisation ab (Versandkanäle, Verträge, Sorgfalt bei der Vergabe); die Technik kann es begrenzen, nicht beheben.

## 4. Besondere Risikofaktoren

Merkmale nach § 24 IDV und dem Merkblatt «Vorabkontrolle» der Datenschutzbeauftragten des Kantons Zürich (V 3.1,
Oktober 2025). Einschätzung des Projekts als Arbeitshilfe.

| Merkmal | Trifft zu? | Begründung |
| --- | --- | --- |
| Abrufverfahren | ja (mit Ident) | Module beziehen Rollen im Token und rufen Sperrstand und Herkunft bei Ident ab |
| Vielzahl besonderer Personendaten | zu prüfen | Das Modell speichert keine Fachinhalte, steuert aber den Zugang dazu; ob Zuweisungen auf einzelne Lernende und zugehörige Protokolleinträge selbst besondere Personendaten sind, behandelt das Projekt als besonders schützenswert (O11, Risiko 7); die Bestätigung durch die Fachperson steht aus |
| Neue Technologien | nein | Rollenmodell mit Geltungsbereichen und OpenID Connect sind verbreitete Verfahren |
| Gemeinsame Bearbeitung durch mindestens drei öffentliche Organe | ja (Plattform) | Ab drei Schulen bzw. Schulgemeinden auf derselben Plattform; im Übertritt arbeiten zudem abgebende und aufnehmende Gemeinde zusammen |
| Grosse Anzahl betroffener Personen | ja (Plattform) | alle Mitarbeitenden der angeschlossenen Schulen, mit Zugang ohne Konto auch Eltern und Lernende |
| Automatisierte Einzelentscheidungen | eher nein, zu prüfen | Zugriffsentscheide und die Sperre nach versäumter Überprüfung laufen automatisch, sind aber umkehrbar und entscheiden nicht über Ansprüche einer Person |
| Systematische Überwachung | eher nein, zu prüfen | Das Sicherheitsprotokoll erfasst Mitarbeitende, ist aber im Umfang begrenzt und zweckgebunden (E33) |
| Zusammenführen aus unterschiedlichen Prozessen | teilweise | Rollenvorschläge aus Edulog, Stammdaten aus connect, Zuweisungen aus Ident |
| Scoring oder Profiling | nein | Die «Auswertung ungenutzter Rechte» steht nur im Ausblick; würde sie beschlossen, ist diese Abschätzung nachzuführen |

**Folgerung:**

- **Plattformbetrieb mit Ident:** Mehrere Merkmale treffen zu. Eine Vorabkontrolle ist voraussichtlich nötig.
  Das deckt sich mit der Einschätzung für Ident (Ident #42). Sinnvoll ist eine gemeinsame Einreichung von Ident und
  Rollenmodell, weil das Modell im Plattformbetrieb über Ident läuft.
- **Lokaler Betrieb eines einzelnen Moduls bei einer einzelnen Organisation:** Die Merkmale «Abrufverfahren» und
  «drei öffentliche Organe» entfallen; eine grosse Anzahl Betroffener kann weiterhin zutreffen. Ob eine Vorabkontrolle nötig ist, ergibt dann die Folgenabschätzung des Moduls
  nach seinen Fachdaten.

## 5. Massnahmen und Nachweise

| Massnahme bzw. Nachweis | Wo | Status |
| --- | --- | --- |
| Automatisierte Sicherheitstests je Regel; die CI weist nach, dass jede Regel einen Test hat (R35) | `tests/regeln-rollen.php`, `RegelnachweisTest` | Im Test (2a), Offen (übrige Etappen) |
| Unabhängige Datenschutzprüfung je Etappe (privacy-reviewer), Auflagen eingearbeitet | Konzept, «Entscheide 1.6» bis «1.15» | Im Test (2a), Offen (übrige Etappen) |
| Verbindliche Sicherheitstests vor Freigabe jeder Etappe | Konzept, «Verbindliche Sicherheitstests» | In Arbeit |
| Protokoll der Lesezugriffe auf besonders schützenswerte Daten (DB B11) über Rechte mit `audit` | Etappe 2c (#157) | Offen |
| Sicherheitsnachweis: ASVS Level 2, Scan, Penetrationstest (API C10) | je Modul und für Ident vor Produktivbetrieb | Offen |
| Rollen-Rechte-Matrix je Organisation als Nachweis für das ISMS (R10) | Etappe 10 (#154); bisheriges Modell: `eduksx:rollen-rechte` | Offen |
| Anleitung der Organisations-Admins (Vergabe, Geltungsbereiche, Überprüfung, Zugang ohne Konto) | mit Etappe 10 | Offen |
| Ablauf bei Datenschutzverletzungen (DB B13): Betroffene über Protokoll und Zuweisungen bestimmbar | Betriebskonzept | Offen |
| Festlegung der Aufbewahrungsfristen durch die Organisation (E40) | vor Produktivbetrieb | Offen |
| Restrisiko und Ersatzmassnahmen von Registry bis zur Umstellung (E50) | Registry | Offen |

## 6. Ergebnis

| Punkt | Ergebnis | Status |
| --- | --- | --- |
| Folgenabschätzung nötig | Ja (DB-Standard B10: das Modell steuert den Zugang zu besonders schützenswerten Daten und stellt Personendaten vielen Personen online bereit) | Im Test (dieser Entwurf) |
| Restrisiko | Aus Sicht des Projekts erst tragbar, wenn (a) die Massnahmen der für das jeweilige Modul nötigen Etappen umgesetzt und geprüft sind (2b, 2c, 5; mit Ident zusätzlich 3, mit Übertritt 4; für Risiko 15 und 21 auch 8 und 10 oder eine dokumentierte Ersatzmassnahme), (b) der Sicherheitsnachweis vorliegt und (c) O3, O4 und O7 geklärt sind. Mit dem heutigen Stand (nur 2a) ist ein Produktivbetrieb des neuen Modells nicht vorgesehen | Offen (Urteil der verantwortlichen Stelle) |
| Vorabkontrolle nötig | Plattformbetrieb mit Ident: voraussichtlich ja. Lokaler Betrieb: nach der Folgenabschätzung des Moduls. Den Entscheid trifft die bzw. der Datenschutzbeauftragte | Offen (Bestätigung) |
| Einreichung | Durch das öffentliche Organ, das EduKSX einsetzt (Schule bzw. Schulgemeinde), in der Konzeptphase, spätestens vor dem Produktivbetrieb. Unterlagen nach Merkblatt: ISDS-Konzept, Folgenabschätzung auf dem Formular der Datenschutzbeauftragten, Rechtsgrundlagenanalyse; bei Auslagerung zusätzlich Nachweis der Geheimhaltungspflichten und Vertragsentwurf | Offen |
| Freigabe durch die verantwortliche Stelle (Kunde) | Name, Funktion, Datum | Offen |

## 7. Offene Punkte für Projektverantwortliche:r und Datenschutzbeauftragte

Diese Punkte kann das Projekt nicht selbst entscheiden. Projektverantwortliche:r hat am 18.12.2026 jeden Punkt
durchgesehen (Kacheln) und die Haltung des Projekts festgelegt. Die rechtliche Wertung bleibt bei der Fachperson, der
bzw. dem Datenschutzbeauftragten und dem öffentlichen Organ; die Spalte «Läuft weiter in» nennt, wo der Punkt
verfolgt wird. «Erledigt» heisst hier: Die Haltung des Projekts steht und der Punkt hat einen festen Ort.

| Nr. | Punkt | Wer | Haltung des Projekts (18.12.2026) | Läuft weiter in | Status |
| --- | --- | --- | --- | --- | --- |
| O1 | Bewertung der Risiken und Restrisiken (Abschnitt 3) durch eine Fachperson prüfen | Fachperson | Die Bewertung des Projekts gilt als Arbeitsstand, bis die Fachperson geprüft hat | Architektur #22 | In Arbeit |
| O2 | Bestätigen, ob die Vorabkontrolle nötig ist, und ob Ident und Rollenmodell gemeinsam eingereicht werden | Datenschutzbeauftragte:r | Das Projekt geht im Plattformbetrieb von einer Vorabkontrolle aus und bereitet Ident und Rollenmodell als ein Paket vor | #244, Ident #42 | In Arbeit |
| O3 | Rechtsgrundlagenanalyse je einsetzendem Organ (Zuweisungen, Protokolle, Zugang ohne Konto, Übertritt zwischen Gemeinden) | öffentliches Organ | Das Projekt liefert eine Vorlage ([VORLAGE-RECHTSGRUNDLAGENANALYSE.md](VORLAGE-RECHTSGRUNDLAGENANALYSE.md)); das Organ füllt sie aus und verantwortet sie | #241 | Im Test |
| O4 | Aufbewahrungsfristen der Protokolle (E40: 12 Monate bzw. 5 Jahre) und Verhältnis zur Löschung nach Kontolöschung (Risiko 17) | öffentliches Organ, Fachperson | Die Fristen nach E40 bleiben; nach einer Kontolöschung bleibt in Protokollen und Zuweisungshistorie nur eine nicht rückführbare Referenz. Im Konzept als E104 a, umgesetzt mit F104 (Core #397). Das Organ bestätigt die Fristen | Architektur #235, Core #397 | Im Test; Bestätigung der Fristen durch das Organ Offen |
| O5 | Protokollierung der Mitarbeitenden: Vereinbarkeit mit dem Personalrecht und Information der Mitarbeitenden (Risiko 9) | öffentliches Organ | Das Projekt liefert eine Musterinformation ([MUSTERINFORMATION-PROTOKOLLIERUNG.md](MUSTERINFORMATION-PROTOKOLLIERUNG.md)); das Organ prüft das Personalrecht und passt an | #242 | Im Test |
| O6 | Zugang ohne Konto für Eltern und Lernende: zulässige Kanäle für Link und Code, Information der Betroffenen, Umgang mit Minderjährigen (Risiko 6) | öffentliches Organ, Fachperson | Die Kanäle gelten mit E44, E70 und E71 als entschieden; seit E103 genügt der Zugangscode aus dem Brief nie allein (Einmalcode je Sitzung per E-Mail oder SMS an eine Adresse je Zugang, gelöscht mit dessen Ende, E103 e; ohne E-Mail und SMS persönlich oder am Telefon, E103 f; Core #391). Lernende erhalten vorerst keinen eigenen Zugang, er läuft über die Eltern (E80, E104 c). Das Projekt liefert eine Musterinformation ([MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md](MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md)); das Organ passt sie an | #243, #391, Architektur #233, #235 | Im Test |
| O7 | Notfallzugriff ohne vorgängige Zweitfreigabe (nachträgliche Sichtung nach E42): genügt das? (Risiko 8) | Datenschutzbeauftragte:r | E42 bleibt; die Frage geht ausdrücklich in die Unterlagen der Vorabkontrolle | #244 | Offen |
| O8 | Einordnung der Merkmale «automatisierte Einzelentscheidungen» und «systematische Überwachung» (Abschnitt 4) | Datenschutzbeauftragte:r | Beide eher nein, mit der Begründung aus Abschnitt 4; die Frage geht in die Unterlagen der Vorabkontrolle | #244 | Offen |
| O9 | Inhalte auf das Formular der Datenschutzbeauftragten übertragen; ISDS-Konzept erstellen | öffentliches Organ mit Projekt | Als Entwurf vorbereitet, gemeinsam mit Ident: [vorabkontrolle/](vorabkontrolle/README.md) (Formular, ISDS-Konzept, Fragen F1–F3 zu O2, O7 und O8). Das Organ überträgt, ergänzt und reicht ein | #244 | Im Test |
| O10 | Begriffe und Verweise nach Inkrafttreten des totalrevidierten IDG prüfen | Projekt | Für alle Repos an einem Ort vorgemerkt | Architektur #234 | Offen |
| O11 | Einstufung von Zuweisungen mit `pupil` oder `relation`, zugehörigen Protokolleinträgen und dem Feld «Grundlage» als besondere Personendaten; Folgen für das Leseprotokoll (DB B11) und die Aufbewahrung | Fachperson | Dauerhaft wie besonders schützenswert, mit Leseprotokoll nach B11; im Code schon so eingestuft (`DataClass::Sensitive`). Im Konzept als E104 b (Core #397); die Bestätigung durch die Fachperson bleibt bei Architektur #22 | Architektur #235, #22, Core #397 | Im Test |
| O12 | Sicherheitsprotokoll enthält bei Feldern mit erhöhtem Schutz (E77, #282) je Zugriff die technischen Referenzen der betroffenen Datensätze (meist Lernende, nur UUID oder ULID), Merkmal und Zweckkategorie; Aufbewahrung 12 Monate, Exporte 5 Jahre. Datentabelle (Abschnitt 2) ergänzen; Auskunft nach Datensatz-Referenz (§ 20 IDG) und Erkennung auffälliger Zugriffe (E77 s) klären | Fachperson | Referenzen nur als UUID oder ULID; Auskunft und Auswertung als Folge-Issue | #282 | Offen |
| O15 | Auskunft über Bekanntgaben (F89, #317): Abfrage nach Referenz des Datensatzes und ob die Auskunft bei Polizei, KESB oder laufenden Verfahren eingeschränkt oder aufgeschoben wird | Fachperson | Abfrage nach Referenz als Folge (#299, F81 c) | #317 | Offen |
| O16 | Bekanntgabe nach dem Vergessen eines Kontos (F89, #317): Steht die UUID eines vergessenen Kontos in einer Bekanntgabe, wird der Eintrag mit `SecurityLog::forget()` zur leeren Hülle; Grundlage und Kategorie gehen vor Ablauf der 5 Jahre verloren, ausser ein Halt läuft | Fachperson | Verhalten wie bei allen Einträgen (Löschung geht vor); ob Bekanntgaben als Hülle mit Anzahl erhalten bleiben sollen, ist **ZU PRÜFEN** | #317 | Offen |
| O17 | Mindestanzahl einer zusammengefassten Bekanntgabe ohne Referenzen (F89, #317): ab Werk 5 Datensätze (`Disclosures::MIN_AGGREGATE`) | Fachperson | Wert 5 als Vorgabe; Bestätigung **ZU PRÜFEN** | #317 | Offen |
| O13 | Datensicherung im Core (Risiken 24 bis 28): Erweitert der Baustein die Vorabkontrolle? Genügen 30 Tage Verbleib gelöschter Daten in Snapshots? Meldepflicht bei Verlust eines Dumps oder Schlüssels | Fachperson, Datenschutzbeauftragte:r | Die Frage geht als F4 in die Unterlagen der Vorabkontrolle; bis zur Antwort bleibt der Download auf `prod` ausgeschaltet | #279, Architektur Prüfauftrag Frage 14 | Offen |
| O14 | Verzeichnis der Bearbeitungen und Information der Organisationen um die Datensicherung ergänzen (Zweck des Downloads: Umzug einer Instanz; Löschregister; Fristen) | öffentliches Organ | Textbausteine in [DATENSICHERUNG-KOPIEN.md](DATENSICHERUNG-KOPIEN.md) | #279 | Im Test |
| O18 | Bestandsabgleich mit Ident (#310, KONZEPT-BESTANDSABGLEICH): Vermerke mit Konto-ID, Organisation, Status, Stand-Kennung und Zeitpunkten, ohne Subjekt; gelöscht beim Aufheben, mit der Ausführung, mit dem Konto und ohne Verknüpfung. Empfänger der Anfrage: Ident (Subjekt, Organisation). Protokoll pseudonym. Rechtsgrundlage der Abfrage, Nachtrag der Folgenabschätzung je Modul und Vorabkontrolle sind ZU PRÜFEN | Fachperson, Datenschutzbeauftragte:r | Ab Werk ausgeschaltet; Löschung bei `unknown` erst nach Klärung der Stabilität der Subjekte (Auflage C10) | Architektur #245 (§4.5) | Offen |
| O19 | Bestandsabgleich: Die handelnde Person bei Freigabe, Verwerfen, Schwellen und Aufheben steht nur als UUID im Sicherheitsprotokoll; der Core prüft sie nicht gegen ein Verzeichnis des Betriebs, der Grund ist Freitext (ohne Namen) | Projekt, Betrieb | Berechtigung organisatorisch im Betriebshandbuch regeln (MarKusSX-Operation) | #310 | Offen |
| O20 | Eingeschränkte Bearbeitung: Darf an der Antwort auf einen Schreibversuch erkennbar sein, dass die Bearbeitung eingeschränkt ist (Reihenfolge der Prüfung)? | Fachperson | Nein für alle ohne Lese- und Schreibrecht: Mandant und Leserecht zuerst (E93 a). Ja für Konten nur mit Schreibrecht (E101 a, entschieden am 18.12.2026): Sie erkennen den Zustand ohnehin am gescheiterten Schreibzugriff | #338, #346, Architektur Prüfauftrag Frage 18 | Offen |
| O21 | Eingeschränkte Bearbeitung: Fristen des Protokolls (5 Jahre bzw. 12 Monate) und Verbleib von Datensatz-Referenz und Geschäftsnummer nach dem Löschen des Datensatzes | Fachperson, öffentliches Organ | Gestuft nach E93 b; der Eintrag zum Entfernen nennt den Datensatz nicht | #338, Architektur Prüfauftrag Frage 19 | Offen |
| O22 | Eingeschränkte Bearbeitung an kleinen Schulen: Bestätigung der Aufhebung durch das Schulpräsidium; mit Ident Meldung der Besetzung als Stufe ohne Kennungen. Erweitert der Baustein die Vorabkontrolle? | Fachperson, Datenschutzbeauftragte:r | Nur das Schulpräsidium, ohne Einsicht in Datensatz und Inhalt (E84 h, E93 c) | #339, EduKSX-Ident #102, Architektur Prüfauftrag Fragen 17 und 20 | Offen |
| O23 | Protokoll der Plattform: Aufgabe und Grundlage des Lesens schulübergreifender Einträge durch den Betreiber (Bearbeiten im Auftrag); Regelung im Vertrag; Erweitert es die Vorabkontrolle? | Fachperson, Datenschutzbeauftragte:r, öffentliches Organ | Kein produktives Lesen vor der Klärung (E95, PP12) | #333, Architektur Prüfauftrag Frage 21 | Offen |
| O24 | Protokoll der Plattform: Karenz von 12 Monaten nach dem Ende der Betriebsrolle; Auskunft zu zweit bei Betreibern ohne dritte Person | Fachperson | Karenz 12 Monate, je Konto und nicht je Person (F96 c); ohne dritte Person nur Auskunft (E95 d, e) | #343, Architektur Prüfauftrag Frage 21 | Offen |
| O25 | Protokoll der Plattform: Information der Schulen, wenn Konten ihrer Angehörigen nach einem Vorfall gesichtet werden; Fristen je Kategorie und der Exportdatei | Fachperson, öffentliches Organ | Meldung von Export und Auskunft an die auftraggebende Stelle (E95 f); Fristen nach E40 | #333, Architektur Prüfauftrag Frage 21 | Offen |
| O26 | Bestandsabgleich: Jedes Modul muss `isSuspended()` bzw. `loginBlocked()` bei Sitzung, Zugriff und «Angemeldet bleiben» prüfen und `suspend()` Sitzungen sofort beenden lassen (Auflage C2); Nachweis je Modul vor dem Einschalten | Projekt | Gehört in die Übernahme je Modul | #310 | Offen |
| O27 | Empfänger der Meldung `PlatformAuditReported` (Plattformbetrieb und «auftraggebende Stelle» bei Einträgen ohne Organisation) und Frist der Exportdateien (PP7, PP11) | Betreiber, Module | Systemprüfung meldet fehlenden Empfänger als Fehler | Architektur RO16 | Offen |
| O28 | Auskunft zu zweit: Personen des Plattformbetriebs erhalten Protokolldaten einer betroffenen Person (Ausnahme zu E47, begründet mit PP6); Vorgänge mit Konto und Geschäftsnummer können bis zu 24 Stunden und in Sicherungen länger bestehen; Namen in Geschäftsnummer oder Begründung lassen sich technisch nicht ausschliessen (Hinweis «nie Namen») | Fachperson | Nur ohne dritte Person, Bestätigung durch eine zweite Person, Vorgang gelöscht | Architektur RO16 | Offen |
| O29 | Abfrage der Besetzung mit `rights: ["access.audit.hold"]` weicht von EduKSX-Architektur §8a ab: Ident erfährt den Zeitpunkt, zu dem das Schulpräsidium einen Halt bestätigen will (Risiko 41). Beurteilung der Abweichung und der Fristen | Fachperson | Nur Stufe, keine Kennungen, kein Speichern; beschlossen in KONZEPT-IDENT IA8 (Architektur PR 276) | #22 | Offen |
| O30 | Halt im Betrieb mit Ident: Das Recht `access.audit.hold` kommt nur an, wenn die Zuordnung des Moduls den Funktionsrollen der Vorlage eine Modulrolle gibt (E102 h); das Modul braucht den Scope `ident:access.staffing`. Zwei Konten derselben Person verhindert der Code weiterhin nicht. Geht `ident.user.deleted` für eine Kennung ohne lokale Verknüpfung verloren, bleibt sie in offenen Anträgen bis zu deren Verfall (30 Tage) und im Protokoll bis zur Frist | Projekt, Module | Warnung bei der Prüfung der Anmeldung (P5, E102 h entschieden: über die Zuordnung) | #320 | Offen |
| O31 | Auskunft aus dem Sicherheitsprotokoll (#434): Die Schule gibt Auskunft, der Plattformbetrieb liefert ihr den Teil ohne Organisation zu. Zu bestätigen: Zuständigkeit; ob die Schule diesen Teil einsehen darf oder er verschlossen bzw. direkt an die Person geht; Identitätsprüfung, Übergabekanal und Löschfrist; Hinweis auf andere Schulen; Umgang mit gelösten Verknüpfungen; wer Einträge einer gelöschten Organisation bis zum Fristablauf lesen darf | Fachperson Datenschutz, öffentliches Organ | Schule gibt Auskunft, Umfang steht in der Auskunft | #434 | **OFFEN** |
| O32 | Lokale Zuweisungen neben Ident (E108, #442): Einsatz ausserhalb von test erst mit allen Bedingungen aus F108 q, technisch erzwungen. Zu bestätigen: Fristen von 30 Tagen (Übergang), 12 Monaten (Ruhen) und 30 bzw. 7 Tagen (Servicekonto ohne verantwortliche Person) | Fachperson | Fristen wie im Konzept, ZU PRÜFEN | #22 | Offen |
| O33 | Lokale Zuweisungen neben Ident: Eine Person mit zwei Konten kann Rollen aus beiden Quellen haben, nie in derselben Sitzung; technisch nicht erkennbar. Genügt es, dass jedes Modul das Restrisiko in seine Folgenabschätzung aufnimmt? | Fachperson | Ja, mit Hinweis in der Anleitung | #22 | Offen |
| O34 | Kopie einer Sperre aus Ident nach dem Lösen der Verknüpfung (E108, #442): Konto im Modul und Kennung aus Ident; Zweck ist allein, die Aufhebung durch Ident nachzuvollziehen. Genügt die Aufbewahrung bis zur Aufhebung oder Löschung ohne Höchstfrist? | Fachperson | Bis zur Aufhebung oder Löschung, Höchstfrist ZU PRÜFEN | #22 | Offen |
| O35 | Ruheregister (F108 m, #442): Konto-, Zuweisungs- und Organisations-ID mit Zeitpunkt, verschlüsselt ausserhalb der Datenbank; Zweck allein die Wiederherstellung. Aufbewahrung und Kürzung ungeklärt, auch für abgelöste Register und gelöschte Konten | Fachperson, Projekt | Nichts kürzen, bis das Verfahren steht; Vorschlag: 12 Monate plus längste Aufbewahrung einer Sicherung | #22 | Offen |
| O36 | Zugangsrolle (E109, #470): Mitarbeitende erhalten bei der ersten Anmeldung über Ident ein Konto im Modul. Zu bestätigen: Fristen (30 Tage Ruhen, 12 Monate ohne Anmeldung) und ihr Verhältnis zu BA6, der Ausschluss von Lernenden über die Funktionsrolle (GR7) und ob minderjährige Berufslernende der Verwaltung die Zugangsrolle erhalten (GR2). Die Angaben beim Konto und die Löschung beschreibt die Folgenabschätzung des Moduls | Fachperson, Module | Wie EduKSX-Architektur GR6 bis GR8 | #22 | Offen |
| O37 | Personen, die ein Konto geändert haben (E112, #477): Ihre Konto-ID steht bei der Sperre zum neuen Verknüpfen. Weg der Auskunft an sie und Höchstfrist festlegen (§§ 5, 20 IDG) | Fachperson, Projekt | Bis zur neuen Verknüpfung oder Löschung eines der beiden Konten | #22 | Offen |

## 7a. Nachtrag: Anmeldung Stufe 2 (#86, #95)

Grundlage: [KONZEPT-ANMELDUNG](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-ANMELDUNG.md)
AN7 bis AN11 (§2 NK, §3a PK, §3b RG, §3c ZF, §4 FA), beschlossen am 18.12.2026. Der Nachtrag ist vor dem Bau
geschrieben; der Status nennt den Stand im Core und wird mit den Issues #351 bis #354 und #95 nachgeführt. Die
Bewertung ist ein Vorschlag des Projekts (O1). Bisher verwies Abschnitt 1.1 die Anmeldung ganz an Ident; mit der
Stufe 2 führt der Core selbst zwei Tabellen mit Personendaten.

**Daten, die neu im Core liegen**

| Bestand | Inhalt | Löschung | Status |
| --- | --- | --- | --- |
| Passkeys (`auth_passkeys`, #351) | Konto, zufällige Benutzerkennung, Kennung und öffentlicher Schlüssel des Passkeys, Zähler, Transportwege, Merkmal «synchronisierbar», Bezeichnung, Datum der Einrichtung und der letzten Nutzung. Keine biometrischen Daten, kein Gerätemodell | mit dem Konto; einzeln durch die Person | Offen |
| Offene Einladungen und Registrierungen (`account_requests`, #354) | Adresse (verschlüsselt) und Schlüssel-Hash, bei Selbstregistrierung allenfalls der Name, Rolle, Fristen, handelnde Konten, Version des Datenschutzhinweises, Hash des Links | Adresse, Name und Hashes sofort nach Annahme, Ablehnung, Widerruf oder Verfall; Rest nach höchstens 30 Tagen; unbestätigte Anfragen ganz | Offen |
| Stand der Passkey-Durchsetzung (`auth_passkey_enforcement_changes`, #396) | Stand, Grund des Wechsels, Zeitpunkt; keine Konto-ID. Das Merkmal `eduksx_passkey_required` aus dem Token wird nur im Speicher ausgewertet, nie abgelegt, protokolliert oder angezeigt | 1 Jahr, die geltende Zeile bleibt | Im Test |
| Sicherheitsprotokoll, neue Ereignisse | Abmelden, Notfallkonto, Passkey eingerichtet oder entfernt, Einladung, Freigabe, Ablehnung, Sperren, Zurücksetzen; feste Feldliste, nie Adresse, Hash, Kennung des Passkeys oder Token | 1 Jahr; Freigabe und Ablehnung 5 Jahre | Offen |

**Risiken und Massnahmen**

| Nr. | Risiko | W | S | Massnahmen | Restrisiko | Status |
| --- | --- | --- | --- | --- | --- | --- |
| AS1 | **Kontoübernahme durch eine einzelne Admin:** Sie setzt den zweiten Faktor eines Kontos zurück und verschafft sich danach Zugang. Die Datenschutzprüfung zum Plan verlangte eine zweite Person; entschieden ist «eine Person genügt» (AN10) | mittel | hoch | ZF1 bis ZF7: frischer eigener Faktor; nicht für sich selbst, Notfallkonten oder Konten mit gleichen oder höheren Rechten; Sitzungen enden; neuer Faktor nur durch die Person über einen Link an ihre bisherige Adresse; wer zurücksetzt, kann 24 Stunden lang weder Adresse noch Passwort desselben Kontos ändern; Meldung an die Person und an eine Funktionsadresse; Begrenzung je handelnder Person; Protokoll | mittel (bewusst getragen; nachgelagerte statt vorgängige Kontrolle) | Offen |
| AS2 | Einladungen oder Registrierungen werden missbraucht, um fremden Adressen Mails zu schicken | mittel | tief | RG7: Begrenzung je Adresse, Herkunft, einladender Person und Organisation; kein Freitext und kein Name in Mails; keine Erinnerungen; erlaubte Domänen | tief | Offen |
| AS3 | Antworten verraten, ob jemand ein Konto hat (Aufzählung) | mittel | mittel | RG7, PK6: gleiche Antwort, nicht unterscheidbare Antwortzeit; keine Liste der Passkeys vor geprüftem Passwort; Auskunft «Adresse vergeben» nur in der eigenen Organisation (RG9) | tief | Offen |
| AS4 | Adressen von Personen, die nie ein Konto erhalten, bleiben liegen | mittel | mittel | RG4 bis RG6: Konto erst nach Annahme bzw. Freigabe; sofortige Löschung nach Abschluss; unbestätigte Anfragen ganz gelöscht | tief | Offen |
| AS5 | Bekanntgabe an Google oder Microsoft bei der Anmeldung (Zeitpunkt und Dienst der Anmeldung, bei `max_age` auch die erneute Anmeldung) | hoch | mittel | FA1 bis FA5: minimale Scopes, kein `login_hint`, `hd` und `acr`/`amr` nur geprüft und nicht gespeichert; Anerkennung des Faktors ab Werk aus; Vertrag und Standort vor dem Einschalten (FA7). Umgesetzt mit Core #353 | mittel, abhängig vom Vertrag der Schule | Im Test |
| AS6 | Synchronisierte Passkeys liegen beim Anbieter der Plattform; wer dessen Konto übernimmt, erhält den Passkey | tief | hoch | PK3, PK5, NK3: Information der Betroffenen; Notfallkonten nur gerätegebunden, soweit das Gerät es meldet; Benutzerverifikation Pflicht für die Anrechnung als zweiter Faktor | mittel | Offen |
| AS7 | Notfallkonten werden im Alltag genutzt, oder ihre Nutzung bleibt unbemerkt | tief | hoch | NK1 bis NK6: genau zwei, nicht personengebunden, Zugang versiegelt; Meldung an zwei Funktionsadressen ohne Personendaten; Protokoll; Versandfehler sichtbar | tief | Offen |
| AS8 | Die Benutzerverwaltung zeigt mehr als nötig (z. B. letzte Anmeldung) oder dient der Überwachung von Mitarbeitenden | mittel | mittel | feste Feldliste für `accounts.view` ohne letzte Anmeldung, ohne Einzelheiten zu Passkeys, ohne Export; Rechte `accounts.*` privilegiert | tief | Offen |
| AS9 | Ein älterer zweiter Faktor gilt bei der Bestätigung über Ident als frisch, weil `auth_time` nur die letzte Prüfung nennt | mittel | hoch | `second_factor` ab Werk aus; Einschalten für Ident ausserhalb von test erst nach der Erprobung (Core #402, `docs/plan/PLAN-402-faktor-ueber-amr-2026-12.md` G1) | tief, sobald erprobt | Offen |
| AS10 | Das Sicherheitsprotokoll zeigt bei einer abgewiesenen Anmeldung oder Bestätigung, dass ein Konto unter der Passkey-Pflicht stand (#396) | mittel | tief | fester Grundcode ohne Wert des Merkmals; Eintrag zur Aufklärung nötig (PM8); erfolgreiche Anmeldungen nennen die Art des Belegs nicht; 1 Jahr | tief | Im Test |
| AS11 | Der Steckbrief zeigt öffentlich, ob ein Modul die Passkey-Pflicht durchsetzt (PD10, #413) | mittel | tief | nur der Stand, keine Zahlen und keine Personen; `noindex`, Abruf begrenzt | tief (bewusst getragen) | Im Test |
| AS12 | Die Durchsetzung greift nicht für alle Sitzungen sofort: Eine laufende Sitzung gilt bis zu ihrem Ende, höchstens 12 Stunden (PM5) | mittel | mittel | heikle Aktionen verlangen eine Bestätigung bei Ident, die höchstens 10 Minuten gilt; Module mit eigener Bestätigungsseite fragen `stepUpProvider()` ab | tief, sobald die Module angepasst sind | Offen |
| AS13 | Personen werden ausgesperrt, weil Ident das Merkmal nicht liefert oder die Anerkennung des Faktors ausgeschaltet wird | tief | mittel | Einschalten nur mit eigenem Beleg und zwei Notfallkonten; eigene Störungsmeldung und Meldung an den Betrieb; Notfallbefehl auf dem Server | tief, sobald erprobt | Offen |
| AS14 | Der Passkey-Beleg ist nicht eindeutig, wenn der Anmeldedienst U2F als zweiten Faktor zulässt (PP-O6 e) | tief | mittel | U2F im Anmeldedienst abschalten; Erprobung vor dem Einschalten (EduKSX-Ident #118, T2) | tief, sobald erprobt | Offen |
| AS15 | Die Verknüpfung eines bestehenden Kontos mit Ident bestätigt die Person noch mit dem lokalen Passwort statt mit dem Passkey (PP8, letzter Satz) | tief | hoch | vor dem Einschalten alle Konten verknüpfen oder PP8 umsetzen (#424); privilegierte Konten zusätzlich mit zweitem Faktor | mittel, bis umgesetzt | Offen |

**Offene Punkte zum Nachtrag**

| Nr. | Punkt | Wer | Läuft weiter in | Status |
| --- | --- | --- | --- | --- |
| AO1 | Muss der Nachtrag in die Vorabkontrolle (zusammen mit O2)? | Datenschutzbeauftragte:r | #244 | Offen |
| AO2 | Rechtsgrundlage der Selbstregistrierung je Schule (RG11) | öffentliches Organ, Fachperson | Architektur #22 | Offen |
| AO3 | Vertrag, Datenstandort und Zugriff aus dem Ausland bei Google und Microsoft (FA7); bei Spam-Schutz über einen fremden Dienst ebenso | öffentliches Organ | Vorlage Rechtsgrundlagenanalyse (O3) | Offen |
| AO4 | Beurteilung von AS1: Genügt die nachgelagerte Kontrolle (ZF7), oder verlangt die Fachperson eine zweite Person? | Fachperson | Architektur #22 | Offen |
| AO5 | Information der Betroffenen um Passkeys (PK3), Registrierung und Anmeldung über Google bzw. Microsoft ergänzen | öffentliches Organ, Modul | je Modul | Offen |

## 8. Nachführen

Diese Abschätzung wird nachgeführt, wenn eine Etappe in den Test geht, wenn das Konzept eine neue Datenkategorie,
einen neuen Empfänger oder einen neuen Zugangsweg einführt (z. B. Konten für Lernende, Auswertung ungenutzter Rechte),
und vor jedem Produktivstart eines Moduls mit dem neuen Modell.

## 9. Quellen

- Gesetz über die Information und den Datenschutz des Kantons Zürich (IDG, LS 170.4), § 10; Verordnung (IDV,
  LS 170.41), § 24 (bisheriges Recht)
- Datenschutzbeauftragte des Kantons Zürich: Merkblatt «Datenschutz-Folgenabschätzung» (V 2.1, Oktober 2025) und
  Merkblatt «Vorabkontrolle» (V 3.1, Oktober 2025), [datenschutz.ch](https://www.datenschutz.ch)
- EduKSX-Architektur: DB-Standard B10, B11, B13; KONZEPT-DATENSCHUTZ-ZH; Vorlage `DATENSCHUTZ-FOLGENABSCHAETZUNG.md`

## 10. Verlauf

- 2026-12-23: Nachträge zu Ident (E110 bis E112, F112; #472, #476, #477, #485): neu `identity_link_blocks.triggered_by_ids` (siehe Sperre zum neuen Verknüpfen) und `resumed_at` an den Zuweisungen. Der Tag `valid_from` steht nur im verschlüsselten Zustand der Sitzung, höchstens 12 Stunden; ein ID-Token mit Angaben zur Person wird nicht mehr aufbewahrt.
- 2026-12-23: Zugangsrolle eines Moduls (E109, F111; #470): kein neuer Datenbestand im Core, offener Punkt O36.
- 2026-12-23: Bezeichnung des Ident-Kontos beim Verknüpfen (#455): Datenbestand, ab Werk aus.
- 2026-12-23: Lokale Zuweisungen neben Ident (E108, F108; #442): zwei Datenbestände, offene Punkte O32 bis O34. Zweiter Teil: Ruheregister und verantwortliche Person der Servicekonten, O32 angepasst, O35 neu.
- 2026-12-18: Halt und eingeschränkte Bearbeitung im Betrieb mit Ident (E102, F102; #320, #339): Risiken 41 bis 43, offene Punkte O29 und O30.
- 2026-12-18: Eingeschränkte Bearbeitung, Punkte aus #346 (E101, F101): Risiko 29 und O20 um das Konto nur mit Schreibrecht ergänzt; Leeren der Datensatz-Referenz (#372) und Protokoll des abgewiesenen Schreibversuchs (#373) offen, Frage 19.
- 2026-12-18: Umsetzung Protokoll der Plattform (#343, F96): Risiken 37, 38, 40 im Test; neu O27 (Empfänger der Meldung, Frist der Exportdatei) und O28 (Auskunft zu zweit); doppelte O20 des Bestandsabgleichs neu O26.
- 2026-12-18: Sicherheitsprotokoll der Plattform und Plattformrollen ergänzt (E95, F84 c; #333): zwei Datenbestände, Risiken 35 bis 40, offene Punkte O23 bis O25.
- 2026-12-18: Eingeschränkte Bearbeitung ergänzt (E84, E93, F87 f; #330): Datenbestand, Risiken 29 bis 34, offene Punkte O20 bis O22.
- 2026-12-18: Nachtrag 7a Anmeldung Stufe 2 (#86, #95): neue Bestände, Risiken AS1 bis AS8, offene Punkte AO1 bis AO5; Abschnitt 1.1 angepasst.
- 2026-12-18: Bekanntgaben an Stellen ohne Anmeldung (F89, #317): Datenbestand und O15.
- 2026-12-21: Risiko 6 und O6 um E103 (Zugangscode nur mit Einmalcode je Sitzung, #391) ergänzt; Risiko 17, O4 und O11 um E104 und F104 (nicht rückführbare Referenz nach der Kontolöschung, #397).
- 2026-12-18: O18 Bestandsabgleich mit Ident (#310).
- 2026-12-18: Lernende vorerst ohne Zugang ohne Konto (E80, #314); Zugriffe mit besonders schützenswerten Rechten 5 Jahre im Sicherheitsprotokoll (E81, #315).
- 2026-12-18: Nachtrag Datensicherung im Core: Risiken 24 bis 28, O13, O14 (#279).
- 2026-12-18: Risiko 8 um die Umsetzung des Notfallzugriffs im neuen Rollenmodell ergänzt (#316, Auflagen Q1–Q14); O7 bleibt offen.
- 2026-12-18: O5 verweist auf die Musterinformation Protokollierung (#242).
- 2026-12-18: O9 als Entwurf vorbereitet: Unterlagen für die Vorabkontrolle unter [vorabkontrolle/](vorabkontrolle/README.md) (#244).
- 2026-12-18: O3 und O6 verweisen auf die Vorlage Rechtsgrundlagenanalyse (#241) und die Musterinformation Zugang ohne Konto (#243).
- 2026-12-18: Zeile «Zugang ohne Konto» an den Baustein angeglichen (#149).
- 2026-12-18: Risiko 6 um E70 (Code auf Anforderung über denselben Kanal) und E71 (Zugangscode) ergänzt; O6 bleibt offen.
- 2026-12-18: O1 bis O11 mit Projektverantwortliche:r durchgesehen; Haltung des Projekts und Ort der Weiterarbeit je Punkt eingetragen (#176).
- 2026-12-18: angelegt als Entwurf (#176), auf Grundlage von Konzept 1.15; Auflagen der unabhängigen Datenschutzprüfung
  eingearbeitet (Risiken 18–23, O11, Bedingungen für das Restrisiko, Status je Risiko geschärft).
