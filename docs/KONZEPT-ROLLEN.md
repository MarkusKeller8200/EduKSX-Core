# Konzept: Rollen und Berechtigungen (#147)

Stand: 2026-12-16 (Version 1.1, Meilenstein 0.9.0) · Status: **BESCHLOSSEN** (Konzept), Umsetzung in Etappen

Verbindlichkeit nach `docs/KONZEPT-VORLAGE.md`: Alles in diesem Dokument ist **BESCHLOSSEN** (Markus, 16.12.2026),
ausser dem Abschnitt «Ausblick» (vorbereitet, nicht beschlossen). Ein Konzept ist keine
Freigabe: Jede Etappe wird erst umgesetzt, wenn ihr Issue auf `_1 bereit` steht.

## Kurzfassung

**EduKSX vergibt Rechte über eine Kette: Zuweisung → Funktionsrolle → Modulrolle → Recht.** Eine Funktionsrolle beschreibt, was jemand an der Schule ist (z. B. Klassenlehrperson), und gilt in allen Modulen. Jedes Modul legt fest, welche seiner Modulrollen eine Funktionsrolle bekommt, und prüft im Code immer das einzelne Recht.

Der Core liefert einen festen Katalog von Grundrollen in 15 Bereichen mit 84 zuweisbaren Rollen. Jede Rolle hat einen festen Schlüssel `bereich.rolle` und einen frei wählbaren Anzeigenamen. Eine Schule schaltet optionale Rollen ein, leitet eigene Rollen ab und passt an, welche Modulrollen eine Funktionsrolle bekommt, ohne dass Code geändert wird.

**Grundsätze**

- **Ident verwaltet, wer jemand ist. Das Modul legt fest, was die Person darf. Der Core setzt es durch.**
- Ohne zugewiesenes oder geerbtes Recht gibt es keinen Zugriff.
- Vererbung gibt nur Rechte dazu, nimmt nie welche weg.
- Besonders schützenswerte Rechte werden nie vererbt.
- Wer Rollen verwaltet, sieht dadurch keine Fachdaten.
- Jedes Recht gilt nur im Geltungsbereich seiner Zuweisung.
- Jede Entscheidung über einen Zugriff ist nachvollziehbar und protokolliert.
- Module laufen auch ohne Ident mit demselben Rollenmodell.
- Jede Prüfung läuft auf dem Server und berücksichtigt den Mandanten; fehlen Angaben oder sind sie nicht auflösbar, wird der Zugriff verweigert.
- Ein Modul-Update vergibt nie unbemerkt neue Rechte.

## Modell

**Eine Person erhält Rechte nur über Zuweisung → Funktionsrolle → Modulrolle → Recht; geprüft wird immer das Recht, nie der Name einer Rolle.**

| Ebene | Inhalt | Wer legt fest | Wo | Beispiel |
| --- | --- | --- | --- | --- |
| Zuweisung | Person + Funktionsrolle + Geltungsbereich + Zeitraum | Organisations-Admin der Schule | Ident, ohne Ident lokal im Modul | M. Muster ist Klassenlehrperson der 3a bis 31.07.2027 |
| Funktionsrolle | Was jemand an der Schule ist; gilt in allen Modulen | Core (Grundrollen), Schule (eigene Rollen) | Core-Katalog, Ident bzw. lokal | `pedagogy.class_teacher`, `org.pedagogy.cycle3_head` |
| Zuordnung | Welche Modulrollen eine Funktionsrolle bekommt | Modul (Vorlage), Schule (Anpassung) | Vorlage im Code des Moduls, Anpassung in Ident bzw. lokal | `pedagogy.teacher` → `registry: reader` |
| Modulrolle | Bündel von Rechten eines Moduls | Modul | Code des Moduls | `registry: secretariat` |
| Recht | Eine Aktion auf einer Ressource, mit Eigenschaften | Modul, beim Core angemeldet | Code des Moduls | `registry: transition_rounds.read` |

**Zuständigkeiten**

| Teil | Verantwortung |
| --- | --- |
| Ident | Identitäten, Mitgliedschaften, Zuweisungen, eigene Funktionsrollen und angepasste Zuordnungen je Organisation; löst die Kette auf und liefert je Modul die Modulrollen mit Geltungsbereich im Claim `eduksx_roles` |
| connect | Stammdaten: Standorte, Stufen, Fachstellen, Klassen und Gruppen, Beziehungen |
| Core (`src/Access`) | Rollenkatalog, Register der Rechte, Auflösung von Rechten und Geltungsbereichen, Vererbung je Recht, Bedingungen, Funktionstrennung, Rechte-Inspektor, Protokoll; gemeinsame Oberfläche für die Zuordnung; Zuweisungen und Auflösung für Module ohne Ident |
| Modul | Rechte mit Eigenschaften, Modulrollen, Vorlage der Zuordnung, fachliche Bedingungen (z. B. Prozessstatus) |

**Mit und ohne Ident:** Katalog, Zuweisungen und Auflösung sind ein Baustein im Core. Ein Modul mit lokaler Anmeldung (`eduksx.auth.local`) führt Zuweisungen und Zuordnungen selbst, mit denselben Regeln. Mit Ident kommen sie aus dem Claim, und Ident nutzt denselben Core-Code. Ein Wechsel von lokal zu Ident übernimmt die Zuweisungen.

### Berechtigungsmanifest

**Jedes Modul beschreibt seine Rechte, Modulrollen und die Vorlage der Zuordnung in einem Manifest, das der Core auswertet.** Es steht in `config/eduksx.php` und im Steckbrief des Moduls; eine eigene Datei braucht es nicht. Jedes Recht trägt seine Eigenschaften (R16): vererbbar, delegierbar, Schutzklasse, besonders schützenswert, Freigabe nötig, Step-up nötig, Protokoll nötig, zulässige Geltungsbereiche.

```php
'access' => [
    'abilities' => [
        'pupils.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal',
                          'scopes' => ['organization', 'site', 'class']],
        'pupils.export_sensitive' => ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                          'sensitive' => true, 'approval' => true, 'step_up' => true],
    ],
    'roles' => [
        'reader'             => ['pupils.read'],
        'sensitive_exporter' => ['pupils.export_sensitive'],
    ],
    'function_roles' => [
        'pedagogy.teacher' => ['reader'],
    ],
],
```

### Lebenszyklus eines Moduls

