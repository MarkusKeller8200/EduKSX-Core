# EduKSX-Core – Projektstand

> Stand 06.12.2026 (2): Meilenstein 0.6.0 «Standards und Qualität» umgesetzt und gemergt (unveröffentlicht):
> `eduksx:module-init` (#63), DB-Standard 1.5 mit Codelisten, Pflichtspalten, Stufe Kanton ZH, Archivangebot und
> deutschen Beschreibungen (#62), ci:check mit PHPStan Stufe 8 und Abdeckung 80 % (#61, gemessen 91.8 %),
> Notfallzugriff (#66).
>
> Stand 06.12.2026: Release 0.5.0 «Konten und Zugang»: erlaubte E-Mail-Domains (#55), Mail-Protokoll (#53), Super-Admin
> ohne `*_sensitive` (#52), Servicekonten (#51), Step-up (#50), Vier-Augen-Vergabe (#49).
>
> Stand 26.11.2026: Release 0.3.0 – Stack PHP 8.5 (#29) und die Bausteine Einstellungen (#31), Protokollierung
> (#33, #35) und Sicherheitsprotokoll (#36). Release 0.4.0: Rechte und Rollen (#39), Anmeldung Stufe 1 (#41), Text mit
> Muster in den Einstellungen (#44). Als Nächstes aus #28: ci:check nach KONZEPT-QUALITAET, DB 1.4/1.5, eduksx:module-init;
> Core 0.3 (OIDC, Token-Prüfung, Standardtabellen) nach dem Zitadel-PoC (EduKSX-Architektur #36). Module:
> [EduKSX-Glossary](https://github.com/MarkusKeller8200/EduKSX-Glossary) und
> [EduKSX-Ident](https://github.com/MarkusKeller8200/EduKSX-Ident) (Ident #8–#13).

## Umgesetzt

| Bereich | Stand | Seit Version | Konzept |
|---|---|---|---|
| Grundgerüst Paket | im Beta-Test | 0.1.0 | EduKSX-Architektur `docs/KONZEPT-CORE.md` |
| HTTP-Basis (problem+json, Request-ID, Kopfzeilen, Abruflimit) | im Beta-Test | 0.1.0 | API-Standard A6, C5–C7 |
| DB-Basis (StrictSchema, lock_version) | im Beta-Test | 0.1.0 | DB-Standard A4, A6 |
| Listen (Cursor, ETag, CORS) | im Beta-Test | 0.1.0 | API-Standard A5, B2, B5, C6 |
| Prüfungen (Spectral-Regelsatz, Konformitätstest) | im Beta-Test | 0.1.0 | API-Standard D3, D8; DB E5 |
| Steckbrief und /health (#13) | veröffentlicht | 0.2.0 | Plattform S5 |
| Empfang S4-Ereignisse, Signer, CloudEvent (#14) | veröffentlicht | 0.2.0 | Plattform S4, SP6 |
| Historie data_changes mit Datenklassen (#15) | veröffentlicht | 0.2.0 | DB-Standard A7, B2 |
| Plattform-Schemas aus spec/ (#16) | veröffentlicht | 0.2.0 | Core C11 |
| Einstellungen und Feature-Schalter (#31) | im Beta-Test | 0.3.0 | KONZEPT-STACK ST5 |
| Protokollierung: JSON, Maskierung, traceparent (#33) | im Beta-Test | 0.3.0 | KONZEPT-PROTOKOLLIERUNG §6, §7 |
| Befristetes Debug je Organisation, Protokollpaket (#35) | im Beta-Test | 0.3.0 | KONZEPT-PROTOKOLLIERUNG §5, §9 |
| Sicherheitsprotokoll, hash-verkettet (#36) | im Beta-Test | 0.3.0 | DB-Standard A7, DB-E7 |
| Rechte und Rollen, Matrix eduksx:rollen-rechte (#39) | im Beta-Test | 0.4.0 | KONZEPT-ROLLEN RO1, RO2, §8 |
| Anmeldung Stufe 1: TOTP, Codes, Passwortregeln, Versuche, Sitzung (#41) | im Beta-Test | 0.4.0 | KONZEPT-ANMELDUNG §3, AN5 |
| Erlaubte E-Mail-Domains `accounts.allowed_domains` (#55) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN (Registry) |
| Mail-Protokoll ohne Inhalt (#53) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD11 |
| Super-Admin ohne `*_sensitive` (#52) | im Beta-Test | 0.5.0 | KONZEPT-ROLLEN RO3, ADMIN AD9 |
| Servicekonten (#51) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD16 |
| Step-up mit TOTP (#50, optional) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD8 |
| Vier-Augen-Vergabe sensibler Rollen (#49, optional) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD6/AD7, U32 |
| Modul-Grundgerüst `eduksx:module-init` (#63) | gemergt, unveröffentlicht | – | KONZEPT-MODULVORLAGE 4.2 |
| Codelisten Sprachen, Schulstufen, Zyklen, Kantone (#62) | gemergt, unveröffentlicht | – | DB-Standard E4, DB-E17 |
| Pflichtspalten je Tabellenart im Konformitätstest (#62) | gemergt, unveröffentlicht | – | DB-Standard A3a, DB-E14 |
| Stufe Kanton ZH, `classification` im Steckbrief (#62) | gemergt, unveröffentlicht | – | DB-Standard B2, DB-E19 |
| Archivangebot «anbieten, dann löschen» (#62) | gemergt, unveröffentlicht | – | DB-Standard B3, DB-E20 |
| Deutsche Beschreibungen, DB-Standard 1.5 mit Versionsbindung (#62) | gemergt, unveröffentlicht | – | DB-Standard A8, E5 |
| ci:check: PHPStan Stufe 8, Abdeckung 80 % (#61) | gemergt, unveröffentlicht | – | KONZEPT-QUALITAET QZ3 |
| Notfallzugriff auf `*_sensitive` (#66) | gemergt, unveröffentlicht | – | KONZEPT-ROLLEN RO3 |

## Offen bzw. geplant

- Release 0.6.0 (nach Freigabe); Glossary und Registry auf die Bausteine aus 0.5.0 und 0.6.0 umstellen (DB-Standard 1.5
  übernehmen: `eduksx.manifest.standards`, TableKinds, Descriptions, `classification`; Matrix neu erzeugen)
- Tabellen von Core nach A3a angleichen (heute in `TableKinds::CORE` ausgenommen), braucht Migrationen in den Modulen
- Archivangebot: Fristen und Zuständigkeit je Unterlagenart ZU PRÜFEN (#22, Architektur); eCH-0160 erst auf Verlangen
- 0.1.0, 0.1.1 und 0.2.0 veröffentlicht; Meilenstein 0.2.0 geschlossen
- Lizenz der Schemas geklärt: `spec/` steht zusätzlich unter MIT (Architektur PR #56)
- Core 0.3 (nach PoC #36): OIDC-Client und Abmelden, JWT-/Scope-Prüfung, Standardtabellen (C7); Ausnahmeregister im Konformitätstest

## Technik

- Namensraum `EduKSX\Core\`, Quellcode in `src/`, Konfiguration `config/eduksx.php`, Tests in `tests/` (Testbench).
- Prüfen: `composer ci:check` (Version, Schemas, Pint, PHPStan Stufe 8 mit Larastan, Tests mit Abdeckung ≥ 80 % über `bin/eduksx-coverage`; ohne pcov lokal ohne Abdeckung); PostgreSQL: `DB_CONNECTION=pgsql composer test`. Workflow `tests` (PHP 8.5 × SQLite/PostgreSQL 18).
