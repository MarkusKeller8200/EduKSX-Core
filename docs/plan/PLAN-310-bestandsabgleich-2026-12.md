<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #310 – Bestandsabgleich mit Ident (Lauf im Modul)

Stand 18.12.2026 · Grundlage: EduKSX-Architektur `docs/KONZEPT-BESTANDSABGLEICH.md` (BA1–BA16, beschlossen),
`spec/v2/account-status-request` und `spec/v2/account-status` (#258), Ident PR 100 (`POST /api/v1/accounts/status`,
Schalter `IDENT_ACCOUNTS_STATUS_ENABLED` ab Werk aus). Status je Punkt: Offen, In Arbeit, Im Test, Erledigt.

| Nr. | Punkt | Status |
| --- | --- | --- |
| P1 | Schnittstelle des Moduls `Federation\AccountReconciliation` (erweitert `AccountLifecycle`): `memberships(list<Konto-ID>)` → Organisationen je Konto, `hasLocalAssignment(Konto, Org)` (BA10), `suspend(Konto, ?Org)` und `release(Konto, ?Org)` für Schritt 1. Das Modul prüft dazu `IdentReconciliation::isSuspended()`; damit hebt `release` nie eine andere Sperre auf. | Im Test |
| P2 | Client `Events\IdentAccountStatusClient`: `POST {ident_url}/api/v1/accounts/status`, Dienst-Token (eigene Einstellung, sonst das des Sperrstands), Zeitlimit, ohne Weiterleitung; Anfrage und Antwort gegen `spec/v2` geprüft. Fehlertexte ohne Subjekt, ohne Antwortinhalt, ohne Token. | Im Test |
| P3 | Lauf `Events\IdentReconciliation::run()`: Paare aus `identity_links` (nur Aussteller Ident) × Zugehörigkeiten aus dem Modul; Blöcke zu 500; alle Antworten sammeln, dann prüfen: Schema, Aussteller, genau die gefragten Paare, eine Stand-Kennung für alle Blöcke, `unknown` je Konto einheitlich. Sonst ändert der Lauf nichts (BA12). Konten ohne Zugehörigkeit werden nicht angefragt. | Im Test |
| P4 | Stand-Kennung (BA15): wechselt sie, wendet der Lauf nichts an, hebt keine Sperre auf, setzt die Bestätigungen aller Vermerke neu (Zeitpunkt jetzt, neue Kennung) und schreibt `ident_reconciliation.state_changed` ins Sicherheitsprotokoll. | Im Test |
| P5 | Schritt 1 (BA6): Vermerk in `ident_reconciliation_marks` (Konto-ID, Organisation oder Null-UUID für das Konto, Status, Stand-Kennung, erster Lauf, Zeitpunkt). `unknown` → Konto gesperrt; `removed` und `unassigned` ohne lokale Zuweisung → Zugehörigkeit ruht. Meldet ein Lauf mit gleicher Stand-Kennung `active` (bzw. `unassigned` mit lokaler Zuweisung), hebt er nur diesen Vermerk auf. Schritt 1 gilt auch bei gehaltener Notbremse. | Im Test |
| P6 | Schritt 2 nach Bestätigung (Vermerk ≥ 24 h alt, gleiche Stand-Kennung, gleicher Status): derselbe Code wie die Ereignisse (`IdentAccountEvents`): Löschung samt `IdentityLinks::forgetAccount` und `SecurityLog::forget`, bzw. Entzug über `removeMembership` (K2, 30 Tage im Modul). Gleiche Ereignisnamen im Sicherheitsprotokoll, Angabe `origin: reconciliation`. | Im Test |
| P7 | Notbremse (BA7): zählt nur neue Abweichungen des Laufs; hält bei > 2 Paaren und > 1 % neu `unknown` oder > 5 Paaren und > 5 % neu `removed`/`unassigned`. Hält nur Schritt 2, bis der Betrieb freigibt oder verwirft (`eduksx:bestandsabgleich --freigeben|--verwerfen --person=<UUID> --grund=…`). Verwerfen lässt die Sperren bestehen, setzt die Bestätigung zurück, die Paare zählen im nächsten Lauf wieder neu (C3). Entscheid nennt den Lauf (`--lauf`, D2). Schwellen je Modul mit `--schwelle`, höchstens das Vierfache, mit Person und Grund im Sicherheitsprotokoll. | Im Test |
| P8 | Fristen (BA12, BA16): kein erfolgreicher Lauf seit 3 Tagen → Warnung der Systemprüfung und Kennzahl; seit 7 Tagen oder Notbremse seit 7 Tagen → Fehler der Systemprüfung und Protokollwarnung (Eskalation an die projektverantwortliche Person über den Betrieb). | Im Test |
| P9 | Zeitplan (BA4, BA13): alle 15 Minuten `eduksx:bestandsabgleich --falls-faellig`; fällig ab einer je Instanz festen, zufällig verteilten Zeit 01:00–05:00 (aus dem App-Schlüssel abgeleitet), sofern seit diesem Zeitpunkt kein erfolgreicher Lauf war (holt Verpasstes nach, wiederholt Fehlschläge stündlich). `eduksx.ident_reconciliation.hourly` = true für Instanzen ohne eingehende Verbindungen. | Im Test |
| P10 | Pflichtlauf nach dem Zurückspielen (§4.2): `BackupRestore::after()` setzt «Pflichtlauf offen» und versucht sofort einen Lauf (nach dem Löschregister). Bis ein Lauf Schritt 1 angewendet hat, verweigert `FederatedLogin` die Anmeldung über den Anbieter für Ident (`account_locked`); Notfallkonten und lokale Anmeldung bleiben. Die Tabellen des Abgleichs kommen nie aus der Sicherung (`BackupRestore::KEEP`). | Im Test |
| P11 | Sicherheitsprotokoll mit fester Feldliste: Ziel Konto- bzw. Organisations-ID, Ergebnis, Anbieter, `origin`, Status; nie das Subjekt. Je Lauf ein Eintrag `ident_reconciliation.completed` mit Zahlen. Anwendungsprotokoll nur Art und Zahlen. | Im Test |
| P12 | Kennzahlen für `/metrics` ohne Personendaten: letzter erfolgreicher Lauf, offene Vermerke je Status, offene Bestätigungen, «angehalten seit». | Im Test |
| P13 | Systemprüfung: Ident-Anmeldung an, aber Abgleich nicht eingerichtet (Schnittstelle, Adresse, Token, Tabelle) → Fehler; Fristen aus P8; Pflichtlauf offen → Fehler. | Im Test |
| P14 | Anmeldung gesperrter Konten: `FederatedLogin` verweigert Konten mit Vermerk `unknown`. | Im Test |
| P15 | Tests nur mit erfundenen Kennungen: je Status, beide Schritte, Notbremse mit Freigabe und Verwerfen, Wechsel der Stand-Kennung, ungültige Antwort, Ident nicht erreichbar, Pflichtlauf, Aufheben nur des eigenen Vermerks, kein Subjekt in Protokoll, Fehlertexten und Kennzahlen. | Im Test |
| P16 | Doku: README, CHANGELOG, `docs/DATENSCHUTZ.md` (Abschnitt Bestandsabgleich: Daten, Fristen, Empfänger), Übergabe. | Im Test |

