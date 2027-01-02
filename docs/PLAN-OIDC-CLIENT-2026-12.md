# Plan: OIDC-Client für die Anmeldung (#162)

**Stand:** 17.12.2026. Plan, noch kein Code. Grundlage sind im Architektur-Repository
[KONZEPT-ANMELDUNG](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-ANMELDUNG.md) §2 und §4
(AN1 bis AN5, beschlossen), KONZEPT-PLATTFORM §5 S1, die Auflage Z1 aus
[VERGLEICH-IDENT-2026-12](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/VERGLEICH-IDENT-2026-12.md)
und [PLAN-S3-S6-S7-2026-12](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/PLAN-S3-S6-S7-2026-12.md)
§1 und §5. Der Plan ändert keine beschlossene Regel; die Entscheide dazu stehen in §5.

**Status je Punkt:** Offen, In Arbeit, Im Test, 🟢 Erledigt.

## 1. Ausgangslage

| Punkt | Befund | Status |
| --- | --- | --- |
| Anmeldung | Core kennt nur das lokale Login (`src/Auth/LocalLogin.php`, Schalter `eduksx.auth.local`). Konten, Anmelderouten und Controller liegen im Modul | 🟢 Erledigt |
| OIDC | Weder OIDC-Ablauf noch Prüfung von JWT; `composer.json` verlangt nur `laravel/framework` und `opis/json-schema` | Offen |
| Nutzbar | `SecurityLog`, `Settings`, `Masking` (maskiert JWT), `Problem`, Einstellung `auth.federation_grace_days`, WireMock in `compose.test.yaml` | 🟢 Erledigt |
| Doku | `docs/PROJEKTSTAND.md` nennt «Core 0.3: OIDC-Client»; 0.3 erschien ohne. Mit Etappe 1 berichtigt (#216) | Im Test |

## 2. Baustein `EduKSX\Core\Federation`

Schicht `dienste`, alle Klassen zuerst `@experimental`. Schalter `eduksx.federation.routes` mit `eduksx.federation.middleware` (Muster wie `eduksx.step_up.routes`), Vorgabe **aus**; das
lokale Login bleibt Standard (AN1). Routen entstehen nur bei eingeschaltetem Schalter.

| Klasse | Aufgabe | Status |
| --- | --- | --- |
| `Provider` | Wertobjekt: Aussteller, Client-ID, Geheimnis (verschlüsselt), Scopes; Arten `entra`, `generic`, `ident` (#221) | Im Test |
| `Discovery` | lädt `.well-known/openid-configuration`, prüft den Aussteller, Zwischenspeicher | Offen |
| `Jwks` | Schlüsselmenge mit Zwischenspeicher (1 Stunde); bei unbekannter `kid` ein Neuabruf mit Sperrfrist | Offen |
| `AuthorizationRequest` | Weiterleitung mit PKCE (S256), `state`, `nonce`; Zustand in der Sitzung, einmalig | Offen |
| `IdTokenVerifier` | Signatur, `iss`, `aud`, `azp`, `exp`, `nbf`, `nonce`; nur RS256 und ES256 | Offen |
| `Identity` | Wertobjekt: `issuer`, `subject`, `sid`, bei Entra `tid`, `oid`; von `acr`/`amr` nur das Ergebnis `providerFactor` (und `freshFactor`), Core #353 | Offen |
| `IdentityLinks` | Verknüpfung nachschlagen, anlegen, lösen | Offen |
| `LinkPolicy` | entscheidet über die Verknüpfung (§3) | Offen |
| `FederatedLogin` | setzt den Ablauf zusammen, schreibt ins Sicherheitsprotokoll | Offen |
| `AccountResolver` | Schnittstelle, die das Modul umsetzt: Konto suchen und anmelden. Core führt kein Kontomodell | Offen |
| `FederationController` | liegt wie die übrigen Controller in `src/Http/Controllers` (Schicht `einstieg`). Routen unter einem einstellbaren Präfix (Vorgabe `/anmelden/extern`, damit nichts mit `eduksx.auth.login_path` zusammenstösst): `GET {präfix}/{provider}`, `GET {präfix}/{provider}/rueck`, `POST {präfix}/abmelden` | Offen |

**Tabelle `identity_links`** (abschliessende Feldliste; Feinplanung nach den Datenbank-Standards):

| Feld | Zweck | Status |
| --- | --- | --- |
| Aussteller, Subjekt | Schlüssel der Verknüpfung (KONZEPT-ANMELDUNG §4), eindeutig | Offen |
| Verweis auf das Konto des Moduls | Anmeldung dem Konto zuordnen | Offen |
| `tid`, `oid` | nur bei Entra: Mandant prüfen | Offen |
| Zeitpunkt der Verknüpfung | Übergangsfrist nach AN5 (nicht verknüpfte Konten erkennen), Nachvollziehbarkeit | Offen |

Kein Name, keine E-Mail-Adresse, keine Tokens, kein Zeitpunkt der letzten Anmeldung (Auflage D1 des Plans S3). Wird ein
Konto gelöscht, löscht das Modul die Verknüpfung über `IdentityLinks` mit; ein Verweis ohne Konto darf nicht bleiben.

**Scopes und Claims:** Angefordert wird `openid`; `profile` oder `email` nur, wenn das Modul die Angaben fachlich braucht
und das begründet. Nicht benötigte Claims werden nach der Prüfung verworfen. Core ruft weder UserInfo noch Graph ab.
Status: Offen.

**Tokens:** ID-, Access- und Refresh-Token werden nicht gespeichert; nach der Prüfung bleibt nur die Identität.
Ausnahme P3a (#221, §10): Beim Anbieter der Art `ident` bleiben die geprüften Claims und das Refresh-Token verschlüsselt
ausserhalb der Sitzung, damit die Claims nach höchstens 5 Minuten ohne neue Anmeldung erneuert werden (R18). `state`,
`nonce` und der PKCE-Wert liegen nur in der Sitzung und gelten einmal. Die Sitzung folgt AN5. Das Client-Geheimnis liegt
verschlüsselt in den Einstellungen, nie im Code oder Protokoll; Rücksprungadressen mit `code` und `state` werden nicht
protokolliert. Status: Offen.

## 3. Sicherheit

«Konzept» heisst: so beschlossen in KONZEPT-ANMELDUNG §2 oder §4. «Vorschlag» heisst: Schärfung dieses
Plans, beschlossen am 17.12.2026 mit dem Entscheid E (§5).

| Nr. | Regel | Herkunft | Status |
| --- | --- | --- | --- |
| 1 | Authorization Code mit PKCE und vertraulichem Client; Prüfung von `state`, `nonce`, Signatur, Aussteller, Audience, Ablauf und Rücksprungadresse | Konzept §4 | Offen |
| 2 | Schlüssel des Kontos ist Aussteller und Subjekt, bei Entra ergänzend `tid` und `oid`. Eine gleiche E-Mail-Adresse allein verknüpft nie | Konzept §4 | Offen |
| 3 | Bestehende Konten werden einmalig mit dem lokalen Passwort bestätigt | Konzept §2 | Offen |
| 4 | `amr` gilt nur als zweiter Faktor (`acr` nie, #402), wenn das für den Anbieter freigegeben ist | Konzept §4 | Offen |
| 5 | `state` und `nonce` einmalig und an die Sitzung gebunden; Sitzungs-ID nach der Anmeldung erneuert | Vorschlag | Offen |
| 6 | Algorithmen fest (RS256, ES256); `none` und HS* abgelehnt; `kid` muss in der Schlüsselmenge stehen; Toleranz bei `exp` höchstens 60 Sekunden | Vorschlag | Offen |
| 7 | Entra: Aussteller aus der Konfiguration wird gegen `tid` geprüft, «common» ist nicht erlaubt | Vorschlag | Offen |
| 8 | Konten mit Verwaltungsrechten bestätigen die Verknüpfung zusätzlich mit dem zweiten Faktor; Bestätigung mit Ratenbegrenzung; die Antwort verrät nicht, ob ein Konto besteht | Vorschlag | Offen |
| 9 | Neue Konten legt nur das Modul an. Ohne Zuweisung entsteht kein Datensatz (Auflage D2 des Plans S3) | Vorschlag | Offen |
| 10 | Sicherheitsprotokoll mit fester Feldliste: Ereignis (`login.succeeded`, `login.failed`, `identity.linked`, `identity.unlinked`, `identity.link_refused`; mit #353 `logout.succeeded`, `step_up.succeeded`, `step_up.failed` und die Angabe `factor: provider`), Zeitpunkt, Anbieter, interne Konto-ID, Fehlercode. Nie Subjekt im Klartext, E-Mail-Adresse, Token oder Rohmeldungen des Anbieters. Aufbewahrungsfrist: offen, entscheidet die projektverantwortliche Person | Vorschlag | Offen |

Abmelden: RP-initiated Logout (Konzept §4). Beschlossen mit §5, Punkt E: Die Sitzung im Modul endet zuerst, danach folgt die Abmeldung beim Anbieter; so bleibt keine Sitzung übrig, wenn der Anbieter ausfällt. Back-Channel-Logout (Rollenkonzept R18, R38) folgt mit
EduKSX-Core #184 (S3, Konten). Status: Offen.

## 4. Grenzen dieses Plans

| Punkt | Festlegung | Status |
| --- | --- | --- |
| Claims | `spec/v2/oidc-claims.schema.json` (`eduksx_orgs`, `eduksx_roles`) gilt nur für Tokens von Ident. Mit Entra kommen Organisation und Rollen weiter aus dem Modul | Offen |
| Edulog | Ident I13 nimmt OIDC an (ZU PRÜFEN); die Anfrage läuft über EduKSX-Architektur #207. Bis dahin ist Edulog nicht Teil der Umsetzung | Offen |
| Tokenlaufzeit | S1 verlangt höchstens 5 Minuten für Tokens von Ident; der PoC liess 15. Für Entra bestimmt der Anbieter die Laufzeit, die Sitzung des Moduls folgt AN5 | Offen |
| Google | Eigene Art `google` mit festem Aussteller und Prüfung von `hd` gegen `domains` (KONZEPT-ANMELDUNG FA1, Core #353) | Im Test |
| Passkeys | eigenes Folge-Issue | Offen |
| Datenschutz | Sichtung durch den `privacy-reviewer` am 17.12.2026: «unbedenklich mit Auflagen», siehe §7. Das ist keine Freigabe der Umsetzung | Offen |
| Bekanntgabe | Der Anbieter erfährt bei jeder Anmeldung Zeitpunkt, Modul und Person; auch der Abruf von Discovery und Schlüsseln ist ein Zugriff nach aussen. Je Anbieter sind Datenstandort, Zugriff aus dem Ausland und Vertrag (Bearbeiten im Auftrag) zu klären: entscheidet die projektverantwortliche Person, vor dem Einschalten bei einem Kunden | Offen |

## 5. Entscheide

Entschieden von der projektverantwortlichen Person am 17.12.2026: alle fünf Punkte wie empfohlen.

| Nr. | Frage | Entscheid | Status |
| --- | --- | --- | --- |
| A | Prüfung der Signatur | `firebase/php-jwt` (BSD-3-Clause). Nur dieser Teil kommt aus einer Bibliothek, Ablauf und Discovery bleiben eigener Code | 🟢 Erledigt |
| B | Moduswechsel (`auth.mode`, Probeanmeldung, Sperre der lokalen Konten nach AN2) | Eigenes Folge-Issue, nicht Teil von #162 | 🟢 Erledigt |
| C | Erste Anbieter | Entra ID und allgemeines OIDC. Edulog erst nach EduKSX-Architektur #207 | 🟢 Erledigt |
| D | Konten | `AccountResolver` im Modul. Core führt kein Kontomodell | 🟢 Erledigt |
| E | Schärfungen aus §3 (Zeilen 5 bis 10, Reihenfolge beim Abmelden) | Übernommen. Sie werden im KONZEPT-ANMELDUNG §4 nachgeführt (Architektur-Repository) | 🟢 Erledigt |

## 6. Etappen

| Nr. | Inhalt | Tests | Status |
| --- | --- | --- | --- |
| 1 | Gerüst: Ordner, Zeile in `tests/bausteine.php`, Konfiguration, Migration `identity_links` unter `database/migrations/federation/` mit eigenem Publish-Tag (Muster `eduksx-mail-connection-migrations`), Doku berichtigt (#216) | Eindeutigkeit, Schicht | In Arbeit |
| 2 | `Discovery`, `Jwks`, `IdTokenVerifier` (#217) | Signatur, `iss`, `aud`, `exp`, `nonce`; `alg=none`, HS256 und unbekannter Schlüssel abgelehnt; Schlüsselwechsel | In Arbeit |
| 3 | Ablauf mit PKCE, Routen, Controller (#218) | gegen WireMock: falscher `state`, wiederholter Code, falsche Rücksprungadresse. Umgesetzt mit `Http::fake` in der Suite `feature`, weil der Client nur https zulässt und WireMock im Testaufbau über http läuft | In Arbeit |
| 4 | `IdentityLinks`, `LinkPolicy`, `FederatedLogin` (#219) | keine Verknüpfung über E-Mail, doppelte Verknüpfung, gesperrtes Konto, Mandantenprüfung bei Entra, Löschen des Kontos löscht die Verknüpfung | In Arbeit |
| 5 | Abmelden, Sicherheitsprotokoll ohne Tokens, README, Befehl für die Probeanmeldung (#220) | Maskierung; lokales Login unverändert | Im Test |
| 6 | Moduswechsel `auth.mode` mit Probeanmeldung, Sperre der lokalen Konten, Notfallkonten, Übergangsfrist (#189, §8) | Umschalten ohne Probe, ohne zweiten Faktor, ohne Notfallkonto scheitert; Sperre normaler Konten; Notfallkonto bei Ausfall; Zurückschalten; Deaktivierung als Probelauf | In Arbeit |

Jede Etappe ist ein eigener PR; vor jedem Abschluss prüfen `reviewer` und `privacy-reviewer`.

## 7. Auflagen aus der Datenschutzsichtung (17.12.2026)

Rechtsgrundlagen, Fristen, Verträge und die Frage einer Datenschutz-Folgenabschätzung sind nicht geprüft und bleiben bei
der projektverantwortlichen Person.

| Nr. | Auflage | Wo im Plan | Status |
| --- | --- | --- | --- |
| P1 | Abschliessende Feldliste mit Zweck; `tid` und `oid` nur bei Entra; kein Zeitpunkt der letzten Anmeldung | §2 | Offen |
| P2 | Scopes und Claims begrenzen, nichts nachladen | §2 | Offen |
| P3 | Keine Tokens speichern; Zustand nur in der Sitzung; Geheimnis verschlüsselt | §2 | Offen |
| P3a | Ausnahme zu P3 für die Art `ident` (#221): Refresh-Token und geprüfte Claims verschlüsselt im Cache, Auflagen P221-1 bis P221-14 (§10); Entscheid Markus per Kachel 18.12.2026 | §10 | Im Test |
| P4 | Feste Feldliste im Protokoll; Aufbewahrungsfrist klären | §3 Zeile 10 | Offen |
| P5 | Verknüpfung wird mit dem Konto gelöscht, auch in Sicherungen nach Löschkonzept des Moduls; Test in Etappe 4 | §2, §6 | Offen |
| P6 | Bekanntgabe an den Anbieter: Standort, Zugriff aus dem Ausland, Vertrag klären | §4 | Offen |
| P7 | Ratenbegrenzung bei der Bestätigung, keine Auskunft über bestehende Konten, Verknüpfen protokollieren | §3 Zeilen 8 und 10 | Offen |
| P8 | Sitzung im Modul endet vor der Abmeldung beim Anbieter | §3 | Offen |
| P9 | Tests nur mit erfundenen Daten | §6 | Offen |

## 8. Moduswechsel (#189)

Grundlage KONZEPT-ANMELDUNG §2 (AN2, AN5). Datenschutzprüfung des Plans am 18.12.2026: «unbedenklich mit Auflagen»; die
Auflagen A1 bis A12 sind im Code umgesetzt. Entscheide der projektverantwortlichen Person per Kachel am 18.12.2026.

| Nr. | Punkt | Umsetzung | Status |
| --- | --- | --- | --- |
| M1 | Speicher | Hilfstabelle `auth_mode_changes`, nur anhängen, ohne Konto-ID (A8); nicht in den allgemeinen Einstellungen, damit nie ohne Probe umgeschaltet wird; fehlende Zeile = `local`, Lesefehler werden nicht verschluckt (A9) | Im Test |
| M2 | Umschalten auf den Anbieter | Verwaltungsrecht, frischer zweiter Faktor (A2), Probeanmeldung desselben Kontos, höchstens 10 Minuten, einmalig (A1), Anbieter eingetragen | Im Test |
| M3 | Notfallkonto fehlt | Entscheid: hart abweisen (`emergency_missing`), seit #352 mit weniger als zwei bereiten Konten (AM33); ein Notfallkonto hat immer einen zweiten Faktor (A3) | Im Test |
| M4 | Bestehende Sitzungen | Entscheid: sofort beenden (`ModeAccounts::revokeLocalSessions`), ausser Notfallkonten und der umschaltenden Admin (A5) | Im Test |
| M5 | Sperre | `AuthMode::attemptLocal()`: gleiche Antwort und Antwortzeit (A6); `mixed` nur Externe ohne Verwaltungsrecht (A4) | Im Test |
| M6 | Notfallkonten | `breakglass.login` und Ereignis `BreakGlassLogin` nach dem zweiten Faktor (`localLoginSucceeded`) | Im Test |
| M7 | Deaktivierung nach Frist | Entscheid: von Hand per Befehl, Probelauf als Standard, Externe und gesperrte Konten ausgenommen, Admin über `UnlinkedAccountsDeactivated` (A7) | Im Test |
| M8 | Information der Betroffenen | Entscheid: Core stösst an (`AuthModeChanged`, `FederationGraceEnding` 7 Tage vor Fristende), das Modul informiert. Rechtsgrundlage und Nutzungsreglement der Schule: ZU PRÜFEN | Offen |
| M9 | Aufbewahrung `auth_mode_changes` | Entscheid: 1 Jahr, die Zeilen des laufenden Modus bleiben (`--prune` täglich) | Im Test |
| M10 | Notfallbefehl | `eduksx:anmeldemodus local --konto=<id>` prüft das Konto, Akteur «Konsole», Grund `command` (A10); nur Richtung `local` | Im Test |
| M11 | Protokoll | feste Ereignisse und Gründe (A11); Befehl gibt nur die Anzahl aus, IDs mit `--ids` (A12) | Im Test |
| M12 | Deaktivierte Konten | Frist bis zur Löschung bzw. Angebot ans Archiv regelt das Löschkonzept des Moduls (§ 5 IDG) | Offen |

## 9. Konten aus Ident (#184)

Plan S3 (EduKSX-Architektur `docs/PLAN-S3-S6-S7-2026-12.md` §1). Prüfung des Plans durch den `privacy-reviewer`
(18.12.2026): «unbedenklich mit Auflagen» Q1–Q8. Entscheide K1–K7 von Markus per Kachel am 18.12.2026, alle wie
empfohlen.

| Nr. | Punkt | Festlegung | Status |
| --- | --- | --- | --- |
| S1 | Sperre, Löschung, Organisation (F4, F6, F10) | `Federation\AccountLifecycle` im Modul, `IdentAccountEvents` mit `eduksx.federation.ident_provider`; Prüfung mit `eduksx:anmeldung-pruefen` (Etappe 1, PR 283) | Im Test |
| S2 | Rückmeldung der Löschung an Ident (K1) | keine; Nachweis im Sicherheitsprotokoll mit Pseudonym. Folge: Löschbegehren über alle Module zentral nicht nachweisbar (D7) | Offen |
| S3 | Entzug der Zugehörigkeit (F5, F9; K2, K5) | `ident.membership.removed` → `AccountLifecycle::removeMembership()` (Core #302): Zugehörigkeit sofort weg, Sitzungen in der Organisation beendet, ohne weitere Zugehörigkeit Konto gesperrt bis zur Löschfrist (30 Tage). Zuordnung über `subject` (Vertrag EduKSX-Architektur PR 257); ohne `subject` keine Wirkung. Nachweis im Sicherheitsprotokoll: `membership.removed_by_ident` (Konto, Organisation); die Sperre nach der letzten Zugehörigkeit weist das Modul nach. Sitzungsende und Sperre (Q5, K2) testet jedes Modul selbst. Wirkt erst, wenn Ident `subject` mitsendet (EduKSX-Ident #87) | In Arbeit |
| S4 | Bestandsabgleich für verpasste Lösch- und Entzugsereignisse (F7, K3) | eigenes Konzept EduKSX-Architektur #245 | Offen |
| S5 | Endgültig nicht zugestellte Ereignisse (K7, Q6) | Ident meldet sie dem Betrieb (EduKSX-Ident #88). **Lücke bis S4 und #88:** ein endgültig gescheitertes Lösch- oder Entzugsereignis bleibt unerkannt, die Daten bleiben im Modul | Offen |
| S6 | Profilabgleich (F2, K4) | Freigabeliste `eduksx.federation.profile_claims`, Standard leer, Auflage Q2 (`Federation\ProfileClaims`, Etappe 2, PR 290) | Im Test |
| S7 | Frist gesperrter Konten (K6) | Entscheid Markus per Kachel 18.12.2026: **30 Tage** nach der Sperre, gleich wie die Löschfrist in Ident; danach löscht das Modul das Konto. Jedes Modul übernimmt die Frist in sein Löschkonzept (`docs/DATENSCHUTZ.md` des Moduls) | Erledigt |
| S8 | Organisation in der Sitzung (#232, Q7) | Entscheid Markus per Kachel 18.12.2026: die Organisation liegt nur als SHA-256-Hash in der Sitzung (`Platform\IdentModules`); das genügt für Q7, Ausnahme hiermit festgehalten | Erledigt |

## 10. Claims von Ident an die Zugriffsprüfung (#221)

Grundlage: KONZEPT-ROLLEN «Claim und Entzug» (R7, R18, R38, E56) und `spec/v2/oidc-claims`. Gebaut gegen das Schema
und den Test-Anbieter `Testing\FakeIdent` (Entscheid Markus «Core gegen Schema bauen»); der Ende-zu-Ende-Test folgt mit
EduKSX-Ident #36. Datenschutzprüfung des Plans 18.12.2026: «unbedenklich mit Auflagen». Die Abweichung von P3 hat Markus
am 18.12.2026 per Kachel entschieden («Ja, mit Auflagen P221»).

**Ablauf:** Anbieterart `ident` (`ProviderKind::Ident`, höchstens einer; `ident_provider` muss, wenn gesetzt, auf ihn
zeigen) verlangt immer `offline_access`. Nach der Anmeldung legt `Access\IdentClaims` die geprüften Claims und das
Refresh-Token ab. Die Middleware `Http\Middleware\ResolveIdentClaims` erneuert vor Ablauf (weniger als 30 Sekunden
Restlaufzeit) oder bei abweichender Konfigurationsversion (E56, höchstens einmal je Minute), prüft das neue ID-Token voll
und legt `RoleClaim`/`PlatformClaim` in die Anfrage; `AccessGates::registerFromRequest()` registriert die Gates ohne
Code im Modul. Step-up (R7): `GET {präfix}/{anbieter}/bestaetigen` mit `prompt=login`, `max_age=0`.

| Nr. | Auflage | Umsetzung | Status |
| --- | --- | --- | --- |
| P221-1 | Abweichung von P3 per Kachel, P3 und DSFA nachführen | Kachel 18.12.2026; P3a oben, DSFA §1.3 | Im Test |
| P221-2 | Refresh-Token nur Art `ident`, kein Access-Token im Zustand | `TokenClient::refreshToken()`, `IdentClaims::store()` | Im Test |
| P221-3 | Schlüssel aus `APP_KEY` und Griff | HKDF-SHA256, AES-256-GCM je Griff | Im Test |
| P221-4 | Griff 256 Bit, neu bei Anmeldung und Step-up, alter Eintrag sofort weg | `store()`; bei anderen Wechseln der Sitzungs-ID zieht der Griff mit (an das Konto gebunden) | Im Test |
| P221-5 | Löschen bei Abmelden, Ablauf der Sitzung, gescheiterter Erneuerung, Sperre, Löschung von Konto und Organisation | `FederationController::logout`, `SessionTimeout`, `IdentClaims::fail()`, Sperrstand, `IdentAccountEvents` | Im Test |
| P221-6 | Widerruf beim Anbieter | `TokenClient::revoke()` (RFC 7009) beim Abmelden, Ablauf, Fehler, Step-up und neuer Anmeldung; das neue Token auch nach gescheiterter Bestätigung, Anmeldung oder Erneuerung (`IdentClaims::revokeUnused()`, #405). Seit #409 auch aus einer Antwort ohne ID-Token, bei unerwarteten Fehlern und wenn die Sitzung während der Erneuerung endet; der gelöschte Zustand entsteht dann nicht neu (Löschmarke, `IdentClaims::replace()`) | Im Test |
| P221-7 | Eigener Präfix; Cache-Store im Datenschutzdokument des Moduls nennen, Datenbank-Cache ins Löschkonzept | Präfix `eduksx.ident_claims.`; Pflicht im Modul (ANLEITUNG-ROLLENMODELL §5) | Offen (je Modul) |
| P221-8 | Kein `eduksx_orgs`, nur nötige Claims; Verzeichnisse ohne Klartext | `IdentClaims::KEEP`; Verzeichnisse mit HMAC | Im Test |
| P221-9 | Lebensdauer, Rotation und Widerruf der Refresh-Tokens in Ident | EduKSX-Ident #36. **Aufteilung (#409):** Bei Sperre oder Löschung über ein Ereignis von Ident löscht der Core nur den Zustand. Widerrufen kann er das Token dort nicht: Es ist mit dem Griff aus der Sitzung verschlüsselt (P221-3). Ident soll für ein gesperrtes oder gelöschtes Konto keine Tokens mehr ausstellen; nach dem Löschen einer Organisation endet ein Token, das niemand mehr hält, mit der Leerlauffrist (Ident `docs/BETRIEB.md`: 1 Stunde). Trifft der Core die Sperre bei einer Anfrage der Sitzung im Sperrstand an, widerruft er selbst. Verhalten von Zitadel auf test prüfen | Offen |
| P221-10 | Nur bei aktuellem Sperrstand erneuern; fremdes Subjekt oder fremde Organisation beendet die Sitzung | `stateCurrent()`, `mismatch()`, `endSession()` | Im Test |
| P221-11 | Step-up an Griff, `state`, `nonce` gebunden; `auth_time` ≥ Start; `mfa` in `amr` (#402) nur mit `second_factor` | `IdentClaims::completeStepUp()` | Im Test |
| P221-12 | Protokoll nur feste Codes, gleiche Fehler zusammengefasst | `claims.discarded`, `step_up.succeeded`, `step_up.failed`; 5 Minuten je Konto und Code | Im Test |
| P221-13 | Test-Anbieter nur in Tests, Aussteller `.invalid` in Produktion abgewiesen | `FakeIdent::install()`, `Provider::fromArray()` | Im Test |
| P221-14 | Tests ohne Token in Sitzung und Protokoll, Löschen, fremdes Subjekt | `tests/Feature/Federation/IdentClaimsTest.php` | Im Test |

Bekannt: Ein Entzug der Zugehörigkeit (`membership.removed_by_ident`) löscht den Zustand nicht; er wirkt mit der nächsten
Erneuerung, höchstens nach 5 Minuten (R18), und über `AccountLifecycle::removeMembership()` sofort auf die Sitzungen.

## 11. Anbindung der Module (#414, #415, #417, #419)

Grundlage KONZEPT-ANMELDUNG §4 und KONZEPT-PLATTFORM S2. Datenschutzprüfung am 22.12.2026 in zwei Durchgängen: «mit
Auflagen»; die Auflagen vor dem Merge sind umgesetzt.

| Nr. | Punkt | Umsetzung | Status |
| --- | --- | --- | --- |
| AM1 | Verknüpfen aus einer angemeldeten Sitzung | `Federation::startLink()`: neue Anmeldung beim Anbieter, nie ein neues Konto, nie ein Wechsel der Person, bestätigt wird nur das angemeldete Konto | Im Test |
| AM2 | Neues Konto | `ProvisionsWithProfile` nur mit geltender Zuweisung aus dem geprüften Token; Gäste und Dienste nie; Anlegen und Verknüpfen in einer Transaktion | Im Test |
| AM3 | E-Mail-Adresse | nur wenn Ident sie als bestätigt nennt, beim Anlegen und beim Abgleich | Im Test |
| AM4 | Abmeldung vom Anbieter | Marken nur als HMAC, 24 Stunden, stündlich gelöscht; Vergleich über `iat`; jede Meldung wirkt einmal (`jti`); trifft auch eine offene Bestätigung | Im Test |
| AM5 | Sitzungsdauer über den Anbieter | mit eingeschalteter Abmeldung höchstens 24 Stunden | Im Test |
| AM6 | Dienste | Beleg `actor` = `service` Pflicht, Rechte nur aus `scope`, höchstens 5 Minuten, Abruflimit je Dienst | Im Test |
| AM7 | Grenze | Trifft die Abmeldung zwischen der Anmeldung beim Anbieter und dem Ausstellen des ID-Tokens ein, bleibt die Sitzung | Erledigt |
| AM8 | Neue Anmeldung auch beim gewöhnlichen ersten Verknüpfen | eigenes Issue | Offen |
| AM9 | Organisation im Protokoll (#428) | Anmelden, Abmelden, Verknüpfen und Bestätigen über Ident tragen die Organisation aus dem geprüften Token, wo sie bekannt ist; ein Halt der Schule erfasst sie, auch wenn die Auswahl die Kennung aus Ident nennt. Bis zur Bestätigung einer Verknüpfung liegt die Organisation verschlüsselt im Cache, in der Sitzung nur ein Griff (Q7). Ohne bekannte Organisation bleibt der Eintrag im Protokoll der Plattform, ebenso verworfene Claims und eine gelöste Verknüpfung, ohne Halt einer Schule (Entscheid 22.12.2026, Kachel; Nachtrag im Konzept: EduKSX-Architektur #322). Ältere Einträge ändern sich nicht | Im Test |
| AM10 | Eigener Faktor nach Bestätigung beim Anbieter (#427) | `eduksx.step_up.own_factor`, Vorgabe aus (Entscheid 22.12.2026, Kachel): FA4 gilt unverändert; eingeschaltet ist es eine zusätzliche Prüfung des Moduls | Im Test |
| AM11 | Erwartete Organisation (#439) | Anforderung mit `urn:eduksx:org:<ID>` nur bei der Art `ident`; Vergleich beim Rücksprung vor dem Anlegen, Verknüpfen und Anmelden, in der Sitzung nur ein HMAC-Merkmal (Q7). Feste Vorgabe je Modul mit `Federation::organizationUsing()`, ohne gültige ID keine Anmeldung. Bestätigung fordert die Organisation der Sitzung an; Erneuerung behält die Scopes und wird wie bisher verglichen. Wie jemand die Organisation wählt oder wechselt, klärt zuerst das Konzept | Im Test |
| AM12 | Grenzen von AM11 | Die feste Vorgabe gilt für neue Anmeldungen. Laufende Sitzungen bleiben bestehen, eine offene Verknüpfung bis 10 Minuten; nach dem Setzen oder Ändern beendet der Betrieb alle Sitzungen. Nach dem Quelltext gibt Zitadel 4.22.1 den Scope nicht an die Brücke weiter (auf test noch zu prüfen): Personen mit Rollen in mehreren Organisationen erhalten keine Rollen und werden mit angeforderter oder fester Organisation abgewiesen (`organization_mismatch`). Den Weg klärt EduKSX-Architektur; der Vergleich im Core bleibt | Offen |
| AM13 | Höchstens eine Verknüpfung je Konto und Aussteller (#453, KONZEPT-ANMELDUNG §4a VK1 bis VK3, VK8) | Eindeutiger Index auf Konto und Aussteller, dazu die Prüfung in `IdentityLinks::link()`, die auch ohne die Migration wirkt. Konten mit mehreren ruhen in `IdentityLinks::accountFor()`, also auch bei eigenem Abschluss des Moduls. Die Migration bricht mit Anzahl ab, der Prüfbefehl nennt nur interne IDs. `link()` weist auch Notfallkonten ab (VK5, AN8), wenn das Modul `ModeAccounts` umsetzt | Im Test |
| AM14 | Lösen und Freigeben (VK4 bis VK7, VK12) | `Access\LinkManagement` mit `ManagesIdentityLinks`. Nach dem Lösen durch die Kontoverwaltung sperrt `identity_link_blocks` das Neuverknüpfen; die Freigabe gilt 7 Tage (Vorschlag, das Konzept nennt keine Dauer). Kann weder Core noch Modul die Sitzungen beenden, wird nicht gelöst; der Prüfbefehl verlangt dann `--sitzungen-beendet` | Im Test |
| AM15 | Ereignisse und Nachweis (VK10, VK11) | Eine Sperre aus Ident wirkt auf das Konto, eine Löschung bei mehreren nur auf die Verknüpfung. `unclear_since` in `identity_link_blocks` hält das Konto danach im Ruhen, bis die Kontoverwaltung klärt (`identity.clarified`); die Tabelle hat deshalb eine eigene Migration vor dem Index. Der Bestandsabgleich sperrt, löscht aber nie. `identity.ambiguous` hält den Zeitraum fest, die Auskunft nennt ihn bei jedem Aussteller (`ambiguous`) und sagt, dass Einträge fehlen können | Im Test |
| AM16 | Grenze: laufende Sitzungen ruhender Konten | Der Core beendet sie nicht von sich aus; der Betrieb beendet beim Einspielen alle Sitzungen und «Angemeldet bleiben», als erster Schritt der Anleitung im CHANGELOG | Offen |
| AM17 | Abmelden bei Ident ohne Rückfrage (#456, KONZEPT-ANMELDUNG §4c AB1 bis AB11) | Das zuletzt erhaltene ID-Token liegt im verschlüsselten Zustand der Sitzung (`IdentClaims`), nur wenn es eine Sitzung (`sid`) nennt. Beim Abmelden geht es einmal von Server zu Server an die Abmeldeadresse (`TokenClient::endSession()`); laut Quelltext von Zitadel 4.22.1 gilt es auch abgelaufen und ohne Cookie. Sonst Seite mit Hinweis (AB7). Auf test noch zu erproben | Im Test |
| AM18 | Ident-Konto vor dem Verknüpfen anzeigen (#455, Glossary #808) | Einstellung `eduksx.federation.link_label`, ab Werk aus, einziger Wert `email`, nur Anbieter der Art `ident`. Zweck: Die Person erkennt ein falsches Konto, bevor sie verknüpft, auch auf geteilten Geräten. Der Scope `email` steht nur in der Anforderung zum Verknüpfen (`startLink()`, `start(…, linkLabel: true)`), nie in einer gewöhnlichen Anmeldung; enger als im Issue vorgeschlagen, weil `freshLogin` auch gewöhnliche Anmeldungen betrifft (#396). Ausnahme von Auflage Q2 («nie in der Sitzung»): nur die bestätigte Adresse, nur im verschlüsselten Eintrag der offenen Verknüpfung, lesbar höchstens 10 Minuten und nach `startLink()` nur für das Konto, aus dem das Verknüpfen begann; weg nach Bestätigung, Abbruch und Ende der Sitzung. Verlangt immer eine neue Anmeldung bei Ident. Restrisiko: Ohne angemeldetes Konto sieht sie, wer denselben Browser innert 10 Minuten weiter benutzt. Ein ID-Token mit nur dafür angeforderter Adresse wird nicht für das Abmelden aufbewahrt (AM17); dann führt die Seite mit Hinweis zu Ident. Das kommt nur vor, wenn das Konto schon verknüpft ist oder neu entsteht; Erneuerungen nennen die Adresse dann bis zum Ende der Sitzung, nur im Speicher. Datenschutzprüfung vom 23.12.2026: mit Auflagen, eingearbeitet. Auf test zu prüfen: Zitadel nennt die Adresse nur mit «User Info inside ID Token», und was der Schalter sonst ins Token legt | Im Test |
| AM19 | Angaben für den eigenen Abschluss (#414) | `completeUsing()` erhält Profilangaben und Zuweisung und reicht sie nur an `FederatedLogin::complete()` weiter; dort gelten AM2 und die Freigabe der Angaben unverändert. Der Abschluss speichert und protokolliert sie nicht | Im Test |
| AM20 | Zweiter Faktor vom Modul verlangt (#479, KONZEPT-ANMELDUNG FA2) | Grund `factor_missing` mit eigener Meldung für einen Abschluss, der ohne belegten zweiten Faktor abweist. Protokoll: `login.failed` mit dem Grund, ohne Konto und Organisation (AI2). Nur bei der Art `ident` beginnt der nächste Versuch mit einer neuen Anmeldung; andere Anbieter belegen `auth_time` nicht verlässlich | Im Test |
| AM21 | Ungültig eingetragener Anbieter (#474) | Ist der Eintrag von Ident ungültig, brechen Sperren, Lösen und Löschen nicht ab. Für den Sperrstand und die Frage «verknüpft?» zählt dann jede Verknüpfung ausser jenen mit einem anderen eingetragenen Anbieter, also im Zweifel strenger. Die Auskunft nennt nur die Angabe selbst und weist auf Lücken hin. Lösen durch die Person geht, wenn genau eine Verknüpfung zum Eintrag passt, sonst über die Kontoverwaltung. Der tägliche Lauf schreibt das Ruhen deswegen nicht fest. Anmeldung und Ruheregister brechen weiter ab | Im Test |
| AM22 | ID-Token mit Angaben zur Person (KONZEPT-ANMELDUNG FA8) | Aufbewahrt wird das ID-Token nur, wenn es ausschliesslich technische Angaben, Rollen und Organisation trägt (feste Liste), auch nach einer Erneuerung. Ersetzt die engere Regel aus AM18. Sonst führt das Abmelden über die Seite mit Hinweis (AB7) | Im Test |
| AM23 | Lösen nach einer Änderung am Konto (#477, VK14) | `LinkManagement::unlinkAfterChange()` löst alle Verknüpfungen des Kontos und sperrt das neue Verknüpfen in einer Transaktion. `identity_link_blocks.triggered_by_ids` hält die Personen fest, die das Konto geändert haben, bis neu verknüpft ist oder eines der Konten gelöscht wird; sie geben nicht selbst frei | Im Test |
| AM24 | Name und Adresse nur für ein neues Konto (#489, KONZEPT-ANMELDUNG FA8, AB2) | Ohne die Scopes `profile` und `email` beim Anbieter `ident`: Hinweisseite mit den Texten aus `OffersAccount::accountNotice()`, nur mit einer Rolle in einer Organisation (GR5). Identität der ersten Anfrage und Texte liegen verschlüsselt im Cache (`AccountOffer`), ihre minimalen Tokens getrennt mit eigenem Griff (`IdentClaims::hold()`), beides höchstens 10 Minuten; in der Sitzung stehen nur die Griffe. Die zweite Anfrage verlangt nur die nötigen Scopes, kein `offline_access` und keine neue Anmeldung (`AuthorizationRequest::startAccount()`), gilt nur für diese Seite und einmal. Danach prüft Core Person, Organisation, Rolle und nochmals `accountNotice()`. Die Angaben gehen allein an `provisionWithProfile()`; Zugriffsprüfung und Abmelden nutzen die Tokens der ersten Anfrage. Abbruch und Fehler widerrufen deren Refresh-Token; läuft nur die Frist ab, bleibt es bei Ident bis zu seinem Ablauf gültig, ist im Modul aber nicht mehr lesbar. Ein eigener Abschluss (`completeUsing()`) läuft nach der zweiten Anfrage nicht. Die Seite gilt nur für das beim Öffnen angemeldete Konto (oder niemanden) und endet mit jeder anderen Anmeldung und beim Abmelden. Die Sprache (`locale`) gehört nicht zu den Angaben (GR6). Meldungen der Datenbank beim Speichern ersetzt Core durch `account_not_saved`, weil sie Werte nennen können. Die Modulliste aus Ident folgt erst mit der nächsten Anmeldung, weil das Zugriffstoken nicht aufbewahrt wird. Geänderte Angaben führt Core nicht nach (im Konzept offen) | Im Test |
| AM25 | Token ohne Rolle, gewechselte Organisation (#487, OA4 bis OA8) | `IdentClaims::assertAccepted()` vor dem Anlegen, Verknüpfen und Anmelden: ohne Rolle nur mit `eduksx.federation.login_only`, nie aus dem Token abgeleitet. In diesem Betrieb gelten Rollen und Organisation aus dem Token nie und fehlen im Zustand der Sitzung; das ID-Token für das Abmelden bleibt unverändert und verschlüsselt. Er legt dann nie ein Konto an, auch nicht über `provision()`, und protokolliert keine Organisation. Ident muss die Anwendung ebenfalls als «nur Anmeldung» führen: Ein Token, das mehrere Organisationen nennt, wird auch hier abgewiesen. Gäste mit einer Rolle melden sich mit einem verknüpften Konto an, erhalten aber nie ein neues. Bei jeder Erneuerung gilt die Organisation der Sitzung; sonst endet sie (`IdentClaims::ENDED`), und die Middleware antwortet, ohne die Anfrage auszuführen | Im Test |
| AM26 | Gelöste Identität (#497, VK4, VK5, VK14 a bis d) | Tabelle `identity_link_block_identities`: Konto, Aussteller, HMAC über Aussteller und Subjekt mit eigenem Zweck (`PseudonymousKey`), Ablauf nach 12 Monaten (Lauf täglich 02:55). `IdentityLinks::identityBlock()` vor der Hinweisseite, vor dem Anlegen nach der zweiten Anfrage und vor `provisionWithProfile()`; Grund `identity_blocked`, Meldung wie OA8. Auch mit gültiger Freigabe entsteht kein neues Konto: Die Anmeldung führt ohne Hinweisseite zur Bestätigung des bisherigen, und `IdentityLinks::link()` weist jedes andere Konto ab (VK4 a, E116). `ident_reconciliation_marks.confirmed_by_ids` nennt, wer gehaltene Läufe freigegeben hat | Im Test |
| AM27 | Zugang über die Kontoverwaltung (#500, VK4 b und d) | Tabelle `identity_link_requests` (HMAC von Identität und Code, Entscheid, höchstens 7 Tage; Lauf täglich 02:55), dazu `involved_ids` und `released_to_id` in `identity_link_blocks`. Anfrage auf der Bestätigungsseite, ab Werk aus (`eduksx.federation.link_requests`; `verknuepfen/anfrage`, `FederatedLogin::requestConfirmation()`), Entscheid mit `LinkManagement::confirmLink()`, `allowNewAccount()` oder `releaseTo()` und `agreeToTarget()`. Höchstens 5 falsche Codes in 5 Minuten je handelnde Person. Der Entscheid legt nichts an; das geschieht mit der nächsten Anmeldung | Im Test |
| AM28 | Ident stellt kein Token aus (#504, OA4, OA8) | Antwort 403 des Token-Endpunkts, nur Anbieterart `ident`: Grund `token_refused` mit demselben Text wie `no_assignment` und `organization_mismatch`. Belegt im Quelltext von Zitadel 4.22.1 und der Brücke: Eine Ablehnung ergibt 403, ein falsches Geheimnis oder ein verbrauchter Code 400 oder 401. Auf test noch zu bestätigen. Der Text nennt keine Ursache, die der Core nicht kennt | Im Test |
| AM29 | Anzeige der Organisation, Sitzungen nach dem Zurückspielen (#464, #460; OA9, AB10) | `IdentClaims::sessionOrganization()`: Kennung aus dem geprüften Zustand der laufenden Sitzung, null bei anderer Person, lokaler Sitzung und «nur Anmeldung»; kein Name in der Sitzung und in den Claims. Einzige Ausnahme ist das verschlüsselte ID-Token für das Abmelden (AB1), auch während des Hinweises vor dem Anlegen eines Kontos (AM24): Es kann den Namen der Organisation enthalten und wird nie ausgewertet. Die Kennung bleibt bis zur Erneuerung des Tokens stehen (OA6, #524). Sicherungen enthalten weder Sitzungen noch Cache, gleich wie die Tabellen heissen. `BackupRestore` beendet die Sitzungen direkt nach dem Ersetzen der Tabellen, vor Löschregister und Schritten des Moduls (#524); der Cache des laufenden Systems bleibt, ohne Sitzung führt kein Weg zu den Zuständen darin, sie verfallen nach höchstens 12 Stunden | Im Test |
| AM30 | Dienste mit Token von Ident (#445, #446, #449, #454; KONZEPT-ROLLEN §8i, Rollenkonzept E118) | `AccessTokenVerifier`: genau ein Kontext, leeres `modules`, passende `eduksx_orgs`, keine Angaben zu einer Person. `IdentServiceTokens`: zulässige Organisationen der Instanz, Plattformkontext nur mit Schalter, dann Sperrstand. Codes im Protokoll: `service_organization`, `service_blocked` (401), `state_stale`, `state_disabled` (503). `ServiceAccessLog`: Fachrechte einzeln, technische je Stunde, Frist 12 Monate bzw. 5 Jahre (E81). Vor dem produktiven Einschalten mit Ident auf test erproben | Im Test |
| AM31 | Anderes Konto nach einer Abweisung (#508) | Nur bei den Gründen mit der gemeinsamen Meldung nach OA8 (`token_refused`, `no_assignment`, `organization_mismatch`, `identity_blocked`), nie bei Ausfall oder Einrichtungsfehler: `Federation::OTHER_ACCOUNT` mit der Adresse `…/{anbieter}?konto=waehlen`. Diese Anmeldung schickt `prompt=select_account`; der Wert steht in der Dokumentation von Zitadel, mit der Brücke von Ident auf test noch zu erproben. Übergeht der Anbieter ihn, bleibt es beim heutigen Verhalten. Eine neu verlangte Anmeldung (#396) geht vor. Verknüpfen und Bestätigung bleiben unverändert; wer schon angemeldet ist, erhält den Link nicht | Im Test |
| AM32 | Bestätigung von Schritt 2 festhalten (#517, KONZEPT-ANMELDUNG VK4 h) | `identity.unlinked` nennt beim Bestandsabgleich `confirmation`: `automatic` (Folgelauf), `person` (gehaltener Lauf freigegeben) oder `unknown`. Je bestätigende Person steht `identity.unlink_confirmed` mit derselben Vorgangsnummer `case` und ihr als handelnder Person: So gelten Auskunft, Halt und Löschung auch für sie. Ist ihr Konto inzwischen gelöscht, bleibt `person` ohne Namen. Beginnt die Frist nach einer Wiederherstellung oder einem Wechsel der Stand-Kennung neu, bleiben die Bestätigenden vermerkt, weil die Notbremse diese Vermerke nicht noch einmal zählt. Bei `unknown` weist der Core jeden Entscheid anstelle der Person ab. `LinkManagement::mayDecide()` sagt dem Modul, ob die angemeldete Person entscheiden darf, ohne zu nennen, wer beteiligt war. Abgewiesene Versuche nach VK4 d und e tragen keine Organisation aus dem Token (`identity.link_refused`); angenommene tragen sie nach AI1 | Im Test (#517) |
| AM33 | Zwei Notfallkonten (#352, KONZEPT-ANMELDUNG NK1 bis NK6, PK5) | Herausgelöst aus dem Ablauf der Registry (#432). `Federation\EmergencyAccounts` ist die Schnittstelle zum Kontomodell, `EmergencyAccess` prüft die Bereitschaft: besteht, nicht gesperrt, nie verknüpft, Einmalcode oder Passkey, kein synchronisierbarer Passkey, zwei verschiedene Funktionsadressen. Der Riegel `emergencyAccountsReady()` des Moduls gilt zusätzlich. Kann der Core die Konten nicht zählen, schaltet er nicht um. `eduksx:notfallkonto` zeigt Zugangsdaten einmal und speichert erst nach richtigem Code; ein bestehendes Konto behält seine Kennung. Wo der Core die feste Rolle führt (F108 p), entzieht Zurücksetzen sie zuerst und setzt sie neu; gelten lokale Plattformrollen nicht, geht Zurücksetzen trotzdem. Sperren geht immer. Ereignisse `breakglass.*` mit Nummer und Modus, 1 Jahr (NK6); falscher Code: jeder Versuch im Protokoll, Meldung höchstens einmal je Stunde. Ein Fehler beim Versand hält nichts auf und steht ohne Adresse als `breakglass.notice_failed` im Protokoll. Ist das Protokoll selbst gestört, gehen Anmelden, Sperren und die Meldung trotzdem (gewählt am 23.12.2026, weil der Notfall sonst am Protokoll scheitert; NK4 verlangt den Eintrag; bestätigt am 25.12.2026, Nachtrag in EduKSX-Architektur #448). Ein weiteres Konto, das das Modul als Notfallkonto meldet, erscheint mit Nummer 0 als «nicht vorgesehen» | Im Test |
| AM34 | Neue Anmeldung nach unvollständiger Abmeldung (#518, KONZEPT-ANMELDUNG AB7) | Bestätigt Ident die Abmeldung nicht, merkt sich die Sitzung des Browsers den Anbieter, und die nächste Anmeldung verlangt `prompt=login`. Der Vermerk fällt erst, wenn der Rücksprung eine neue Anmeldung belegt, und überdauert das Abmelden bei einem anderen Anbieter. Er enthält nur den Schlüssel des Anbieters und endet mit der Sitzung; danach schützt nur noch der Hinweis aus AB7. Nur bei Ident: Andere Anbieter belegen eine neue Anmeldung nicht zuverlässig, dort bliebe die Person ausgesperrt | Im Test |
| AM35 | Neue Anmeldung nach dem Ende der Sitzung (#538) | Endet eine über Ident angemeldete Sitzung, ohne dass Ident die Abmeldung bestätigt hat (Leerlauf, Höchstdauer, von Laravel weggeräumt), verlangt die nächste Anmeldung im selben Browser `prompt=login`, auch am eigenen Gerät (Entscheide von Markus vom 28.12.2026). Den Vermerk trägt das Cookie `eduksx_open_login`: nur der Schlüssel des Anbieters, verschlüsselt, `HttpOnly`, 30 Tage; Ident bestätigt die Abmeldung: gelöscht. Andere Anbieter und lokale Sitzungen erhalten keines | Im Test |
| AM36 | Neue Anmeldung vor der Bestätigung eines bestehenden Kontos (#426) | Galt beim Anbieter nur eine schon offene Sitzung (`auth_time` vor dem Start, Toleranz `leeway`, oder kein `auth_time`), beginnt die Anmeldung mit `prompt=login` neu, bevor eine offene Verknüpfung entsteht, auch von der Hinweisseite aus. Das Token der ersten Anmeldung wird widerrufen. In der Sitzung steht nur ein pseudonymes Merkmal der Identität: Dieselbe Person kommt danach direkt zur Bestätigung, für eine andere gelten die gewöhnlichen Regeln. Fehlt der Beleg auch dann, endet die Anmeldung mit `login_not_fresh`, nie im Kreis. Google kennt `prompt=login` nicht und liefert `auth_time` nur auf Verlangen; dort gilt die ausdrückliche Wahl des Kontos (`prompt=select_account`). Verknüpfte und neue Konten: unverändert | Im Test |
| AM37 | Rücksprung ohne lokales Konto (#514) | `Federation\LoginReturn` ist der einzige Weg, einen Rücksprung auszuwerten; `FederationController::callback()` und `Federation::receive()` bauen darauf auf. `receive()` liefert `ProviderLogin` und widerruft das Refresh-Token immer, auch nach einem Fehler. Konto, Sitzung, Sperren und Protokoll bleiben Sache der Anwendung | Im Test |
| AM38 | Notfallkonto: Protokoll und Meldung zugleich gestört (#549, KONZEPT-ANMELDUNG NK4) | Eintrag `critical` `eduksx.emergency.unnoticed` mit Ereignis und Nummer im Anwendungsprotokoll; dazu hält eine Datei im Ablageordner nur den Zeitpunkt fest, höchstens 30 Tage und 100 Einträge, je Server. Systemprüfung und Kennzahl zeigen sie, die Kennzahl auch bei gestörter Datenbank. Gilt auch ohne eingerichtetes Sicherheitsprotokoll. Ein gestörtes Anwendungsprotokoll hält die Anmeldung nicht auf. Nachgeführt wird von Hand nach NK4, nie im Sicherheitsprotokoll. Deckt auch #682 ab (Wunsch aus EduKSX-Architektur #524) | Im Test |
