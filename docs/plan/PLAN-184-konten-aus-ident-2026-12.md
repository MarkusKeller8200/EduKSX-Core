<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #184 – Konten aus Ident: Anlage, Abgleich, Sperre, Löschung

**Stand:** 18.12.2026, Plan geprüft durch den `privacy-reviewer` (18.12.2026): «unbedenklich mit Auflagen» Q1–Q8, siehe §5. Grundlage: EduKSX-Architektur
`docs/PLAN-S3-S6-S7-2026-12.md` §1 (Fälle F1–F11, Auflagen D1–D7), Core `docs/PLAN-OIDC-CLIENT-2026-12.md`
(Entscheid D: Core führt keine Konten; Auflagen P1–P7), Core `docs/KONZEPT-ROLLEN.md` (Sperrstand, R18, E57; wird
hier nicht geändert). **Status je Punkt:** Offen, In Arbeit, Im Test, 🟢 Erledigt.

## 1. Ausgangslage (geprüft)

| Nr. | Befund | Status |
| --- | --- | --- |
| A1 | Ereignisempfang S4 besteht: `POST api/v1/platform-events` (`ReceivePlatformEvent`), Signatur, Schema, Absenderliste, Idempotenz (`received_events`), Laravel-Event `eduksx:<art>` in derselben Transaktion (Fehler → 500 → Ident stellt erneut zu). **Kein eigenes Issue nötig.** | 🟢 Erledigt |
| A2 | Ident sendet: `ident.user.disabled`, `ident.user.updated`, `ident.user.deleted` (Daten: `user_id`, `subject`), `ident.membership.added/removed` (`organization_id`, `user_id`, `role`), `ident.role.changed`, `ident.organization.deleted`, `ident.access.changed` (v2, Sperrstand) | 🟢 Erledigt |
| A3 | Anlage beim ersten Login (F1) besteht im Grundsatz: `AccountResolver::provision()` legt nur mit Zuweisung an, sonst kein Datensatz (D2) | 🟢 Erledigt |
| A4 | Rechte und Sperrstand (F3, Teil von F4) regelt der Rollenbaustein `src/Access` (`ident.access.changed`, Abgleich ≤ 1 Minute, E57). #184 fasst ihn nicht an | 🟢 Erledigt |
| A5 | Was fehlt: Konto im **Modul** sperren, Sitzungen beenden, Konto löschen, Zugehörigkeit oder Organisation entfernen, Profilabgleich. Core hat dafür keine Schnittstelle zum Modul | Offen |
| A6 | Ereignisse tragen `subject` (Zitadel) und `user_id` (Ident), nicht den Aussteller. `identity_links` ist nach Aussteller und Subjekt verknüpft → Core braucht den Aussteller des Ident-Anbieters aus der Konfiguration | Offen |

## 2. Lösung

Core bleibt ohne Konten. Neue, **optionale** Schnittstelle `Federation\AccountLifecycle` (Ergänzung zum
`AccountResolver`, wie `ModeAccounts`). Nur ein Resolver, der sie umsetzt, erhält die Ereignisse; sonst hängt sich Core
nicht an (keine Änderung für bestehende Module).

```php
interface AccountLifecycle {
    public function lock(string $accountId): void;                       // F4: sperren, Sitzungen und «Angemeldet bleiben» sofort beenden
    public function removeMembership(string $accountId, string $organizationId): void; // F5, F9
    public function removeOrganization(string $organizationId): void;     // F10
    public function delete(string $accountId): void;                      // F6: nach Löschkonzept, inkl. Sicherungen, Exporte, Zwischenspeicher (D3)
    public function syncProfile(Authenticatable $account, array $profile): void; // F2: nur freigegebene Felder
}
```

