# Konzept: Rollen und Berechtigungen (#147)

Stand: 2026-12-14 (Meilenstein 0.9.0) · Status: **BESCHLOSSEN** (Konzept), Umsetzung in Etappen

Verbindlichkeit nach `docs/KONZEPT-VORLAGE.md`: Die Entscheide E1–E15 sind **BESCHLOSSEN** (Markus, 14.12.2026).
Hinweise mit **OFFEN** oder **ZU PRÜFEN** werden vor der jeweiligen Etappe geklärt. Ein Konzept ist keine
Freigabe: Jede Etappe wird erst umgesetzt, wenn ihr Issue auf `_1 bereit` steht.

## Kurzfassung

**Empfehlung: ein hierarchisches Rollenmodell in vier Ebenen – Recht, Modulrolle, Funktionsrolle, Zuweisung – mit Vererbung zwischen Funktionsrollen und Geltungsbereichen von der Organisation bis zur Klasse.** Der Core liefert einen festen Satz Grundrollen (z. B. Lehrperson, Klassenlehrperson, Schulleitung, Schulverwaltung). Jede Schulinstanz kann daraus eigene Rollen ableiten, etwa «Stufenleitung Zyklus 3», ohne die Grundrollen zu verändern.

Drei Grundsätze tragen das Modell: Vererbung gibt nur Rechte dazu, nimmt nie welche weg. Besonders schützenswerte Rechte werden nie vererbt, sondern stehen in jeder Rolle ausdrücklich. Wer Rollen verwaltet, sieht dadurch noch keine Fachdaten.

Erarbeitet mit Markus vom 12. bis 14.12.2026; die Entscheide (Abschnitt «Entscheide») sind **BESCHLOSSEN** (14.12.2026). Umgesetzt wird je Etappe erst nach Freigabe des Issues (`_1 bereit`).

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
| Funktionsrolle | Core (Grundrollen) oder Schule (eigene) | Code bzw. Ident | Lehrperson, Stufenleitung Zyklus 3 |
| Zuweisung | Organisations-Admin der Schule | Ident | M. Muster ist Klassenlehrperson der 3a bis 31.07.2027 |

Jedes Modul sagt im Code, welche seiner Modulrollen eine Grundrolle bekommt (Abbildung Grundrolle → Modulrollen). So muss eine Schule nicht jedes Modul einzeln kennen.

## Rollenhierarchie

**Der Core liefert die Rollen, die es im Schulkontext gibt, als Baum mit 14 Bereichen.** Oben hängen direkt an den Schulangehörigen die Bereiche ohne Anstellung (Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt), unten unter den Mitarbeitenden die Bereiche mit Anstellung (Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung). Die Liste folgt den Vorgaben von Markus (12.12.2026), ergänzt um die Funktionen, die das Volksschulamt (VSA) nennt. Jede Rolle erbt alle Rechte ihrer Elternrolle; optionale Rollen schaltet die Schule ein, eigene Rollen hängt sie an eine Grundrolle an. Jede Rolle kann für die ganze Organisation, einen Standort (Schulhaus), eine Klasse, ein Modul oder einzelne Lernende zugewiesen werden. Der Organisations-Admin verwaltet Personen und Rollen, erbt aber keine Fachrechte.

Rollenbaum: 14 Bereiche, 94 Einträge (Bereiche und Grundrollen), davon 29 optional. Oben (ohne Anstellung) unter `member`: Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt. Unten (mit Anstellung) unter `staff`: Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung.