| Ereignis | Verhalten |
| --- | --- |
| Installation | Rechte, Modulrollen und Vorlage beim Core anmelden |
| Aktivierung | freigegebene Zuordnungen werden wirksam |
| Update mit neuen oder erweiterten Rechten | Vorschau, wer Rechte gewinnt; wirksam erst nach Freigabe |
| Update mit geänderten Rechten | bestehende Freigaben werden geprüft |
| Update mit entfernten Rechten | betroffene Zuordnungen werden sofort bereinigt, ohne auf eine Freigabe zu warten |
| Deaktivierung | alle Zugriffe auf das Modul gesperrt |
| Deinstallation | aktive Zuordnungen entfernt, Historie bleibt erhalten |

## Schlüssel

**Jede zuweisbare Rolle hat einen festen technischen Schlüssel `bereich.rolle`; der Name, den die Schule sieht, ist frei.** Am Schlüssel sieht man, wohin die Rolle gehört, und die Liste sortiert sich nach Bereichen.

| Nr. | Regel | Beispiel |
| --- | --- | --- |
| S1 | Zuweisbare Rolle = `bereich.rolle`; ohne Punkt nur Wurzel (`person`), Gruppe (`staff`), Bereiche und `org_admin`. | `board.member` |
| S2 | Bereiche und Gruppen sind nie zuweisbar. | `administration.clerk`, nicht `administration` |
| S3 | Bereich in der Einzahl, Englisch, Kleinbuchstaben, Wörter mit `_`. | `parent`, `pupil`, `provider` |
| S4 | Kein Präfix, der den Bereich wiederholt. | `administration.hr` |
| S5 | Leitung eines Bereichs = `bereich.head`, Leitung einer Teilgruppe = `bereich.<gruppe>_head`. | `care.head`, `administration.pupils_head` |
| S6 | Schulleitung heisst überall `principal`. | `pedagogy.principal`, `transition.principal` |
| S7 | Rollen heissen nach der Person, nicht nach der Tätigkeit. | `counseling.speech_therapist` |
| S8 | Keine Abkürzungen ausser `ict`; die deutsche Bezeichnung trägt die gewohnten Kürzel (PICTS, DaZ, HSK). | `ict.pedagogical_support` |
| S9 | Die Elternrolle steht nicht im Schlüssel, sondern im Katalog. So bleibt der Schlüssel gleich, wenn sich der Baum ändert. | `pedagogy.class_teacher` erbt von `pedagogy.teacher` |
| S10 | Eigene Rollen der Schule: `org.<bereich>.<rolle>`, damit sie nie mit Grundrollen kollidieren. | `org.pedagogy.cycle3_head` |

**Anzeigenamen:** Der Schlüssel einer Grundrolle ändert sich nie. Jede Schule kann ihr einen eigenen Anzeigenamen geben, z. B. «Schulleitung Primar» für `pedagogy.principal`. Protokolle und Matrix zeigen beides.

**Edulog:** Die Rollen aus Edulog werden als Vorschlag übernommen: `teacher` → `pedagogy.teacher`, `principal` → `pedagogy.principal`, `administration` → `administration.clerk`, `technician` → `ict.technical_support`. Der Organisations-Admin bestätigt sie.

## Rollenkatalog

**Der Core liefert 101 Einträge: die Wurzel, die Gruppe Mitarbeitende, 15 Bereiche und 84 zuweisbare Grundrollen, davon 30 optional.** Oben unter `person` stehen die Bereiche ohne Anstellung (Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt), unten unter `staff` die Bereiche mit Anstellung (Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung). Jede Rolle erbt alle vererbbaren Rechte ihrer Elternrolle; Bereiche und Gruppen ordnen nur und sind nie zuweisbar.

