# Vorlage: Rechtsgrundlagenanalyse zum Rollen- und Berechtigungsmodell (Core)

Stand: 2026-12-18 · Grundlage: [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) Version 1.17,
[DATENSCHUTZ-FOLGENABSCHAETZUNG.md](DATENSCHUTZ-FOLGENABSCHAETZUNG.md) (O3) · Issue #241 · Status der Vorlage: **Im Test**

**Wozu diese Vorlage dient:** Ein öffentliches Organ, das EduKSX einsetzt, muss für jede Bearbeitung von Personendaten
eine gesetzliche Grundlage nennen können (Gesetzmässigkeit nach IDG Kanton Zürich) und sie für die Vorabkontrolle
belegen. Die Vorlage nimmt Ihnen den Aufbau ab: Zweck, Datenkategorien und betroffene Personen sind aus dem
Rollenmodell vorbereitet. **Die Rechtsgrundlage tragen Sie selbst ein.** Das Projekt gibt keine Rechtsauskunft und
setzt in diese Vorlage keine Gesetzesstellen ein. Ob eine Grundlage genügt, entscheiden das Organ, seine
Rechtsdienst- oder Fachperson und die bzw. der Datenschutzbeauftragte.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. Für die Zeilen unten setzt das Organ den Status; die
Vorbelegung lautet «Offen».

## So füllen Sie die Vorlage aus

1. Kopieren Sie dieses Dokument in Ihre eigene Ablage (nicht ins öffentliche Repository) und tragen Sie den Namen
   des Organs, die verantwortliche Person und das Datum ein.
2. Prüfen Sie je Zeile in Abschnitt 2, ob Zweck, Datenkategorien und betroffene Personen für Ihren Einsatz stimmen,
   und passen Sie an, wo Ihr Einsatz abweicht (z. B. lokaler Betrieb statt Plattformbetrieb).
3. Tragen Sie in der Spalte «Rechtsgrundlage des Organs» die Grundlage ein, mit Fundstelle und Wortlaut oder Verweis.
   Unterscheiden Sie, ob die Bearbeitung ausdrücklich geregelt ist, sich aus einer gesetzlichen Aufgabe ergibt oder
   auf Einwilligung beruht. Ist keine Grundlage auffindbar, schreiben Sie das so hin; die Zeile bleibt «Offen».
4. Halten Sie in «Bemerkungen» Verhältnismässigkeit, Fristen und Abweichungen fest und vermerken Sie Fragen an die
   Datenschutzbeauftragte bzw. den Datenschutzbeauftragten.
5. Legen Sie das ausgefüllte Dokument der Vorabkontrolle bei (zusammen mit der Folgenabschätzung und, wo nötig, mit
   dem Formular der Datenschutzbeauftragten).

Keine Personendaten eintragen: weder Namen von Betroffenen noch Beispiele aus dem Betrieb.

## 1. Angaben zum Organ

| Angabe | Eintrag des Organs |
| --- | --- |
| Öffentliches Organ (Schule, Gemeinde, Schulgemeinde, Kanton) | |
| Verantwortliche Person | |
| Fachperson (Rechtsdienst, Datenschutzberatung) | |
| Betriebsart (mit Ident im Plattformbetrieb / lokal im Modul) | |
| Eingesetzte Module | |
| Datum der Analyse und Version | |

## 2. Analyse je Bearbeitung

Die vier Bearbeitungen entsprechen den Vorgängen in der Folgenabschätzung (Abschnitt 1.2 und 1.3). Hinweise zu den
Datenkategorien: «Geltungsbereich `pupil` oder `relation`» (Zuweisung auf ein einzelnes Kind oder eine Beziehung) gilt im
Projekt dauerhaft wie besonders schützenswert (O11); das Organ bestätigt die Einstufung.

