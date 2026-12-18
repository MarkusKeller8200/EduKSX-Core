<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #189 – Moduswechsel `auth.mode` (KONZEPT-ANMELDUNG §2, AN2, AN5)

Rahmen: Core führt keine Konten (Entscheid D, `Federation\AccountResolver` im Modul). Masken des lokalen Logins liegen im Modul.
Bereich `src/Federation` (Schicht dienste), alles `@experimental`. Nicht in `src/Access`.

## 1. Zustand und Speicher
- Neue Hilfstabelle `auth_mode_changes` (nur anhängen, TableKind::Helper, Tag `eduksx-federation-migrations`):
  id (uuid), mode (`local|federated|mixed`, CHECK), changed_at, account_id (interne Konto-ID, 64, keine E-Mail),
  provider (Schlüssel des Anbieters bei federated/mixed, sonst null), reason (kurz, fester Code: `probe`, `step_up`, `command`).
- `AuthMode::current()`: letzte Zeile, ohne Zeile `local`. Kein Eintrag in den allgemeinen Einstellungen: so lässt sich der
  Modus nicht über die Einstellungsmaske ohne Probeanmeldung setzen. `federated_since` = changed_at des letzten Wechsels
  weg von `local` (für die Übergangsfrist).
- Aufbewahrung: Zeilen sind Nachweis der Konfiguration; je Wechsel eine Zeile, Personenbezug nur interne Konto-ID.
  Vorschlag: Zeilen älter als 1 Jahr löschen, die jeweils letzte bleibt (gleiche Frist wie Sicherheitsprotokoll, DB-E15).

## 2. Umschalten auf `federated` (oder `mixed`)
- `AuthMode::switchTo(Request, 'federated', Authenticatable $admin)` verlangt die **Probeanmeldung** in derselben Sitzung:
  - Sitzung hat `Federation::SESSION_PROVIDER` (gesetzt von `FederatedLogin::login`) und eine Zeitmarke ≤ 10 Minuten
    (neu: `Federation::SESSION_AT`),
  - das angemeldete Konto ist über `identity_links` verknüpft (beim Anbieter dieser Sitzung),
  - `AccountResolver::isPrivileged($admin)` und nicht `isLocked`,
  - der Anbieter ist konfiguriert und `Jwks::usable()`.
  Sonst `AuthModeRefused` mit festem Grund (`probe_missing`, `not_privileged`, `provider_unknown`); kein Wechsel.
- `mixed` nur, wenn das Modul es erlaubt (`config eduksx.federation.mixed_allowed`, Standard false; Konzept: nur Module mit
  öffentlicher Selbstregistrierung).

## 3. Zurück auf `local`
- `AuthMode::switchTo(Request, 'local', $admin)`: frischer zweiter Faktor (`StepUp::isFresh`) und `isPrivileged`; kein
  Anbieter nötig (Ausfall).
- Befehl `eduksx:anmeldemodus {modus} --konto=<id>` auf dem Server für den Notfall (ohne Probeanmeldung nur Richtung `local`).

## 4. Lokales Login sperren
- `AuthMode::allowsLocal(Authenticatable $account): bool` – das Modul ruft das in seinem lokalen Login **vor** der
  Passwortprüfung auf (Antwort gleich wie falsches Passwort, keine Kontoauskunft):
  - `local`: true,
  - `federated`: nur Notfallkonten (`AccountResolver::isEmergency`, neue Methode),
  - `mixed`: Notfallkonten und Konten, die das Modul als selbstregistriert meldet (`AccountResolver::isExternal`, neu).
- Notfallkonten: Core prüft, dass höchstens zwei Konten als Notfallkonto gelten? Nicht möglich ohne Kontoliste. Das Modul
  meldet sie; Core protokolliert jede Anmeldung eines Notfallkontos als `breakglass.login` und löst das Ereignis
  `BreakGlassLogin` (für die Meldung an die Verantwortlichen im Modul) aus: `AuthMode::localLoginSucceeded($request, $account)`.
  Notfallkonten müssen Passkey oder TOTP nutzen: das Modul verlangt es; Core prüft `verifySecondFactor` nicht selbst.
- Die einmalige Bestätigung beim Verknüpfen (Etappe 4, Passwort im Formular `/anmelden/extern/verknuepfen`) bleibt im Modus
  `federated` erlaubt: sie ist der Weg zur Verknüpfung und setzt eine gültige Anmeldung beim Anbieter voraus.