| Bereich | Rolle | Schlüssel | erbt von | Hinweis |
| --- | --- | --- | --- | --- |
| – | Person mit Zugang | `person` | – | Wurzel, nicht zuweisbar; jede bestätigte Person |
| – | Organisations-Admin | `org_admin` | `person` | verwaltet Personen und Rollen, ohne Fachrechte (R6) |
| – | Mitarbeitende | `staff` | `person` | Gruppe, nicht zuweisbar |
| Schulbehörde | Schulbehörde / Schulpflege | `board` | `person` | Bereich; das Gremium ist zugleich Geltungsbereich |
| Schulbehörde | Behördenmitglied | `board.member` | `board` |  |
| Schulbehörde | Schulpräsidium | `board.president` | `board.member` |  |
| Governance | Governance | `governance` | `person` | Bereich; intern oder extern; prüfen, nicht bearbeiten |
| Governance | Datenschutzbeauftragte:r | `governance.data_protection_officer` | `governance` | Protokolle, Rollen-Rechte-Matrix, Verzeichnis der Datenbestände; keine Fachdaten |
| Governance | Informationssicherheitsverantwortliche:r (ISV) | `governance.security_officer` | `governance` | Sicherheitsprotokoll, Vorfälle, Matrix; keine Fachdaten |
| Governance | Anwendungsdatenverantwortliche:r (ADV) | `governance.data_owner` | `governance` | fachlich verantwortlich für die Daten einer Anwendung; Geltungsbereich: Modul; gibt Rollen und Dienstleister-Zugänge frei |
| Governance | Externe Revision | `governance.auditor` | `governance` | optional; befristet, nur lesend |
| Governance | Auskunft (§ 20 IDG) | `governance.subject_access` | `governance` | nur zusätzlich zu einer Rolle der Verwaltung; in keiner Admin-Rolle; Vier-Augen; Inhalt nur nach den eigenen Leserechten |
| Eltern | Eltern | `parent` | `person` | Bereich |
| Eltern | Erziehungsberechtigte | `parent.guardian` | `parent` | nur Daten der eigenen Kinder |
| Eltern | Elternrat-Mitglied | `parent.council_member` | `parent.guardian` | zusätzlich Daten des Gremiums, keine weiteren Daten von Lernenden |
| Eltern | Elternrat-Präsidium | `parent.council_president` | `parent.council_member` |  |
| Dienstleister | Dienstleister | `provider` | `person` | Bereich; nur mit Vertrag, befristet, Geltungsbereich: Modul; jede Nutzung protokolliert |
| Dienstleister | Externer IT-Dienstleister | `provider.it_support` | `provider` | optional; Support ohne Adminrechte, sieht Konfiguration und Fehlermeldungen, keine Fachdaten |
| Dienstleister | Externer IT-Dienstleister mit Adminrechten | `provider.it_admin` | `provider.it_support` | optional; Vier-Augen-Freigabe durch ADV, Step-up, höchstens bis Auftragsende |
| Dienstleister | Auftragsbearbeiter | `provider.processor` | `provider` | optional; Bearbeiten im Auftrag (IDG), Zugriff nur im vertraglichen Umfang |
| Dienstleister | Software-Hersteller (Support) | `provider.vendor_support` | `provider` | optional; Fehleranalyse auf Anfrage, keine Fachdaten |
| Lernende | Lernende | `pupil` | `person` | Bereich |
| Lernende | Schülerin, Schüler | `pupil.student` | `pupil` | nur eigene Daten (Geltungsbereich Selbst) |
| Lernende | Klassenrat | `pupil.class_council` | `pupil.student` | Geltungsbereich: Klasse |
| Lernende | Schulparlament | `pupil.school_parliament` | `pupil.student` | Geltungsbereich: Standort |
| Externe | Externe | `external` | `person` | Bereich; keine Daten von Lernenden ohne ausdrückliche Zuweisung |
| Externe | Schulärztin, Schularzt | `external.school_doctor` | `external` | optional; nur Klassenlisten und Termine, Befunde bleiben im kantonalen System eSUK |
| Externe | Schulzahnärztin, Schulzahnarzt | `external.school_dentist` | `external` | optional; wie Schularzt (Schulzahnpflege) |
| Externe | HSK-Lehrperson | `external.heritage_language_teacher` | `external` | optional; Heimatliche Sprache und Kultur |
| Externe | Externe Fachstelle | `external.specialist` | `external` | optional; z. B. Stopp Gewalt, Prävention |
| Externe | Externe Therapeutin, externer Therapeut | `external.therapist` | `external` | optional; im Auftrag der Schule, Geltungsbereich: einzelne Lernende |
| Externe | Berufsberatung (biz) | `external.career_counselor` | `external` | optional; kantonale Berufs-, Studien- und Laufbahnberatung |
| Partnerschulen | Partnerschulen | `partner` | `person` | Bereich; Zugriff nur auf einzelne betroffene Lernende |
| Partnerschulen | Sonderschule | `partner.special_school` | `partner` | optional; Tagessonderschule, HPS, Schulheim |
| Partnerschulen | Lehrperson Sonderschule (ISS) | `partner.special_school_teacher` | `partner.special_school` | optional; integrierte Sonderschulung in einer eigenen Klasse |
| Partnerschulen | Spitalschule | `partner.hospital_school` | `partner` | optional |
| Partnerschulen | Privatschule | `partner.private_school` | `partner` | optional |
| Partnerschulen | Andere Volksschule | `partner.public_school` | `partner` | optional; Schulwechsel eines Kindes (Fall C) |
| Partnerschulen | Weiterführende Schule | `partner.upper_secondary_school` | `partner` | optional; Mittel- und Berufsfachschule beim Übertritt |
| Übertritt | Übertritt | `transition` | `person` | Bereich; nur für Schulen mit Übertritt; alle Zuweisungen enden mit dem Abschluss |
| Übertritt | Abgebende Schulverwaltung | `transition.administration` | `transition` | optional; Geltungsbereich abgebende Schulgemeinde |
| Übertritt | Leitung abgebende Schulverwaltung | `transition.administration_head` | `transition.administration` | optional; erfasst Personen der eigenen Gemeinde (Fall B) |
| Übertritt | Abgebende Schulleitung | `transition.principal` | `transition` | optional; meist ohne Modulrechte, z. B. nur Unterzeichnende |
| Übertritt | Abgebende Lehrperson | `transition.teacher` | `transition` | optional; meist Klassenlehrperson; Zugang ohne Konto; Geltungsbereich Klasse im Übertritt |
| Gesamtleitung | Gesamtleitung | `leadership` | `staff` | Bereich |
| Gesamtleitung | Geschäftsleitung | `leadership.executive_board` | `leadership` | optional |
| Gesamtleitung | Leitung Bildung | `leadership.education_head` | `leadership` | optional |
| Therapie und Beratung | Therapie und Beratung | `counseling` | `staff` | Bereich; alle Daten besonders schützenswert (R5) |
| Therapie und Beratung | Logopädie | `counseling.speech_therapist` | `counseling` |  |
| Therapie und Beratung | Psychomotorik | `counseling.psychomotor_therapist` | `counseling` |  |
| Therapie und Beratung | Psychotherapie | `counseling.psychotherapist` | `counseling` |  |
| Therapie und Beratung | Audiopädagogik | `counseling.audio_educator` | `counseling` |  |
| Therapie und Beratung | Schulsozialarbeit | `counseling.school_social_worker` | `counseling` |  |
| Therapie und Beratung | Schulpsychologischer Dienst | `counseling.school_psychologist` | `counseling` | optional, oft regional |
| Pädagogik | Pädagogik | `pedagogy` | `staff` | Bereich |
| Pädagogik | Schulleitung | `pedagogy.principal` | `pedagogy` | meist je Standort |
| Pädagogik | Schulleitungsassistenz | `pedagogy.principal_assistant` | `pedagogy` | optional; erbt nicht von der Schulleitung |
| Pädagogik | Lehrperson | `pedagogy.teacher` | `pedagogy` |  |
| Pädagogik | Klassenlehrperson | `pedagogy.class_teacher` | `pedagogy.teacher` | Geltungsbereich: Klasse |
| Pädagogik | Fachlehrperson | `pedagogy.subject_teacher` | `pedagogy.teacher` | Geltungsbereich: Kurs oder Fach |
| Pädagogik | Vikariat lang | `pedagogy.long_term_substitute` | `pedagogy.teacher` | befristet, wie Lehrperson; kantonal angestellt |
| Pädagogik | Schulische Heilpädagogik / Förderlehrperson | `pedagogy.special_needs_teacher` | `pedagogy.teacher` | Integrative Förderung, auch spezialisierte Förderlehrperson; besonders schützenswert (R5) |
| Pädagogik | DaZ-Lehrperson | `pedagogy.second_language_teacher` | `pedagogy.teacher` | Deutsch als Zweitsprache |
| Pädagogik | Kurslehrperson | `pedagogy.course_teacher` | `pedagogy.teacher` | optional; Kurse, Begabtenförderung |
| Pädagogik | Lehrperson Mittelschulvorbereitung | `pedagogy.exam_prep_teacher` | `pedagogy.teacher` | optional; Vorbereitungskurs für die Aufnahmeprüfung |
| Pädagogik | Berufswahl-Coach | `pedagogy.career_coach` | `pedagogy` | optional; schulinterne Begleitung der Berufswahl, auch ohne Lehrdiplom |
| Pädagogik | Kurzvikariat | `pedagogy.short_term_substitute` | `pedagogy` | höchstens 3 Tage, kommunal angestellt; weniger als Lehrperson |
| Pädagogik | Schulassistenz | `pedagogy.school_assistant` | `pedagogy` |  |
| Pädagogik | Klassenassistenz | `pedagogy.class_assistant` | `pedagogy` | Geltungsbereich: Klasse |
| Pädagogik | Zivildienstleistende | `pedagogy.civilian_service` | `pedagogy` | optional, befristet |
| Pädagogik | Praktikantinnen und Praktikanten | `pedagogy.intern` | `pedagogy` | optional, befristet |
| Pädagogik | Schulkonferenz | `pedagogy.school_conference` | `pedagogy` | Gremium der Lehrpersonen eines Standorts |
| Schulverwaltung | Schulverwaltung | `administration` | `staff` | Bereich |
| Schulverwaltung | Schulverwaltung allgemein | `administration.clerk` | `administration` | allgemeine Aufgaben der Verwaltung |
| Schulverwaltung | Schulverwaltungsleitung | `administration.head` | `administration` |  |
| Schulverwaltung | Fachbereich Mitarbeitende | `administration.hr` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Mitarbeitende | `administration.hr_head` | `administration.hr` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Lernende | `administration.pupils` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Lernende | `administration.pupils_head` | `administration.pupils` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Sonderpädagogik | `administration.special_needs` | `administration` | besonders schützenswert (R5) |
| Schulverwaltung | Leitung Fachbereich Sonderpädagogik | `administration.special_needs_head` | `administration.special_needs` | besonders schützenswerte Rechte stehen ausdrücklich in der Rolle (R5) |
| Schulverwaltung | Fachbereich Finanzen | `administration.finance` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Finanzen | `administration.finance_head` | `administration.finance` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Infrastruktur / Liegenschaften | `administration.facilities` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Infrastruktur / Liegenschaften | `administration.facilities_head` | `administration.facilities` | Geltungsbereich = Fachstelle |
| ICT | ICT | `ict` | `staff` | Bereich |
| ICT | Leitung ICT | `ict.head` | `ict` | weitere ICT-Rollen nach Bedarf zusätzlich zuweisen |
| ICT | Pädagogischer ICT-Support (PICTS) | `ict.pedagogical_support` | `ict` | meist je Standort |
| ICT | Technischer ICT-Support (TICTS) | `ict.technical_support` | `ict` | meist je Standort |
| ICT | Systemadministration | `ict.system_admin` | `ict` | Einstellungen, Anbindungen und Servicekonten der Schule; keine Fachdaten |
| ICT | Applikationsverantwortliche:r | `ict.application_manager` | `ict` | technisch verantwortlich für ein Modul; Geltungsbereich: Modul |
| ICT | Lizenzverwaltung | `ict.license_manager` | `ict` | Lizenzen und Zuteilungen |
| Betrieb | Betrieb | `operations` | `staff` | Bereich |
| Betrieb | Hauswart / Hausdienst | `operations.caretaker` | `operations` | meist je Standort |
| Betrieb | Hauswartleitung | `operations.caretaker_head` | `operations.caretaker` |  |
| Betrieb | Hallenwart | `operations.hall_caretaker` | `operations` |  |
| Betrieb | Reinigung | `operations.cleaner` | `operations` |  |
| Betrieb | Schulbusfahrerin, Schulbusfahrer | `operations.bus_driver` | `operations` |  |
| Betreuung | Betreuung / Tagesstrukturen | `care` | `staff` | Bereich; Hort, Mittagstisch, Tagesschule |
| Betreuung | Betreuungsperson | `care.carer` | `care` |  |
| Betreuung | Leitung Betreuung | `care.head` | `care.carer` |  |

