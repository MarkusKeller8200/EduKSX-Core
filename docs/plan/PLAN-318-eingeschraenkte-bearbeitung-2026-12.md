<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #318 – eingeschränkte Bearbeitung (E84)

Grundlage: KONZEPT-ROLLEN 1.24 E84 a–h (h entschieden 18.12.2026: genehmigende Stelle bestätigt, sieht nur Antrag mit Geschäftsnummer), DB-Standard B13 EB1–EB8 (DB-E29).

| Nr. | Teil | Umsetzung | Status |
| --- | --- | --- | --- |
| P1 | Manifest (E84 a, b) | `AccessManifest`: Recht mit Aktion `restrict_processing` hat feste Kombination: `protection: privileged`, `step_up`, `audit`, nicht `sensitive`, nicht `elevated`, nicht vererbbar, nicht delegierbar, `actors: [person]`, kein `approval`/`expiry_required`-Zwang. `<ressource>.read` muss im Manifest stehen; `scope_types` Teilmenge davon. Widersprüche → Problem | In Arbeit |
| P2 | Ab Werk und Zuordnung (E84 f) | Manifest: Modulrollen mit dem Recht nur unter `function_roles['governance.subject_access']`. `RoleMapping::problems`: nie für `org_admin` und `ict.system_admin` (Zweitperson bei der Änderung gilt schon, R15) | In Arbeit |
| P3 | Setzen (E84 c) | `Access\ProcessingRestrictions::restrict(RoleClaim, ressource, record_id, scopes, case_ref, review_on)`: Prüfung über `AccessCheck` (Step-up über das Flag), wirkt sofort, Tabelle `processing_restrictions` (Organisation, Ressource, Datensatz-ID, Geschäftsnummer, Überprüfungsdatum, gesetzt von/um; offener Aufhebungsantrag). Ereignis `ProcessingRestricted` (nur IDs) für das Modul (EB4) | In Arbeit |
| P4 | Abfrage | `isRestricted()`, `restricted(org, ressource, ids)` für Listen; Problemtyp `processing-restricted` (403) für Schreibzugriffe (EB3) | In Arbeit |
| P5 | Aufheben (E84 d, h) | `requestLift()` (eine offene je Einschränkung), `confirmLift()` durch zweite Person mit demselben Recht für den Datensatz (nie die antragstellende), `reject()`/`withdraw()`, Verfall nach 30 Tagen (`expire()`, täglich). E84 h: `confirmLiftAsApprovingAuthority()` nur lokal, nur Schulpräsidium (`board.president`, nicht delegiert, ganze Organisation), nur wenn sonst niemand das Recht für den Datensatz hat; sieht in `openForAuthority()` nur Antrags-ID, Geschäftsnummer, Datum. Mit Ident: offen (Modul bzw. Ident, Folgepunkt). Bestätigt → Zeile gelöscht (Nachweis im Sicherheitsprotokoll) | In Arbeit |
| P6 | Überprüfungsdatum (E84 c) | `reviewsDue()` täglich: Ereignis `ProcessingRestrictionReviewDue` einmal je Datum, Eintrag im Protokoll; endet nie von selbst | In Arbeit |
| P7 | Einsicht (E84 e) | `inspect(RoleClaim, restriction_id, purpose)`: Zweck aus fester Liste, verlangt das Recht und `<ressource>.read` für den Datensatz; protokolliert; Felder `*_sensitive`/`*_protected` prüft das Modul weiter (Hinweis in der Doku) | In Arbeit |
| P8 | Protokoll (E84 g) | Aktionen `processing.*` in Kategorie `sensitive` (5 Jahre): wer, wann, Geschäftsnummer, Ressource und Datensatz-ID, bei Einsicht Zweck; jede Ablehnung; nie Freitext | In Arbeit |
| P9 | Tests, Doku | Feature-Tests, README, CHANGELOG; Konzept 1.26 (E84 h) nach Merge von 1.25 | Offen |

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-318.md (Core #318, eingeschränkte Bearbeitung, E84)

Stand: origin/main EduKSX-Core. Nur gelesen.

**Einstufung: Plan** (Umsetzungstabelle P1–P9; Konzept E84/F87 in KONZEPT-ROLLEN).

Issue Core #318: closed. PR #325 gemergt 18.12.2026 13:14 (Commit 202f688, Konzept 1.26). Folge-PR #342 (#330 a/b) gemergt 15:24.

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| P1 | Manifest `restrict_processing` | 🟢 Erledigt | `AccessManifest::RESTRICT_ACTION` Z. 91; `AccessManifestTest` |
| P2 | Ab Werk `governance.subject_access`, nie Admins | 🟢 Erledigt | `RESTRICT_DEFAULT_ROLE` Z. 94; `RoleMapping` Z. 97; `test_restriction_never_for_administrators` |
| P3 | `restrict()`, Tabelle, Ereignis | 🟢 Erledigt | `src/Access/ProcessingRestrictions.php`, Migration `create_processing_restrictions_table`, `ProcessingRestricted` |
| P4 | `isRestricted()`, `restricted()`, Problemtyp | 🟢 Erledigt | `ProcessingRestrictions`; `lang/*/problems.php` |
| P5 | Aufheben, Verfall 30 Tage, E84 h | 🟢 Erledigt | `requestLift`, `confirmLift`, `confirmLiftAsApprovingAuthority`, `openForAuthority`, `expire()`; KONZEPT E84 h (Z. 1016) |
| P6 | Überprüfungsdatum | 🟢 Erledigt | `reviewsDue()`, `ProcessingRestrictionReviewDue` |
| P7 | Einsicht mit Zweck | 🟢 Erledigt | `inspect()` |
| P8 | Protokoll `processing.*` in `sensitive` | 🟢 Erledigt | `SecurityRetention` (im PR geändert) |
| P9 | Tests, Doku, Konzept 1.26 | 🟢 Erledigt | `ProcessingRestrictionsTest`, README, CHANGELOG, KONZEPT 1.26 / F87 |

Zähler: Erledigt 9, Im Test 0, In Arbeit 0, Offen 0.

## Offen oder unklar
- Mit Ident (Betrieb): Weg über das Schulpräsidium ist dort noch OFFEN (Konzept E84 h, `ProcessingRestrictions` verweigert ihn dort).
- Folge-Issue Core #330 «offene Punkte F87» ist open; a/b durch PR #342 umgesetzt, übrige Unterpunkte nicht geprüft.
- Issue #318 wurde wieder geöffnet und erneut geschlossen: Testliste war laut Kommentar nicht abgehakt (Abnahme durch Projektverantwortliche:n).