| Bereich | Grundrolle | Schlüssel | erbt von | Hinweis |
| --- | --- | --- | --- | --- |
| – | Schulangehörige | `member` | – | jede bestätigte Person |
| – | Organisations-Admin | `org_admin` | `member` | verwaltet Personen und Rollen, ohne Fachrechte (R6); ersetzt «Admin» |
| – | Mitarbeitende | `staff` | `member` | Bereich, wird nicht direkt zugewiesen |
| Schulbehörde | Schulbehörde / Schulpflege | `board` | `member` | Bereich; das Gremium ist zugleich Geltungsbereich |
| Schulbehörde | Behördenmitglied | `board_member` | `board` |  |
| Schulbehörde | Schulpräsidium | `board_president` | `board_member` |  |
| Governance | Governance | `governance` | `member` | Bereich; intern oder extern; prüfen, nicht bearbeiten |
| Governance | Datenschutzbeauftragte:r | `dpo` | `governance` | Protokolle, Rollen-Rechte-Matrix, Verzeichnis der Datenbestände; keine Fachdaten |
| Governance | Informationssicherheitsverantwortliche:r (ISV) | `iso` | `governance` | Sicherheitsprotokoll, Vorfälle, Matrix; keine Fachdaten |
| Governance | Anwendungsdatenverantwortliche:r (ADV) | `data_owner` | `governance` | fachlich verantwortlich für die Daten einer Anwendung; Geltungsbereich: Modul; gibt Rollen und Dienstleister-Zugänge frei |
| Governance | Externe Revision | `auditor` | `governance` | optional; befristet, nur lesend |
| Governance | Auskunft (§ 20 IDG) | subject_access | governance | nur zusätzlich zu einer Rolle der Verwaltung; in keiner Admin-Rolle; Vier-Augen; Inhalt nur nach den eigenen Leserechten (heute Registry subject_access) |
| Eltern | Eltern | `parents` | `member` | Bereich |
| Eltern | Erziehungsberechtigte | `parent` | `parents` | nur Daten der eigenen Kinder |
| Eltern | Elternrat-Mitglied | `parent_council_member` | `parent` | zusätzlich Daten des Gremiums, keine weiteren Daten von Lernenden |
| Eltern | Elternrat-Präsidium | `parent_council_president` | `parent_council_member` |  |
| Dienstleister | Dienstleister | `providers` | `member` | Bereich; nur mit Vertrag, befristet, Geltungsbereich: Modul; jede Nutzung protokolliert |
| Dienstleister | Externer IT-Dienstleister | `it_provider` | `providers` | optional; Support ohne Adminrechte, sieht Konfiguration und Fehlermeldungen, keine Fachdaten |
| Dienstleister | Externer IT-Dienstleister mit Adminrechten | `it_provider_admin` | `it_provider` | optional; Vier-Augen-Freigabe durch ADV, Step-up, höchstens bis Auftragsende |
| Dienstleister | Auftragsbearbeiter | `processor` | `providers` | optional; Bearbeiten im Auftrag (IDG), Zugriff nur im vertraglichen Umfang |
| Dienstleister | Software-Hersteller (Support) | `vendor_support` | `providers` | optional; Fehleranalyse auf Anfrage, keine Fachdaten |
| Lernende | Lernende | `pupils` | `member` | Bereich |
| Lernende | Schülerin, Schüler | `pupil` | `pupils` | nur eigene Daten (Geltungsbereich Selbst) |
| Lernende | Klassenrat | `class_council` | `pupil` | Geltungsbereich: Klasse |
| Lernende | Schulparlament | `school_parliament` | `pupil` | Geltungsbereich: Standort |
| Externe | Externe | `external` | `member` | Bereich; keine Daten von Lernenden ohne ausdrückliche Zuweisung |
| Externe | Schulärztin, Schularzt | `school_doctor` | `external` | optional; nur Klassenlisten und Termine, Befunde bleiben im kantonalen System eSUK |
| Externe | Schulzahnärztin, Schulzahnarzt | `school_dentist` | `external` | optional; wie Schularzt (Schulzahnpflege) |
| Externe | HSK-Lehrperson | `hsk_teacher` | `external` | optional; Heimatliche Sprache und Kultur |
| Externe | Externe Fachstelle | `external_specialist` | `external` | optional; z. B. Stopp Gewalt, Prävention |
| Externe | Externe Therapeutin, externer Therapeut | `external_therapist` | `external` | optional; im Auftrag der Schule, Geltungsbereich: einzelne Lernende |
| Externe | Berufsberatung (biz) | `career_counseling` | `external` | optional; kantonale Berufs-, Studien- und Laufbahnberatung |
| Partnerschulen | Partnerschulen | `partners` | `member` | Bereich; Zugriff nur auf einzelne betroffene Lernende |
| Partnerschulen | Sonderschule | `special_school` | `partners` | optional; Tagessonderschule, HPS, Schulheim |
| Partnerschulen | Lehrperson Sonderschule (ISS) | `iss_teacher` | `special_school` | optional; integrierte Sonderschulung in unserer Klasse |
| Partnerschulen | Spitalschule | `hospital_school` | `partners` | optional |
| Partnerschulen | Privatschule | `private_school` | `partners` | optional |
| Partnerschulen | Andere Volksschule | `other_school` | `partners` | optional; Schulwechsel eines Kindes (Fall C); die abgebende Schulgemeinde beim Übertritt steht im Bereich Übertritt |
| Partnerschulen | Weiterführende Schule | `secondary_school` | `partners` | optional; Mittel- und Berufsfachschule beim Übertritt |
| Übertritt | Übertritt | transition | member | Bereich; nur für Schulen mit Übertritt; alle Zuweisungen enden mit dem Abschluss (Fälle A, B, C) |
| Übertritt | Abgebende Schulverwaltung | sending_administration | transition | optional; Geltungsbereich abgebende Schulgemeinde; Leitung = zusätzlich Fachstellenleitung (heute Registry primary_office, primary_office_admin) |
| Übertritt | Abgebende Schulleitung | sending_school_head | transition | optional; in Registry ohne Modulrolle, nur Unterzeichnende im ZE2 |
| Übertritt | Abgebende Lehrperson | sending_teacher | transition | optional; meist Klassenlehrperson; Zugang ohne Konto; Geltungsbereich Klasse im Übertritt |
| Gesamtleitung | Gesamtleitung | `leadership` | `staff` | Bereich |
| Gesamtleitung | Geschäftsleitung | `executive_board` | `leadership` | optional |
| Gesamtleitung | Leitung Bildung | `head_of_education` | `leadership` | optional |
| Therapie und Beratung | Therapie und Beratung | `counseling` | `staff` | Bereich; alle Daten besonders schützenswert (R5) |
| Therapie und Beratung | Logopädie | `speech_therapy` | `counseling` |  |
| Therapie und Beratung | Psychomotorik | `psychomotor_therapy` | `counseling` |  |
| Therapie und Beratung | Psychotherapie | `psychotherapy` | `counseling` |  |
| Therapie und Beratung | Audiopädagogik | `audio_pedagogy` | `counseling` |  |
| Therapie und Beratung | Schulsozialarbeit | `school_social_work` | `counseling` |  |
| Therapie und Beratung | Schulpsychologischer Dienst | `school_psychology` | `counseling` | optional, oft regional |
| Pädagogik | Pädagogik | `pedagogy` | `staff` | Bereich |
| Pädagogik | Schulleitung | `school_head` | `pedagogy` | meist je Standort |
| Pädagogik | Schulleitungsassistenz | `school_head_assistant` | `pedagogy` | optional; erbt nicht von der Schulleitung |
| Pädagogik | Lehrperson | `teacher` | `pedagogy` |  |
| Pädagogik | Klassenlehrperson | `class_teacher` | `teacher` | Geltungsbereich: Klasse |
| Pädagogik | Fachlehrperson | `subject_teacher` | `teacher` | Geltungsbereich: Kurs oder Fach |
| Pädagogik | Vikariat lang | `substitute_long` | `teacher` | befristet, wie Lehrperson; kantonal angestellt |
| Pädagogik | Schulische Heilpädagogik / Förderlehrperson | `special_needs_teacher` | `teacher` | Integrative Förderung, auch spezialisierte Förderlehrperson; besonders schützenswert (R5) |
| Pädagogik | DaZ-Lehrperson | `daz_teacher` | `teacher` | Deutsch als Zweitsprache |
| Pädagogik | Kurslehrperson | `course_teacher` | `teacher` | optional; Kurse, Begabtenförderung |
| Pädagogik | Lehrperson Mittelschulvorbereitung | `gym_prep_teacher` | `teacher` | optional; Vorbereitungskurs für die Aufnahmeprüfung |
| Pädagogik | Berufswahl-Coach | `career_coach` | `pedagogy` | optional; schulinterne Begleitung der Berufswahl, auch ohne Lehrdiplom |
| Pädagogik | Kurzvikariat | `substitute_short` | `pedagogy` | höchstens 3 Tage, kommunal angestellt; weniger als Lehrperson |
| Pädagogik | Schulassistenz | `school_assistant` | `pedagogy` |  |
| Pädagogik | Klassenassistenz | `class_assistant` | `pedagogy` | Geltungsbereich: Klasse |
| Pädagogik | Zivildienstleistende | `civilian_service` | `pedagogy` | optional, befristet |
| Pädagogik | Praktikantinnen und Praktikanten | `intern` | `pedagogy` | optional, befristet |
| Pädagogik | Schulkonferenz | `school_conference` | `pedagogy` | Gremium der Lehrpersonen eines Standorts |
| Schulverwaltung | Schulverwaltung | `administration` | `staff` | zuweisbar für allgemeine Aufgaben |
| Schulverwaltung | Schulverwaltungsleitung | `administration_head` | `administration` |  |
| Schulverwaltung | Fachstellenleitung | `department_head` | `administration` | immer zusammen mit einer FB-Rolle, Geltungsbereich = Fachstelle |
| Schulverwaltung | SV Fachbereich Mitarbeitende | `sv_hr` | `administration` |  |
| Schulverwaltung | SV Fachbereich Lernende | `sv_pupils` | `administration` |  |
| Schulverwaltung | SV Fachbereich Sonderpädagogik | `sv_special_needs` | `administration` | besonders schützenswert (R5) |
| Schulverwaltung | SV Fachbereich Finanzen | `sv_finance` | `administration` |  |
| Schulverwaltung | SV Fachbereich Infrastruktur / Liegenschaften | `sv_facilities` | `administration` |  |
| ICT | ICT | `ict` | `staff` | Bereich; ersetzt «SV Fachbereich ICT»; Leitung über Fachstellenleitung |
| ICT | Pädagogischer ICT-Support (PICTS) | `picts` | `ict` | meist je Standort |
| ICT | Technischer ICT-Support (TICTS) | `ticts` | `ict` | meist je Standort |
| ICT | Systemadministration | `system_admin` | `ict` | Einstellungen, Anbindungen und Servicekonten der Schule; keine Fachdaten |
| ICT | Applikationsverantwortliche:r | `app_manager` | `ict` | technisch verantwortlich für ein Modul; Geltungsbereich: Modul |
| ICT | Lizenzverwaltung | `license_manager` | `ict` | Lizenzen und Zuteilungen |
| Betrieb | Betrieb | `operations` | `staff` | Bereich |
| Betrieb | Hauswart / Hausdienst | `caretaker` | `operations` | meist je Standort |
| Betrieb | Hauswartleitung | `caretaker_head` | `caretaker` |  |
| Betrieb | Hallenwart | `hall_caretaker` | `operations` |  |
| Betrieb | Reinigung | `cleaning` | `operations` |  |
| Betrieb | Schulbusfahrerin, Schulbusfahrer | `school_bus_driver` | `operations` |  |
| Betreuung | Betreuung / Tagesstrukturen | `care` | `staff` | Bereich; Hort, Mittagstisch, Tagesschule |
| Betreuung | Betreuungsperson | `carer` | `care` |  |
| Betreuung | Leitung Betreuung | `care_head` | `carer` |  |