- Ohne Aufruf durch das Modul gibt es keine Sperre: README sagt das klar; `eduksx:anmeldung-pruefen` meldet den Modus.

## 5. Übergangsfrist (AN5, `auth.federation_grace_days`, vorhanden, 1–30, Standard 30)
- `AuthMode::graceEndsAt()`, `AuthMode::inGrace()`.
- Befehl `eduksx:anmeldung-uebergang`: zeigt Modus, Ende der Frist, Zahl nicht verknüpfter Konten. Dafür
  `AccountResolver::activeAccountIds(): iterable<string>` (neu; nur IDs). Anzeige: nur Anzahl und interne IDs, keine
  Namen/E-Mails. Mit `--deaktivieren` nach Fristende: ruft `AccountResolver::deactivate($id)` (neu) für nicht verknüpfte
  normale Konten (nicht Notfallkonten), protokolliert je Konto `account.deactivated` (nur ID, Grund `federation_grace`) und
  einmal `auth.grace_ended` mit der Anzahl. Nicht automatisch im Zeitplan (Entscheid offen: Kachel).

## 6. Protokoll
- `auth.mode_changed` (from, to, provider, reason) im Sicherheitsprotokoll, Akteur = internes Konto.
- `auth.mode_refused` (Grund) bei abgewiesenem Wechsel.
- `breakglass.login`, `auth.grace_ended`, `account.deactivated` wie oben. Nie Tokens, `subject`, E-Mail.

## 7. Tests (erfundene Daten, P9)
Umschalten ohne Probeanmeldung scheitert; mit Probeanmeldung, aber ohne Adminrecht scheitert; abgelaufene Probe (> 10 Min)
scheitert; nach dem Umschalten `allowsLocal` false für normale Konten, true für Notfallkonto (auch wenn der Anbieter nicht
erreichbar ist); Zurückschalten mit frischem zweitem Faktor; ohne Step-up abgewiesen; Protokolleinträge ohne Personendaten;
Übergangsfrist und `--deaktivieren` lassen Notfallkonten und verknüpfte Konten in Ruhe.