**Fachstellen:** Ist ein Fachbereich als Fachstelle organisiert, ist die Fachstelle eine Einheit (Geltungsbereich). Mitarbeitende erhalten die Rolle des Fachbereichs, die Leitung die Rolle `<fachbereich>_head`, die von ihr erbt.

**Stellen ohne Anmeldung:** Volksschulamt, kjz, KESB, Polizei und Gemeindeamt erhalten keine Rolle. Sie bekommen Daten über eine Schnittstelle oder einen Export; jede Bekanntgabe wird protokolliert.

**Funktionen ohne Modulrechte:** Eine Funktionsrolle braucht nicht in jedem Modul Rechte. Sie kann in einem Modul nur als Adresse, Eingeladene oder Unterzeichnende vorkommen.

**Leitungen:** Der Rollenbaum ist kein Organigramm. Schulleitung, Gesamtleitung, Schulverwaltungsleitung, Leitung ICT und Schulpräsidium erben nur vom Bereich, nicht die Rechte der Personen, die sie führen. Braucht eine Leitung solche Rechte, bekommt sie die Rolle zusätzlich zugewiesen. Nur die Leitung einer Teilgruppe (Fachbereich, Hauswart, Betreuung) erbt die Rolle ihrer Gruppe.

## Geltungsbereiche und Bedingungen

**Jede Zuweisung nennt einen Geltungsbereich; die Rolle gilt dort und in allem, was darin liegt.** Es braucht deshalb keine Rolle «Lehrperson Schulhaus Nord», sondern die Rolle Lehrperson mit dem Geltungsbereich Schulhaus Nord.

| Geltungsbereich | Beispiel | Hinweis |
| --- | --- | --- |
| Organisation | Sekundarschulgemeinde | grösster Bereich einer Schule |
| Standort / Einheit | Schulhaus Nord, Fachstelle, Gremium | jedes Schulhaus ist ein Standort |
| Stufe | Kindergarten, Primarstufe, Sekundarstufe |  |
| Klasse / Gruppe | Klasse 3a, Fördergruppe |  |
| Fach / Kurs | Mathematik, Wahlfach Informatik |  |
| Modul | Registry | z. B. für ADV, Applikationsverantwortliche, Dienstleister |
| Einzelne Lernende | ein Kind | Partnerschulen, externe Therapien, ISS |
| Beziehung | eigene Kinder, zugeordnete Personen | Eltern |
| Selbst | eigene Daten | Lernende |
| Übertritt | Übertritt 2027 | endet mit dem Abschluss |
| Abgebende Schulgemeinde | Primarschule X | eine externe Gemeinde ist kein Standort der eigenen Schule |
| Klasse im Übertritt | 6a der Primarschule X | auch mit Stellenteilung |