**Drei Arten von Admins:** Der Organisations-Admin verwaltet Personen und Rollen, die Systemadministration die Technik der Schule, der Super-Admin die Plattform. Keiner sieht dadurch Fachdaten.

**Technik getrennt vom Fachlichen (Entscheid 14.12.2026):** Ein Modul hat keine Admin-Rolle, die beides mischt. Benutzer, Einstellungen, System und Servicekonten verwalten der Organisations-Admin und die Systemadministration. Fachliche Admin-Rechte, etwa der Export mit AHV-Nummer oder das Abschliessen einer Einschulung, liegen in einer eigenen fachlichen Modulrolle, z. B. für die Applikationsverantwortlichen oder die Leitung FB Lernende.

**Servicekonten** erhalten keine Funktionsrolle, sondern direkt Modulrollen mit Geltungsbereich und Enddatum. Der Organisations-Admin verwaltet sie.

**Stellen ohne Anmeldung:** Volksschulamt (Portal Besondere Förderung, Bildungsstatistik), kjz, KESB, Polizei und Gemeindeamt erhalten keine Rolle. Sie bekommen Daten über eine Schnittstelle oder einen Export; jede Bekanntgabe wird protokolliert (R10).

**Fachstellen:** Ist ein Fachbereich als Fachstelle organisiert, gibt es immer eine Leitung und Mitarbeitende. Die Fachstelle ist dann eine Einheit (Geltungsbereich). Mitarbeitende erhalten die FB-Rolle, die Leitung zusätzlich `department_head`, beide mit der Fachstelle als Geltungsbereich. So braucht es keine sechs eigenen Leitungsrollen, und die Leitung erbt alle Rechte ihrer Mitarbeitenden.

