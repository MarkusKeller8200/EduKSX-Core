# ISDS-Konzept – Ident und Rollenmodell im Plattformbetrieb

Informationssicherheits- und Datenschutzkonzept (ISDS-Konzept) als Unterlage für die Vorabkontrolle.

Stand: 2026-12-18 · Erstellt von: Claude (Entwurf, #244) · Geprüft durch Fachperson: **OFFEN** ·
Freigabe durch die verantwortliche Stelle: **OFFEN**

Teil des Pakets [Unterlagen für die Vorabkontrolle](README.md). Der Aufbau folgt den Inhalten, die das Merkblatt
«Vorabkontrolle» der Datenschutzbeauftragten des Kantons Zürich (V 3.1, Oktober 2025) für ein ISDS-Konzept nach Hermes
nennt. Arbeitshilfe, keine Rechtsberatung.

**Zwei Fassungen:** Dieses Dokument ist die öffentliche Fassung des Projekts. Sie beschreibt Grundsätze, Zuständigkeiten
und den Stand, aber bewusst keine Einzelheiten zur Absicherung (keine Adressen, Netzpläne, Versionen einzelner
Systeme, Schlüssel oder Befunde). Das öffentliche Organ ergänzt mit dem Betrieb die mit **[Betrieb]** bzw. **[Organ]**
bezeichneten Punkte in seiner eigenen, nicht öffentlichen Fassung und reicht diese ein.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. «Im Test» heisst: gebaut und in der Testphase, oder
als Entwurf zur Prüfung vorgelegt.

## 1. Gegenstand und Abgrenzung

| Gehört dazu | Gehört nicht dazu | Wo es steht | Status |
| --- | --- | --- | --- |
| EduKSX-Ident: Konten, Organisationen, Zugehörigkeiten, Rollen im Token, Meldungen an die Module | Fachdaten der Module (zum Beispiel Lernende, Förderung, Übertritt) | ISDS-Konzept bzw. Folgenabschätzung des jeweiligen Moduls | Im Test |
| Rollen- und Berechtigungsmodell (EduKSX-Core) in Ident und in den Modulen | Passwörter und Anmeldeverfahren des Anmeldedienstes | Unterlagen des Anmeldedienstes, **[Betrieb]** | Im Test |
| Sicherheitsprotokoll der Zugriffe und der Rechteverwaltung | Arbeitsplätze und Netz der Schule | ISMS der Schule, **[Organ]** | Im Test |
| Schnittstellen zwischen Anmeldedienst, Ident und Modulen | Lokaler Betrieb eines einzelnen Moduls ohne Ident | Folgenabschätzung des Moduls | Im Test |

## 2. Übersicht der Anwendungen, Systeme und Netzwerke

### 2.1 Anwendungen

| Anwendung | Aufgabe | Personendaten | Status |
| --- | --- | --- | --- |
| Anmeldedienst (Zitadel) | Anmeldung, zweiter Faktor, Ausstellen der Tokens; wahlweise Anmeldung über Edulog | ja | Offen (Betrieb auf test und prod) |
| EduKSX-Ident («Brücke») | Konten, Organisationen, Zugehörigkeiten und Rollen führen; dem Anmeldedienst die Angaben für das Token liefern; Module über Änderungen benachrichtigen | ja | Im Test |
| EduKSX-Core | Gemeinsame Bibliothek in Ident und in jedem Modul: Zugriffsprüfung, Sperrstand, Zuweisungen, Zugang ohne Konto, Sicherheitsprotokoll. Kein eigener Dienst, keine eigene Datenbank | über das einbindende Modul | Im Test |
| Module der Plattform | Facharbeit; prüfen jedes Recht mit dem Core, rufen Sperrstand und Herkunft bei Ident ab | je Modul | Offen (je Modul) |

### 2.2 Datenflüsse

| Von | Nach | Inhalt | Schutz | Status |
| --- | --- | --- | --- | --- |
| Person | Anmeldedienst | Anmeldung, zweiter Faktor | verschlüsselte Verbindung | Offen (Betrieb) |
| Anmeldedienst | Ident | Aufrufe beim Anmelden und beim Ausstellen des Tokens, Meldung gelöschter Konten | signiert, je Ziel eigener Schlüssel, jede Signatur gilt nur einmal | Im Test |
| Ident über den Anmeldedienst | Modul | Token mit Organisationen und Modulrollen, höchstens 5 Minuten gültig; nur technische Kennungen | signiertes Token, ein Token je Modul und Organisation | Im Test (Core), Offen (Ident: heute Rollen aller Module ohne Bezug zur Organisation, Etappe 3) |
| Modul | Ident | Abruf von Sperrstand und Herkunft | nur für das eigene Modul und die angefragte Organisation | Offen (Gegenstellen, Etappe 3) |
| Ident | Module | Meldungen über Änderungen an Konten, Zugehörigkeiten und Rollen; nur Kennungen, keine Namen | signiert, nur verschlüsselte Verbindung, nur abonnierte Arten | Im Test |

### 2.3 Umgebungen und Anbieter

Nach [KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md),
Abschnitt 4 (Entscheid DZ3).

| Umgebung | Zweck | Daten | Anbieter und Ort | Status |
| --- | --- | --- | --- | --- |
| dev | Entwicklung | nur erfundene bzw. anonymisierte Daten | Anbieter ohne Personendaten | Im Test |
| test | Abnahme | nur erfundene bzw. anonymisierte Daten | Schweiz | In Arbeit |
| prod | Betrieb, Sicherungen | Personendaten | Schweiz; **[Betrieb]**: Anbieter, Standort, Unterauftragnehmer, Risikoanalyse nach Merkblatt Cloud Computing | Offen |

- Personendaten der Module laufen nie über Dienste von Anbietern ausserhalb der Schweiz; solche Dienste sind auf
  öffentliche Inhalte und den Zugangsschutz vor Verwaltungsoberflächen des Betriebs beschränkt (DZ3). Status: Im Test.
- ZU PRÜFEN, **[Betrieb]**: ob über diesen Zugangsschutz Verwaltungsoberflächen von Ident oder des Anmeldedienstes
  laufen, auf denen Personendaten sichtbar sind; wenn ja, im Formular unter «Bekanntgaben» ausweisen. Status: Offen.
- Quellcode und Issues liegen öffentlich auf GitHub; dort stehen keine echten Daten. Status: Im Test.
- **[Betrieb]**: Systemübersicht mit Servern, Netzzonen, Übergängen und Verwaltungszugängen. Status: Offen.

## 3. Eingesetzte Technologie

| Bereich | Technologie | Status |
| --- | --- | --- |
| Anwendungen | PHP mit dem Rahmenwerk Laravel; quelloffene Komponenten, je Repository im Verzeichnis `docs/third-party.json` mit Lizenz | Im Test |
| Anmeldung | OpenID Connect über Zitadel; wahlweise Edulog als vorgelagerte Anmeldung | Offen (Betrieb) |
| Datenhaltung | Relationale Datenbank je Anwendung; jede Zeile gehört zu genau einer Organisation (Mandantentrennung) | Im Test |
| Schnittstellen | HTTP-Schnittstellen nach dem API-Standard des Projekts, Fehler ohne technische Einzelheiten, Abruflimits | Im Test |
| Geheimnisse | Passwörter liegen nur beim Anmeldedienst; Schlüssel und Geheimnisse verschlüsselt, nie im Quellcode; Zugang ohne Konto nur als Prüfwert | Im Test |

Einschätzung des Projekts: Neue Technologien im Sinn von § 24 IDV (zum Beispiel Biometrie, künstliche Intelligenz für
Entscheide über Personen) werden nicht eingesetzt. Status: Im Test.

## 4. Schutzbedarf und Sicherheitsstufe

Klassifizierung nach den vier Stufen des Kantons (öffentlich, intern, vertraulich, geheim) mit der Zuordnung aus
KONZEPT-DATENSCHUTZ-ZH, Abschnitt 2 (Entscheid DZ1).

| Datenbestand | Datenklasse im Projekt | Stufe Kanton Zürich | Status |
| --- | --- | --- | --- |
| Konto (Kennung, Name, E-Mail-Adresse), Zugehörigkeiten, Rollen | personenbezogen | intern | Im Test |
| Zuweisungen mit Geltungsbereich auf ein einzelnes Kind oder eine Beziehung, zugehörige Protokolleinträge, Feld «Grundlage» | wie besonders schützenswert (O11) | vertraulich | In Arbeit (Bestätigung Fachperson) |
| Sicherheitsprotokoll, Notfallzugriffe | personenbezogen | intern; Einträge zu besonderen Personendaten vertraulich | Im Test |
| Schlüssel, Signaturgeheimnisse, Geheimnisse von Servicekonten | geheim (technisch) | vertraulich | Im Test |

| Schutzziel | Bedarf (Vorschlag) | Begründung | Status |
| --- | --- | --- | --- |
| Vertraulichkeit | hoch | Die Berechtigungen entscheiden über den Zugang zu besonderen Personendaten in den Modulen | Im Test |
| Integrität | hoch | Eine verfälschte Zuweisung oder ein verfälschter Sperrstand öffnet oder verhindert Zugriffe | Im Test |
| Verfügbarkeit | mittel | Ohne Ident keine Anmeldung; Unterricht und Notfälle hängen nicht unmittelbar davon ab. **[Organ]** bestätigt | Offen |
| Nachvollziehbarkeit | hoch | Vergaben und heikle Zugriffe müssen über mehrere Schuljahre belegbar sein | Im Test |

**Höchste Stufe nach Einschätzung des Projekts: vertraulich.** Informationen der Stufe «geheim» des Kantons werden in EduKSX nicht bearbeitet.
**[Organ]**: Sicherheitsstufe nach der Verordnung über die Informationsverwaltung und -sicherheit (IVSV, LS 170.8)
festlegen bzw. bestätigen. Status: Offen.

## 5. Sicherheitsstrategie, Risikoanalyse und Massnahmen

### 5.1 Grundsätze

| Grundsatz | Bedeutung | Status |
| --- | --- | --- |
| Ohne Recht kein Zugriff | Jedes Recht wird einzeln auf dem Server geprüft, im Kontext genau einer Organisation; fehlt eine Angabe, wird verweigert | Im Test |
| Geringste Rechte | Rechte nur für die Aufgabe, im eigenen Geltungsbereich, befristet oder jährlich überprüft | Im Test |
| Funktionstrennung | Verwalten ist nicht Sehen; niemand vergibt sich selbst Rechte; Kontrolle und Vergabe nie bei derselben Person | Im Test |
| Datenminimierung | Nur technische Kennungen in Token, Meldungen und Sperrstand; Protokolle ohne Inhalte | Im Test |
| Nachvollziehbarkeit | Vergaben, Sperren, heikle Zugriffe und Exporte werden protokolliert; ohne Protokoll kein protokollpflichtiger Zugriff | Im Test |
| Sicher bei Störung | Bei veraltetem Sperrstand werden privilegierte Rechte und Zugriffe auf besondere Personendaten verweigert | Im Test |
| Geprüft vor Betrieb | Kein Modul stellt produktiv um, bevor die nötigen Prüfungen gebaut und nachgewiesen sind | In Arbeit |

### 5.2 Risikoanalyse

Die Risikoanalyse steht in der Folgenabschätzung: 23 Risiken zum Rollenmodell
([DATENSCHUTZ-FOLGENABSCHAETZUNG.md](../DATENSCHUTZ-FOLGENABSCHAETZUNG.md), Abschnitt 3), dazu Ausfall der Brücke und
Kontoübernahme bei Ident. Für das Formular sind sie zu sechs Gruppen A bis F zusammengezogen
([FORMULAR-DSFA.md](FORMULAR-DSFA.md), Ziffern 3 und 4). Status: Im Test (Prüfung durch Fachperson offen, O1).

**[Betrieb]**: Risikoanalyse der Infrastruktur (Anbieter, Standort, Netz, Verwaltungszugänge, Sicherung). Status: Offen.

### 5.3 Massnahmen nach Bereich

Spalte «Zuständig»: Anwendung (Ident, Core, Modul), Betrieb (Plattformbetrieb als Auftragsbearbeiter) oder Organ
(Schule bzw. Schulgemeinde). Spalte «Risiko» verweist auf die Gruppen A bis F.

| Nr. | Bereich | Massnahme | Zuständig | Risiko | Status |
| --- | --- | --- | --- | --- | --- |
| M1 | Anmeldung | Anmeldung nur über den Anmeldedienst; zweiter Faktor, höchstens 15 Minuten alt, für privilegierte Vergaben und wo ein Recht ihn verlangt | Betrieb, Anwendung | B | Im Test (Core), Offen (Anmeldedienst) |
| M2 | Sitzung | Tokens höchstens 5 Minuten; Kontosperre wirkt ab Eingang der Meldung; reguläre Entzüge nach höchstens 5 Minuten | Anwendung | B, C | Im Test |
| M3 | Mandantentrennung | Jede Prüfung im Kontext genau einer Organisation; ein Token je Modul und Organisation; Tests mit zwei Organisationen | Anwendung | A | Im Test (Core), Offen (Token von Ident, Etappe 3) |
| M4 | Berechtigung | Rollenkonzept nach Abschnitt 6: Vier-Augen-Prinzip bei sensiblen Rollen, keine Selbstzuweisung, Vorschau vor jeder Änderung, Freigabe neuer Rechte nach einem Update | Anwendung, Organ | A | Im Test (Core), Offen (Ident, Etappe 3) |
| M5 | Lebensdauer der Rechte | Enddatum oder jährliche Überprüfung, Sperre bei Versäumnis; Klassen und Gruppen enden mit dem Schuljahr; Externe immer befristet und mit Grundlage | Anwendung, Organ | C | Im Test (Core), Offen (Ident) |
| M6 | Zugang ohne Konto | Link und Code über getrennte Wege; über denselben Weg nur ein Einmalcode, der erst in der laufenden Anmeldung entsteht und höchstens 10 Minuten gilt; mehrfach gültiger Zugangscode nur per Brief oder persönlich; nur Prüfwerte gespeichert, Sperre nach Fehlversuchen, höchstens 90 Tage, nie privilegierte Rechte oder besondere Personendaten | Anwendung, Organ | B | Im Test |
| M7 | Schnittstellen | Aufrufe zwischen Anmeldedienst, Ident und Modulen signiert bzw. mit Token; Schutz vor Wiederholung; Abruflimits; Fehler ohne technische Einzelheiten | Anwendung | A, B | Im Test |
| M8 | Protokollierung | Sicherheitsprotokoll mit Schutz vor Veränderung; keine Inhalte, Codes oder Geheimnisse; Lesen nur für Kontrollrollen; Fristen 12 Monate bzw. 5 Jahre je Kategorie mit selbsttätiger Löschung | Anwendung | D, E, F | In Arbeit (#188, #157) |
| M9 | Betriebsprotokolle | Personendaten in technischen Protokollen maskiert, Kennungen nur als Prüfwert | Anwendung, Betrieb | D | Im Test |
| M10 | Plattformbetrieb | Keine Rechte in einer Organisation; Plattformrollen getrennt, mit zweiter Person, zweitem Faktor und Befristung; Notfallzugriff nach Abschnitt 8.3 | Anwendung, Betrieb | E | Im Test (Core), Offen (Ident, Betrieb) |
| M11 | Servicekonten | Fachrechte nur nach Freigabe, Geheimnis nur einmal angezeigt, Enddatum, Zugriffe protokolliert | Anwendung | D | Im Test (Core), Offen (Ident) |
| M12 | Exporte und Listen | Autorisierung gilt auch für Abfragen, Suche, Berichte, Exporte und Hintergrundprozesse; Exporte werden protokolliert | Anwendung | D | Im Test (Core), Offen (je Modul) |
| M13 | Entwicklung | Automatisierte Sicherheitstests je Regel, statische Prüfung, Prüfung der Fremdkomponenten, unabhängige Datenschutzprüfung je Etappe; nur erfundene Testdaten | Anwendung | A bis F | Im Test |
| M14 | Härtung und Netz | **[Betrieb]**: Härtung der Systeme, Netztrennung, geschützte Verwaltungszugänge, Einspielen von Sicherheitsaktualisierungen | Betrieb | A, B | Offen |
| M15 | Verschlüsselung | Übertragung immer verschlüsselt; **[Betrieb]**: Verschlüsselung der Ablage und der Sicherungen, Schlüssel getrennt vom Anbieter | Betrieb | D, F | Offen |
| M16 | Sicherung | **[Betrieb]**: Sicherung, Aufbewahrung der Sicherungen, Wiederherstellungstest, Ziele für Datenverlust und Wiederanlauf | Betrieb | F | Offen |
| M17 | Verfügbarkeit | Ident mit zwei Instanzen und Zustandsprüfung, Überwachung mit Meldung beim Ausfall einer Instanz | Betrieb, Anwendung | F | Im Test (Anwendung), Offen (Betrieb) |
| M18 | Verträge | Vertrag über das Bearbeiten im Auftrag nach den AGB des Kantons, Geheimhaltungspflichten, Liste der Unterauftragnehmer | Organ, Betrieb | D, E | Offen |
| M20 | Datensicherung im Core | Dumps nur verschlüsselt mit dem öffentlichen Schlüssel des Betriebs, privater Schlüssel getrennt vom Server und von der Person, die herunterlädt (SI3, SI4); Zwischenstände im Klartext nur 0700/0600 und gelöscht; Snapshots höchstens 30 Tage; Liste ohne Pfade, Akteure und Gründe; jeder Vorgang im Sicherheitsprotokoll | Anwendung, Betrieb | D, F | Im Test (Core #276–#278), Offen (Schlüssel beim Betrieb) |
| M21 | Löschregister | Endgültige Löschungen zusätzlich im Löschregister ausserhalb der Datenbank (nur Art, Kennung, Zeitpunkt, Grund), verschlüsselt und verkettet; eigenes Volume mit eigenen Ständen; nach jedem Zurückspielen vor der ersten Anfrage angewendet | Anwendung, Betrieb | F | Im Test (Core #276), Offen (Ablage MarKusSX-Operation #211) |
| M22 | Download und Wiederherstellen | Download ab Werk aus und nur für den Umzug einer Instanz (Plattformkontext, zweiter Faktor höchstens 10 Minuten, Pflichtgrund, einmaliger Link, Obergrenze, Alarm); einmaliger Link nur für dieselbe Person, ohne Weitergabe über den Referrer (der Link steht im Zugriffsprotokoll des Webservers; er gilt einmal und höchstens 1 Stunde); Wiederherstellen nur per Befehl auf dem Server, Sperrstand und Sicherheitsprotokoll gehen nie zurück (ausser beim ausdrücklichen Umzug in ein leeres System), Wartungsmodus bleibt nach einem Fehler an; Abgleich des Sperrstands mit Ident und Löschlauf trägt jedes Modul ein (Pflicht); Regel für heruntergeladene Kopien. Offen: Ablehnungen durch die Middleware (fehlendes Recht, zweiter Faktor zu alt) erzeugen noch keinen eigenen Alarm | Anwendung, Betrieb | D, E, F | Im Test (#280, #281), Offen (Alarm bei Ablehnung durch die Middleware, Abgleich je Modul) |
| M19 | Organisation der Schule | Rollen sorgfältig vergeben, Austritte melden, jährliche Überprüfung durchführen, Protokolle kontrollieren, Mitarbeitende und Eltern informieren | Organ | A, C, E | Offen |

### 5.4 Rechte der betroffenen Personen

| Recht | Umsetzung | Zuständig | Status |
| --- | --- | --- | --- |
| Auskunft | Eigene Rolle für Auskünfte mit Vier-Augen-Prinzip; Ident sieht eine Auskunft über die eigenen Daten vor | Organ, Anwendung | Offen |
| Berichtigung | Stammdaten des Kontos beim Anmeldedienst bzw. bei der Schule; Ablauf bei Ident noch nicht beschrieben | Organ, Anwendung | Offen |
| Löschung | Kontolöschung beim Anmeldedienst löscht bei Ident Konto, Zugehörigkeiten und Rollen sofort; Protokolle und Historie nach den Fristen (O4) | Anwendung, Organ | In Arbeit |
| Information | Musterinformationen für Mitarbeitende und zum Zugang ohne Konto (#242, #243); die Schule informiert | Organ | Offen |

## 6. Rollen- und Berechtigungskonzept

Kurzfassung; massgebend ist [KONZEPT-ROLLEN.md](../KONZEPT-ROLLEN.md).

| Thema | Regel | Status |
| --- | --- | --- |
| Kette | Zuweisung → Funktionsrolle → Modulrolle → Recht. Geprüft wird immer das einzelne Recht | Im Test |
| Geltungsbereich | Jede Zuweisung gilt für eine Organisation und einen Bereich (zum Beispiel Schulhaus, Klasse, einzelnes Kind). «Ganze Organisation» wird nie aus einer leeren Angabe abgeleitet | Im Test |
| Vergabe | Durch berechtigte Personen der Schule; keine Zuweisung an die eigene Person, keine Selbstgenehmigung; sensible Rollen mit zweiter Person | Im Test (Core), Offen (Ident) |
| Organisations-Admin | Verwaltet Zugehörigkeiten und Rollen, hat selbst keine Fachrechte. Der erste wird mit schriftlichem Auftrag der Schule und Bestätigung über getrennte Wege eingesetzt | Im Test (Core), Offen (Ident) |
| Anpassung durch die Schule | Zuordnung von Funktionsrollen zu Modulrollen und eigene Rollen der Schule, je mit Vorschau der Wirkung, Freigabe und Version | Im Test |
| Überprüfung | Enddatum oder jährliche Überprüfung zum Schuljahreswechsel; versäumt heisst gesperrt | Im Test (Core), Offen (Ident) |
| Sperren und Entzug | Konto, Zuweisung, Rolle oder Sitzung lassen sich sofort sperren; ein Zurücksetzen der Daten hebt keine Sperre auf | Im Test |
| Delegation | Nur delegierbare Rechte im eigenen Umfang und in der eigenen Laufzeit; nie für besondere Personendaten | Im Test |
| Kontrollrollen | Datenschutz, Informationssicherheit und Revision lesen Protokolle und Matrix der eigenen Organisation, keine Fachdaten | In Arbeit |
| Plattformrollen | Eigener Kontext; eine Plattformrolle gibt nie Fachrechte in einer Organisation | Im Test (Core), Offen (Ident) |
| Externe und Übertritt | Immer befristet, mit Grundlage, bestätigt von der Zielorganisation | Offen (Etappe 4) |
| Zugang ohne Konto | Für Eltern und abgebende Lehrpersonen; Lernende vorerst ohne eigenen Zugang (O6) | Im Test |
| Nachweis | Rollen-Rechte-Matrix je Organisation, Rechte-Inspektor («warum hat dieses Konto dieses Recht?») | Im Test |

**[Organ]**: Wer in der Schule welche Funktion wahrnimmt (Organisations-Admin, Kontrollrollen, Stellvertretungen),
steht in der Fassung des Organs, nicht hier. Status: Offen.

## 7. Einhaltung, Überprüfung und Abnahme der Schutzmassnahmen

| Nr. | Prüfung | Wann | Zuständig | Status |
| --- | --- | --- | --- | --- |
| P1 | Automatisierte Sicherheitstests; die Prüfung im Entwicklungsablauf weist nach, dass jede Regel des Rollenkonzepts einen Test hat | bei jeder Änderung | Anwendung | Im Test |
| P2 | Unabhängige Datenschutzprüfung je Etappe, Auflagen eingearbeitet und im Konzept festgehalten | je Etappe | Projekt | Im Test (Core), Offen (Ident, Etappen 3 und 4) |
| P3 | Sicherheitsnachweis: Prüfung nach OWASP ASVS Level 2, Scan und Penetrationstest für Ident und jedes Modul | vor Produktivbetrieb, danach **[Betrieb]**: Rhythmus | Betrieb, Projekt | Offen |
| P4 | Prüfung der Unterlagen durch eine Fachperson für Datenschutz (O1, EduKSX-Architektur #22) | vor dem ersten Kunden | Projekt | In Arbeit |
| P5 | Vorabkontrolle durch die Datenschutzbeauftragte | Konzeptphase, spätestens vor Produktivbetrieb | Organ | Offen |
| P6 | Abnahme durch das Organ: Massnahmen M1 bis M19 und die geplanten Massnahmen N1 bis N5 des Formulars geprüft, Restrisiko getragen, Freigabe unterschrieben | vor Produktivbetrieb | Organ | Offen |
| P7 | Jährliche Überprüfung der Zuweisungen; Kontrolle der Protokolle und der Rollen-Rechte-Matrix durch die Kontrollrollen | jährlich | Organ | Offen |
| P8 | Wiederherstellungstest der Sicherung | **[Betrieb]**: Rhythmus | Betrieb | Offen |
| P9 | Nachführen dieses Konzepts und der Folgenabschätzung bei neuer Datenkategorie, neuem Empfänger oder neuem Zugangsweg | bei Änderung | Projekt, Organ | Offen |

Je Modul liefert das Projekt einen Nachweis für das ISMS der Schule (`docs/NACHWEIS-ISMS.md`): was das Modul erfüllt,
was beim Betrieb liegt und was die Schule selbst tut. Für Ident liegt er als Entwurf vor; für den Core als Bibliothek
gibt es keinen eigenen. Status: In Arbeit.

## 8. Notfallkonzept und -planung

### 8.1 Störungen und Verhalten

| Fall | Verhalten | Status |
| --- | --- | --- |
| Eine Instanz von Ident fällt aus | Die zweite Instanz übernimmt; die Überwachung meldet den Ausfall | Im Test (Anwendung), Offen (Betrieb) |
| Ident fällt ganz aus | Keine neue Anmeldung und kein Erneuern des Tokens; es gibt bewusst keinen Ersatzweg und keinen Zwischenspeicher von Rollen. Laufende Zugänge enden nach höchstens 5 Minuten. Die Person sieht eine Meldung ohne technische Einzelheiten | In Arbeit |
| Ein Modul erreicht Ident nicht | Bekannte Sperren gelten weiter; privilegierte Rechte und Zugriffe auf besondere Personendaten werden verweigert, übrige höchstens bis zum Ablauf des Tokens | Im Test |
| Sicherheitsprotokoll nicht verfügbar | Protokollpflichtige Zugriffe werden verweigert | Im Test |
| Verlust oder Verfälschung von Daten | Wiederherstellung aus der Sicherung; der Sperrstand geht dabei nie zurück. **[Betrieb]**: Ablauf, Ziele für Datenverlust und Wiederanlauf | Offen |
| Verdacht auf gestohlenes Konto oder abgefangenen Zugang | Konto bzw. Zugang sofort sperren; Zugangscode vor dem Entsperren ersetzen | Im Test |

### 8.2 Datenschutzverletzungen

| Schritt | Zuständig | Status |
| --- | --- | --- |
| Erkennen und eindämmen (sperren, Geheimnisse wechseln) | Betrieb | Offen |
| Betroffene Personen und Daten über Protokoll und Zuweisungen bestimmen | Betrieb mit Organ | Offen |
| Meldung des Betriebs an das Organ; **[Betrieb]**: Meldeweg und Frist nach Vertrag | Betrieb | Offen |
| Beurteilen und der Datenschutzbeauftragten melden, Betroffene informieren | Organ | Offen |

### 8.3 Notfallzugriff des Plattformbetriebs

Der Plattformbetrieb hat keine Rechte in einer Organisation. Für Notfälle gilt: dokumentierter Anlass, begrenzter
Umfang, zweiter Faktor, höchstens 60 Minuten; Meldung an Organisations-Admins, Informationssicherheit und Datenschutz
der Organisation; Sichtung innert fünf Arbeitstagen, sonst Meldung an das Schulpräsidium. Eine vorgängige Freigabe durch
eine zweite Person ist nicht vorgesehen; ob das genügt, ist Frage F2 an die Datenschutzbeauftragte
([FORMULAR-DSFA.md, Beilage A](FORMULAR-DSFA.md#beilage-a-fragen-an-die-datenschutzbeauftragte)). Status: Offen.

### 8.4 Notfallorganisation

**[Betrieb]** und **[Organ]**: Erreichbarkeit, Stellvertretungen, Eskalation und Kommunikation an die Schulen. Status:
Offen.

## 9. Ausserbetriebnahme und Liquidation

| Nr. | Schritt | Zuständig | Status |
| --- | --- | --- | --- |
| L1 | Organisation verlässt die Plattform: Daten der Organisation exportieren und übergeben (Zuweisungen, Rollen-Rechte-Matrix, Protokolle) | Betrieb, Organ | Offen |
| L2 | Geschäftsunterlagen vor dem Löschen dem zuständigen Archiv anbieten («anbieten, dann löschen») | Organ | Offen |
| L3 | Daten der Organisation in Ident und in den Modulen löschen, Tokens und Zugänge ohne Konto sperren, Servicekonten und Schlüssel widerrufen | Betrieb | Offen |
| L4 | Sicherungen: Löschung nach Ablauf der Aufbewahrung der Sicherungen; **[Betrieb]**: Frist | Betrieb | Offen |
| L5 | Löschnachweis an das Organ | Betrieb | Offen |
| L6 | Einstellung der ganzen Plattform: Ankündigungsfrist, Übergabe an alle Organisationen, danach L2 bis L5 | Betrieb | Offen |

Der Ablauf ist im Konzept noch nicht im Einzelnen festgelegt. Bis dahin gilt die Regelung im Vertrag über das
Bearbeiten im Auftrag.

## 10. Weitere Detailkonzepte

| Dokument | Inhalt | Status |
| --- | --- | --- |
| [KONZEPT-ROLLEN.md](../KONZEPT-ROLLEN.md) | Rollen- und Berechtigungsmodell mit Regeln, Entscheiden und Festlegungen | Im Test |
| [DATENSCHUTZ-FOLGENABSCHAETZUNG.md](../DATENSCHUTZ-FOLGENABSCHAETZUNG.md) | Folgenabschätzung zum Rollenmodell | Im Test |
| [EduKSX-Ident: Verzeichnis, Folgenabschätzung, Betrieb, Nachweis ISMS](https://github.com/MarkusKeller8200/EduKSX-Ident/tree/main/docs) | Unterlagen von Ident | In Arbeit |
| [KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md) | Klassifizierung, Bearbeiten im Auftrag, Anbieter, Archivierung | Im Test |
| [Vorlage Auftragsbearbeitung](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md) | Vertragsergänzung mit Abgleich zu den Checklisten der Datenschutzbeauftragten | Im Test |
| Betriebskonzept | **[Betrieb]**, nicht öffentlich | Offen |

## 11. Offene Punkte

| Nr. | Punkt | Wer | Status |
| --- | --- | --- | --- |
| 1 | Abschnitte mit **[Betrieb]** ergänzen: Systemübersicht, Anbieter, Härtung, Verschlüsselung, Sicherung, Notfallorganisation | Betrieb | Offen |
| 2 | Abschnitte mit **[Organ]** ergänzen: Sicherheitsstufe nach IVSV, Verfügbarkeit, Besetzung der Rollen, Abnahme | Organ | Offen |
| 3 | Ausserbetriebnahme im Konzept festlegen (Abschnitt 9) | Projekt, über EduKSX-Architektur | Offen |
| 4 | Folgenabschätzung von Ident fertigstellen und dieses Konzept danach abgleichen (Ident #68) | Projekt | Offen |
| 5 | Gegenstellen in Ident und Übertritt bauen (Etappen 3 und 4), danach Status in Abschnitt 5.3 und 6 nachführen | Projekt | Offen |
| 6 | Antworten der Datenschutzbeauftragten auf F1 bis F4 einarbeiten | Organ, Projekt | Offen |
| 7 | Datensicherung im Core: Schlüsselpaar erzeugen und verwahren, Objektsperre für das Löschregister, Regel für heruntergeladene Kopien umsetzen (M20 bis M22) | Betrieb | Offen |

## 12. Verlauf

- 2026-12-18: angelegt als Entwurf (#244).
- 2026-12-18: Massnahmen M20 bis M22 zur Datensicherung im Core, offener Punkt 7 (#279).