| Nr. | Fall | Umsetzung im Core | Etappe | Status |
| --- | --- | --- | --- | --- |
| U1 | Zuordnung Ereignis → Konto (A6) | `IdentityLinks::accountForSubject(issuer, subject)`; Aussteller aus dem Anbieter, den `eduksx.federation.ident_provider` nennt (Schlüssel eines konfigurierten Anbieters; die eigene Art `ident` folgt erst mit #221). Ohne Einstellung hängt sich Core nicht an. Unbekanntes Subjekt: keine Wirkung, Protokoll nur `type` und Anzahl, nie das Subjekt (D4) | 1 | Offen |
| U2 | F1 Erste Anmeldung | bleibt wie heute (`provision`). Ergänzung: `Identity::$organizationId` aus `eduksx_roles.organization_id`, nur wenn `eduksx_roles.modules` einen Eintrag für dieses Modul hat (= Zuweisung, D2). Keine Rollen, keine Namen in `Identity`; Rollen bleiben beim Rollenbaustein. Nur beim Anbieter aus U1 ausgewertet | 2 | Offen |
| U3 | F2 Erneute Anmeldung | Liste `eduksx.federation.profile_claims` (Standard leer; erlaubt nur `email`, `given_name`, `family_name`, `name`, `locale`). Core reicht nur diese Claims einmalig an `syncProfile` weiter und speichert sie nie (P2 eng ausgelegt, D1). Ohne Liste kein Abgleich | 2 | Offen |
| U4 | F4 Sperre `ident.user.disabled` | `lock(accountId)`; Sicherheitsprotokoll `account.locked_by_ident` mit Konto-ID (UUID), ohne Subjekt | 1 | Offen |
| U5 | F6 Löschung `ident.user.deleted` | `delete(accountId)`, danach `IdentityLinks::forgetAccount` (P5) und Eintrag `account.deleted_by_ident` (pseudonyme Konto-ID, Zeitpunkt, Ergebnis; Frist des Sicherheitsprotokolls, D3). Wirft das Modul, 500 → Ident wiederholt | 1 | Offen |
| U6 | F5/F9 `ident.membership.removed` | `removeMembership(accountId, organizationId)`; was das Modul danach tut (Sperre bis Löschfrist), legt Entscheid K2 fest | 1 | Offen |
| U7 | F10 `ident.organization.deleted` | `removeOrganization(organizationId)`; bestehende Listener (Sperrstand, Zugang ohne Konto) bleiben | 1 | Offen |
| U8 | F7 Verpasstes Ereignis | Sperren: Abgleich des Rollenbausteins (A4). Löschung und Entzug: siehe K3 | – | Offen |
| U9 | Testhilfe | Beispiel-Umsetzung im Testmodul, Tests mit `SendsPlatformEvents` (je Fall, unbekanntes Subjekt, Wiederholung, Fehler im Modul → 500) | 1–2 | Offen |
| U10 | Doku | `docs/PLAN-OIDC-CLIENT-2026-12.md` um §«Konten aus Ident», PROJEKTSTAND, CHANGELOG; Architektur `PLAN-S3-S6-S7` Status F1–F10 per PR | 3 | Offen |

**Nicht Teil von #184:** Back-Channel-Logout (F4, braucht Ident), F8 (SCIM), F11 (Selbst-Hosting ohne eingehende
Verbindungen), Rückkehr nach Sperre und weitere Fälle aus D7. `ident.user.updated` entsperrt **nicht** automatisch
(Rückkehr nach Sperre ist nach D7 nicht geplant).

## 3. Offene Entscheide (Kacheln)

| Nr. | Frage | Empfehlung | Status |
| --- | --- | --- | --- |
| K1 | F6: Meldet das Modul Ident die Löschung zurück? | Nein. Nachweis nur im Sicherheitsprotokoll des Moduls (D3); Rückmeldung später über Architektur, falls nötig | 🟢 Erledigt (Kachel 18.12.2026) |
| K2 | F5: Was geschieht nach Entzug der Zugehörigkeit? | Zugehörigkeit sofort entfernen; hat das Konto keine Zugehörigkeit mehr, bleibt es gesperrt bis zur Löschfrist des Moduls (Vorschlag aus PLAN-S3) | 🟢 Erledigt (Kachel 18.12.2026) |
| K3 | F7: Bestandsabgleich für Löschung und Entzug | Eigenes Issue mit `triage` in EduKSX-Architektur (Schnittstelle in Ident, Takt); #184 baut ihn nicht | 🟢 Erledigt (Kachel 18.12.2026) |
| K4 | F2: Profilabgleich | Freigabeliste je Modul, Standard leer (U3), mit Q2 | 🟢 Erledigt (Kachel 18.12.2026) |
| K5 | `ident.membership.*` und `ident.role.changed` tragen nur `user_id`, kein `subject` (Q1): wie zuordnen? | Ident ergänzt `subject` in diesen Ereignissen (Issue in Ident, Schema über Architektur); bis dahin baut #184 U6 nicht | 🟢 Erledigt (Kachel 18.12.2026) |
| K6 | Wie lange bleibt ein gesperrtes Konto (nach Sperre oder letztem Entzug) im Modul? | Frist legt das Löschkonzept des Moduls fest; Core verlangt sie im Docblock und in der Modulvorlage `DATENSCHUTZ.md` (Frist selbst: Entscheid je Modul durch Markus) | 🟢 Erledigt (Kachel 18.12.2026) |
| K7 | Endgültig nicht zugestellte Lösch- und Entzugsereignisse (Ident-Zustand `FAILED`) | Ident meldet sie dem Betrieb ohne Personendaten (Issue in Ident, `triage`); Lücke OFFEN in `docs/DATENSCHUTZ.md` bis zum Bestandsabgleich (K3) | 🟢 Erledigt (Kachel 18.12.2026) |