**Edulog** schlägt vor: `teacher` → Lehrperson, `principal` → Schulleitung, `administration` → Schulverwaltung, `technician` → SV Fachbereich ICT; bestätigt wird wie heute durch den Organisations-Admin (I7). Die Schlüssel sind englisch wie die Modulrollen, die Bezeichnungen deutsch. Den Rechteumfang legt jedes Modul in seiner Abbildung fest; der Core gibt nur Namen, Bedeutung und Baum vor.

**Übertritt (Entscheid 14.12.2026):** Der Bereich hängt oben unter den Schulangehörigen und ist optional. Er hat drei Grundrollen: Abgebende Schulverwaltung, Abgebende Schulleitung und Abgebende Lehrperson (meist die Klassenlehrperson). Die Leitung der abgebenden Schulverwaltung folgt dem Fachstellen-Muster: Abgebende Schulverwaltung plus Fachstellenleitung. Das Modell kennt drei Fälle:

- **Fall A, eigene Schulgemeinde mit beiden Stufen:** Beim Eröffnen eines Übertritts entstehen die Zuweisungen automatisch aus den bestehenden, z. B. Klassenlehrperson der 6. Klasse → Abgebende Lehrperson.
- **Fall B, externe Schulgemeinde** (z. B. Primarschule auf Gemeindegebiet, Sekundarschule als Kreisschulgemeinde): Die aufnehmende Schulverwaltung lädt die abgebende Schulverwaltung ein. Deren Leitung erfasst Personen der eigenen Gemeinde, die aufnehmende Schulverwaltung bestätigt sie. Rechte reichen nie über die eigene Gemeinde hinaus.
- **Fall C, Schulwechsel eines einzelnen Kindes:** Die Zuweisung gilt nur für dieses Kind.

