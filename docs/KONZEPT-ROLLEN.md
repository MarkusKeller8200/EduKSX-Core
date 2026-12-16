# Konzept: Rollen und Berechtigungen (#147)

Stand: 2026-12-16 (Meilenstein 0.9.0) · Status: **BESCHLOSSEN** (Konzept), Umsetzung in Etappen

Verbindlichkeit nach `docs/KONZEPT-VORLAGE.md`: Die Entscheide E1–E20 sind **BESCHLOSSEN** (Markus, 14. und 16.12.2026).
Hinweise mit **OFFEN** oder **ZU PRÜFEN** werden vor der jeweiligen Etappe geklärt. Ein Konzept ist keine
Freigabe: Jede Etappe wird erst umgesetzt, wenn ihr Issue auf `_1 bereit` steht.

## Kurzfassung

**Empfehlung: ein hierarchisches Rollenmodell in vier Ebenen – Recht, Modulrolle, Funktionsrolle, Zuweisung – mit Vererbung zwischen Funktionsrollen und Geltungsbereichen von der Organisation bis zur Klasse.** Der Core liefert einen festen Satz Grundrollen (z. B. Lehrperson, Klassenlehrperson, Schulleitung, Schulverwaltung). Jede Schulinstanz kann daraus eigene Rollen ableiten, etwa «Stufenleitung Zyklus 3», ohne die Grundrollen zu verändern. Jede Rolle hat einen festen Schlüssel `bereich.rolle` (z. B. `pedagogy.class_teacher`) und einen frei wählbaren Anzeigenamen. Welche Modulrollen eine Funktionsrolle bekommt, liefert jedes Modul als Vorlage; die Schule kann diese Zuordnung ohne Codeänderung anpassen.

Drei Grundsätze tragen das Modell: Vererbung gibt nur Rechte dazu, nimmt nie welche weg. Besonders schützenswerte Rechte werden nie vererbt, sondern stehen in jeder Rolle ausdrücklich. Wer Rollen verwaltet, sieht dadurch noch keine Fachdaten.

Erarbeitet mit Markus vom 12. bis 16.12.2026; die Entscheide (Abschnitt «Entscheide») sind **BESCHLOSSEN** (14. und 16.12.2026). Umgesetzt wird je Etappe erst nach Freigabe des Issues (`_1 bereit`).

## Ausgangslage

Der Bereich `src/Access` im Core (Stand 0.8.0) regelt Rechte heute **je Modul**; über Module hinweg und je Schule gibt es noch keine Rollen.