Organisation ⊃ Standort/Einheit ⊃ Klasse/Gruppe ⊃ Selbst. Standorte, Stufen, Fachstellen und Klassen kommen aus connect. Die Plattform liegt ausserhalb jeder Organisation: Der Super-Admin hat keinen Geltungsbereich in einer Schule, nur den protokollierten Notfallzugriff.

**Kein Ausweiten:** Jedes Recht behält den Geltungsbereich seiner Zuweisung. Wer als PICTS für das ganze Schulhaus und als Klassenlehrperson für die 3a zugewiesen ist, hat die Rechte der Klassenlehrperson trotzdem nur in der 3a. Rechte als Eltern hängen immer an der Beziehung zum eigenen Kind, auch im Elternrat.

**Kombinierte Geltungsbereiche:** Eine Zuweisung kann mehrere Geltungsbereiche haben; sie gelten alle zugleich (UND). Mehrere Zuweisungen sind getrennte Zugriffswege (ODER). Ein Geltungsbereich schränkt nur ein: Er erweitert nie, was ein Recht erlaubt, und ersetzt keine Beziehung oder Bedingung. Beim Klassenrat bleibt das Recht «eigene Daten» deshalb bei den eigenen Daten, auch mit dem Geltungsbereich Klasse.

| Funktion | Kombination |
| --- | --- |
| Stufenleitung | Standort + Stufe |
| Fachlehrperson | Standort + Klasse + Fach |
| Applikationsverantwortliche | Organisation + Modul |
| Externer Dienstleister | Organisation + Modul, mit Enddatum |
| Abgebende Lehrperson | Übertritt + abgebende Schulgemeinde + Klasse im Übertritt |
| Schulsozialarbeit | Standort + zugeordnete Lernende |
| Betreuungsperson | Standort + Betreuungsgruppe |

```json
{"role": "org.pedagogy.cycle3_head",
 "scopes": {"organization": "org-001", "site": "site-nord", "level": "cycle-3"}}
```

**Bedingungen:** Fall, Prozessstatus (z. B. Übertritt nur im Entwurf bearbeiten), einzelnes Objekt, Datenkategorie oder Feld sind keine Geltungsbereiche einer Zuweisung. Das Modul prüft sie über einen Haken im Core, nachdem Recht und Geltungsbereich erfüllt sind. Ein Zugriff ist nur erlaubt, wenn Recht, Geltungsbereich und alle Bedingungen erfüllt sind.

## Zuweisung und Zugang

**Rechte kommen auf drei Wegen zu einer Person oder einem System: über die Zuweisung einer Funktionsrolle, über einen befristeten Zugang ohne Konto oder als Servicekonto mit Modulrollen.**

| Art | Für wen | Inhalt | Ende |
| --- | --- | --- | --- |
| Zuweisung | Personen mit Konto | Funktionsrolle + Geltungsbereich + Beginn und Ende | Enddatum oder Überprüfung zum Schuljahreswechsel |
| Zugang ohne Konto | abgebende Lehrpersonen, Eltern, Lernende | Link und Einmalcode, gebunden an eine Klasse im Übertritt oder ein Kind; nur Hashes gespeichert, Sperre nach Fehlversuchen | Frist oder Abschluss, immer befristet |
| Servicekonto | Schnittstellen | direkt Modulrollen mit Geltungsbereich, keine Funktionsrolle; verwaltet vom Organisations-Admin | Enddatum |

- Eine Person kann mehrere Zuweisungen haben; die Rechte werden vereinigt, jedes im eigenen Geltungsbereich.
- **Stellvertretung** ist eine befristete Zuweisung; bei sensiblen Rollen bestätigt eine zweite Person, und die vertretene Person behält ihre Rolle.
- **Enddatum Pflicht** bei Vikariat, Praktikum, Zivildienst, Stellvertretung und Übertritt. Alle übrigen Zuweisungen werden zum Schuljahreswechsel überprüft.
- **Besonders schützenswerte Rollen** werden über einen Vier-Augen-Antrag zugewiesen.
- Ein **Konto in Ident** bekommen Eltern und Lernende erst, wenn ein Modul es wirklich braucht. Der Zugang ohne Konto ist ein Baustein im Core.

### Übertritt

**Beim Übertritt arbeiten Personen der abgebenden Schule befristet mit; ihre Rechte reichen nie über die eigene Gemeinde und den eigenen Übertritt hinaus.** Der Bereich Übertritt ist optional und hat vier Rollen: Abgebende Schulverwaltung, deren Leitung, Abgebende Schulleitung und Abgebende Lehrperson.

| Fall | Situation | Wie die Zuweisungen entstehen |
| --- | --- | --- |
| A | Eigene Schulgemeinde mit beiden Stufen | automatisch aus bestehenden Zuweisungen, z. B. Klassenlehrperson der 6. Klasse → Abgebende Lehrperson |
| B | Externe Schulgemeinde, z. B. Primarschule auf Gemeindegebiet und Sekundarschule als Kreisschulgemeinde | Die aufnehmende Schulverwaltung lädt die abgebende ein. Deren Leitung erfasst Personen der eigenen Gemeinde, die aufnehmende Schulverwaltung bestätigt sie. |
| C | Schulwechsel eines einzelnen Kindes | Zuweisung nur für dieses Kind |

Alle Zuweisungen im Übertritt enden mit seinem Abschluss.

## Anpassung durch die Schule

**Eine Schule passt das Modell an ihre Organisation an, ohne Code zu ändern; die Grundrollen und ihre Schlüssel bleiben unverändert.** Eine eigene Rolle hängt an genau einer Grundrolle und gibt nur Rechte dazu. Kennt ein Modul die eigene Rolle nicht, gilt die Zuordnung dieser Grundrolle.