## Auflagen privacy-reviewer (18.12.2026, «unbedenklich mit Auflagen») – in den Plan zu übernehmen
1. Probe an Konto binden (Anbieter + Konto-ID + Zeit in der Sitzung, einmalig, beim Abmelden verwerfen).
2. Auch Richtung federated/mixed: StepUp::isFresh.
3. emergencyAccountsReady() vor dem Umschalten (Grund emergency_missing); Notfallkonto braucht zweiten Faktor; localLoginSucceeded erst nach 2. Faktor.
4. mixed: isExternal + isPrivileged (ohne Notfall) → kein lokales Login.
5. Bestehende lokale Sitzungen / Remember-Tokens / Passwort-Reset → Hook revokeLocalSessions() + README + Test.
6. Gleiche Antwort und Zeit (Dummy-Hash), keine eigene Meldung/Ratenbegrenzung.
7. Deaktivierung: isExternal und gesperrte ausnehmen, Probelauf als Standard, Benachrichtigung Admin (Ereignis).
8. auth_mode_changes ohne account_id (Akteur nur im Sicherheitsprotokoll).
9. Bereinigung behält Zeilen seit letztem Wechsel weg von local; Lesefehler wirft, fehlende Zeile = local.
10. Notfallbefehl: --konto gegen find(); Akteur Konsole, Grund command.
11. Neue Ereignisse in feste Liste (LocalLogin-Kommentar); Gründe fest; BreakGlassLogin nur interne ID.
12. Übergangsbefehl: nur Anzahl, IDs nur mit Option.
Kacheln (b): Notfallkonten fehlen; Sitzungen beim Umschalten; Deaktivierung Hand/Zeitplan; Information Betroffene; Aufbewahrung. Offen ohne Kachel: Umgang mit deaktivierten Konten (Löschkonzept Modul).
- Entscheid Kachel 18.12.2026: Notfallkonto fehlt → hart abweisen (mind. eines mit zweitem Faktor).
- Entscheid Kachel 18.12.2026: Sitzungen beim Umschalten → sofort beenden (normale Konten inkl. Angemeldet bleiben; Notfallkonten und Admin-Sitzung bleiben).
- Entscheid Kachel 18.12.2026: Deaktivierung → von Hand per Befehl (Probelauf, dann Bestätigung, Admin benachrichtigt).
- Entscheid Kachel 18.12.2026: Information → Core löst Ereignis beim Umschalten und 7 Tage vor Fristende aus, Modul meldet; Rechtsgrundlage Schule ZU PRÜFEN.
- Entscheid Kachel 18.12.2026: Aufbewahrung auth_mode_changes → 1 Jahr, Zeilen seit letztem Wechsel weg von local bleiben; keine Konto-ID.

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-189-entwurf (Core #189 – Moduswechsel `auth.mode`)

Stand der Prüfung: 18.12.2026, gegen `origin/main`. Issue Core #189: **geschlossen** (18.12.2026), umgesetzt mit **PR 240** (gemergt).

**Einstufung: Plan** (Entwurf mit Auflagen und Entscheiden). Im Repo als Doku: Core `docs/PLAN-OIDC-CLIENT-2026-12.md` §8 «Moduswechsel (#189)», `CHANGELOG.md` («Anmeldung, Moduswechsel (#189)»); Architektur `KONZEPT-ANMELDUNG.md` §2, AN2, AN5. Kein eigenes `docs/PLAN-189`.

| Nr | Punkt (Stichwort) | Status heute | Beleg |
| --- | --- | --- | --- |
| §1 | Tabelle `auth_mode_changes`, `AuthMode::current()` | 🟢 Erledigt | PR 240; `database/migrations/federation/…create_auth_mode_changes_table.php` |
| §2 | Umschalten mit Probeanmeldung (`probe_missing` usw.) | 🟢 Erledigt | `src/Federation/AuthMode.php`, `AuthModeRefused.php` |
| §2 | `mixed` nur mit `mixed_allowed` | 🟢 Erledigt | `AuthMode.php` |
| §3 | Zurück auf `local` mit frischem 2. Faktor; Notfallbefehl | 🟢 Erledigt | `AuthMode.php:135`, `src/Console/AuthModeCommand.php` (`eduksx:anmeldemodus`) |
| §4 | `allowsLocal`, `isEmergency`, `isExternal`, `localLoginSucceeded`, `BreakGlassLogin` | 🟢 Erledigt | `AuthMode.php`, `ModeAccounts.php`, `Events/BreakGlassLogin.php` |
| §5 | Übergangsfrist, `graceEndsAt`, `activeAccountIds`, `--deaktivieren` | 🟢 Erledigt | Abweichung: im Befehl `eduksx:anmeldemodus` (`--deaktivieren`, `--bestaetigt`, `--erinnern`, `--prune`), nicht als eigener Befehl `eduksx:anmeldung-uebergang` |
| §6 | Protokoll `auth.mode_changed`, `auth.mode_refused`, `auth.grace_ended` | 🟢 Erledigt | `AuthMode.php:146`, `Auth/LocalLogin.php` |
| §7 | Tests | 🟢 Erledigt | PR 240 (Einzelfälle nicht geprüft) |
| A1 | Probe an Konto binden | 🟢 Erledigt | Stichprobe `AuthMode.php` |
| A2 | Step-up auch Richtung federated | 🟢 Erledigt | `AuthMode.php:135` |
| A3 | `emergency_missing` vor Umschalten | 🟢 Erledigt | `AuthModeRefused.php` |
| A4–A7 | mixed, Sessions (`revokeLocalSessions`), Gleichheit, Deaktivierung mit Probelauf | 🟢 Erledigt | `AuthMode.php`, `ModeAccounts.php`, `AuthModeCommand.php` |
| A8 | `auth_mode_changes` ohne `account_id` | 🟢 Erledigt | Migration (kein `account_id`-Feld) |
| A9 | Bereinigung (`prune`), 1 Jahr | 🟢 Erledigt | `AuthMode::prune`, Zeitplan in `CoreServiceProvider.php:204` |
| A10–A12 | Notfallbefehl, feste Ereignisliste, nur Anzahl | 🟢 Erledigt | Stichprobe |
| Kachel | 5 Entscheide (hart abweisen, Sitzungen beenden, Hand, Information 7 Tage, 1 Jahr) | 🟢 Erledigt | `FederationGraceEnding` («7 Tagen»), `--deaktivieren`/`--bestaetigt` |

## Offen oder unklar
- Offen laut Plan ohne Kachel: Umgang mit deaktivierten Konten (Löschkonzept im Modul); Rechtsgrundlage Information Betroffene (ZU PRÜFEN, Markus).
- Plan nennt Befehl `eduksx:anmeldung-uebergang`; umgesetzt als Optionen von `eduksx:anmeldemodus` (Doku-Abgleich prüfen).
- A4–A12 nur stichprobenartig, nicht Test für Test.
