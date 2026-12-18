<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Sicherheitsprotokoll (Core #188)

Stand 18.12.2026. Grundlage: Plan des `architect` zu K1–K8. Massgebend bleibt `docs/KONZEPT-ROLLEN.md` (E33, E40, R10, R43).

## Empfehlung je Punkt

| Nr. | Punkt | Empfehlung | Status |
| --- | --- | --- | --- |
| K1 | Ziel | Felder `target_type`, `target_id` und Pseudonym `target_ref`; in die Kette gehen Typ und Pseudonym | Im Test |
| K2 | Ergebnis | Feld `result` mit `ok`, `denied`, `failed`, in der Kette ab Hash-Version 2 | Im Test |
| K3 | Lesen | Eigene Klasse zum Lesen mit Filter und Blättern, Organisation Pflicht, gebunden an `access.audit.read`; jede Abfrage wird protokolliert | Im Test |
| K4 | Fristen je Kategorie | Eine Kette; abgelaufene Einträge bleiben als leere Hülle (nur Hash und Löschmarke), Hüllen am Kettenanfang werden gelöscht | Im Test |
| K5 | Vergessen als Ziel | `forget()` leert auch das Ziel; alte Einträge mit Konto in den Angaben werden zur Hülle | Im Test |
| K6 | Auskunft | Lesefunktion «Einträge zu dieser Person» ohne Angaben zu Dritten, selbst protokolliert | Im Test |
| K7 | Akteur bei Serverbefehlen | Feste Werte, neu `console` für von Hand ausgeführte Befehle | Im Test |
| K8 | Nachweis der Löschung | Je Lauf ein Eintrag mit Anzahl je Kategorie, ohne IDs | Im Test |

## Entscheide für Markus

| Nr. | Frage | Optionen | Empfehlung | Status |
| --- | --- | --- | --- | --- |
| 1 | Kette und Löschung (K4) | A Kette je Kategorie; B leere Hülle; C Löschmarken überbrücken | B (braucht Nachtrag zum DB-Standard A7 über EduKSX-Architektur). **Entschieden 18.12.2026 (Kachel): B, leere Hülle**; Nachtrag: EduKSX-Architektur #238 (triage) | In Arbeit |
| 2 | Fristbeginn (K4) | a ab Ereignis; b ab dem Ende-Eintrag desselben Ziels; c zuerst a, später b | b. **Entschieden 18.12.2026 (Kachel): b, ab dem Ende-Eintrag** | In Arbeit |
| 3 | Halt bei Vorfall oder Gesuch (K4) | a Schalter je Organisation; b Halt auf einer Auswahl von Einträgen mit Geschäftsnummer; c beides | b. **Entschieden 18.12.2026 (Kachel): b, Halt auf Auswahl** | In Arbeit |
| 4 | Alte Einträge mit Konto in den Angaben (K5) | a bis Fristablauf stehen lassen; b beim Vergessen zur Hülle machen; c Architektur #235 abwarten | b. **Entschieden 18.12.2026 (Kachel): b, zur Hülle machen** | In Arbeit |
| 5 | Rechte für Export und Auskunft (K3, K6) | `access.audit.read` genügt; eigenes Recht für den Export | Eigenes Recht für den Export. **Entschieden 18.12.2026 (Kachel): eigenes Recht für den Export** | In Arbeit |

Zusätzlich zu klären: DB-E15 (eine Frist, 1 Jahr) widerspricht E40 (je Kategorie, bis 5 Jahre).

## Aufteilung

| PR | Inhalt | Braucht Entscheid | Status |
| --- | --- | --- | --- |
| 1 | Felder und Hash-Version 2 (K1, K2, K7), abwärtskompatibel | nein | Im Test |
| 2 | Aufbewahrung, Hüllen, Halt, Löschnachweis (K4, K5, K8) | 1 bis 4 | Im Test |
| 3 | Lesen, Auskunft, Export, Anschluss des Zugriffsprotokolls (K3, K6) | 5 | Im Test |

## Stand 18.12.2026, 11:30 Zürich

Alle Teile sind gemergt und im Test: Core PR 263 ff., 268, 271, 273, 275 und 284 (zuletzt Halt mit eigenem Recht `access.audit.hold` und zweiter Person, Seite «Halt»). Offene Festlegungen stehen in `docs/KONZEPT-ROLLEN.md` des Core: F77 b, F80, F81, F82, F83 (Status Offen).

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-sicherheitsprotokoll.md (Core #188)

Stand der Prüfung: origin/main EduKSX-Core, 18.12.2026. Nur gelesen.

**Einstufung: Mischform** (Plan K1–K8 und PR-Aufteilung, dazu Entscheide und Verweis auf das Konzept). Massgebendes Konzept: `docs/KONZEPT-ROLLEN.md` (E33, E40, F77–F83); DB-Nachtrag A7a in Architektur `docs/KONZEPT-DB-GUIDELINE.md`.

Issue Core #188: closed. PRs gemergt am 18.12.2026: #261 (erster Teil), #268, #271, #273, #275, #284 (merged_at gesetzt), dazu #289 (#287) und #332 (#329).

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| K1 | Ziel: target_type, target_id, target_ref | 🟢 Erledigt | Migration `database/migrations/security/2026_12_18_000500_add_target_and_result_to_security_events.php`; PR #261 |
| K2 | Ergebnis ok/denied/failed, Hash-Version 2 | 🟢 Erledigt | `SecurityLog::RESULTS`, Spalte `hash_version` (CoreDescriptions) |
| K3 | Lesen mit Filter, `access.audit.read` | 🟢 Erledigt | `Access\AuditLog`, `Security\SecurityLogReader`; PR #271, #273 |
| K4 | Fristen je Kategorie, leere Hülle | 🟢 Erledigt | `Security\SecurityRetention` (Hülle, Kategorien); PR #268 |
| K5 | Vergessen leert auch das Ziel | 🟢 Erledigt | `SecurityLog::forget()`; PR #268 |
| K6 | Auskunft «Einträge zu dieser Person» | 🟢 Erledigt | `SecurityLogReader::subject()`, `AuditLog::subject()`; PR #271, #332 |
| K7 | Akteur `console` | 🟢 Erledigt | `Data\Actor::console()`; PR #261 |
| K8 | Löschnachweis je Lauf | 🟢 Erledigt | `security_log.pruned` in `SecurityRetention` (Zeile 196) |
| E1 | Kette: leere Hülle (B) | 🟢 Erledigt | Architektur PR #239 «DB-Standard A7a» (Doku dort «im Test»), Core `SecurityRetention` |
| E2 | Fristbeginn ab Ende-Eintrag (b) | 🟢 Erledigt | Konzept F77; PR #268, #289 |
| E3 | Halt auf Auswahl mit Geschäftsnummer (b) | 🟢 Erledigt | `Security\SecurityHolds`, F78; PR #268, #275, #284 |
| E4 | Alte Einträge mit Konto zur Hülle (b) | 🟢 Erledigt | `SecurityLog::forget()`; PR #268 |
| E5 | Eigenes Recht für Export | 🟢 Erledigt | `AccessAdministration::AUDIT_EXPORT` = `access.audit.export`; Architektur RO7 (#241) |
| PR1 | Felder, Hash-Version 2 (K1, K2, K7) | 🟢 Erledigt | PR #261 |
| PR2 | Aufbewahrung, Hüllen, Halt, Nachweis | 🟢 Erledigt | PR #268 |
| PR3 | Lesen, Auskunft, Export | 🟢 Erledigt | PR #271 |
| Z | DB-E15 widerspricht E40 | 🟢 Erledigt | Architektur: «DB-E15 neu gefasst» (KONZEPT-DB-GUIDELINE Zeile 8–9) |

Zähler: Erledigt 17, Im Test 0, In Arbeit 0, Offen 0.

## Offen oder unklar
- Offene Festlegungen im Core-Konzept (nicht Teil der Plan-Punkte): F77 b, F80 a–c, F81 c/d, F82, F83 (Status «Offen» in KONZEPT-ROLLEN). Auskunft für Betroffene ohne Konto (#299) ZU PRÜFEN.
- Die Statusspalte der Planzeile «Im Test» bedeutet laut Repo: umgesetzt, Abnahme durch Projektverantwortliche:n noch nicht in den Dateien vermerkt.