| Die Schule darf | Die Schule darf nicht |
| --- | --- |
| optionale Grundrollen ein- und ausschalten | Grundrollen ändern oder löschen |
| Grundrollen eigene Anzeigenamen geben | den Schlüssel einer Grundrolle ändern |
| eigene Funktionsrollen `org.<bereich>.<rolle>` anlegen, umbenennen, archivieren (Tiefe begrenzt, z. B. 3 Ebenen) | einer Rolle Rechte wegnehmen, die sie von der Elternrolle erbt |
| eigene Bereiche und Gruppen zum Ordnen anlegen (nicht zuweisbar) | eine Rolle unterordnen, ohne dass sie erbt |
| die Zuordnung Funktionsrolle → Modulrollen anpassen, ausgehend von der Vorlage des Moduls | Modulrollen aus einzelnen Rechten zusammenstellen |
| Rollen mit Geltungsbereich und Enddatum zuweisen | besonders schützenswerte Modulrollen ohne Vier-Augen-Antrag zuweisen |
| die Rollen-Rechte-Matrix der eigenen Organisation ansehen und exportieren | Rechte der Schutzklasse `system` vergeben; Rollen einer anderen Organisation sehen |

**Zuordnung anpassen:** Ohne Einstellung gilt die Vorlage des Moduls. Jede Anpassung ist versioniert und protokolliert; vor dem Speichern zeigt eine Vorschau, wer Rechte gewinnt oder verliert. Die Oberfläche dafür ist ein gemeinsamer Baustein aus dem Core. Später kann ein Modul zusätzlich erlauben, eigene Modulrollen aus einzelnen Rechten zu bauen; deshalb melden die Module ihre Rechte schon jetzt mit allen Eigenschaften beim Core an.

### Zustände der Zuordnung

| Zustand | Verhalten |
| --- | --- |
| Standard | verwendet die aktuelle freigegebene Vorlage des Moduls |
| Individuell | verwendet die Zuordnung der Schule |
| Keine Zuordnung | die Rolle erhält ausdrücklich keine direkten Modulrollen; eine leere Zuordnung aktiviert die Vorlage nicht wieder |

Geerbte Rechte bleiben in allen drei Zuständen erhalten. Jede individuelle Zuordnung lässt sich auf die Vorlage zurücksetzen.

### Lebenszyklus einer Rolle

| Zustand | Bedeutung |
| --- | --- |
| Entwurf | wird vorbereitet, nicht zuweisbar; Freigabe über den Vier-Augen-Antrag, wo nötig |
| Aktiv | zuweisbar und wirksam |
| Abgelöst | bestehende Zuweisungen wirken weiter, keine neuen Zuweisungen |
| Archiviert | nicht mehr wirksam, bleibt im Protokoll nachvollziehbar |

Vor dem Ablösen oder Archivieren zeigt der Core die Wirkung auf untergeordnete Rollen, Zuweisungen und Zuordnungen. Eine Rolle mit aktiven Abhängigkeiten wird nur mit einer geführten Migration archiviert.

## Administration

**Verwalten und fachlich Bearbeiten sind getrennt: Keine Admin-Rolle sieht dadurch Fachdaten.** In kleinen Schulen kann dieselbe Person mehrere dieser Aufgaben haben; sie bleiben trotzdem getrennte Rollen.

| Rolle | Verantwortung | Fachdaten |
| --- | --- | --- |
| Super-Admin (Plattform) | Plattformbetrieb, Schutzklasse `system` | nein; besonders schützenswerte Daten nur über den Notfallzugriff (höchstens 60 Minuten, protokolliert) |
| Organisations-Admin (`org_admin`) | Personen, Zuweisungen, eigene Rollen, Servicekonten | nein |
| Systemadministration (`ict.system_admin`) | Einstellungen, Anbindungen, Servicekonten der Schule | nein |
| Applikationsverantwortliche (`ict.application_manager`) | Technik eines Moduls | nein |
| Zuordnung verwalten (eigenes Recht) | Zuordnung Funktionsrolle → Modulrollen eines Moduls | nein |
| Fachliche Modulrolle | fachliche Admin-Aufgaben, z. B. Export mit AHV-Nummer, Einschulung abschliessen | ja, im Geltungsbereich |
| ADV (`governance.data_owner`) | fachliche Verantwortung für die Daten eines Moduls, gibt Rollen und Dienstleister-Zugänge frei | nach eigenen Rechten |
| Datenschutz und ISV | Kontrolle: Protokolle, Matrix, Vorfälle | nein |

Ein Modul hat keine Admin-Rolle, die Technik und Fachliches mischt.

### Rechte der Rechteverwaltung

**Auch die Verwaltung von Rollen und Rechten läuft über einzelne Rechte des Core.** So kann z. B. eine Applikationsverantwortliche die Zuordnung ihres Moduls bearbeiten, ohne Rollen zuweisen zu dürfen. Wer vergibt, darf nur Rollen und Rechte vergeben, die als delegierbar gekennzeichnet sind und im eigenen Geltungsbereich liegen.

| Recht | Funktion |
| --- | --- |
| `access.roles.read` | Rollen ansehen |
| `access.roles.create` | eigene Rollen erstellen |
| `access.roles.update` | Rollen bearbeiten |
| `access.roles.archive` | Rollen ablösen und archivieren |
| `access.assignments.read` | Zuweisungen ansehen |
| `access.assignments.create` | Rollen zuweisen |
| `access.assignments.revoke` | Zuweisungen entziehen |
| `access.mappings.read` | Zuordnungen ansehen |
| `access.mappings.update` | Zuordnungen bearbeiten |
| `access.approvals.review` | Anträge prüfen |
| `access.approvals.approve` | Anträge genehmigen |
| `access.delegations.manage` | Stellvertretungen verwalten |
| `access.reviews.manage` | jährliche Überprüfung durchführen |
| `access.matrix.export` | Rollen-Rechte-Matrix exportieren |
| `access.inspector.use` | Rechte-Inspektor verwenden |
| `access.audit.read` | Sicherheitsprotokoll ansehen |

### Funktionstrennung

**Eine Person darf mehrere Rollen haben, aber nie zwei Schritte desselben Vorgangs ausführen, die getrennt sein müssen.** Niemand genehmigt den eigenen Antrag, die eigene Rechteausweitung oder die eigene Rechnung, weder direkt noch über eine Stellvertretung. Diese dynamische Trennung gilt von Anfang an und passt auch für kleine Schulen. Verbote bestimmter Rollenkombinationen (statische Trennung, z. B. externe Revision und Sachbearbeitung) sind im Modell vorbereitet und kommen später als Einstellung je Schule.

## Regeln