Alle Zuweisungen im Übertritt enden mit seinem Abschluss.

**Auskunft (§ 20 IDG):** Neue Grundrolle unter Governance. Sie wird nur zusätzlich zu einer Rolle der Verwaltung zugewiesen, steckt in keiner Admin-Rolle und braucht Vier-Augen. Die Auskunft enthält nur, was die Person selbst lesen darf.

**Funktionen ohne Modulrechte:** Eine Funktionsrolle braucht nicht in jedem Modul Rechte. Die abgebende Schulleitung, die Lehrperson der aufnehmenden Schule und die Schulbehörde kommen in Registry nur als Adresse, Eingeladene oder Unterzeichnende vor und erhalten dort keine Modulrolle.

## Geltungsbereiche

**Jede Zuweisung nennt einen Geltungsbereich; die Rolle gilt dort und in allem, was darin liegt.** Damit braucht es keine eigene Rolle «Lehrperson Schulhaus Nord»: Es ist die Rolle Lehrperson mit dem Geltungsbereich Schulhaus Nord.

Organisation ⊃ Standort/Einheit (Schulhaus, Fachstelle, Gremium) ⊃ Klasse/Gruppe ⊃ Selbst; daneben Stufe, Modul, einzelne Lernende sowie im Übertritt: Übertritt, abgebende Schulgemeinde, Klasse im Übertritt.

