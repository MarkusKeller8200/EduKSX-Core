# Plan Core #402 – Faktor von Ident über `amr` erkennen

Stand 22.12.2026, Basis main 51cee29. Freigabe: Kacheln vom 22.12.2026 («Weg A», «Alle drei freigeben»).
Massgebend: KONZEPT-ANMELDUNG §3d PP8 und PP-O6, §4 «Belege je Anbieterart» (EduKSX-Architektur, PR 308).

## Befund

| Punkt | Befund |
| --- | --- |
| Heute | Der Core erkennt den zweiten Faktor von Ident an `acr` = `mfa`. Zitadel v4.22.1 liefert kein `acr` und wertet `acr_values` nicht aus. Gegen den echten Anmeldedienst wäre der Faktor nie belegt: Rechte mit zweitem Faktor blieben gesperrt (sicherer Zustand, aber unbrauchbar) |
| Beleg | `amr` im ID-Token. Beim Erneuern mit dem Refresh-Token stellt Zitadel `amr` und `auth_time` der ursprünglichen Anmeldung wieder aus (Quelltext `internal/command/oidc_session.go`, `internal/api/oidc/token.go`); nicht erprobt |
| Datenschutz | `amr` nennt die Mittel der Anmeldung (`pwd`, `otp`, `user`). Der Claim-Zustand (#221) darf davon nur das Ergebnis behalten (FA3) |

## Umsetzung

| Nr. | Inhalt | Status |
| --- | --- | --- |
| T1 | `ProviderFactor::proven()`: Ident wie Entra und allgemeines OIDC, `amr` enthält `mfa`; `acr` zählt bei keinem Anbieter | Im Test |
| T2 | `ProviderFactor::passkey()`: Beleg für die Passkey-Pflicht. Ident: `user` und `mfa`, weder `pwd` noch `otp`; Entra: `fido`; sonst nie. Nur mit `second_factor` (FA2). Noch ohne Aufrufer, siehe Abgrenzung | Im Test |
| T3 | `IdentClaims`: im Zustand steht nur `amr` = `['mfa']` oder nichts; `acr` und die Rohwerte werden verworfen. Endet die Freigabe `second_factor`, zählt ein gespeicherter Beleg nicht mehr | Im Test |
| T4 | Step-up: derselbe Beleg und `auth_time` nach dem Start; `acr_values` entfällt in der Anfrage (wirkungslos, FA5) | Im Test |
| T5 | `RoleClaim`, `PlatformClaim`, `LocalClaim`: `amr` statt `acr` | Im Test |
| T6 | `FakeIdent` stellt `amr` wie Zitadel aus (`$mfa`, `$amr`) | Im Test |
| T7 | Übergang: Ein vor dem Update gespeicherter Zustand trägt kein `amr`. Bis zur Erneuerung (höchstens 5 Minuten) verlangt der Core eine neue Bestätigung; keine Migration | Im Test |

## Abgrenzung: Passkey-Pflicht (PP-O6)

> Nachtrag 22.12.2026: PP-O6 ist entschieden (PM1 bis PM8) und mit [PLAN-396](PLAN-396-passkey-pflicht-2026-12.md)
> umgesetzt. Offen bleiben die Erprobungen (d, e, G1, G2).

Das Abweisen einer Anmeldung ohne Passkey-Beleg gehört zu #396 (Punkt 6, `triage`): Es braucht die Einstellung
`auth.passkey_required`, die Fristen nach PP10 und das Merkmal von Ident, das es im Schema noch nicht gibt.
Ohne diese Teile würde eine Durchsetzung alle Konten aussperren. Vorschläge für den Nachtrag im Konzept:

| PP-O6 | Vorschlag | Status |
| --- | --- | --- |
| a Name und Schema | `eduksx_passkey_required`, Ja oder Nein, nur im ID-Token auf oberster Ebene, nicht in Access-Token oder Userinfo; in `spec/v1` und `spec/v2` | Offen |
| b Merkmal fehlt | Ident liefert immer ausdrücklich `true` oder `false`; «fehlt» ist nur der Fehlerfall. Ist `auth.passkey_required` im Modul ein, gilt das Konto als unter der Pflicht. Ist die Einstellung aus, bleibt das Merkmal ohne Wirkung. Offen: Verhältnis zum Schalter für Lernende (PL1). Einschalten verweigern, wenn `second_factor` für Ident aus ist | Offen |
| c Übergang | Ident kennt Konto, Personengruppe und Frist: Es liefert `true` erst nach Ablauf der Frist und fordert vorher selbst zur Einrichtung auf. Das Modul wertet das Merkmal nur bei der Anmeldung aus und speichert, protokolliert oder zeigt es nie; Ident nennt nie den Grund (`false` könnte auf eine Ausnahme nach PP7 hindeuten) | Offen |
| d Einrichtung | nie mit dem Passwort allein; Erprobung T8 (EduKSX-Ident #118) ist Bedingung vor dem Einschalten | Offen |
| e U2F | als zweiter Faktor im Anmeldedienst abgeschaltet; Prüfung auf test (T2) ist Bedingung vor dem Einschalten | Offen |

## Grenzen

| Nr. | Grenze | Status |
| --- | --- | --- |
| G1 | Zitadel bildet `amr` aus allen geprüften Mitteln der Sitzung und `auth_time` aus dem letzten. Bleibt beim Step-up eine alte Sitzung bestehen und wird nur das Passwort neu geprüft, könnte ein älterer Code als frisch gelten. Auf test prüfen, ob `prompt=login` eine neue Sitzung beginnt | Offen |
| G2 | Nichts davon ist gegen den echten Anmeldedienst erprobt (T1 des Berichts zu EduKSX-Ident #118) | Offen |

Bis G1 und G2 geklärt sind, bleibt `second_factor` für Ident ausserhalb von test aus (Vorgabe).

## Datenschutzprüfung (22.12.2026, `privacy-reviewer`)

Urteil: Code und Nachtrag im Konzept (PP8, §4) «mit Auflagen». Keine Rechtsauskunft.

| Auflage | Stand | Status |
| --- | --- | --- |
| `second_factor` für Ident erst nach G1 und G2 einschalten; Hinweis in der Konfiguration | `config/eduksx.php` | Erledigt 🟢 |
| Doku an den Code angleichen (F98, PLAN-OIDC, Folgenabschätzung, CHANGELOG) | nachgeführt | Erledigt 🟢 |
| Risiko «älterer Faktor gilt als frisch» in der Folgenabschätzung | AS-Tabelle | Erledigt 🟢 |
| Vorschläge zu PP-O6 schärfen (oben eingearbeitet), «derselbe Beleg» in §4 klarstellen, Beschreibung von `acr` im Schema | Issue in EduKSX-Architektur | Offen |
| Gescheiterte Bestätigung: neu erhaltenes Refresh-Token widerrufen (bestand schon vorher) | #405 | Im Test |