Alle ändern oder schliessen Punkte im Architektur-Plan: Nach dem Entscheid trägt ein Architektur-PR sie in
`PLAN-S3-S6-S7-2026-12.md` nach (U10).

## 4. Etappen

1. U1, U4, U5, U7, U9 (Ereignisse → Modul) – ein PR. U6 erst nach K5.
2. U2, U3 (Anmeldung) – ein PR, berührt `IdTokenVerifier` und `Identity`.
3. U10 Doku und Architektur-PR.

`src/Access` und `docs/KONZEPT-ROLLEN.md` bleiben unberührt.

## 5. Auflagen privacy-reviewer (18.12.2026)

| Nr. | Auflage | Punkt | Status |
| --- | --- | --- | --- |
| Q1 | Membership-Ereignisse ohne `subject` nicht zuordenbar; keine Ident-`user_id` in `identity_links` ohne eigenen Entscheid (P1) | U6, K5 | Offen |
| Q2 | Profilclaims nicht in `Identity` (landet sonst in der Sitzung), eigener Parameter mit `#[\SensitiveParameter]`; nie in Protokollen, Ausnahmen, Audit; Scopes `profile`/`email` nur bei Bedarf, unpassende Einstellung → Start scheitert; fehlender Claim als `null`; Modul begründet jedes Feld in `DATENSCHUTZ.md`; `name`/`locale` nur mit eigenem Zweck. Ausnahme «Sitzung» nur für die Bezeichnung beim Verknüpfen (#455, Plan OIDC AM18) | U3 | Offen |
| Q3 | Modul-Methoden idempotent (Pflicht im Docblock, Test); bei 500 kein Subjekt, keine Konto-ID, kein Ausnahmetext im Log, nur `type` und Code | U4–U7 | Offen |
| Q4 | `account.deleted_by_ident` mit fester Feldliste (Konto-ID, Ergebnis-Code) in fester Ereignisliste; unbekanntes Subjekt ohne Konto-Eintrag; Hinweis: Konto-ID bleibt als `actor_id` in älteren Protokollzeilen bis zur Frist des Sicherheitsprotokolls | U5 | Offen |
| Q5 | Entzug der letzten Zugehörigkeit und `removeOrganization` beenden Sitzungen und «Angemeldet bleiben» sofort; bei F9 mindestens die Sitzung der entzogenen Organisation | U6, U7 | Offen |
| Q6 | Verschiebung von K3 nur mit K7 und Lücke OFFEN in `docs/DATENSCHUTZ.md` | U8 | Offen |
| Q7 | `organizationId` nur im Speicher, nie in der Sitzung | U2 | Offen |
| Q8 | Tests nur mit erfundenen Subjekten und IDs | U9 | Offen |

Offen für Markus (nicht geprüft): Rechtsgrundlage je Modul (§ 8 IDG), Fristen Sicherheitsprotokoll und gesperrte
Konten, DSFA-Pflicht (§ 10), Verträge Ident/Zitadel (P6), Löschkonzepte der Module inkl. Sicherungen, F11. K1 heisst
auch: Löschbegehren über alle Module ist zentral nicht nachweisbar (D7, OFFEN).

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-184 (Core #184 – Konten aus Ident)

Stand der Prüfung: 18.12.2026, gegen `origin/main` (Core 80f998a, Architektur 0eca0bc, Ident a2f5761). Stichprobenartig.
Issue Core #184: **geschlossen** (18.12.2026).

**Einstufung: Mischform.** Umsetzungsplan mit Etappen (U1–U10), dazu Entscheide (K1–K7) und Auflagen (Q1–Q8). Inhalt steht bereits als Konzept/Doku im Repo: Core `docs/PLAN-OIDC-CLIENT-2026-12.md` §9 «Konten aus Ident (#184)», `CHANGELOG.md`; Architektur `docs/PLAN-S3-S6-S7-2026-12.md`.

| Nr | Punkt (Stichwort) | Status heute | Beleg |
| --- | --- | --- | --- |
| A1 | Ereignisempfang S4 (`platform-events`) | 🟢 Erledigt | bestand schon; `src/Events/` |
| A2 | Ident sendet user/membership/role/org-Ereignisse | 🟢 Erledigt | Ident `main`, PR 73 |
| A3 | Anlage beim ersten Login (`provision`) | 🟢 Erledigt | PR 290 (Etappe 2) |
| A4 | Rechte/Sperrstand im Rollenbaustein | 🟢 Erledigt | `src/Access`, unverändert |
| A5 | Schnittstelle zum Modul (Sperre, Löschung, Zugehörigkeit) | 🟢 Erledigt | `src/Federation/AccountLifecycle.php`, PR 283 |
| A6 | Aussteller des Ident-Anbieters aus Konfiguration | 🟢 Erledigt | `eduksx.federation.ident_provider` in `config/eduksx.php`, PR 283 |
| U1 | Zuordnung Ereignis → Konto | 🟢 Erledigt | PR 283 (`IdentityLinks`, `IdentAccountEvents`) |
| U2 | F1 `organizationId` in `Identity` | 🟢 Erledigt | PR 290; `src/Federation/Identity.php` |
| U3 | F2 Profilabgleich (`profile_claims`, `syncProfile`) | 🟢 Erledigt | PR 290; `ProfileClaims.php`, `ProfileSync.php` mit `#[\SensitiveParameter]` |
| U4 | F4 Sperre `lock` + `account.locked_by_ident` | 🟢 Erledigt | PR 283; `IdentAccountEvents.php:102` |
| U5 | F6 Löschung + `account.deleted_by_ident` | 🟢 Erledigt | PR 283; `IdentAccountEvents.php:125` |
| U6 | F5/F9 Entzug Zugehörigkeit | 🟢 Erledigt | PR 323 (#302), PR 311 (Schemas mit `subject`) |
| U7 | F10 `removeOrganization` | 🟢 Erledigt | PR 283; `IdentAccountEvents.php:171` |
| U8 | F7 Bestandsabgleich verpasste Ereignisse | 🟢 Erledigt | Core PR 337 (#310), Ident PR 100 (#92), Architektur PR 259/260 |
| U9 | Testhilfe und Tests | 🟢 Erledigt | `tests/Feature/Federation/IdentAccountEventsTest.php`, `IdentReconciliationTest.php` |
| U10 | Doku + Architektur-PR (F1–F10 Status) | Offen | Core-Teil erledigt (PLAN-OIDC §9, CHANGELOG); Architektur `PLAN-S3-S6-S7` F1–F10 stehen noch auf «Offen» |
| K1–K4, K6 | Entscheide (Rückmeldung, Entzug, Abgleich, Profil, Frist) | 🟢 Erledigt | Kachel 18.12.; umgesetzt in PR 283/290/323/337 |
| K5 | `subject` in Membership-Ereignissen | 🟢 Erledigt | Architektur PR 257, Core PR 311; Ident-Seite siehe unten |
| K7 | Nicht zugestellte Ereignisse melden | 🟢 Erledigt | Ident #88 geschlossen (PR 90); Lücke in `PLAN-OIDC` §9 (S5) vermerkt |
| Q1 | Membership nur mit `subject` zuordnen | 🟢 Erledigt | PR 323, 311 |
| Q2 | Profilclaims nicht in `Identity`, `SensitiveParameter` | 🟢 Erledigt | `ProfileSync.php:25` |
| Q3 | Idempotenz, kein Subjekt im Log bei 500 | 🟢 Erledigt | Docblock `AccountLifecycle.php:13` (Test nicht einzeln geprüft) |
| Q4 | feste Feldliste `account.deleted_by_ident` | 🟢 Erledigt | `FederationAudit.php:30` |
| Q5 | Sitzungen beenden bei Entzug/Org-Löschung | 🟢 Erledigt | PR 283/323 (nur Stichprobe) |
| Q6 | K3 nur mit K7 und Lücke OFFEN | 🟢 Erledigt | `PLAN-OIDC` §9 S5 |
| Q7 | `organizationId` nur im Speicher | 🟢 Erledigt | `Identity.php:16` |
| Q8 | Tests mit erfundenen Daten | 🟢 Erledigt | Stichprobe |

## Offen oder unklar
- U10: Architektur-PR, der `PLAN-S3-S6-S7-2026-12.md` F1–F10 (und Fristen) auf «Erledigt» nachführt, fehlt (kein PR/Branch gefunden).
- Ident #87 (subject in Zugehörigkeits-Ereignissen) ist noch **offen**, Ident-PR 89 offen (nicht gemergt). Bis dahin liefert Ident das `subject` nicht; Core-Seite (U6) ist fertig, Ende-zu-Ende wirkt erst danach.
- Q3/Q5/Q8 nur stichprobenartig, nicht test-für-test geprüft.
- Rechtsgrundlage, Fristen, DSFA, Löschkonzepte der Module: bei Markus (im Plan als «nicht geprüft»).