Die Ebenen entsprechen den im Core angekündigten Geltungsbereichen `unit`, `group` und `self`. Die Plattform liegt ausserhalb jeder Organisation: Der Super-Admin hat keinen Geltungsbereich in einer Schule, nur den protokollierten Notfallzugriff. Einzelne Lernende: Partnerschulen, externe Therapien und die Lehrperson einer Sonderschule (ISS) erhalten ihre Rolle nur für die betroffenen Kinder. Standorte: Hat eine Schule mehrere Schulhäuser, ist jedes Schulhaus ein Standort (Einheit). Alle Rollen lassen sich je Standort zuweisen, z. B. Schulleitung, Hauswart oder Schulkonferenz nur für das Schulhaus Nord; Fachstellen und Gremien (Schulbehörde, Elternrat, Schulparlament) sind ebenfalls Einheiten. Standorte, Stufen, Fachstellen und Klassen kommen aus connect (Stammdaten); ein Modul führt sie höchstens als Übergang selbst (Entscheid 14.12.2026).

**Neue Geltungsbereiche (Entscheid 14.12.2026):** Stufe (Kindergarten, Primarstufe, Sekundarstufe), Übertritt (endet mit dem Abschluss), abgebende Schulgemeinde (eine externe Gemeinde ist kein Standort der eigenen Schule) und Klasse im Übertritt (mit Stellenteilung). Die beiden letzten verhindern, dass Rechte aus dem Übertritt auf die eigene Schule übergreifen.

**Zugang ohne Konto:** Neben der Zuweisung an ein Konto gibt es eine zweite Art, den befristeten Zugang mit Link und Einmalcode. Er gilt für die abgebende Lehrperson (Klasse im Übertritt) und für Eltern und Lernende (eigenes Kind bzw. sich selbst) und endet mit der Frist oder dem Abschluss. Ein Konto in Ident bekommen Eltern und Lernende erst, wenn ein Modul es wirklich braucht.

## Erweitern in der Schulinstanz

**Eine Schule erweitert, indem sie eigene Funktionsrollen von genau einer Grundrolle ableitet und ihnen Modulrollen dazugibt; die Grundrollen selbst bleiben unverändert.** So bleibt jede eigene Rolle verständlich («wie Lehrperson, plus …»), und ein Modul, das die eigene Rolle nicht kennt, nimmt die Abbildung der Grundrolle.

| Die Schule darf | Die Schule darf nicht |
| --- | --- |
| eigene Funktionsrollen anlegen, umbenennen und löschen (z. B. Stufenleitung Z3, Schulsozialarbeit, Mittagstisch) | Grundrollen ändern oder löschen |
| einer eigenen Rolle zusätzliche Modulrollen geben | einer Rolle Rechte wegnehmen, die sie von der Elternrolle erbt |
| eigene Rollen von eigenen Rollen ableiten (Tiefe begrenzt, z. B. 3 Ebenen) | Rechte der Schutzklasse `system` vergeben |
| Rollen mit Geltungsbereich und Enddatum zuweisen | besonders schützenswerte Modulrollen ohne Vier-Augen-Antrag zuweisen |
| die Rollen-Rechte-Matrix der eigenen Organisation ansehen und exportieren | Rollen einer anderen Organisation sehen oder verwenden |

