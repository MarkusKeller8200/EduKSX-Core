# Formular «Datenschutz-Folgenabschätzung» – Inhalte zum Übertragen

Stand: 2026-12-18 · Erstellt von: Claude (Entwurf, #244) · Geprüft durch Fachperson: **OFFEN** ·
Freigabe durch die verantwortliche Stelle: **OFFEN**

Vorhaben: **Einsatz von EduKSX im Plattformbetrieb – zentrale Anmeldung und Kontenführung (EduKSX-Ident) mit dem
Rollen- und Berechtigungsmodell (EduKSX-Core).** Teil des Pakets [Unterlagen für die Vorabkontrolle](README.md).

Dieses Dokument enthält je Feld des Formulars der Datenschutzbeauftragten des Kantons Zürich einen Textvorschlag. Es
ersetzt das Formular nicht: Das öffentliche Organ überträgt die Inhalte in das aktuelle Formular, prüft und ergänzt
sie und unterschreibt. Alle Bewertungen und Kreuze sind Vorschläge des Projekts, keine Rechtsberatung. Felder in
[eckigen Klammern] füllt das Organ aus. Keine Personendaten in diesem Dokument.

Die Ziffern folgen dem Aufbau des Formulars (README, Abschnitt 4: vor dem Übertragen mit dem aktuellen Formular
vergleichen). Die ausführliche Herleitung steht in den Beilagen: Folgenabschätzung zum Rollenmodell
([DATENSCHUTZ-FOLGENABSCHAETZUNG.md](../DATENSCHUTZ-FOLGENABSCHAETZUNG.md), Risiken 1–23) und die Unterlagen von
[EduKSX-Ident](https://github.com/MarkusKeller8200/EduKSX-Ident/tree/main/docs).

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. «Im Test» heisst: Textvorschlag liegt zur Prüfung vor.

## 1. Angaben zum verantwortlichen Organ

| Feld | Inhalt | Status |
| --- | --- | --- |
| Verantwortliches Organ | [Name der Schule bzw. Schulgemeinde] | Offen |
| Kontaktperson | [Name, Funktion] | Offen |
| Telefon | [Telefonnummer] | Offen |
| E-Mail | [E-Mail-Adresse] | Offen |

## 2. Beschreibung der beabsichtigten Bearbeitung von Personendaten

### 2.1 Welche (besonderen) Personendaten sollen bearbeitet werden?

Status: Im Test

**Kontenführung und Anmeldung (Ident):**

- Kennung des Kontos aus der Anmeldung (technische Kennung, bei Anmeldung über Edulog zusätzlich dessen technische
  Kennung), Name, E-Mail-Adresse
- Organisationen und bestätigte Zugehörigkeiten einer Person, Rolle in der Organisation, Rollen je Modul
- Historie der Zugehörigkeiten: wer wann bestätigt, abgelehnt oder Rollen geändert hat
- Meldungen an die Module über Änderungen: nur technische Kennungen, keine Namen, keine E-Mail-Adressen

**Rollen- und Berechtigungsmodell (Core, in Ident und in den Modulen):**

- Zuweisungen: Konto, Funktionsrolle, Organisation, Geltungsbereiche (zum Beispiel Schulhaus, Klasse, einzelnes Kind),
  Beginn und Ende, Grundlage, Freigabe
- Anträge und Genehmigungen (Vier-Augen-Prinzip), Delegationen und Stellvertretungen
- Angaben im Token: technische Kennungen, Modulrollen, Geltungsbereiche; nie Geltungsbereiche auf ein einzelnes Kind
  oder eine Beziehung
- Sperrstand: technische Kennungen gesperrter Konten, Zuweisungen, Rollen und Sitzungen
- Zugang ohne Konto: Prüfwerte von Link und Code, Funktionsrolle, Geltungsbereich, Grundlage, Frist, Fehlversuche
- Servicekonten: technische Identität, Rollen, verwaltende Person
- Sicherheitsprotokoll: Zeitpunkt, handelnde Person, Organisation, Modul, Recht, Ergebnis und Grund, Verweise; keine
  Inhalte
- Notfallzugriff des Plattformbetriebs: Anlass, Umfang, Beginn und Ende, Sichtung

**Besondere Personendaten:** Ident und das Rollenmodell speichern keine Fachinhalte (keine Angaben zu Förderung,
Gesundheit oder Leistung). Das Rollenmodell steuert aber den Zugang zu solchen Daten in den Fachmodulen. Zuweisungen
auf ein einzelnes Kind oder eine Beziehung, die Protokolleinträge dazu und das Feld «Grundlage» können Rückschlüsse
erlauben (zum Beispiel auf eine Therapie). Das Projekt behandelt sie deshalb dauerhaft wie besondere Personendaten
(O11). Die Fachmodule selbst sind nicht Gegenstand dieses Formulars; jedes Modul hat seine eigene Folgenabschätzung.

**Betroffene Personen:** Lehrpersonen, Schulleitungen, Verwaltung und Behördenmitglieder; externe Fachpersonen und
Personen anderer Schulgemeinden (Übertritt); mit dem Zugang ohne Konto auch Eltern. Lernende erhalten vorerst keinen
eigenen Zugang (O6); ihre Daten sind mittelbar betroffen, weil Zuweisungen auf sie verweisen können.

### 2.2 Wie sollen Personendaten bearbeitet werden (Bearbeitungsvorgänge, Bekanntgaben, Empfangende)?

Status: Im Test

- **Anmeldung:** Die Person meldet sich über den Anmeldedienst der Plattform an (Zitadel, wahlweise über Edulog). Ident
  führt keine Passwörter und keine eigene Anmeldung. Beim ersten Mal legt Ident ein Konto an und schlägt eine
  Zugehörigkeit vor; sie gilt erst nach einer Bestätigung. Vorgesehen ist die Bestätigung durch einen
  Organisations-Admin; heute bestätigt der Plattformbetrieb mit einem protokollierten Befehl (Ident, Risiko I2).
- **Rollen vergeben:** Berechtigte Personen der Schule weisen Funktionsrollen zu, befristen, überprüfen jährlich,
  sperren und entziehen sie. Niemand weist sich selbst Rechte zu; sensible Rollen brauchen eine zweite Person.
- **Zugriff prüfen:** Ein Modul erhält im Token nur die Rollen der angemeldeten Person für dieses Modul und diese
  Organisation. Es prüft jedes einzelne Recht auf dem Server und ruft den Sperrstand bei Ident ab (Abrufverfahren).
  So ist es beschlossen; heute nennt das Token von Ident noch die Rollen aller Module, ohne Bezug zur Organisation
  (Ident, Risiko I1; ändert mit Etappe 3).
- **Zugang ohne Konto:** Die Schule stellt einen befristeten Zugang aus, höchstens 90 Tage, nie für privilegierte
  Rechte oder besondere Personendaten. Drei Formen: Link und Code über getrennte Wege; Link mit einem Einmalcode, der
  erst in der laufenden Anmeldung entsteht, höchstens 10 Minuten gilt und über denselben Weg kommen darf (E70); Link
  mit einem Zugangscode, der nur per Brief oder persönlich übergeben wird und bis zur Frist mehrfach gilt (E71).
- **Protokollieren:** Vergaben, Sperren, heikle Zugriffe, Exporte und Notfallzugriffe werden protokolliert; die
  Einträge werden nach festen Fristen selbsttätig gelöscht (12 Monate bzw. 5 Jahre je Kategorie, Vorgabe ab Werk).
- **Löschen:** Wird ein Konto beim Anmeldedienst gelöscht, löscht Ident Konto, Zugehörigkeiten und Rollen sofort; in
  Protokollen bleibt nur ein Verweis, der sich nicht mehr auf die Person zurückführen lassen soll (Haltung des
  Projekts zu O4). ZU PRÜFEN (Status: Offen): ob der heute bei Ident verwendete Prüfwert der Kennung das erfüllt.
- **Fristen bei Ident:** Meldungen an die Module 7 Tage nach Zustellung, sonst höchstens 30 Tage. Die Aufbewahrung der
  Historie der Zugehörigkeiten und die Rechtsgrundlagen je Bearbeitung sind im Verzeichnis von Ident noch offen
  (Ident #68). Status: Offen.

**Bekanntgaben und Empfangende:**

| Empfangende | Was | Status |
| --- | --- | --- |
| Module der Plattform | Rollen im Token, Sperrstand, Meldungen über Änderungen; nur was das Modul und die angefragte Organisation betrifft | Im Test (Core), Offen (Ident, Etappe 3) |
| Anmeldedienst (Zitadel), Edulog | Profil, E-Mail-Adresse und technische Kennungen für die Anmeldung | Im Test |
| Kontrollrollen der eigenen Organisation (Datenschutz, Informationssicherheit, Revision) | Protokolle und Rollen-Rechte-Matrix, keine Fachdaten | Im Test |
| Andere Schulgemeinde beim Übertritt | Personen der anderen Gemeinde arbeiten mit einer bestätigten, befristeten Zuweisung der aufnehmenden Organisation | Offen (Etappe 4) |
| Plattformbetrieb als Auftragsbearbeiter | Betrieb und Sicherung; keine Rechte in einer Organisation, besondere Personendaten nur über den protokollierten Notfallzugriff | Offen (Vertrag) |
| Ausland | Keine Bekanntgabe vorgesehen; Datenort Schweiz. ZU PRÜFEN: Vor Verwaltungsoberflächen des Betriebs steht der Zugangsschutz eines Anbieters ausserhalb der Schweiz (ISDS-Konzept 2.3). Der Betrieb klärt, ob dort Personendaten aus Ident oder dem Anmeldedienst sichtbar sind; wenn ja, wird es hier ausgewiesen | Offen (Bestätigung durch den Betrieb) |

### 2.3 Zu welchem Zweck sollen Personendaten bearbeitet werden?

Status: Im Test

- Personen sicher anmelden und der richtigen Organisation zuordnen.
- Jeder Person und jedem System nur die Rechte geben, die für die Aufgabe nötig sind, nur im eigenen Geltungsbereich
  und nur so lange wie nötig.
- Jede Vergabe und jeden heiklen Zugriff nachvollziehbar machen (Nachweis für Schule, Aufsicht und Betroffene).

Die Daten werden nicht für andere Zwecke ausgewertet; insbesondere nicht zur Leistungs- oder Verhaltenskontrolle der
Mitarbeitenden und nicht für Profile.

### 2.4 In welchem Umfang sollen Personendaten bearbeitet werden?

Status: Offen

- Angeschlossene Organisationen: [Anzahl Schulen bzw. Schulgemeinden]
- Konten von Mitarbeitenden, Behörden und Externen: [Anzahl]
- Zugänge ohne Konto für Eltern je Schuljahr: [Anzahl, Schätzung]
- Mittelbar betroffene Lernende: [Anzahl]

Grössenordnung aus Sicht des Projekts: alle Mitarbeitenden der angeschlossenen Schulen; je Konto in der Regel wenige
Zuweisungen; Protokolleinträge nur für Vergaben und protokollpflichtige Zugriffe, kein lückenloses Protokoll aller
erlaubten Zugriffe.

## 3. Risikoanalyse

### 3.1 Risiken für die Grundrechte der betroffenen Personen

Das Formular sieht sechs Zeilen vor. Die 23 Risiken der Folgenabschätzung zum Rollenmodell und die Risiken von Ident
sind hier zu sechs Gruppen zusammengezogen; die Spalte «Beilage» nennt die Einzelrisiken.

| Nr. | Risiko | Betroffene | Beilage | Status |
| --- | --- | --- | --- | --- |
| A | Unbefugter Zugriff: über die Grenze der Organisation hinweg, durch zu weite Rechte (Vererbung, Zuordnung, Update, Fehlkonfiguration der Schule) oder weil sich jemand selbst Rechte verschafft | alle | Risiken 1, 2, 3, 15, 16, 20 | Im Test |
| B | Zugriff mit fremder Identität: gestohlenes Konto oder Token, abgefangener Link und Code eines Zugangs ohne Konto, Übernahme eines Kontos bei der Verknüpfung mit der Anmeldung | alle | Risiken 5, 6, 19; Ident: Kontoübernahme | Im Test |
| C | Rechte bestehen ohne Grund: Aufgabe beendet, Stammdaten oder Beziehungen veraltet, Externe über das Auftragsende hinaus | Lernende, Eltern, Mitarbeitende | Risiken 4, 11, 18, 23 | Im Test |
| D | Rückschluss auf besondere Personendaten aus Zuweisungen und Abfluss über Listen, Exporte, Berichte oder Servicekonten | alle, vor allem Lernende | Risiken 7, 12, 21 | Im Test |
| E | Überwachung und Missbrauch von innen: Protokolle dienen der Verhaltenskontrolle der Mitarbeitenden; der Plattformbetrieb missbraucht den Notfallzugriff | alle, vor allem Mitarbeitende und Lernende | Risiken 8, 9 | Im Test |
| F | Verlust von Nachvollziehbarkeit, Verfügbarkeit und Betroffenenrechten: Protokoll fehlt oder ist verändert, Ident fällt aus, Berechtigungsdaten gehen verloren, Auskunft oder Löschung lassen sich nicht erfüllen, Übergangszeit mit zwei Modellen | alle | Risiken 10, 13, 14, 17, 22; Ident: Ausfall der Brücke | Im Test |

### 3.2 Besondere Risikofaktoren

Vorschlag des Projekts für die Kreuze. Wo «Frage» steht, bittet das Organ die Datenschutzbeauftragte um die
Einordnung (Beilage A).

| Risikofaktor im Formular | Kreuz (Vorschlag) | Begründung | Status |
| --- | --- | --- | --- |
| Automatisierte Einzelentscheidungen | nein, Frage F3 | Zugriffsentscheide und die Sperre nach versäumter Überprüfung laufen automatisch, sind aber umkehrbar und entscheiden nicht über Ansprüche einer Person | Offen |
| Systematische Überwachung | nein, Frage F3 | Das Sicherheitsprotokoll erfasst Handlungen von Mitarbeitenden, ist aber im Umfang begrenzt, zweckgebunden und befristet | Offen |
| Bearbeitung von besonderen Personendaten | ja, vorsorglich | Keine Fachinhalte; Zuweisungen auf einzelne Lernende und zugehörige Protokolleinträge behandelt das Projekt wie besondere Personendaten (O11) | Im Test |
| Personendaten, die in grossem Umfang bearbeitet werden | ja | Alle Mitarbeitenden der angeschlossenen Schulen, mit dem Zugang ohne Konto auch Eltern | Im Test |
| Zusammenführen bzw. Kombinieren von Personendaten aus unterschiedlichen Prozessen | ja, teilweise | Angaben aus dem Anmeldedienst und Edulog, Stammdaten der Schule, Zuweisungen | Im Test |
| Einsatz neuer Technologien oder biometrischer Verfahren | nein | Rollenmodell mit Geltungsbereichen und OpenID Connect sind verbreitete Verfahren; keine Biometrie | Im Test |
| Zusammenarbeit von mehr als drei Amtsstellen | ja, im Plattformbetrieb | Mehrere Schulen bzw. Schulgemeinden auf derselben Plattform; im Übertritt arbeiten abgebende und aufnehmende Gemeinde zusammen. Die Verordnung nennt «mindestens drei» öffentliche Organe; den Wortlaut der Schwelle am aktuellen Formular prüfen. [Vom Organ zu bestätigen: Anzahl] | Offen |
| Scoring/Profiling | nein | Keine Bewertung von Personen. Eine «Auswertung ungenutzter Rechte» steht nur im Ausblick des Konzepts; würde sie beschlossen, ist die Folgenabschätzung nachzuführen | Im Test |
| Online-Zugriffe/Abrufverfahren | ja | Module beziehen Rollen im Token und rufen Sperrstand und Herkunft bei Ident ab | Im Test |
| Andere Risikofaktoren | nein | – | Im Test |
| Keine besonderen Risikofaktoren vorhanden | nein | – | Im Test |

## 4. Bewertung der Risiken

Bewertet ohne Massnahmen. Das Formular kennt für Schwere und Wahrscheinlichkeit die Spalten gering, mittel und schwer;
die Beilage nennt die Stufen tief, mittel und hoch. Hier steht bei der Wahrscheinlichkeit «hoch» für die Spalte
«schwer». Je Gruppe gilt die höchste Stufe ihrer Einzelrisiken aus der Beilage. Die letzte Spalte nennt das angestrebte Restrisiko
mit allen Massnahmen; es ist erst erreicht, wenn die Massnahmen aus Ziffer 5 umgesetzt und geprüft sind. Die Bewertung
ist ein Vorschlag und wird von einer Fachperson geprüft (O1).

| Nr. | Risiko (Kurzform) | Schwere des Eingriffs | Wahrscheinlichkeit | Angestrebtes Restrisiko | Status |
| --- | --- | --- | --- | --- | --- |
| A | Unbefugter Zugriff | schwer | hoch (Fehlkonfiguration durch die Schule, sonst mittel) | gering bis mittel (mittel bei Fehlkonfiguration durch die Schule) | Im Test |
| B | Fremde Identität | schwer | mittel | mittel | Im Test |
| C | Rechte ohne Grund | schwer | hoch | gering bis mittel | Im Test |
| D | Rückschluss und Abfluss | schwer | mittel | mittel | Im Test |
| E | Überwachung und Missbrauch von innen | schwer | mittel | gering bis mittel (mittel beim Notfallzugriff, Frage F2) | Im Test |
| F | Nachvollziehbarkeit, Verfügbarkeit, Betroffenenrechte | schwer (einzelne Teilrisiken, dort Wahrscheinlichkeit gering) | mittel | gering bis mittel | Im Test |

## 5. Massnahmen

### 5.1 Bereits getroffene Massnahmen

«Getroffen» heisst: im Konzept beschlossen und im Core gebaut und in der Testphase (Stand 18.12.2026, Etappen 2a, 2b,
5 und 8 bis 10; `docs/UEBERGABE.md`). Die Gegenstellen in Ident und der Betrieb fehlen noch (5.2). Die Massnahmen im
Einzelnen stehen im [ISDS-Konzept](ISDS-KONZEPT.md), Abschnitt 5.3 (M1 bis M19).

| Nr. | Massnahme | Wirkt auf | Dokumentation vorhanden | Status |
| --- | --- | --- | --- | --- |
| G1 | Zugriff nur mit ausdrücklichem Recht, geprüft auf dem Server im Kontext genau einer Organisation; ein Token je Modul und Organisation; Vererbung nur additiv und nie für besondere Personendaten | A | ja: Rollenkonzept, Beilage Risiken 1, 2 | Im Test (Core), Offen (Token von Ident, Etappe 3) |
| G2 | Kurzlebige Tokens (höchstens 5 Minuten), Sperren wirken ab Eingang der Meldung, zweiter Faktor für privilegierte Rechte; Zugang ohne Konto befristet, nur als Prüfwert gespeichert, Sperre nach Fehlversuchen. Verbleibend: Wer beim Einmalcode auf Anforderung das Postfach hat, hat Link und Code; wer Brief und Link hat, kommt bis zur Frist hinein | B, C | ja: Rollenkonzept, Beilage Risiken 5, 6 | Im Test |
| G3 | Vergabe mit Funktionstrennung: keine Zuweisung an die eigene Person, zweite Person bei sensiblen Rollen, Verwalten gibt keine Fachrechte; Befristung und jährliche Überprüfung mit Sperre bei Versäumnis | A, C | ja: Rollenkonzept, Beilage Risiken 3, 4 | Im Test |
| G4 | Datenminimierung: nur technische Kennungen in Token, Meldungen und Sperrstand; Geltungsbereiche auf ein einzelnes Kind oder eine Beziehung nie im Token; Protokolle ohne Inhalte; kein lückenloses Protokoll erlaubter Zugriffe | D, E | ja: Rollenkonzept, Beilage Abschnitt 2, Risiken 7, 9 | Im Test |
| G5 | Protokollpflicht: ohne angeschlossenes Sicherheitsprotokoll wird ein protokollpflichtiger Zugriff verweigert; automatisierte Sicherheitstests je Regel und unabhängige Datenschutzprüfung je Etappe | E, F | ja: Rollenkonzept, Regelnachweis in den Tests | Im Test |

### 5.2 Geplante Massnahmen

Termine setzt das Organ mit dem Projekt und dem Betrieb. Alle Massnahmen sind Voraussetzung für den Produktivbetrieb.

| Nr. | Massnahme | Wirkt auf | Geplant per | Status |
| --- | --- | --- | --- | --- |
| N1 | Zuweisungen, Vergabe und Gegenstellen in Ident (Etappe 3, Ident #36); externe Schulgemeinden im Übertritt (Etappe 4, Ident #37); klären, wer im Anmeldedienst die Angaben für die Verknüpfung mit Edulog setzen darf; Lücken aus der Folgenabschätzung von Ident schliessen (I1 Token je Modul und Organisation, I2 Bestätigung durch Organisations-Admins, I13 Konten ohne Löschweg, I14 Konten ohne Rollenprüfung) | A, B, C | [Datum], vor Produktivbetrieb | Offen |
| N2 | Sicherheitsprotokoll vollständig: Fristen je Kategorie, Lesezugriff nur für Kontrollrollen, Schutz vor Veränderung, Leseprotokoll für besondere Personendaten (#188, #157) | D, E, F | [Datum], vor Produktivbetrieb | In Arbeit |
| N3 | Sicherheitsnachweis für Ident und jedes Modul: Prüfung nach OWASP ASVS Level 2, Scan und Penetrationstest | A, B, D | [Datum], vor Produktivbetrieb | Offen |
| N4 | Betrieb: Ident mit zwei Instanzen, Überwachung, Sicherung und Wiederherstellungstest, Ablauf bei Datenschutzverletzungen; Vertrag über das Bearbeiten im Auftrag | B, F | [Datum], vor Produktivbetrieb | Offen |
| N5 | Organisation der Schule: Rechtsgrundlagenanalyse (#241), Aufbewahrungsfristen und Umgang mit Protokollen nach einer Kontolöschung bestätigen (O4), Information der Mitarbeitenden und der Eltern (#242, #243), Anleitung der Organisations-Admins, Folgenabschätzung von Ident fertigstellen (Ident #68) | C, E, F | [Datum], vor Produktivbetrieb | Offen |

Das Restrisiko ist aus Sicht des Projekts erst tragbar, wenn N1 bis N5 umgesetzt und geprüft sind, Rechte-Inspektor und
Rollen-Rechte-Matrix (Etappen 8 und 10) abgenommen sind oder eine dokumentierte Ersatzmassnahme besteht und die Punkte
O3, O4 und O7 geklärt sind (Beilage, Abschnitt 6). Status: Offen.

## 6. Notwendigkeit der Vorabkontrolle

Status: Offen (Entscheid der Datenschutzbeauftragten, Frage F1)

Im Plattformbetrieb mit Ident treffen aus Sicht des Projekts mehrere besondere Risikofaktoren zu (Ziffer 3.2:
Abrufverfahren, grosser Umfang, mehrere öffentliche Organe, Zusammenführen, vorsorglich besondere Personendaten).
Das Projekt geht deshalb davon aus, dass das Vorhaben der Datenschutzbeauftragten zur Vorabkontrolle vorzulegen ist.

Setzt eine einzelne Organisation ein einzelnes Modul lokal ein, ohne Ident, entfallen «Abrufverfahren» und «mehrere
öffentliche Organe». Dann entscheidet die Folgenabschätzung des Moduls nach seinen Fachdaten; dieses Formular gilt für
diesen Fall nicht.

## 7. Weiteres Vorgehen

| Auswahl im Formular | Kreuz (Vorschlag) | Status |
| --- | --- | --- |
| Das Projekt wird der Datenschutzbeauftragten zur Vorabkontrolle eingereicht | ja | Offen (Entscheid des Organs) |
| Eine Vorabkontrolle ist nicht erforderlich | nein | Offen (Entscheid des Organs) |

## 8. Unterschriften

| Name | Funktion | Ort und Datum | Unterschrift | Status |
| --- | --- | --- | --- | --- |
| [Name] | [Funktion im verantwortlichen Organ] | [Ort, Datum] | [Unterschrift] | Offen |

## Beilage A: Fragen an die Datenschutzbeauftragte

Das Organ stellt diese Fragen mit der Einreichung. Die Haltung des Projekts ist eine Arbeitsannahme, keine rechtliche
Wertung.

### F1: Ist die Vorabkontrolle nötig, und ist eine gemeinsame Einreichung möglich? (O2)

Status: Offen

- **Sachverhalt:** EduKSX-Ident führt Konten und Zugehörigkeiten für mehrere Schulen und liefert den Modulen Rollen
  im Token. Das Rollenmodell des Core läuft im Plattformbetrieb über Ident. Die zutreffenden Risikofaktoren stehen in
  Ziffer 3.2.
- **Frage:** Ist für dieses Vorhaben eine Vorabkontrolle nötig? Können Ident und das Rollenmodell als ein Vorhaben
  eingereicht werden, und genügt es, wenn ein Organ einreicht, solange weitere Organe dieselbe Plattform unverändert
  nutzen?
- **Haltung des Projekts:** Vorabkontrolle voraussichtlich nötig; ein gemeinsames Paket.

### F2: Genügt beim Notfallzugriff die nachträgliche Sichtung? (O7)

Status: Offen

- **Sachverhalt:** Der Plattformbetrieb hat keine Rechte in einer Organisation. Im Notfall kann er befristet zugreifen:
  dokumentierter Anlass, begrenzter Umfang, zweiter Faktor, höchstens 60 Minuten. Organisations-Admins,
  Informationssicherheit und Datenschutz der betroffenen Organisation erhalten eine Meldung. Die Sichtung erfolgt innert
  fünf Arbeitstagen, sonst geht eine Meldung an das Schulpräsidium (Entscheid E42 im Rollenkonzept). Eine vorgängige
  Freigabe durch eine zweite Person ist nicht vorgesehen.
- **Frage:** Genügt die nachträgliche Sichtung, oder verlangt die Datenschutzbeauftragte eine vorgängige Freigabe
  durch eine zweite Person, allenfalls nur für Zugriffe auf besondere Personendaten?
- **Haltung des Projekts:** E42 bleibt, bis die Antwort vorliegt.

### F3: Treffen «automatisierte Einzelentscheidungen» und «systematische Überwachung» zu? (O8)

Status: Offen

- **Sachverhalt, automatisierte Einzelentscheidungen:** Das System entscheidet automatisch, ob ein Zugriff erlaubt ist,
  und sperrt eine Zuweisung, wenn die jährliche Überprüfung versäumt wurde. Beides ist umkehrbar, wird der Person
  erklärt und entscheidet nicht über Ansprüche oder Pflichten.
- **Sachverhalt, systematische Überwachung:** Das Sicherheitsprotokoll hält Vergaben, verweigerte und
  protokollpflichtige Zugriffe, Exporte und Notfallzugriffe fest. Es erfasst damit Handlungen von Mitarbeitenden. Es
  gibt kein lückenloses Protokoll erlaubter Zugriffe, Lesen dürfen nur Kontrollrollen, die Einträge werden nach
  festen Fristen gelöscht, eine Auswertung zur Leistungs- oder Verhaltenskontrolle ist nicht vorgesehen.
- **Frage:** Ordnet die Datenschutzbeauftragte eines der beiden Merkmale als zutreffend ein? Wenn ja: Welche
  zusätzlichen Massnahmen erwartet sie?
- **Haltung des Projekts:** Beide eher nein.

## Verlauf

- 2026-12-18: angelegt als Entwurf (#244), auf Grundlage der Folgenabschätzung zum Rollenmodell (Stand 18.12.2026) und
  der Unterlagen von Ident (Stand 18.12.2026, Risiken I1 bis I14).