Nicht Teil: Ident-Seite (Ident #91/#92/#84), Proxy-Vorgaben (Operation #212), KONZEPT-ROLLEN (keine Änderung nötig).

Offen (Konzept §4.4, ZU PRÜFEN): Stabilität der Subjekte in Zitadel (D7). Schutz bis dahin: zwei Schritte und
Notbremse; ein Massenwechsel von Subjekten löst die Notbremse aus.

Umsetzung: EduKSX-Core PR 337. privacy-reviewer Plan C1–C11, Code D1–D5 (eingearbeitet); reviewer R1–R11 (eingearbeitet).
Doku statt `docs/DATENSCHUTZ.md` (gibt es im Core nicht): `docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` O18, O19, O26 (vorher O20).

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-310.md (Core #310, Bestandsabgleich mit Ident)

Stand: origin/main EduKSX-Core. Nur gelesen.

**Einstufung: Plan** (Umsetzungsplan; Konzept liegt in Architektur `docs/KONZEPT-BESTANDSABGLEICH.md`, BA1–BA16).

Issue Core #310: closed. Umsetzung PR #337 (gemergt 18.12.2026 14:31). Ident-Seite: Ident PR #100 gemergt (13:09); Ident-Issue #92 noch «open».

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| P1 | `Federation\AccountReconciliation` | 🟢 Erledigt | `src/Federation/AccountReconciliation.php` (memberships, hasLocalAssignment, suspend, release) |
| P2 | `IdentAccountStatusClient` | 🟢 Erledigt | `src/Events/IdentAccountStatusClient.php`, Schemas `resources/spec/v2/account-status*` |
| P3 | Lauf `IdentReconciliation::run()` | 🟢 Erledigt | `src/Events/IdentReconciliation.php` Z. 240 |
| P4 | Stand-Kennung | 🟢 Erledigt | Z. 316–321 (`state_changed`) |
| P5 | Schritt 1, Vermerke | 🟢 Erledigt | Migration `create_ident_reconciliation_tables`, `IdentReconciliation` |
| P6 | Schritt 2 mit Bestätigung | 🟢 Erledigt | Z. 489 (`origin: reconciliation`), `IdentAccountEvents` |
| P7 | Notbremse, Freigabe, Schwellen | 🟢 Erledigt | `DEFAULT_THRESHOLDS` Z. 63, `release()` Z. 656, `IdentReconciliationCommand` |
| P8 | Fristen 3/7 Tage | 🟢 Erledigt | `WARN_DAYS`=3, `ESCALATE_DAYS`=7 (Z. 69–71, 871) |
| P9 | Zeitplan, `hourly` | 🟢 Erledigt | `CoreServiceProvider` Z. 200, `config/eduksx.php` Z. 111 |
| P10 | Pflichtlauf nach Zurückspielen | 🟢 Erledigt | `CoreServiceProvider` Z. 266 (`BackupRestore::after`), `FederatedLogin` (`account_locked`) |
| P11 | Sicherheitsprotokoll, feste Felder | 🟢 Erledigt | `ident_reconciliation.completed` Z. 642 |
| P12 | Kennzahlen | 🟢 Erledigt | `CoreServiceProvider` Z. 267–268 (Metrics::gauge) |
| P13 | Systemprüfung | 🟢 Erledigt | `src/System/SystemChecks.php` Z. 123 |
| P14 | Anmeldung gesperrter Konten | 🟢 Erledigt | `FederatedLogin::reconciliationBlocks()` |
| P15 | Tests mit erfundenen Kennungen | 🟢 Erledigt | `tests/Feature/Events/IdentReconciliationTest.php` (756 Zeilen) |
| P16 | Doku | 🟢 Erledigt | README, CHANGELOG, `DATENSCHUTZ-FOLGENABSCHAETZUNG.md` O18, O19, O26 (vorher O20), PROJEKTSTAND/UEBERGABE |

Zähler: Erledigt 16, Im Test 0, In Arbeit 0, Offen 0.

## Offen oder unklar
- D7 (Stabilität der Subjekte in Zitadel): Konzept ZU PRÜFEN; Löschung bei `unknown` ab Werk ausgeschaltet (PROJEKTSTAND).
- Ident-Issue #92 (Endpunkt) steht trotz gemergtem PR #100 noch auf «open»; in Architektur `KONZEPT-BESTANDSABGLEICH` Z. 259 steht Core #310 noch auf «Offen» (Doku veraltet).
- Schalter `IDENT_ACCOUNTS_STATUS_ENABLED` und der Abgleich sind ab Werk aus: Wirksamkeit in der Praxis noch nicht belegt (Abnahme im Test offen).