Eine Stufe weiter (vorerst nicht, Entscheid 14.12.2026): Ein Modul könnte erlauben, dass Schulen eigene Modulrollen direkt aus einzelnen Rechten zusammenstellen. Das ist flexibler, macht die Matrix aber schwerer prüfbar.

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

## Beispiel: wie die Rechte einer Person entstehen

**M. Muster hat zwei Zuweisungen und bekommt in Registry die Vereinigung beider Rollen, jeweils nur in ihrem Geltungsbereich.** Die Modulrollen sind ein erfundenes Beispiel, nicht die heutige Registry-Konfiguration.

| Zuweisung | Geltungsbereich | Kette der Funktionsrollen | Modulrollen in Registry (Beispiel) |
| --- | --- | --- | --- |
| Klassenlehrperson bis 31.07.2027 | Klasse 3a | `class_teacher` ← `teacher` ← `staff` ← `member` | `reader` (aus `teacher`) + `class_teacher` |
| Stufenleitung Z3 (eigene Rolle) | Schulhaus Nord | `stufenleitung_z3` ← `teacher` ← … | `reader` (aus `teacher`) + `editor` (von der Schule dazugegeben) |

Im Modul sieht das so aus: Das Modul bildet im Code jede Grundrolle auf seine Modulrollen ab, Ident löst die Kette auf und liefert pro Modul die Modulrollen mit Geltungsbereich im Claim.