**35 Regeln halten das Modell sicher und prüfbar.** Sie folgen dem IDG Kanton Zürich: nur so viele Rechte wie für die Aufgabe nötig, Verwalten getrennt vom Bearbeiten, alles nachvollziehbar.

| Nr. | Regel |
| --- | --- |
| R1 | Geprüft wird immer das Recht, nie der Name einer Rolle. |
| R2 | Vererbung ist nur additiv: Eine Rolle hat alle vererbbaren Rechte der Elternrolle und mehr, es gibt keine Verbote. Eine untergeordnete Rolle erbt immer. |
| R3 | Jede Rolle hat höchstens eine Elternrolle (Baum). Mehrere Aufgaben = mehrere Zuweisungen; die Rechte werden vereinigt. |
| R4 | Jede eigene Rolle einer Schule hängt an genau einer Grundrolle. Kennt ein Modul die eigene Rolle nicht, gilt die Zuordnung dieser Grundrolle. |
| R5 | Besonders schützenswerte Rechte werden nie vererbt: Sie stehen in jeder Rolle ausdrücklich, auch beim Kombinieren und Kopieren, und ihre Zuweisung läuft über den Vier-Augen-Antrag. |
| R6 | Verwalten ist nicht Sehen: Der Organisations-Admin vergibt Rollen, bekommt dadurch aber keine Fachrechte. Eine sensible Rolle kann er sich nicht selbst geben. |
| R7 | Keine Rechteausweitung: Wer delegiert, vergibt nur innerhalb des eigenen Geltungsbereichs; privilegierte Rollen nur mit frischem zweitem Faktor (Step-up). |
| R8 | Rechte der Schutzklasse `system` hat nur der Plattformbetrieb; der Super-Admin bekommt besonders schützenswerte Rechte nur über den Notfallzugriff. |
| R9 | Zuweisungen haben ein Enddatum oder werden zum Schuljahreswechsel überprüft; bei befristeten Einsätzen und im Übertritt ist das Enddatum Pflicht. |
| R10 | Jede Änderung an Rollen, Zuordnungen und Zuweisungen steht im Sicherheitsprotokoll; die Matrix je Organisation lässt sich als ISMS-Nachweis erzeugen. |
| R11 | Grundrollen sind mit dem Core versioniert. Ändert ein Update geerbte Rechte, sieht der Organisations-Admin die Abweichung vor dem Wirksamwerden. |
| R12 | Stellvertretung ist eine befristete Zuweisung; bei sensiblen Rollen bestätigt eine zweite Person. |
| R13 | Zugänge ohne Konto sind immer befristet und an eine Klasse im Übertritt oder ein Kind gebunden. |
| R14 | Ohne zugewiesenes oder gültig geerbtes Recht gibt es keinen Zugriff (Default Deny). |
| R15 | Die Zuordnung Funktionsrolle → Modulrollen ändert nur, wer das eigene Recht dafür hat. Betrifft sie privilegierte oder besonders schützenswerte Rechte, bestätigt eine zweite Person; niemand gibt einer eigenen Rolle allein neue Rechte. |
| R16 | Jedes Recht trägt Eigenschaften: vererbbar, delegierbar, Schutzklasse (`normal`, `privileged`, `system`), besonders schützenswert, Vier-Augen nötig, Step-up nötig, Befristung nötig, zulässige Geltungsbereiche. |
| R17 | Jedes Recht behält den Geltungsbereich seiner Zuweisung; Zuweisungen weiten einander nicht aus. Rechte als Eltern hängen an der Beziehung zum Kind. |
| R18 | Ein Entzug oder eine Änderung wirkt spätestens nach 5 Minuten, auch wenn ein ausgestelltes Token noch gilt; Sperren und Entzüge besonders schützenswerter Rollen wirken sofort. |
| R19 | Jede Entscheidung über einen Zugriff lässt sich erklären: Recht, Modulrolle, Funktionsrolle, geerbt von, Geltungsbereich, Gültigkeit, Bedingungen. |
| R20 | Schlüssel folgen dem Schema S1–S10; eigene Rollen tragen das Präfix `org.`. |

**Betrieb, Lebenszyklus und Durchsetzung**

| Nr. | Regel |
| --- | --- |
| R21 | Eine Zuweisung kann mehrere Geltungsbereiche haben, die alle zugleich gelten. Ein Geltungsbereich schränkt nur ein und erweitert nie, was ein Recht erlaubt. |
| R22 | Jede Prüfung berücksichtigt zwingend den Mandanten; Daten und Rollen einer anderen Organisation sind nie erreichbar. |
| R23 | Rollen haben einen Lebenszyklus: Entwurf, Aktiv, Abgelöst, Archiviert. |
| R24 | Eine Rolle mit aktiven Abhängigkeiten wird nur mit Wirkungsanzeige und geführter Migration abgelöst oder archiviert. |
| R25 | Niemand führt zwei Schritte desselben Vorgangs aus, die getrennt sein müssen. Verbote von Rollenkombinationen sind vorbereitet. |
| R26 | Vergeben darf man nur Rollen und Rechte, die als delegierbar gekennzeichnet sind, im eigenen Geltungsbereich und mit dem passenden `access.*`-Recht. |
| R27 | Die Herkunft jedes wirksamen Rechts bleibt nachvollziehbar: Zuweisung, Funktionsrolle, Quellrolle, Modulrolle, direkt oder geerbt, Geltungsbereich, Gültigkeit, Version, Freigabe. Ob ein Recht vererbt wird, prüft der Core beim einzelnen Recht, nicht bei der Modulrolle. |
| R28 | Installation, Update, Deaktivierung und Deinstallation eines Moduls berücksichtigen seine Rechte und Zuordnungen. |
| R29 | Neue oder erweiterte Rechte aus einem Update werden erst nach Vorschau und Freigabe wirksam; Entzüge wirken sofort. |
| R30 | Jede veröffentlichte Berechtigungskonfiguration hat eine eindeutige Version. |
| R31 | Sicherheitsrelevante Änderungen werden vor der Freigabe simuliert (Vorschau, wer Rechte gewinnt oder verliert). |
| R32 | Eigene Rechteausweitungen werden weder direkt noch indirekt selbst genehmigt. |
| R33 | Rechte werden auf dem Server geprüft; die Oberfläche ist keine Sicherheitsgrenze. |
| R34 | Fehlen Berechtigungsangaben, sind sie ungültig oder nicht auflösbar, wird der Zugriff verweigert. |
| R35 | Jede Regel ist durch automatisierte Sicherheitstests geprüft; diese Tests sind Pflicht in jeder Etappe. |