| Nr. | Bearbeitung | Zweck (vorbereitet) | Datenkategorien (vorbereitet) | Betroffene Personen (vorbereitet) | Rechtsgrundlage des Organs | Bemerkungen des Organs | Status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| B1 | **Zuweisungen** (Rollen, Zuordnungen, Anträge, Genehmigungen, Delegation, Sperren) | Jede Person und jedes System erhält nur die Rechte, die es für die Aufgabe braucht, im eigenen Geltungsbereich und befristet; Vergaben bleiben nachvollziehbar | Konto-Kennung, Funktionsrolle, Organisation, Geltungsbereiche (bei Lernenden und Beziehungen erhöhter Schutz), Beginn und Ende, Grundlage, Freigabe, antragstellende und genehmigende Person; technische Kennungen im Sperrstand | Mitarbeitende, Behörden und Externe; bei Geltungsbereich auf ein Kind mittelbar Lernende und Eltern | *vom Organ einzutragen* | | Offen |
| B2 | **Protokolle** (Sicherheitsprotokoll der Zugriffe und der Rechteverwaltung) | Zugriffe auf heikle Daten und Änderungen der Rechte sind nachvollziehbar; Missbrauch lässt sich erkennen und klären | Kennung der handelnden Person, Zeitpunkt, Recht, Organisation, Entscheid, Anlass; keine Inhalte, keine Codes oder Links; Aufbewahrung nach Vorgaben ab Werk (E40), vom Organ anpassbar | Mitarbeitende, Servicekonten, Plattformbetrieb; Gäste mit ihrer Sitzungs-Kennung; mittelbar Lernende, deren Daten zugegriffen wurden | *vom Organ einzutragen* | Personalrecht prüfen (vgl. Musterinformation für Mitarbeitende, #242) | Offen |
| B3 | **Zugang ohne Konto** (Link, Einmalcode, Zugangscode, Gastsitzung) | Eltern und abgebende Lehrpersonen erhalten befristet und eng begrenzt Zugang zu einer Klasse im Übertritt oder zu den Angaben ihres Kindes, ohne dauerhaftes Konto | Zugangs-Kennung, Zweck, Funktionsrolle, Geltungsbereiche, Grundlage, Frist, Zustellkanal (Art, nicht Adresse), Hashes von Link und Codes, Sitzungs-Kennung, Zeitpunkte; jeder Zugriff protokolliert | Eltern, abgebende Lehrpersonen; mittelbar Lernende (Lernende erhalten vorerst keinen eigenen Zugang, er läuft über die Eltern) | *vom Organ einzutragen* | Umgang mit Minderjährigen und Information: Musterinformation #243 | Offen |
| B4 | **Übertritt zwischen Gemeinden** (Zuweisungen und Zugänge über Organisationsgrenzen) | Abgebende und aufnehmende Organisation geben die für den Übertritt nötigen Zugriffe frei; Zuweisungen enden mit dem Abschluss | Wie B1 und B3, zusätzlich Bezug auf die abgebende und die aufnehmende Organisation, Übertritts-Kennung und Klasse; externe Personen nur mit bestätigter Zuweisung der Zielorganisation | abgebende Lehrpersonen, Eltern, Mitarbeitende der aufnehmenden Schule; mittelbar Lernende | *vom Organ einzutragen* | Bekanntgabe zwischen Organen: Grundlage beider Seiten prüfen | Offen |

## 3. Fragen je Bearbeitung

Die Fragen helfen, die Spalten «Rechtsgrundlage» und «Bemerkungen» zu füllen. Beantwortet wird je Bearbeitung B1 bis B4.

| Nr. | Frage | Hinweis | B1 | B2 | B3 | B4 |
| --- | --- | --- | --- | --- | --- | --- |
| F1 | Welche gesetzliche Aufgabe des Organs erfordert die Bearbeitung? | Aufgabe und Fundstelle nennen | | | | |
| F2 | Ist die Bearbeitung in einem Gesetz im formellen Sinn geregelt, oder genügt die gesetzliche Aufgabe? | Bei besonderen Personendaten gelten strengere Anforderungen; Einstufung selbst prüfen | | | | |
| F3 | Ist die Bearbeitung geeignet und erforderlich, und gibt es eine mildere Möglichkeit? | Verweis auf Abschnitt 2 der Folgenabschätzung | | | | |
| F4 | Gilt die Zweckbindung: Werden die Daten nur für den genannten Zweck verwendet? | Protokolle nicht zur Leistungskontrolle (B2) | | | | |
| F5 | Welche Fristen für Aufbewahrung und Löschung gelten, und stimmen sie mit den Vorgaben ab Werk überein? | Vorgaben ab Werk: Zugriffsentscheide 12 Monate, Rechteverwaltung und Notfallzugriff 5 Jahre (E40); Zugänge ohne Konto höchstens 90 Tage | | | | |
| F6 | Werden Daten an andere Organe oder Dritte bekannt gegeben? Auf welcher Grundlage? | Plattformbetrieb: Bearbeiten im Auftrag mit Vertrag prüfen | | | | |
| F7 | Wie werden die Betroffenen informiert? | Musterinformationen des Projekts anpassen (#242, #243) | | | | |
| F8 | Sind Einwilligungen nötig, und wie werden sie eingeholt und widerrufen? | Nur, wo keine gesetzliche Grundlage genügt | | | | |
| F9 | Bestehen weitere Vorgaben (Personalrecht, Schulrecht, Archivrecht)? | Vom Organ zu prüfen | | | | |

## 4. Ergebnis der Analyse

| Punkt | Eintrag des Organs | Status |
| --- | --- | --- |
| Für alle vier Bearbeitungen ist eine Rechtsgrundlage benannt | | Offen |
| Offene Lücken und geplante Schritte | | Offen |
| Beurteilung durch Fachperson (Name, Datum) | | Offen |
| Einreichung bei der bzw. dem Datenschutzbeauftragten (Datum) | | Offen |

## 5. Abgrenzung und Nachführen

- Die Vorlage deckt das Rollen- und Berechtigungsmodell des Core ab. Fachdaten der Module (Lernende, Förderung,
  Übertritt) und Konten in Ident haben eigene Analysen.
- Die Vorlage wird nachgeführt, wenn das Konzept eine neue Bearbeitung einführt (z. B. Konten für Lernende) oder wenn
  das totalrevidierte IDG in Kraft tritt (O10); die Verweise in dieser Vorlage nennen bewusst keine Paragrafen.
- Quellen: Folgenabschätzung (O3, Abschnitte 1.2, 1.3, 2), Konzept Rollen (E33, E40, E44, E49), Merkblätter der
  Datenschutzbeauftragten des Kantons Zürich zur Datenschutz-Folgenabschätzung und zur Vorabkontrolle.

## Verlauf

- 2026-12-18: angelegt (#241).