| Was | Heute vorhanden | Lücke |
| --- | --- | --- |
| Rechte | `<ressource>.<aktion>` mit Scope-Aktion, Schutzklasse (`normal`, `privileged`, `system`) und Kennzeichen «besonders schützenswert» (`Abilities`) | – |
| Modulrollen | je Modul in `config/eduksx.php`, Pflicht `reader` ⊆ `editor` ⊆ `admin`; eine Rolle kann eine andere enthalten | gelten nur in einem Modul; Rollen wie `school_head` oder `secretariat` legt jedes Modul selbst fest (z. B. Registry) |
| Super-Admin und Notfallzugriff | darf alles ausser besonders schützenswerte Rechte; Notfallzugriff höchstens 60 Minuten, protokolliert | – |
| Vier-Augen-Vergabe | Rollenanträge mit zweiter Person (`RoleRequests`, #49) | nur für Modulrollen |
| Zugehörigkeit (Ident) | Mitgliedschaft je Organisation mit `org_role` `admin`/`member` und Modulrollen; Claim `eduksx_roles` = Modul → Rollen | keine Rollen, die über alle Module gelten; Schule kann keine eigenen Rollen anlegen |
| Geltungsbereiche | im Code angekündigt (`unit`, `group`, `self`) | nicht umgesetzt: eine Rolle gilt immer für die ganze Organisation |

Folge: Eine Lehrperson muss heute in jedem Modul einzeln eine passende Rolle bekommen, und eine Schule kann ihre Organisation (Stufenleitungen, Fachschaften, Schulsozialarbeit) nicht abbilden.

## Das Modell in vier Ebenen

**Eine Person erhält Rechte nur über die Kette Zuweisung → Funktionsrolle → Modulrolle → Recht; geprüft wird im Modul wie heute immer das Recht.** Neu ist die Funktionsrolle: Sie beschreibt, was jemand an der Schule ist, und gilt in allen Modulen.

```mermaid
flowchart LR
  Z["Zuweisung<br/>Person + Funktionsrolle<br/>+ Geltungsbereich + Zeitraum"] --> F["Funktionsrolle<br/>gilt über alle Module"] --> M["Modulrolle<br/>bündelt Rechte eines Moduls"] --> R["Recht<br/>wird im Code geprüft"]
```

| Ebene | Wer legt fest | Wo | Beispiel |
| --- | --- | --- | --- |
| Recht | Modul | Code (`config/eduksx.php`) | `registry: transition_rounds.read` |
| Modulrolle | Modul | Code | `registry: secretariat` |
| Zuordnung Funktionsrolle → Modulrollen | Modul (Vorlage), Schule (Anpassung) | Code (Vorlage) und Ident bzw. lokal (Anpassung) | `pedagogy.teacher` → `registry: reader` |
| Funktionsrolle | Core (Grundrollen) oder Schule (eigene) | Code bzw. Ident | `pedagogy.teacher`, `org.pedagogy.cycle3_head` |
| Zuweisung | Organisations-Admin der Schule | Ident | M. Muster ist Klassenlehrperson der 3a bis 31.07.2027 |

Jedes Modul liefert im Code eine Vorlage, welche seiner Modulrollen eine Grundrolle bekommt (Abbildung Grundrolle → Modulrollen). Ohne Einstellung gilt diese Vorlage, so muss eine Schule nicht jedes Modul einzeln kennen. Die Schule kann die Zuordnung ohne Codeänderung anpassen, aber nur mit bestehenden Modulrollen (E17, R16).

## Rollenhierarchie

**Der Core liefert die Rollen, die es im Schulkontext gibt, als Baum mit 14 Bereichen.** Oben hängen direkt an der Wurzel `person` (Person mit Zugang) die Bereiche ohne Anstellung (Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt), unten unter den Mitarbeitenden die Bereiche mit Anstellung (Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung). Die Liste folgt den Vorgaben von Markus (12.12.2026), ergänzt um die Funktionen, die das Volksschulamt (VSA) nennt. Jede Rolle erbt alle Rechte ihrer Elternrolle; optionale Rollen schaltet die Schule ein, eigene Rollen hängt sie an eine Grundrolle an. Bereiche und Gruppen ordnen nur und sind nie zuweisbar (E18). Jede Rolle kann für die ganze Organisation, einen Standort (Schulhaus), eine Klasse, ein Modul oder einzelne Lernende zugewiesen werden. Der Organisations-Admin verwaltet Personen und Rollen, erbt aber keine Fachrechte.

Rollenbaum: 15 Bereiche (Schulverwaltung ist neu ein reiner Bereich), 101 Einträge, davon 84 zuweisbare Grundrollen und 30 optional. Die Schlüssel folgen dem Schema in Abschnitt «Schlüssel» (E16). Oben (ohne Anstellung) unter `person`: Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt. Unten (mit Anstellung) unter `staff`: Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung.

| Bereich | Grundrolle | Schlüssel | erbt von | Hinweis |
| --- | --- | --- | --- | --- |
| – | Person mit Zugang | `person` | – | Wurzel, nicht zuweisbar; jede bestätigte Person |
| – | Organisations-Admin | `org_admin` | `person` | verwaltet Personen und Rollen, ohne Fachrechte (R6); ersetzt «Admin» |
| – | Mitarbeitende | `staff` | `person` | Gruppe, nicht zuweisbar |
| Schulbehörde | Schulbehörde / Schulpflege | `board` | `person` | Bereich; das Gremium ist zugleich Geltungsbereich |
| Schulbehörde | Behördenmitglied | `board.member` | `board` |  |
| Schulbehörde | Schulpräsidium | `board.president` | `board.member` |  |
| Governance | Governance | `governance` | `person` | Bereich; intern oder extern; prüfen, nicht bearbeiten |
| Governance | Datenschutzbeauftragte:r | `governance.data_protection_officer` | `governance` | Protokolle, Rollen-Rechte-Matrix, Verzeichnis der Datenbestände; keine Fachdaten |
| Governance | Informationssicherheitsverantwortliche:r (ISV) | `governance.security_officer` | `governance` | Sicherheitsprotokoll, Vorfälle, Matrix; keine Fachdaten |
| Governance | Anwendungsdatenverantwortliche:r (ADV) | `governance.data_owner` | `governance` | fachlich verantwortlich für die Daten einer Anwendung; Geltungsbereich: Modul; gibt Rollen und Dienstleister-Zugänge frei |
| Governance | Externe Revision | `governance.auditor` | `governance` | optional; befristet, nur lesend |
| Governance | Auskunft (§ 20 IDG) | `governance.subject_access` | `governance` | nur zusätzlich zu einer Rolle der Verwaltung; in keiner Admin-Rolle; Vier-Augen; Inhalt nur nach den eigenen Leserechten (heute Registry subject_access) |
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
| Externe | Externe Fachstelle | `external.specialist` | `external` | optional; z. B. Stopp Gewalt, Prävention |
| Externe | Externe Therapeutin, externer Therapeut | `external.therapist` | `external` | optional; im Auftrag der Schule, Geltungsbereich: einzelne Lernende |
| Externe | Berufsberatung (biz) | `external.career_counselor` | `external` | optional; kantonale Berufs-, Studien- und Laufbahnberatung |
| Partnerschulen | Partnerschulen | `partner` | `person` | Bereich; Zugriff nur auf einzelne betroffene Lernende |
| Partnerschulen | Sonderschule | `partner.special_school` | `partner` | optional; Tagessonderschule, HPS, Schulheim |
| Partnerschulen | Lehrperson Sonderschule (ISS) | `partner.special_school_teacher` | `partner.special_school` | optional; integrierte Sonderschulung in unserer Klasse |
| Partnerschulen | Spitalschule | `partner.hospital_school` | `partner` | optional |
| Partnerschulen | Privatschule | `partner.private_school` | `partner` | optional |
| Partnerschulen | Andere Volksschule | `partner.public_school` | `partner` | optional; Schulwechsel eines Kindes (Fall C); die abgebende Schulgemeinde beim Übertritt steht im Bereich Übertritt |
| Partnerschulen | Weiterführende Schule | `partner.upper_secondary_school` | `partner` | optional; Mittel- und Berufsfachschule beim Übertritt |
| Übertritt | Übertritt | `transition` | `person` | Bereich; nur für Schulen mit Übertritt; alle Zuweisungen enden mit dem Abschluss (Fälle A, B, C) |
| Übertritt | Abgebende Schulverwaltung | `transition.administration` | `transition` | optional; Geltungsbereich abgebende Schulgemeinde (heute Registry primary_office) |
| Übertritt | Leitung abgebende Schulverwaltung | `transition.administration_head` | `transition.administration` | optional; erfasst Personen der eigenen Gemeinde (Fall B) (heute Registry primary_office_admin) |
| Übertritt | Abgebende Schulleitung | `transition.principal` | `transition` | optional; in Registry ohne Modulrolle, nur Unterzeichnende im ZE2 |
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
| Schulverwaltung | Schulverwaltung | `administration` | `staff` | Bereich; nicht mehr zuweisbar (S2) |
| Schulverwaltung | Schulverwaltung allgemein | `administration.clerk` | `administration` | neu; ersetzt die Zuweisung des Bereichs |
| Schulverwaltung | Schulverwaltungsleitung | `administration.head` | `administration` |  |
| Schulverwaltung | Fachbereich Mitarbeitende | `administration.hr` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Mitarbeitende | `administration.hr_head` | `administration.hr` | Leitung der Fachstelle; Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Lernende | `administration.pupils` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Lernende | `administration.pupils_head` | `administration.pupils` | Leitung der Fachstelle; Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Sonderpädagogik | `administration.special_needs` | `administration` | besonders schützenswert (R5) |
| Schulverwaltung | Leitung Fachbereich Sonderpädagogik | `administration.special_needs_head` | `administration.special_needs` | besonders schützenswerte Rechte stehen ausdrücklich in der Rolle (R5) |
| Schulverwaltung | Fachbereich Finanzen | `administration.finance` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Finanzen | `administration.finance_head` | `administration.finance` | Leitung der Fachstelle |
| Schulverwaltung | Fachbereich Infrastruktur / Liegenschaften | `administration.facilities` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Infrastruktur / Liegenschaften | `administration.facilities_head` | `administration.facilities` | Leitung der Fachstelle |
| ICT | ICT | `ict` | `staff` | Bereich; ersetzt «SV Fachbereich ICT» |
| ICT | Leitung ICT | `ict.head` | `ict` | Leitung der Fachstelle ICT; weitere ICT-Rollen nach Bedarf zusätzlich |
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

**Drei Arten von Admins:** Der Organisations-Admin verwaltet Personen und Rollen, die Systemadministration die Technik der Schule, der Super-Admin die Plattform. Keiner sieht dadurch Fachdaten.

**Technik getrennt vom Fachlichen (Entscheid 14.12.2026):** Ein Modul hat keine Admin-Rolle, die beides mischt. Benutzer, Einstellungen, System und Servicekonten verwalten der Organisations-Admin und die Systemadministration. Fachliche Admin-Rechte, etwa der Export mit AHV-Nummer oder das Abschliessen einer Einschulung, liegen in einer eigenen fachlichen Modulrolle, z. B. für die Applikationsverantwortlichen oder die Leitung FB Lernende.

**Servicekonten** erhalten keine Funktionsrolle, sondern direkt Modulrollen mit Geltungsbereich und Enddatum. Der Organisations-Admin verwaltet sie.

**Stellen ohne Anmeldung:** Volksschulamt (Portal Besondere Förderung, Bildungsstatistik), kjz, KESB, Polizei und Gemeindeamt erhalten keine Rolle. Sie bekommen Daten über eine Schnittstelle oder einen Export; jede Bekanntgabe wird protokolliert (R10).

**Fachstellen (Entscheid 16.12.2026):** Ist ein Fachbereich als Fachstelle organisiert, gibt es immer eine Leitung und Mitarbeitende. Die Fachstelle ist dann eine Einheit (Geltungsbereich). Jeder Fachbereich hat eine eigene Leitungsrolle `administration.<fachbereich>_head`, die von der Rolle des Fachbereichs erbt; dazu kommen `ict.head` und `transition.administration_head`. So erbt die Leitung alle Rechte ihrer Mitarbeitenden, und es gibt keine Rolle mehr, die nur zusammen mit einer anderen gilt.

**Edulog** schlägt vor: `teacher` → `pedagogy.teacher`, `principal` → `pedagogy.principal`, `administration` → `administration.clerk`, `technician` → `ict.technical_support`; bestätigt wird wie heute durch den Organisations-Admin (I7). Die Schlüssel sind englisch wie die Modulrollen, die Bezeichnungen deutsch. Den Rechteumfang legt jedes Modul mit seiner Vorlage fest, die Schule kann die Zuordnung anpassen (E17); der Core gibt nur Schlüssel, Bedeutung und Baum vor.

**Übertritt (Entscheid 14.12.2026):** Der Bereich hängt oben unter `person` und ist optional. Er hat drei Grundrollen: Abgebende Schulverwaltung, Abgebende Schulleitung und Abgebende Lehrperson (meist die Klassenlehrperson). Die Leitung der abgebenden Schulverwaltung hat eine eigene Rolle `transition.administration_head`, die von der abgebenden Schulverwaltung erbt. Das Modell kennt drei Fälle:

- **Fall A, eigene Schulgemeinde mit beiden Stufen:** Beim Eröffnen eines Übertritts entstehen die Zuweisungen automatisch aus den bestehenden, z. B. Klassenlehrperson der 6. Klasse → Abgebende Lehrperson.
- **Fall B, externe Schulgemeinde** (z. B. Primarschule auf Gemeindegebiet, Sekundarschule als Kreisschulgemeinde): Die aufnehmende Schulverwaltung lädt die abgebende Schulverwaltung ein. Deren Leitung erfasst Personen der eigenen Gemeinde, die aufnehmende Schulverwaltung bestätigt sie. Rechte reichen nie über die eigene Gemeinde hinaus.
- **Fall C, Schulwechsel eines einzelnen Kindes:** Die Zuweisung gilt nur für dieses Kind.

Alle Zuweisungen im Übertritt enden mit seinem Abschluss.

**Auskunft (§ 20 IDG):** Neue Grundrolle unter Governance. Sie wird nur zusätzlich zu einer Rolle der Verwaltung zugewiesen, steckt in keiner Admin-Rolle und braucht Vier-Augen. Die Auskunft enthält nur, was die Person selbst lesen darf.

**Funktionen ohne Modulrechte:** Eine Funktionsrolle braucht nicht in jedem Modul Rechte. Die abgebende Schulleitung, die Lehrperson der aufnehmenden Schule und die Schulbehörde kommen in Registry nur als Adresse, Eingeladene oder Unterzeichnende vor und erhalten dort keine Modulrolle.

## Schlüssel

**Jede zuweisbare Rolle hat einen festen technischen Schlüssel `bereich.rolle`; der Name, den die Schule sieht, ist frei (E16).** Am Schlüssel sieht man, wohin die Rolle gehört, und die Liste sortiert sich nach Bereichen. Geprüft wird nie der Schlüssel einer Funktionsrolle, sondern das Recht (R1).

| Nr. | Regel | Beispiel |
| --- | --- | --- |
| S1 | Zuweisbare Rolle = `bereich.rolle`; ohne Punkt nur Wurzel (`person`), Gruppe (`staff`), Bereiche und `org_admin`. | `board.member` |
| S2 | Bereiche und Gruppen sind nie zuweisbar. Wo heute der Bereich zugewiesen wird, gibt es eine eigene Rolle. | `administration.clerk` statt `administration` |
| S3 | Bereich in der Einzahl, Englisch, Kleinbuchstaben, Wörter mit `_`. | `parent`, `pupil`, `provider` |
| S4 | Kein Präfix, der den Bereich wiederholt. | `administration.hr` statt `sv_hr` |
| S5 | Leitung eines Bereichs = `bereich.head`, Leitung einer Teilgruppe = `bereich.<gruppe>_head`. | `care.head`, `administration.pupils_head` |
| S6 | Schulleitung heisst überall `principal` (wie bei Edulog). | `pedagogy.principal`, `transition.principal` |
| S7 | Rollen heissen nach der Person, nicht nach der Tätigkeit. | `counseling.speech_therapist` |
| S8 | Keine Abkürzungen ausser `ict`; die deutsche Bezeichnung trägt die gewohnten Kürzel (PICTS, DaZ, HSK). | `ict.pedagogical_support` |
| S9 | Die Elternrolle steht nicht im Schlüssel, sondern im Katalog. So bleibt der Schlüssel gleich, wenn sich der Baum ändert. | `pedagogy.class_teacher` erbt von `pedagogy.teacher` |
| S10 | Eigene Rollen der Schule: `org.<bereich>.<rolle>`, damit sie nie mit Grundrollen kollidieren. | `org.pedagogy.cycle3_head` |

**Anzeigenamen:** Der Schlüssel einer Grundrolle ändert sich nie. Jede Schule kann ihr aber einen eigenen Anzeigenamen geben, z. B. «Schulleitung Primar» für `pedagogy.principal`. Protokolle und Matrix zeigen beides.

## Geltungsbereiche

**Jede Zuweisung nennt einen Geltungsbereich; die Rolle gilt dort und in allem, was darin liegt.** Damit braucht es keine eigene Rolle «Lehrperson Schulhaus Nord»: Es ist die Rolle Lehrperson mit dem Geltungsbereich Schulhaus Nord.

Organisation ⊃ Standort/Einheit (Schulhaus, Fachstelle, Gremium) ⊃ Klasse/Gruppe ⊃ Selbst; daneben Stufe, Modul, einzelne Lernende sowie im Übertritt: Übertritt, abgebende Schulgemeinde, Klasse im Übertritt.

Die Ebenen entsprechen den im Core angekündigten Geltungsbereichen `unit`, `group` und `self`. Die Plattform liegt ausserhalb jeder Organisation: Der Super-Admin hat keinen Geltungsbereich in einer Schule, nur den protokollierten Notfallzugriff. Einzelne Lernende: Partnerschulen, externe Therapien und die Lehrperson einer Sonderschule (ISS) erhalten ihre Rolle nur für die betroffenen Kinder. Standorte: Hat eine Schule mehrere Schulhäuser, ist jedes Schulhaus ein Standort (Einheit). Alle Rollen lassen sich je Standort zuweisen, z. B. Schulleitung, Hauswart oder Schulkonferenz nur für das Schulhaus Nord; Fachstellen und Gremien (Schulbehörde, Elternrat, Schulparlament) sind ebenfalls Einheiten. Standorte, Stufen, Fachstellen und Klassen kommen aus connect (Stammdaten); ein Modul führt sie höchstens als Übergang selbst (Entscheid 14.12.2026).

**Neue Geltungsbereiche (Entscheid 14.12.2026):** Stufe (Kindergarten, Primarstufe, Sekundarstufe), Übertritt (endet mit dem Abschluss), abgebende Schulgemeinde (eine externe Gemeinde ist kein Standort der eigenen Schule) und Klasse im Übertritt (mit Stellenteilung). Die beiden letzten verhindern, dass Rechte aus dem Übertritt auf die eigene Schule übergreifen.

**Ergänzt am 16.12.2026 (E20):** Fach/Kurs (z. B. Mathematik, Wahlfach Informatik) und Beziehung (eigene Kinder bzw. zugeordnete Personen). Jedes Recht behält den Geltungsbereich seiner Zuweisung: Wer als PICTS für das ganze Schulhaus und als Klassenlehrperson für die 3a zugewiesen ist, hat die Rechte der Klassenlehrperson trotzdem nur in der 3a (R18). Rechte als Eltern hängen immer an der Beziehung zum eigenen Kind, auch wenn dieselbe Person im Elternrat ist. Fall, Prozessstatus (z. B. Übertritt nur im Entwurf bearbeiten) und einzelnes Objekt sind keine Geltungsbereiche einer Zuweisung: Das Modul prüft sie als Bedingung über einen Haken im Core, nachdem Recht und Geltungsbereich erfüllt sind.

**Zugang ohne Konto:** Neben der Zuweisung an ein Konto gibt es eine zweite Art, den befristeten Zugang mit Link und Einmalcode. Er gilt für die abgebende Lehrperson (Klasse im Übertritt) und für Eltern und Lernende (eigenes Kind bzw. sich selbst) und endet mit der Frist oder dem Abschluss. Ein Konto in Ident bekommen Eltern und Lernende erst, wenn ein Modul es wirklich braucht.

## Erweitern in der Schulinstanz

**Eine Schule erweitert, indem sie eigene Funktionsrollen von genau einer Grundrolle ableitet, ihnen Modulrollen dazugibt und die Zuordnung der Grundrollen an ihre Organisation anpasst; die Grundrollen selbst bleiben unverändert.** So bleibt jede eigene Rolle verständlich («wie Lehrperson, plus …»), und ein Modul, das die eigene Rolle nicht kennt, nimmt die Zuordnung der Grundrolle.

| Die Schule darf | Die Schule darf nicht |
| --- | --- |
| eigene Funktionsrollen anlegen, umbenennen und löschen (z. B. Stufenleitung Z3, Schulsozialarbeit, Mittagstisch) | Grundrollen ändern oder löschen |
| einer eigenen Rolle zusätzliche Modulrollen geben | einer Rolle Rechte wegnehmen, die sie von der Elternrolle erbt |
| eigene Rollen von eigenen Rollen ableiten (Tiefe begrenzt, z. B. 3 Ebenen) | Rechte der Schutzklasse `system` vergeben |
| Rollen mit Geltungsbereich und Enddatum zuweisen | besonders schützenswerte Modulrollen ohne Vier-Augen-Antrag zuweisen |
| die Rollen-Rechte-Matrix der eigenen Organisation ansehen und exportieren | Rollen einer anderen Organisation sehen oder verwenden |
| die Zuordnung Grundrolle → Modulrollen anpassen, ausgehend von der Vorlage des Moduls (E17) | Modulrollen aus Einzelrechten bauen (vorerst nicht, E19) |
| optionale Grundrollen ein- und ausschalten, Grundrollen eigene Anzeigenamen geben | den Schlüssel einer Grundrolle ändern |
| eigene Bereiche und Gruppen zum Ordnen anlegen (nicht zuweisbar) | eine Rolle unterordnen, ohne dass sie erbt (E18) |

Eine Stufe weiter (später, E19): Ein Modul könnte erlauben, dass Schulen eigene Modulrollen direkt aus einzelnen Rechten zusammenstellen. Das ist flexibler, macht die Matrix aber schwerer prüfbar. Damit die Stufe später pro Modul dazukommen kann, melden die Module ihre Einzelrechte mit Eigenschaften schon jetzt beim Core an (Etappe 2).

## Regeln

**Elf Regeln halten das Modell sicher und prüfbar; R1, R8 und R10 gelten schon heute, die übrigen sind neu.** Sie folgen dem IDG Kanton Zürich: nur so viele Rechte wie für die Aufgabe nötig, Verwalten getrennt vom Bearbeiten, alles nachvollziehbar.

| Nr. | Regel |
| --- | --- |
| R1 | Geprüft wird immer das Recht, nie der Name einer Rolle. |
| R2 | Vererbung ist nur additiv: Eine Rolle hat alle Rechte der Elternrolle und mehr, es gibt keine Verbote. |
| R3 | Jede Rolle hat höchstens eine Elternrolle (Baum). Wer mehrere Aufgaben hat, bekommt mehrere Zuweisungen; die Rechte werden vereinigt. |
| R4 | Jede eigene Rolle einer Schule hängt an genau einer Grundrolle (Anker). Kennt ein Modul die eigene Rolle nicht, gilt die Abbildung des Ankers. |
| R5 | Besonders schützenswerte Rechte werden nie vererbt: Sie stehen in jeder Rolle ausdrücklich, und ihre Zuweisung läuft über den Vier-Augen-Antrag (#49). |
| R6 | Verwalten ist nicht Sehen: Der Organisations-Admin vergibt Rollen, bekommt dadurch aber keine Fachrechte. Eine sensible Rolle kann er sich nicht selbst geben. |
| R7 | Keine Rechteausweitung: Wer delegiert, vergibt nur innerhalb des eigenen Geltungsbereichs; privilegierte Rollen nur mit frischem zweitem Faktor (Step-up). |
| R8 | Rechte der Schutzklasse `system` hat nur der Plattformbetrieb; der Super-Admin bekommt besonders schützenswerte Rechte nur über den Notfallzugriff. |
| R9 | Zuweisungen haben ein Enddatum oder werden zum Schuljahreswechsel überprüft. |
| R10 | Jede Änderung an Rollen und Zuweisungen steht im Sicherheitsprotokoll; die Matrix je Organisation lässt sich als ISMS-Nachweis erzeugen. |
| R11 | Grundrollen sind mit dem Core versioniert. Ändert ein Core-Update geerbte Rechte, sieht der Organisations-Admin die Abweichung vor dem Wirksamwerden. |

**Ergänzt am 14.12.2026:** R12 Stellvertretung ist eine befristete Zuweisung mit Enddatum; bei sensiblen Rollen bestätigt eine zweite Person, und die vertretene Person behält ihre Rolle. R13 Alle Zuweisungen werden zum Schuljahreswechsel überprüft; ein Enddatum ist Pflicht bei Vikariat, Praktikum, Zivildienst, Stellvertretung und Übertritt. R14 Zugänge ohne Konto sind immer befristet und an eine Klasse im Übertritt oder ein Kind gebunden.

**Ergänzt am 16.12.2026 (E16–E20):**

| Nr. | Regel |
| --- | --- |
| R15 | Ohne ausdrücklich zugewiesenes oder gültig geerbtes Recht gibt es keinen Zugriff (Default Deny). |
| R16 | Die Zuordnung Funktionsrolle → Modulrollen ist versioniert und protokolliert. Ändern darf sie nur, wer das eigene Recht dafür hat (nicht automatisch der Organisations-Admin). Betrifft die Änderung Modulrollen mit privilegierten oder besonders schützenswerten Rechten, bestätigt eine zweite Person. Niemand gibt einer Rolle, die er selbst hat, ohne zweite Person neue Rechte. Vor dem Speichern zeigt eine Vorschau, wer Rechte gewinnt oder verliert. |
| R17 | Jedes Recht trägt Eigenschaften: vererbbar, Schutzklasse (`normal`, `privileged`, `system`), besonders schützenswert, Vier-Augen nötig, erneute Anmeldung (Step-up) nötig, Befristung nötig, zulässige Geltungsbereiche. Sie gelten auch beim Kombinieren und Kopieren von Rollen. |
| R18 | Jedes Recht behält den Geltungsbereich seiner Zuweisung; mehrere Zuweisungen weiten einander nicht aus. Rechte als Eltern hängen an der Beziehung zum Kind. |
| R19 | Ein Entzug oder eine Änderung wirkt innerhalb einer kurzen, festen Frist, auch wenn ein ausgestelltes Token noch gilt (Frist **OFFEN**, wird in Etappe 3 festgelegt). |
| R20 | Jede Entscheidung über einen Zugriff lässt sich erklären: Recht, Modulrolle, Funktionsrolle, geerbt von, Geltungsbereich, Gültigkeit, Bedingungen (Rechte-Inspektor). |

## Beispiel: wie die Rechte einer Person entstehen

**M. Muster hat zwei Zuweisungen und bekommt in Registry die Vereinigung beider Rollen, jeweils nur in ihrem Geltungsbereich.** Die Modulrollen sind ein erfundenes Beispiel, nicht die heutige Registry-Konfiguration.

| Zuweisung | Geltungsbereich | Kette der Funktionsrollen | Modulrollen in Registry (Beispiel) |
| --- | --- | --- | --- |
| Klassenlehrperson bis 31.07.2027 | Klasse 3a | `pedagogy.class_teacher` ← `pedagogy.teacher` ← `pedagogy` ← `staff` ← `person` | `reader` (aus `pedagogy.teacher`) + `class_teacher` |
| Stufenleitung Z3 (eigene Rolle) | Schulhaus Nord | `org.pedagogy.cycle3_head` ← `pedagogy.teacher` ← … | `reader` (aus `pedagogy.teacher`) + `editor` (von der Schule dazugegeben) |

Im Modul sieht das so aus: Das Modul liefert im Code die Vorlage für jede Grundrolle, die Schule kann sie anpassen (E17), Ident löst die Kette mit der angepassten Zuordnung auf und liefert pro Modul die Modulrollen mit Geltungsbereich im Claim.

```php
// config/eduksx.php eines Moduls (Beispiel): Vorlage, die Schule kann sie anpassen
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
  "registry": [
    {"role": "reader",        "scope": "group:3a"},
    {"role": "class_teacher", "scope": "group:3a"},
    {"role": "reader",        "scope": "unit:nord"},
    {"role": "editor",        "scope": "unit:nord"}
  ]
}
```

## Was sich gegenüber heute ändert

**Rechte und Modulrollen bleiben, neu kommen Funktionsrollen im Core und Zuweisungen mit Geltungsbereich in Ident; die Module ergänzen nur eine Abbildung.** Nach dem Projektgrundsatz ist das so gewählt, als würde man neu beginnen: Bestehende Module müssen ihre schulspezifischen Rollen danach an Grundrollen hängen.

| Wo | Heute | Neu |
| --- | --- | --- |
| Core, Bereich `src/Access` | Rechte, Modulrollen, Super-Admin, Notfallzugriff, Vier-Augen-Antrag, Matrix | bleibt; neuer Baustein «Funktionsrollen»: Katalog der Grundrollen, Baum, Prüfregeln R2 bis R7, Auflösung mit Geltungsbereich; Matrix zeigt zusätzlich Funktionsrollen |
| Core, Konfiguration | `access.abilities`, `access.roles` | neu `access.function_roles` (Vorlage Grundrolle → Modulrollen), Prüfung in `Abilities::problems()`; Rechte mit allen Eigenschaften aus R17 |
| Steckbrief (S5) | `roles`, `abilities` | zusätzlich die Vorlage und die Einzelrechte mit Eigenschaften, damit Ident sie lesen kann |
| Ident | Mitgliedschaft mit `org_role` `admin`/`member` und Modulrollen | `org_role` `admin` wird zur Funktionsrolle `org_admin`, `member` zur Wurzel `person`; angepasste Zuordnungen je Organisation und Modul (versioniert); Zuweisungen von Funktionsrollen mit Geltungsbereich und Enddatum; eigene Funktionsrollen je Organisation; Portal für Organisations-Admins |
| Claim `eduksx_roles` | Modul → Liste von Rollennamen | Modul → Liste von Modulrolle mit Geltungsbereich (Format **OFFEN**, wird in Etappe 3 festgelegt) |
| Registry | eigene Rollen `school_head`, `special_needs`, `secretariat` usw. im Code | Modulrollen bleiben, werden über `function_roles` an Grundrollen gehängt |
| Glossary | plattformweite Rollen (Gast, Benutzer, Moderator, Admin) | Funktionsrollen gelten dort nicht, die globalen Rollen bleiben (Entscheid 14.12.2026) |

## Entscheide

**Alle zwölf Fragen hat Markus am 14.12.2026 entschieden, ebenso den Übertritt, die sieben Punkte aus dem Abgleich mit Registry und den Betrieb ohne Ident (E15). Am 16.12.2026 kamen das Schlüsselschema und die Punkte aus einem externen Review dazu (E16–E20).**

1. **Begriff:** «Funktionsrolle» (nicht «Schulrolle»).
2. **Eltern und Lernende:** Zugang ohne Konto mit Link und Einmalcode, beschränkt auf das eigene Kind bzw. sich selbst; ein Konto in Ident erst, wenn ein Modul es braucht.
3. **Vererbung:** nur eine Elternrolle (Baum); mehrere Funktionen = mehrere Zuweisungen.
4. **Eigene Rollen:** geben nur Rechte dazu, nehmen keine weg.
5. **Ort:** Funktionsrollen und Zuweisungen werden zentral in Ident geführt; ein Modul ohne Ident führt sie lokal (E15).
6. **Auflösung:** Ident rechnet die Modulrollen aus; der Claim enthält je Modul nur dessen Modulrollen mit Geltungsbereich.
7. **Eigene Modulrollen:** vorerst nur bestehende Modulrollen kombinieren, nicht aus Einzelrechten bauen.
8. **Stammdaten:** Standorte, Stufen und Klassen kommen aus connect.
9. **Befristung:** jährliche Überprüfung zum Schuljahreswechsel; Enddatum Pflicht bei befristeten Einsätzen und im Übertritt.
10. **Externe Schulgemeinden:** gehören ins Modell (Fall B, Einladung, delegierte Verwaltung mit Bestätigung).
11. **Stellvertretung:** ja, als befristete Zuweisung mit Vier-Augen.
12. **Plattformweite Module (Glossary):** behalten ihre globalen Rollen.
13. **Übertritt:** Bereich Übertritt, Geltungsbereich Stufe, Fälle A, B und C übernommen.
14. **Abgleich Registry:** Zugang ohne Konto, Servicekonten mit direkten Modulrollen, Auskunft § 20 IDG unter Governance, admin in Technik und Fachliches aufteilen, delegierte Verwaltung mit Bestätigung, Geltungsbereiche abgebende Schulgemeinde und Klasse im Übertritt, Funktionen ohne Modulrechte.

15. **Eigenständige Module ohne Ident:** Katalog, Zuweisungen und Auflösung sind ein Baustein im Core. Ohne Ident (lokale Anmeldung, `eduksx.auth.local`) führt das Modul die Zuweisungen selbst, mit denselben Regeln (Vier-Augen, Enddatum, Geltungsbereich); mit Ident kommen sie aus dem Claim, und Ident nutzt denselben Core-Code. Ein Wechsel von lokal zu Ident übernimmt die Zuweisungen.

16. **Schlüsselschema:** Regeln S1–S10 (Abschnitt «Schlüssel»). Wurzel `person` statt `member`; je Fachbereich eine eigene Leitung (`<fachbereich>_head`) statt `department_head`; neue Rolle `administration.clerk`; eigene Rollen mit Präfix `org.`.
17. **Zuordnung konfigurierbar:** Das Modul liefert die Zuordnung Funktionsrolle → Modulrollen als Vorlage, die Schule passt sie ohne Codeänderung an (nur mit bestehenden Modulrollen, E7 bleibt). Gespeichert wird die Anpassung dort, wo die Zuweisungen liegen: in Ident, ohne Ident lokal im Modul (E15). Die Oberfläche dafür kommt als gemeinsamer Baustein aus dem Core, nicht aus jedem Modul neu.
18. **Keine Unterordnung ohne Vererbung:** Eine untergeordnete Rolle erbt immer. Wer Rollen nur ordnen will, nutzt Bereiche oder Gruppen, die nicht zuweisbar sind.
19. **Eigene Pakete aus Einzelrechten später:** Vorerst nur bestehende Modulrollen kombinieren; die Module melden ihre Einzelrechte aber schon jetzt mit Eigenschaften beim Core an.
20. **Übrige Punkte aus dem Review:** Anzeigenamen je Schule, Eigenschaften je Recht (R17), eigenes Recht und Vier-Augen für Änderungen der Zuordnung (R16), Geltungsbereich je Recht (R18), rascher Entzug (R19), Rechte-Inspektor mit Vorschau (R20, eigene Etappe 8), Geltungsbereiche Fach/Kurs und Beziehung; Bedingungen wie Prozessstatus prüft das Modul über einen Haken im Core.

Alle Entscheide: **BESCHLOSSEN** (Markus, E1–E15 am 14.12.2026, E16–E20 am 16.12.2026).

## Umsetzungsplan

Acht Etappen, jede mit eigenem Meilenstein im betroffenen Repo. Jede Etappe ist für sich lauffähig; Registry stellt erst um, wenn Core und Ident bereit sind. Datenschutzprüfung (privacy-reviewer) ist in jeder Etappe Pflicht, weil Rechte und Personendaten betroffen sind.

| Etappe | Repo | Inhalt | Ergebnis | hängt ab von |
| --- | --- | --- | --- | --- |
| 1 Konzept festschreiben | Core | `docs/KONZEPT-ROLLEN.md` aus diesem Dokument, Issues für Etappen 2–7 | Freigegebenes Konzept im Repo | – |
| 2 Katalog und Prüfung im Core | Core | Baustein «Funktionsrollen» in `src/Access`: Baum der Grundrollen mit Bereichen und Kennzeichen optional, Schlüssel nach S1–S10, Anzeigenamen; Typen der Geltungsbereiche inkl. Fach/Kurs und Beziehung; Einzelrechte mit Eigenschaften (R17) anmelden; Vorlage Funktionsrolle → Modulrollen im Manifest, anpassbare Zuordnung mit Version, Protokoll und Vier-Augen (E17, R16); Haken für Bedingungen des Moduls; Prüfung eines Rechts mit Geltungsbereich; Matrix zeigt Funktionsrollen; Zuweisungen und Auflösung als Baustein mit zwei Quellen: lokal (ohne Ident) oder Claim von Ident (E15) | Module können ihre Abbildung erklären, Rechte mit Geltungsbereich prüfen und ohne Ident Zuweisungen selbst führen | 1 |
| 3 Zuweisungen in Ident | Ident | Datenmodell Zuweisung (Konto oder Servicekonto, Funktionsrolle, Geltungsbereich, Beginn, Ende, Stellvertretung); eigene Funktionsrollen je Organisation; Vier-Augen; Überprüfung zum Schuljahreswechsel; `org_role` → `org_admin`/`person`; angepasste Zuordnungen je Organisation; Frist für Entzug (R19); Claim `eduksx_roles` mit Geltungsbereich | Ident liefert fertige Modulrollen mit Geltungsbereich (Auflösung mit dem Core-Baustein); Übernahme lokaler Zuweisungen | 2 |
| 4 Externe Schulgemeinden | Ident | Partner-Organisationen (Fall B): Einladung, delegierte Verwaltung mit Bestätigung, Geltungsbereich abgebende Schulgemeinde; Übertritt als Geltungsbereich mit Ende beim Abschluss; Fall A (automatische Zuweisung) | Übertritt ohne eigene Konten in Registry | 3 |
| 5 Zugang ohne Konto | Core | Baustein aus Registry verallgemeinert (Link, Einmalcode, Sperre, Befristung, nur Hashes); gebunden an Klasse im Übertritt oder Kind | Module nutzen einen gemeinsamen Gastzugang | 2 |
| 6 Registry umstellen | Registry | Vorlage Funktionsrollen → Modulrollen mit neuen Schlüsseln; Einzelrechte mit Eigenschaften anmelden; admin aufteilen (fachliche Modulrolle, Technik zum org_admin); mehrere Zuweisungen je Konto; Schulleitung je Schulhaus als Geltungsbereich Standort; primary_office/_admin → Rollen im Übertritt (Ident); subject_access → Auskunft; Lehrpersonen- und Elternzugang auf Baustein aus Etappe 5; Migration bestehender Konten | Registry vollständig im Rollenmodell, mit und ohne Ident | 2 und 5 (lokal); 3 und 4 für den Betrieb mit Ident |
| 7 Stammdaten und Oberfläche | Ident, connect, UI | Standorte, Stufen, Klassen aus connect; Oberfläche Rollenverwaltung mit Baum, Anzeigenamen und Zuordnung je Modul; Sek-Schulhäuser in Registry ablösen | Keine Stammdaten mehr in Modulen | 3, connect |
| 8 Rechte-Inspektor | Core, Ident | Erklärt, warum eine Person ein Recht hat oder nicht (R20); Vorschau, wer durch eine Änderung Rechte gewinnt oder verliert (P1) | Jede Berechtigung nachvollziehbar | 2, 3 |

**Geklärt 16.12.2026 (Etappe 5): Der Zugang ohne Konto gehört in den Core.** Gründe: Module müssen ohne Ident laufen (E15); Ident macht keine eigene Anmeldung (Nichtziel, Anmeldung über Zitadel) und führt für diese Zugänge keine Konten; Sitzung, Frist und Bindung an Klasse oder Kind liegen im Modul. Ident kennt den Zugang nur als Art der Zuweisung, wenn ein Modul Zuweisungen von dort bezieht.

## Issues

| Issue | Inhalt | Status |
|---|---|---|
| #147 | Etappe 1: Konzept festschreiben | `_2 in Arbeit` |
| #148 | Etappe 2: Katalog der Funktionsrollen und Prüfung mit Geltungsbereich | `_1 bereit` |
| MarkusKeller8200/EduKSX-Ident#36 | Etappe 3: Zuweisungen von Funktionsrollen mit Geltungsbereich | `_1 bereit` |
| MarkusKeller8200/EduKSX-Ident#37 | Etappe 4: Externe Schulgemeinden und Übertritt | `_1 bereit` |
| #149 | Etappe 5: Zugang ohne Konto als Baustein (Core, geklärt 16.12.2026) | `_1 bereit` |
| MarkusKeller8200/EduKSX-Registry#322 | Etappe 6: Registry auf das Rollenmodell umstellen | `_1 bereit` |
| MarkusKeller8200/EduKSX-Ident#38 | Etappe 7: Stammdaten aus connect und Oberfläche | `_1 bereit` |
| #152 | Etappe 8: Rechte-Inspektor und Vorschau bei Rechteänderungen | `triage` |

## Verlauf

- 2026-12-12: Vorschlag erarbeitet (Rollenliste Markus, Funktionen des VSA, Externe, Governance, Dienstleister, ICT).
- 2026-12-16: Ort des Zugangs ohne Konto geklärt (Core); Etappen 2–7 freigegeben (Markus).
- 2026-12-16: Schlüsselschema S1–S10 (E16) und externer Review (E17–E20) entschieden; Etappe 8 Rechte-Inspektor ergänzt.
- 2026-12-14: E15 Betrieb ohne Ident (Kontrollfrage Markus).
- 2026-12-14: Übertritt (Fälle A, B, C) und Abgleich mit Registry; alle offenen Fragen entschieden, Begriff «Funktionsrolle»; Umsetzungsplan in sieben Etappen.