## Beispiel

**M. Muster hat zwei Zuweisungen und bekommt in Registry die Vereinigung beider Rollen, jeweils nur in ihrem Geltungsbereich.** Die Modulrollen sind erfunden, nicht die heutige Registry-Konfiguration.

| Zuweisung | Geltungsbereich | Kette der Funktionsrollen | Modulrollen in Registry |
| --- | --- | --- | --- |
| Klassenlehrperson bis 31.07.2027 | Klasse 3a | `pedagogy.class_teacher` ← `pedagogy.teacher` ← `pedagogy` ← `staff` ← `person` | `reader` (aus `pedagogy.teacher`) + `class_teacher` |
| Stufenleitung Zyklus 3 (eigene Rolle) | Schulhaus Nord | `org.pedagogy.cycle3_head` ← `pedagogy.teacher` ← … | `reader` (aus `pedagogy.teacher`) + `editor` (von der Schule dazugegeben) |

Das Modul liefert die Vorlage im Code; die Schule kann sie anpassen. Ident löst die Kette mit der angepassten Zuordnung auf und liefert je Modul die Modulrollen mit Geltungsbereich.

```php
// config/eduksx.php eines Moduls: Vorlage, die Schule kann sie anpassen
'function_roles' => [
    'pedagogy.teacher'             => ['reader'],
    'pedagogy.class_teacher'       => ['class_teacher'],
    'administration.clerk'         => ['secretariat'],
    'pedagogy.principal'           => ['school_head'],
    'administration.special_needs' => ['special_needs'], // besonders schützenswert: nicht vererbt (R5)
    'org_admin'                    => [],                // verwaltet nur (R6)
],
```

```json
"eduksx_roles": {
  "version": "org-001/42",
  "modules": {
    "registry": [
      {"role": "reader",        "scopes": {"group": "3a"},   "inherited": true,  "assignment": "a-17", "valid_until": "2027-07-31"},
      {"role": "class_teacher", "scopes": {"group": "3a"},   "inherited": false, "assignment": "a-17", "valid_until": "2027-07-31"},
      {"role": "editor",        "scopes": {"unit": "nord", "level": "cycle-3"}, "inherited": false, "assignment": "a-23"}
    ]
  }
}
```

## Umsetzung

**Das Konzept wird in zehn Etappen umgesetzt; jede ist für sich lauffähig, und Registry kann ohne Ident umstellen, sobald die Core-Etappen 2 und 5 fertig sind.** Datenschutzprüfung und automatisierte Sicherheitstests (R35) sind in jeder Etappe Pflicht. Kombinierte Geltungsbereiche, Herkunft je Recht, Delegationskontrolle und Mandantentrennung gehören schon in die Etappen 2 und 3.

| Etappe | Repo | Inhalt | hängt ab von | Issue |
| --- | --- | --- | --- | --- |
| 1 Konzept | Core | `docs/KONZEPT-ROLLEN.md` | – | Core #147 |
| 2 Katalog und Prüfung | Core | Katalog mit Schlüsseln und Anzeigenamen; Rechte mit Eigenschaften; Vorlage und anpassbare Zuordnung; Prüfung mit Geltungsbereich und Haken für Bedingungen; Zuweisungen lokal oder aus Ident | 1 | Core #148 |
| 3 Zuweisungen in Ident | Ident | Zuweisungen, eigene Rollen, angepasste Zuordnungen je Organisation, Vier-Augen, Frist für Entzug, Claim mit Geltungsbereich | 2 | Ident #36 |
| 4 Externe Schulgemeinden | Ident | Übertritt Fälle A, B, C; Einladung und delegierte Verwaltung | 3 | Ident #37 |
| 5 Zugang ohne Konto | Core | Link, Einmalcode, Sperre, Befristung; gebunden an Klasse oder Kind | 2 | Core #149 |
| 6 Registry umstellen | Registry | Vorlage mit neuen Schlüsseln, admin aufteilen, mehrere Zuweisungen, Migration | 2, 5 (lokal); 3, 4 (mit Ident) | Registry #322 |
| 7 Stammdaten und Oberfläche | Ident, connect, UI | Stammdaten aus connect; Rollenverwaltung mit Baum, Anzeigenamen und Zuordnung | 3, connect | Ident #38 |
| 8 Rechte-Inspektor | Core, Ident | erklärt jede Entscheidung, Vorschau bei Änderungen | 2, 3 | Core #152 |
| 9 Lebenszyklus und Funktionstrennung | Core, Ident | Lebenszyklus der Rollen, Schutz vor Abhängigkeiten, dynamische Funktionstrennung, vorbereitete Kombinationsverbote | 2, 3 | Core #153 |
| 10 Gemeinsame Rechteverwaltung | Core, UI | Standard-Oberfläche für alle Module: Matrix, Zuordnung, Kataloge, Vererbung, Geltungsbereiche, Inspektor, Wirkungsanalyse, Rollenvergleich, Freigaben, Überprüfung, Protokoll, Export, Zurücksetzen | 2, 8 | Core #154 |

### Claim und Entzug

**Der Claim `eduksx_roles` nennt je Modul nur die Modulrollen mit kurzer Herkunft; die volle Herkunft fragt der Core bei Bedarf bei Ident ab.** Jeder Eintrag enthält Modulrolle, Geltungsbereiche (kombiniert), geerbt ja/nein, Zuweisungs-ID und, falls befristet, gültig bis; dazu kommt die Version der Konfiguration. Mit «geerbt» filtert der Core nicht vererbbare Rechte einer Modulrolle selbst heraus (R27). Ohne Ident liefert der lokale Baustein dieselbe Struktur.

**Entzug:** Tokens gelten höchstens 5 Minuten. Sperrt die Organisation eine Person oder entzieht sie eine besonders schützenswerte Rolle, meldet Ident das den Modulen sofort, und die Sitzung endet (R18).

## Ausblick

**Diese Erweiterungen sind in der Architektur vorbereitet, aber nicht beschlossen.** Modulrollen aus Einzelrechten, automatische Zuweisung aus Stammdaten, Gruppen aus Entra ID, SCIM-Provisionierung, befristete privilegierte Rechte auf Abruf (Just-in-Time), beantragbare Rechtepakete, Konfigurationsvorlagen je Schultyp, Auswertung ungenutzter Rechte, feinere API-Scopes und feldbezogene Rechte.