```php
// config/eduksx.php eines Moduls (Beispiel)
'function_roles' => [
    'member'         => [],
    'staff'          => [],
    'teacher'        => ['reader'],
    'class_teacher'  => ['class_teacher'],
    'administration' => ['secretariat'],
    'school_head'    => ['school_head'],
    'sv_special_needs' => ['special_needs'], // besonders schützenswert: nicht vererbt (R5)
    'org_admin'      => [],                  // verwaltet nur (R6)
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
| Core, Konfiguration | `access.abilities`, `access.roles` | neu `access.function_roles` (Abbildung Grundrolle → Modulrollen), Prüfung in `Abilities::problems()` |
| Steckbrief (S5) | `roles`, `abilities` | zusätzlich die Abbildung, damit Ident sie lesen kann |
| Ident | Mitgliedschaft mit `org_role` `admin`/`member` und Modulrollen | `org_role` wird zur Funktionsrolle `org_admin` bzw. `member`; Zuweisungen von Funktionsrollen mit Geltungsbereich und Enddatum; eigene Funktionsrollen je Organisation; Portal für Organisations-Admins |
| Claim `eduksx_roles` | Modul → Liste von Rollennamen | Modul → Liste von Modulrolle mit Geltungsbereich (Format **OFFEN**, wird in Etappe 3 festgelegt) |
| Registry | eigene Rollen `school_head`, `special_needs`, `secretariat` usw. im Code | Modulrollen bleiben, werden über `function_roles` an Grundrollen gehängt |
| Glossary | plattformweite Rollen (Gast, Benutzer, Moderator, Admin) | Funktionsrollen gelten dort nicht, die globalen Rollen bleiben (Entscheid 14.12.2026) |

## Entscheide

**Alle zwölf Fragen hat Markus am 14.12.2026 entschieden, ebenso den Übertritt, die sieben Punkte aus dem Abgleich mit Registry und den Betrieb ohne Ident (E15).**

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

Alle Entscheide: **BESCHLOSSEN** (Markus, 14.12.2026).

## Umsetzungsplan

Sieben Etappen, jede mit eigenem Meilenstein im betroffenen Repo. Jede Etappe ist für sich lauffähig; Registry stellt erst um, wenn Core und Ident bereit sind. Datenschutzprüfung (privacy-reviewer) ist in jeder Etappe Pflicht, weil Rechte und Personendaten betroffen sind.

| Etappe | Repo | Inhalt | Ergebnis | hängt ab von |
| --- | --- | --- | --- | --- |
| 1 Konzept festschreiben | Core | `docs/KONZEPT-ROLLEN.md` aus diesem Dokument, Issues für Etappen 2–7 | Freigegebenes Konzept im Repo | – |
| 2 Katalog und Prüfung im Core | Core | Baustein «Funktionsrollen» in `src/Access`: Baum der Grundrollen mit Bereichen und Kennzeichen optional; Typen der Geltungsbereiche; Abbildung Funktionsrolle → Modulrollen im Manifest; Prüfung eines Rechts mit Geltungsbereich; Matrix zeigt Funktionsrollen; Zuweisungen und Auflösung als Baustein mit zwei Quellen: lokal (ohne Ident) oder Claim von Ident (E15) | Module können ihre Abbildung erklären, Rechte mit Geltungsbereich prüfen und ohne Ident Zuweisungen selbst führen | 1 |
| 3 Zuweisungen in Ident | Ident | Datenmodell Zuweisung (Konto oder Servicekonto, Funktionsrolle, Geltungsbereich, Beginn, Ende, Stellvertretung); eigene Funktionsrollen je Organisation; Vier-Augen; Überprüfung zum Schuljahreswechsel; `org_role` → org_admin/member; Claim `eduksx_roles` mit Geltungsbereich | Ident liefert fertige Modulrollen mit Geltungsbereich (Auflösung mit dem Core-Baustein); Übernahme lokaler Zuweisungen | 2 |
| 4 Externe Schulgemeinden | Ident | Partner-Organisationen (Fall B): Einladung, delegierte Verwaltung mit Bestätigung, Geltungsbereich abgebende Schulgemeinde; Übertritt als Geltungsbereich mit Ende beim Abschluss; Fall A (automatische Zuweisung) | Übertritt ohne eigene Konten in Registry | 3 |
| 5 Zugang ohne Konto | Core | Baustein aus Registry verallgemeinert (Link, Einmalcode, Sperre, Befristung, nur Hashes); gebunden an Klasse im Übertritt oder Kind | Module nutzen einen gemeinsamen Gastzugang | 2 |
| 6 Registry umstellen | Registry | Abbildung Funktionsrollen → Modulrollen; admin aufteilen (fachliche Modulrolle, Technik zum org_admin); mehrere Zuweisungen je Konto; Schulleitung je Schulhaus als Geltungsbereich Standort; primary_office/_admin → Rollen im Übertritt (Ident); subject_access → Auskunft; Lehrpersonen- und Elternzugang auf Baustein aus Etappe 5; Migration bestehender Konten | Registry vollständig im Rollenmodell, mit und ohne Ident | 2 und 5 (lokal); 3 und 4 für den Betrieb mit Ident |
| 7 Stammdaten und Oberfläche | Ident, connect, UI | Standorte, Stufen, Klassen aus connect; Oberfläche Rollenverwaltung mit Baum; Sek-Schulhäuser in Registry ablösen | Keine Stammdaten mehr in Modulen | 3, connect |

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

## Verlauf

- 2026-12-12: Vorschlag erarbeitet (Rollenliste Markus, Funktionen des VSA, Externe, Governance, Dienstleister, ICT).
- 2026-12-16: Ort des Zugangs ohne Konto geklärt (Core); Etappen 2–7 freigegeben (Markus).
- 2026-12-14: E15 Betrieb ohne Ident (Kontrollfrage Markus).
- 2026-12-14: Übertritt (Fälle A, B, C) und Abgleich mit Registry; alle offenen Fragen entschieden, Begriff «Funktionsrolle»; Umsetzungsplan in sieben Etappen.
