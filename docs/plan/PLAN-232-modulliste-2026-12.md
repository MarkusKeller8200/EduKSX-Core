<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #232 – Modulliste der Kopfzeile aus Ident (S7 Stufe 2)

**Stand:** 18.12.2026. Entscheid Markus (Kachel 18.12.2026): Abruf nur bei der Anmeldung (und damit bei jedem
Organisationswechsel, der ein neues Token bringt), kein Token gespeichert (P3 bleibt). Grundlage: EduKSX-Architektur
`PLAN-S3-S6-S7-2026-12.md` §3 (S7, Auflagen D5, Z2), `spec/v1/me-modules.schema.json`; Ident
`GET /api/v1/me/modules?organization=<UUID>` mit `Authorization: Bearer <Access-Token aus Zitadel>` (Ident PR 73).
**Status je Punkt:** Offen, In Arbeit, Im Test, 🟢 Erledigt.

| Nr. | Punkt | Umsetzung | Status |
| --- | --- | --- | --- |
| M1 | Token nur im Speicher | `TokenClient::exchange` gibt neben dem ID-Token das Access-Token zurück (Wertobjekt, `#[\SensitiveParameter]`); es wird nur für den einen Abruf verwendet, nie in Sitzung, Cache, Protokoll oder Ausnahme | Offen |
| M2 | Organisation | aus dem Claim `eduksx_roles.organization_id` des geprüften ID-Tokens, nur im Speicher (Q7 aus #184); ohne Claim kein Abruf | Offen |
| M3 | Abruf | nur beim Anbieter `eduksx.federation.ident_provider`, nur wenn `eduksx.modules_from_ident.url` (https) gesetzt ist, und erst nach erfolgreicher Anmeldung (nicht bei offener Verknüpfung). Zeitlimit 2 Sekunden, keine Weiterleitungen, Grösse begrenzt | Offen |
| M4 | Prüfung | Antwort gegen `spec/v1/me-modules`, `organization` muss passen; je Eintrag nur `module`, `name`, `url`, `icon` (https, gleiche Regeln wie Stufe 1); alles andere wird verworfen (D5: keine Rollen) | Offen |
| M5 | Speicher | Liste in der Sitzung der Person (serverseitig), zusammen mit der Organisations-ID; kein gemeinsamer Speicher über Personen, nichts im Browser (D5). Verworfen mit der Sitzung: Abmeldung, Sperre (#184 beendet Sitzungen), neue Anmeldung bzw. Organisationswechsel ersetzt sie | Offen |
| M6 | Abweichung D5 | Ein Entzug zeigt sich in der Kopfzeile erst nach der nächsten Anmeldung statt nach 5 Minuten; das Zielmodul prüft den Zugriff ohnehin selbst. Nachtrag in EduKSX-Architektur PR 249 | Offen |
| M7 | Ausfall (Z2) | Ident nicht erreichbar, Fehler, ungültige Antwort: keine Liste in der Sitzung → `ModuleList::build()` liefert die Liste aus `eduksx.modules` (Stufe 1). Die Anmeldung scheitert nie daran | Offen |
| M8 | Protokoll | nur `eduksx.modules.ident_failed` mit Grund-Code (`unreachable`, `status`, `invalid`), ohne Organisation, Person, Token oder Antworttext | Offen |
| M9 | Ausgabe | `ModuleList::build()`/`forSwitcher()` nehmen die Liste aus der Sitzung, wenn sie zur aktuellen Organisation passt, sonst Stufe 1 | Offen |
| M10 | Einrichtung | Modul muss beim Ident-Anbieter die Zielgruppe der Ident-API anfordern (Zitadel: Scope `urn:zitadel:iam:org:project:id:<Ident-Projekt>:aud`); Doku im README | Offen |
| M11 | Tests | Http::fake: Erfolg, Ausfall, ungültige Antwort, fremde Organisation, Rollen in der Antwort werden verworfen, kein Token in Sitzung und Log; nur erfundene Werte | Offen |

## Auflagen privacy-reviewer (18.12.2026): «mit Auflagen»

| Nr. | Auflage | Punkt | Status |
| --- | --- | --- | --- |
| N1 | Audience-Scope und Abruf als Ausnahme zu P2 festhalten (Zweck Kopfzeile, nur Ident-Anbieter) | M3, M10 | In Arbeit (Architektur PR 249) |
| N2 | Umsetzung erst nach Merge Architektur PR 249; Schema-Beschreibung angepasst; Sitzungsdauer nennen | M6 | In Arbeit |
| N3 | Wertobjekt mit Token: `__debugInfo`/`__toString` ohne Token, `__serialize` wirft; Docblock TokenClient nachführen; Token nur an `modules_from_ident.url` | M1 | Offen |
| N4 | Abruf und Speichern erst nach `regenerate()` und erfolgreichem `Federation::complete`; alten Listeneintrag vorher löschen | M3, M5 | Offen |
| N5 | HTTP-Ausnahmen selbst abfangen (nie an Handler, Telescope, Debugbar); Test: kein `Authorization` und keine Organisations-UUID im Log | M8 | Offen |
| N6 | `eduksx_roles` gilt für genau eine Organisation; ohne oder mehrdeutig → kein Abruf (Stufe 1) | M2 | Offen |
| N7 | Liste bei der Ausgabe erneut prüfen (Regeln wie Stufe 1), nie Rollen speichern | M4, M9 | Offen |
| N8 | Tests: kein Abruf bei offener Verknüpfung oder anderem Anbieter, bei Ausfall kein Rest der alten Liste, 3xx nicht befolgt | M11 | Offen |
| H1 | Hinweis: Symbole mit `referrerpolicy="no-referrer"` (EduKSX-UI) | – | Offen |

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-232 (Core #232 – Modulliste der Kopfzeile aus Ident, S7 Stufe 2)

Stand der Prüfung: 18.12.2026, gegen `origin/main`. Issue Core #232: **geschlossen** (18.12.2026), umgesetzt mit **PR 288** (gemergt).

**Einstufung: Plan** (Umsetzungsplan M1–M11 mit Auflagen N1–N8). Als Doku im Repo: Architektur `docs/PLAN-S3-S6-S7-2026-12.md` §3 (Entscheid ohne gespeichertes Token, Architektur PR 249), Core `README.md` (Stufe 2, Zielgruppe der Ident-API), `src/Platform/IdentModules.php`. Kein eigenes `docs/PLAN-232`.

| Nr | Punkt (Stichwort) | Status heute | Beleg |
| --- | --- | --- | --- |
| M1 | Access-Token nur im Speicher | 🟢 Erledigt | PR 288; `src/Federation/TokenSet.php` |
| M2 | Organisation aus `eduksx_roles.organization_id` | 🟢 Erledigt | PR 288; `Identity.php` |
| M3 | Abruf nur Ident-Anbieter, https-URL, 2 s | 🟢 Erledigt | `IdentModules.php:40,76`; `config/eduksx.php` (`modules_from_ident`) |
| M4 | Prüfung der Antwort, nur module/name/url/icon | 🟢 Erledigt | `IdentModules.php` |
| M5 | Liste in der Sitzung | 🟢 Erledigt | `IdentModules::refresh/forget`, `FederationController.php:124,134` |
| M6 | Abweichung D5 nachgetragen | 🟢 Erledigt | Architektur PR 249 (gemergt, a38b817) |
| M7 | Ausfall → Stufe-1-Liste | 🟢 Erledigt | `ModuleList.php:26` |
| M8 | Protokoll `eduksx.modules.ident_failed` mit Code | 🟢 Erledigt | `IdentModules.php:126` |
| M9 | Ausgabe aus Sitzung bei passender Organisation | 🟢 Erledigt | `ModuleList.php` |
| M10 | Audience-Scope, README | 🟢 Erledigt | `README.md:112` |
| M11 | Tests mit `Http::fake` | 🟢 Erledigt | `tests/Feature/Federation/IdentModulesTest.php` |
| N1 | Ausnahme zu P2 festhalten | 🟢 Erledigt | Architektur PR 249; README |
| N2 | Umsetzung erst nach PR 249 | 🟢 Erledigt | PR 249 vor PR 288 gemergt |
| N3 | Wertobjekt: `__debugInfo`, `__serialize` | 🟢 Erledigt | `TokenSet.php:22,33` |
| N4 | Abruf nach `regenerate()`/`complete` | 🟢 Erledigt | `FederationController.php` (Stichprobe) |
| N5 | HTTP-Ausnahmen selbst abfangen | 🟢 Erledigt | `IdentModules.php` (Stichprobe) |
| N6 | genau eine Organisation, sonst Stufe 1 | 🟢 Erledigt | Stichprobe |
| N7 | Liste bei Ausgabe erneut prüfen | 🟢 Erledigt | Stichprobe |
| N8 | Tests: offene Verknüpfung, Ausfall, 3xx | 🟢 Erledigt | `IdentModulesTest.php` (nicht Fall für Fall geprüft) |
| H1 | Symbole mit `referrerpolicy="no-referrer"` (EduKSX-UI) | Offen | in EduKSX-UI `origin/main` `src` nicht gefunden |

## Offen oder unklar
- H1 (UI): kein Beleg in EduKSX-UI; ggf. eigenes Issue in EduKSX-UI.
- Architektur `PLAN-S3-S6-S7` Tabelle Stufe 2 steht noch auf «Offen» (Doku nachführen).
- N4–N8 nur stichprobenartig geprüft.
