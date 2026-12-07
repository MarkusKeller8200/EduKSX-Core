# Testen – EduKSX-Core

Testsuite für alle Bausteine von Core (#99, freigegeben 07.12.2026). Jeder Bereich unter `src/` hat Tests in festen
Suiten, die CI prüft die Abdeckung je Bereich, nachts laufen echte Anbieter, Mutationstests und die Module.

## Suiten

| Suite | Ordner | Inhalt | braucht | läuft |
|---|---|---|---|---|
| `unit` | `tests/Unit/<Bereich>` | reine Logik ohne Laravel-App | – | jeder Push |
| `feature` | `tests/Feature/<Bereich>` | Baustein im Testbench-Laravel mit DB, Routen, Befehlen | SQLite bzw. PostgreSQL | jeder Push |
| `vertrag` | `tests/Vertrag/<Bereich>` | Konformität, Schemas, problem+json, Steckbrief, Bausteinmatrix | – | jeder Push |
| `integration` | `tests/Integration/<Bereich>` | echte Protokolle gegen Dienste in Docker (SMTP, HTTP) | `compose.test.yaml` | jeder Push |
| `extern` | `tests/Extern/<Bereich>` | echte Anbieter mit Testkonten | Umgebung `test-extern` | Nachtlauf |

`composer test` führt `unit`, `feature` und `vertrag` aus (ohne Dienste). Ohne Dienste wird `integration` lokal
übersprungen; in der CI (`CI` gesetzt) oder mit `EDUKSX_TEST_DIENSTE=1` schlägt ein fehlender Dienst fehl.

Dazu kommen:
- **Architekturregeln** (`tests/Vertrag/Kern/ArchitekturRegeln.php`, phpat in `composer analyse`): `src/` hängt nicht
  von `tests/` ab, kennt keinen Fachcode von Modulen (`App\…`, andere `EduKSX\…`), Testhilfen (`Testing`, PHPUnit,
  Testbench) nur in Tests.
- **Mutationstests** mit [Infection](https://infection.github.io/) (`infection.json5`): nachts vollständig, im PR nur für
  geänderte Dateien (Anmerkungen, keine Pflichtprüfung).

## Pflicht je Baustein

`tests/bausteine.php` nennt jeden Bereich mit Pflicht-Suiten, Mindestabdeckung (`abdeckung`) und Mindest-MSI (`msi`).
`tests/Vertrag/Kern/BausteinMatrixTest.php` scheitert, wenn

- ein Ordner oder eine Datei unter `src/` keinem Bereich gehört,
- ein Bereich in einer Pflicht-Suite keine `*Test.php` hat,
- ein Testordner keinem Bereich entspricht.

`bin/eduksx-coverage --bereiche=tests/bausteine.php` (in `composer test:coverage`) prüft die Abdeckung je Bereich
zusätzlich zu den 80 % über ganz `src/`; `bin/eduksx-msi` den Anteil erkannter Mutationen je Bereich.

**Neuer Baustein:** Ordner `src/<Bereich>/`, Zeile in `tests/bausteine.php`, Tests in jeder Pflicht-Suite unter
`tests/<Suite>/<Bereich>/` (Namensraum `EduKSX\Core\Tests\<Suite>\<Bereich>`).

## Lokal

### Testplattform mit einem Befehl

Für macOS/Linux `./testplattform.sh`, für Windows `testplattform.cmd` (auch per Doppelklick; ruft `testplattform.ps1`
auf). Nötig sind nur Git und Docker (Docker Desktop oder OrbStack); PHP, Composer und OpenSSL laufen im Container.
Das Skript holt den neuesten Stand (`git pull --ff-only`), baut den PHP-8.5-Container, führt `composer install` aus und
startet PostgreSQL, Mailpit und WireMock. Am Ende stehen die Adressen der Dienste.

| macOS/Linux | Windows | Was |
|---|---|---|
| `./testplattform.sh` | `testplattform.cmd` | pull, bauen, Dienste starten |
| `./testplattform.sh test` | `testplattform.cmd test` | dazu alle Suiten ausser `extern` (wie `composer test:alles`) |
| `./testplattform.sh stopp` | `testplattform.cmd stopp` | Dienste beenden |
| `./testplattform.sh status` | `testplattform.cmd status` | laufende Dienste anzeigen |
| `--ohne-pull` | `-OhnePull` | ohne `git pull` |

`.gitattributes` hält Shell-Skripte und `tests/dienste/` auch unter Windows bei LF, sonst scheitern sie im Container.

### Einzelne Befehle

| Befehl | Was |
|---|---|
| `composer test` | `unit`, `feature`, `vertrag` mit SQLite |
| `DB_CONNECTION=pgsql composer test` | dasselbe mit PostgreSQL (`DB_HOST` usw.) |
| `composer dienste:start` / `dienste:stopp` | PostgreSQL 18, Mailpit, WireMock aus `compose.test.yaml` |
| `composer test:integration` | Suite `integration` gegen die laufenden Dienste |
| `composer test:alles` | Dienste starten, alles ausser `extern` in einem PHP-8.5-Container (nur Docker nötig) |
| `composer test:mutation` | Infection und MSI je Bereich (Infection im `PATH`, pcov) |
| `composer test:extern` | echte Anbieter, nur mit `EDUKSX_EXTERN_*` |

In der Cloud-Sitzung (nur PHP 8.3, kein pcov): Dienste mit `docker compose … up -d`, Tests mit
`docker run --rm --network host -v $PWD:/app -w /app php:8.5-cli php vendor/bin/phpunit --testsuite integration`.

### Dienste (`compose.test.yaml`)

| Dienst | Adresse | Zweck |
|---|---|---|
| `postgres` | 5432, `core`/`core`, DB `core_test` | PostgreSQL 18 (CI zusätzlich 17) |
| `mailpit` | SMTP 1025, API 8025 | SMTP ohne Verschlüsselung und mit STARTTLS, Anmeldung `eduksx`/`test-passwort` |
| `mailpit-tls` | SMTP 1465, API 8026 | SMTP mit SSL/TLS ab Verbindungsaufbau |
| `wiremock` | 8080 | Attrappe für Microsoft Entra ID, Graph, Google OAuth und Gmail-API; Tests legen ihre Antworten selbst an |

Zertifikate erzeugt `tests/dienste/zertifikate.sh` (eigene Test-CA unter `build/test-tls/`, nicht im Repo). Core vertraut
ihr über `eduksx.mail.smtp_ca_file` (`EDUKSX_MAIL_SMTP_CA_FILE`, auch für interne Mailserver nutzbar). Die Adressen von
Microsoft und Google stehen in `eduksx.mail.endpoints` und werden nur in Tests umgestellt. Abweichende Adressen der
Dienste: `EDUKSX_TEST_SMTP_HOST`, `_SMTP_PORT`, `_SMTPS_HOST`, `_SMTPS_PORT`, `_MAILPIT_API`, `_MAILPIT_TLS_API`,
`_WIREMOCK`, `_TLS_CA`.

## CI

- **`tests`** (Pflichtprüfung, jeder Push und PR): `composer ci:check` mit SQLite (Version, Schemas, Pint, PHPStan Stufe 8
  mit Architekturregeln, Suiten `unit` bis `integration` mit Abdeckung je Bereich), danach dieselben Suiten mit
  PostgreSQL 18. Job `postgres-17` prüft PostgreSQL 17, `mutation-pr` die geänderten Dateien.
- **`tests-nacht`** (täglich 02:30 Uhr, von Hand, und wenn `VERSION` auf main ändert): `extern`, `mutation` (nicht bei
  `VERSION`) und `module` (Glossary, Ident, Registry gegen Core aus main, unter der Version, die das Modul verlangt). Ein
  Fehler in `module` ist ein Hinweis, keine Sperre. Ein fehlgeschlagener geplanter Lauf legt das Issue «Nachtlauf
  fehlgeschlagen» an. `release.yml` wartet auf `tests` und `tests-nacht` (`versionierung.release_nach`).

### Testkonten für `extern`

Projektverantwortliche:r legt die Umgebung **`test-extern`** an (Settings › Environments) und trägt als Secrets ein:

| Secret | Inhalt |
|---|---|
| `EDUKSX_EXTERN_MS_TENANT`, `_MS_CLIENT_ID`, `_MS_CLIENT_SECRET` | App-Registrierung im Microsoft-365-Testmandanten mit `Mail.Send` (Absender) und `Mail.Read` (Empfänger) |
| `EDUKSX_EXTERN_MS_FROM`, `_MS_TO` | Absender- und Empfangspostfach im Testmandanten |
| `EDUKSX_EXTERN_GOOGLE_SERVICE_ACCOUNT` | Schlüsseldatei (JSON) eines Dienstkontos mit domänenweiter Delegation für `gmail.send` und `gmail.readonly` |
| `EDUKSX_EXTERN_GOOGLE_FROM`, `_GOOGLE_TO` | Absender- und Empfangspostfach der Google-Workspace-Testdomain |

Fehlen sie, werden die Tests übersprungen (sichtbar in der Zusammenfassung des Laufs).

## Testdaten

Nur erfundene Daten (Regel in `AGENTS.md`): Faker, feste Grenzfälle unter `tests/Fixtures/<Bereich>/` (z. B.
`Mail/xss-signaturen.txt`), Prüfvektoren aus Normen. Echte Dienste und Testkonten ja, echte Personendaten nein.
