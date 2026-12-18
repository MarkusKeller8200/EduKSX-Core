<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #316 – Notfallzugriff im neuen Rollenmodell, Meldung und Sichtung (E79, E42, R8)

Grundlage: KONZEPT-ROLLEN 1.24: R8, E42, E79, Abschnitt «Administration» (Z. 414, 423), «Sicherheitsprotokoll»
(Kontrolle E42, Z. 536), Offen je Etappe Z. 1090 («Notfallzugriff im neuen Modell»). Heute: `Access\EmergencyAccess`
(altes Modell, #66): Super-Admin über `Abilities`, Einstellung als JSON, Ereignis `EmergencyAccessChanged`, keine
Sichtung. Im neuen Modell (`AccessCheck`) gibt es für den Plattformbetrieb keinen Weg zu Rechten im Organisationskontext.
Version 1.30, Festlegung F90 (Entscheid E90 nur falls nötig) über den Koordinator.

| Nr. | Massnahme | Status |
| --- | --- | --- |
| N1 | Tabelle `access_emergency_grants` (Migration im Paket `access-assignments`): ID, Organisation, `subject` des Plattformkontos, Recht(e) des Umfangs, Auftragsreferenz (Verweis ohne Leerzeichen wie F78, kein Freitext), Beginn, Ende geplant (höchstens 60 Minuten), Ende tatsächlich und Art (beendet, abgelaufen), Frist der Sichtung, Sichtung (Person, Zeitpunkt, Ergebnis), Meldung ans Präsidium. Keine Inhalte, keine Namen. | Offen |
| N2 | `Access\EmergencyGrants::start(PlatformClaim $claim, $organizationId, array $abilities, $reference, $minutes)`: verlangt das Plattformrecht `access.emergency.start` (Schutzklasse `system`, nur Plattformbetrieb, Step-up frisch, nie vererbbar/delegierbar), Organisation als UUID, 1 bis 60 Minuten, Umfang = ausdrücklich genannte Rechte des Moduls mit `sensitive` oder `elevated` (begrenzter Umfang, Z. 423). Je Konto und Organisation höchstens ein laufender Zugriff. `end()`, `expire()` (Zeitplan jede Minute). | Offen |
| N3 | Prüfung: `AccessCheck::decideEmergency(PlatformClaim $claim, AccessRequest $request)`: erlaubt nur bei laufendem Zugriff für Konto und Organisation, Recht im Umfang, frischem zweitem Faktor, aktuellem Sperrstand der Plattform (Konto nicht gesperrt). Für `elevated` gelten Referenzen der Datensätze wie E77 k. Jede Nutzung steht im Protokoll (`access.emergency_used`, mit Recht und bei `elevated` den Referenzen), nicht nur die erste. Ohne laufenden Zugriff: Ablehnung (`no_path`), auch für alle Rechte mit `sensitive`/`elevated` im Plattformkontext (R8, E79). | Offen |
| N4 | Meldung (E42): Beginn, Ende und Ablauf lösen `Access\EmergencyAccessNotice` aus (Organisation, ID des Zugriffs, Art, Umfang, Zeiten; ohne Auftragsreferenz). Empfänger nach Rolle: Organisations-Admins, `governance.security_officer`, `governance.data_protection_officer`; das Modul stellt zu (Mails gehören dem Modul). | Offen |
| N5 | Sichtung (E42): `Access\EmergencyReviews::review($claim, $grantId, $result)` verlangt das neue Organisationsrecht `access.emergency.review` (ab Werk ISV und Datenschutzbeauftragte:r; nicht Organisations-Admin, E47: Kontrolle und Vergabe getrennt), Ergebnis aus festem Satz (`appropriate`, `not_appropriate`, `unclear`), keine Notiz im Freitext. Frist ab Ende des Zugriffs 5 Arbeitstage (Mo–Fr; Organisation kann verkürzen, nie verlängern: `eduksx.emergency.review_days`). Übersicht offener und überfälliger Sichtungen. | Offen |
| N6 | Ausbleibende Sichtung: täglicher Befehl schreibt einmal `access.emergency_review_overdue` und löst `Access\EmergencyReviewOverdue` aus (Empfänger `board.president`, Zustellung durch das Modul). | Offen |
| N7 | Protokoll: Beginn, Ende, Ablauf, jede Nutzung, Sichtung und Meldung ans Präsidium in Kategorie `emergency` (5 Jahre). Tabelle `access_emergency_grants`: Zeile bis zur Sichtung, danach 5 Jahre ab Ende (Frist im täglichen Lauf); Auftragsreferenz nur in der Tabelle, nicht im Protokoll. | Offen |
| N8 | Altes `EmergencyAccess` (Super-Admin, Einstellung) bleibt für Module im alten Modell bis zum Umstieg, wird als veraltet markiert; Sichtung nur im neuen Modell. | Offen |
| N9 | Konzept 1.30 / F90 (nach Merge 1.29), Musterinformation Protokollierung, Folgenabschätzung (Risiko 8 auf «Im Test»), CHANGELOG, UEBERGABE. | Offen |
| N10 | Tests: ohne Notfallzugriff kein Zugriff auf `elevated`/`sensitive` (Plattformkonto); mit laufendem Zugriff nur im Umfang und innerhalb der Frist; jede Nutzung protokolliert; Start ohne Recht, ohne Step-up, über 60 Minuten, mit Recht ohne `sensitive`/`elevated` abgewiesen; Meldung mit Empfängerrollen; Sichtung nur mit Recht, nur festes Ergebnis; Frist in Arbeitstagen; überfällige Sichtung einmal gemeldet. | Offen |

Offene Fragen für die Kachel: Umfang (einzelne Rechte vs. alle `sensitive`/`elevated` des Moduls), Feiertage bei der Frist
(ohne vs. kantonale Feiertage), altes Modell (weiterführen vs. sofort ersetzen).

## Datenschutzprüfung des Plans (privacy-reviewer: «mit Auflagen»)

| Nr. | Auflage, wie sie in die Umsetzung kommt | Status |
| --- | --- | --- |
| Q1 | Sichtung nie durch das auslösende Konto; `access.emergency.review` in der Kontrollgruppe (E47, R25), nie zusammen mit Vergabe; Test | Offen |
| Q2 | Kann `access.emergency_used` nicht geschrieben werden, wird verweigert (E68); Test | Offen |
| Q3 | Sperre des Plattformkontos oder Entzug von `access.emergency.start` beendet laufende Zugriffe sofort (Art «entzogen», gemeldet); veralteter Sperrstand verweigert (E66) | Offen |
| Q4 | Auftragsreferenz streng geprüft (Muster wie F78) plus feste Anlasskategorie (`incident`, `outage`, `data_recovery`, `support_request`); Sichtende sehen die Referenz | Offen |
| Q5 | Keine Verlängerung; Neustart = neuer Zugriff mit eigener Meldung und Sichtung; mehr als 3 Starts je Konto und Organisation in 24 Stunden lösen einen Hinweis an die Kontrollrollen aus | Offen |
| Q6 | Exporte (`export*`) über den Notfallzugriff ausgeschlossen; optionaler Geltungsbereich; Ausweitung = neuer Start | Offen |
| Q7 | Referenzen der Datensätze auch bei `sensitive` im Protokoll jeder Nutzung | Offen |
| Q8 | Meldung nennt Plattformkonto als Kennung, Eckdaten, keine Referenz; Plattformkonten nie Empfänger | Offen |
| Q9 | Sind ISV und Datenschutz nicht besetzt, geht die Meldung sofort ans Präsidium; fehlende Empfänger im Ereignis gekennzeichnet (Modul protokolliert die Zustellung) | Offen |
| Q10 | Ergebnis `not_appropriate` oder `unclear`: Meldung ans Präsidium und Hinweis auf einen Halt (E76); Sichtung einmalig, unveränderbar, auch nach Fristablauf möglich | Offen |
| Q11 | Frist in Europe/Zurich; Ersatz, falls das Präsidium nicht besetzt ist: **OFFEN** (Stellvertretung im Konzept klären) | Offen |
| Q12 | Tabelle respektiert Halte; Löschung als Zählung; `access.emergency_used` bleibt in `emergency` (5 Jahre, bewusst länger als `elevated`) | Offen |
| Q13 | Im lokalen Betrieb ohne Ident (E82) dieselben Regeln (Step-up, Sperrstand); Test | Offen |
| Q14 | Altes Modell befristet, veraltet markiert, kein Konto in beiden Pfaden; Risiko 8 erst nach Prüfung auf «Im Test»; O7 bleibt offen | Offen |

Empfehlungen zu den offenen Fragen: Umfang einzelne Rechte; Frist Mo–Fr ohne Feiertage; altes Modell befristet weiterführen.

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-316.md (Core #316, Notfallzugriff) und patches/*.patch

Stand: origin/main EduKSX-Core. Nur gelesen.

**Einstufung: Plan** (N1–N10 plus Auflagen Q1–Q14; Konzept: E79, E90, F90).

Issue Core #316: **open** (Testliste mit 3 Punkten nicht abgehakt; Kommentar «Bereit zum Test»). PR #347 gemergt 18.12.2026 15:31 (Commit 3ef7ad4); Konzept 1.30 mit E90/F90 auf main.

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| N1 | Tabelle `access_emergency_grants` | 🟢 Erledigt | Migration `..._001100_create_access_emergency_grants_table.php` (PR #347) |
| N2 | `start()`, `end()`, `expire()` | 🟢 Erledigt | `src/Access/EmergencyGrants.php` Z. 134/187/204; Recht `access.emergency.start`. Abweichung: Namen/Klasse `EmergencyGrants` statt `EmergencyReviews` für Sichtung |
| N3 | `AccessCheck::decideEmergency()`, Protokoll jeder Nutzung | 🟢 Erledigt | `AccessCheck.php` Z. 95; `EmergencyGrants::decide` Z. 229 |
| N4 | Meldung an Empfängerrollen | 🟢 Erledigt | `RECIPIENTS` Z. 92, `notify()`, `EmergencyGrantChanged` |
| N5 | Sichtung, Frist 5 Arbeitstage | 🟢 Erledigt | `review()` Z. 284, `eduksx.emergency.review_days` |
| N6 | Ausbleibende Sichtung an Präsidium | 🟢 Erledigt | `access.emergency_review_overdue` Z. 371 |
| N7 | Protokoll Kategorie `emergency`, Löschung 5 Jahre | 🟢 Erledigt | `prune()` Z. 390; Test `test_prune_after_five_years` |
| N8 | Altes `EmergencyAccess` veraltet | 🟢 Erledigt | `EmergencyAccess.php` Z. 30–33 (@deprecated) |
| N9 | Konzept 1.30/F90, Doku | 🟢 Erledigt | KONZEPT-ROLLEN Z. 1089, 1253; CHANGELOG, FOLGENABSCHAETZUNG, MUSTERINFORMATION |
| N10 | Tests | 🟢 Erledigt | `tests/Feature/Access/EmergencyGrantsTest.php` (12 Tests) |
| Q1 | Sichtung nie durch auslösendes Konto | 🟢 Erledigt | `review()` Z. 279, Test `test_review_rules` |
| Q2 | Ohne Protokoll verweigern | 🟢 Erledigt | Test `test_use_is_denied_when_it_cannot_be_logged` |
| Q3 | Sperre/Entzug beendet sofort | 🟢 Erledigt | `REVOKED`, Test `test_block_or_lost_start_role_revokes_grant` |
| Q4 | Referenz-Muster, Anlasskategorie | 🟢 Erledigt | `REFERENCE_PATTERN`, `CAUSES` Z. 75 |
| Q5 | Keine Verlängerung, >3 Starts/24 h | 🟢 Erledigt | `FREQUENT_STARTS` Z. 68, `test_frequent_starts_are_reported` |
| Q6 | Exporte ausgeschlossen | 🟢 Erledigt | Z. 526 (`export`-Muster) |
| Q7 | Referenzen auch bei `sensitive` | In Arbeit | im Code nicht gezielt belegt (nur Fundstelle `RECORDS_MISSING` Z. 264); nicht im Einzelnen geprüft |
| Q8 | Meldung ohne Referenz, Plattformkonten nie Empfänger | 🟢 Erledigt | `RECIPIENTS` ohne Plattformrollen; im Detail nicht geprüft |
| Q9 | Unbesetzte Kontrollrollen → Präsidium | 🟢 Erledigt | Test `test_unstaffed_control_roles_report_to_president` |
| Q10 | `not_appropriate`/`unclear` → Präsidium, Halt-Hinweis | 🟢 Erledigt | Z. 315 |
| Q11 | Ersatz bei unbesetztem Präsidium | Offen | Plan: **OFFEN**; Konzept F90 a–h «Offen» |
| Q12 | Halte, Löschung als Zählung | 🟢 Erledigt | `prune()` zählt; Halte im Detail nicht geprüft |
| Q13 | Lokaler Betrieb ohne Ident gleiche Regeln | 🟢 Erledigt | `EmergencyGrants` Z. 279/490 (lokal) |
| Q14 | Altes Modell befristet, Risiko 8 «Im Test» | 🟢 Erledigt | @deprecated; Folgenabschätzung im PR geändert |

Zähler: Erledigt 22, Im Test 0, In Arbeit 1, Offen 1. (Q8, Q12 nur Stichprobe.)

## Patches core-316/patches/*.patch
- 0001 «Notfallzugriff im neuen Rollenmodell mit Meldung und Sichtung (#316)», 0002 «Auflagen aus Datenschutz und Code-Prüfung». Dateiliste identisch mit PR #347 (EmergencyGrants.php, AccessCheck.php, Migration, Tests, Doku, CoreDescriptions, DataClasses, TableKinds, CoreServiceProvider). Das Patch-Datum 18.12.2026 13:28.
- Ergebnis: **bereits gemergt** als PR #347 (Squash-Commit 3ef7ad4, KONZEPT-ROLLEN zusätzlich 1.30). Die Patches sind gegenstandslos und können gelöscht werden.

## Offen oder unklar
- Issue #316 offen: Testliste (Notfallzugriff ohne Recht, Meldung/Sichtung, ausbleibende Sichtung) nicht abgehakt.
- F90 a–h im Konzept Status «Offen» (Abnahme); Q11 Stellvertretung des Präsidiums offen; O7 der Folgenabschätzung offen.
- Q7, Q8, Q12 nur grob geprüft.
