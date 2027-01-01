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
- **Mutationstests** mit [Infection](https://infection.github.io/) (`infection.json5`, Version 0.35.16 fest): nachts
  vollständig in Teilen je Bereichsgruppe (siehe «Mutationstests im Nachtlauf»), im PR nur für geänderte Dateien
  (Anmerkungen, keine Pflichtprüfung).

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

### Testplattform mit einem Befehl (Mac und Windows)

Braucht nur Git und Docker (Docker Desktop oder auf dem Mac ohne Admin-Rechte Colima), kein PHP. Holt den neuesten Stand (`git pull`), baut das PHP-Image (PHP 8.5,
pdo_pgsql, pcov), erzeugt die Test-Zertifikate, installiert die Abhängigkeiten und startet die Dienste.

| | macOS / Linux | Windows (PowerShell) |
|---|---|---|
| holen, bauen, starten | `bash tests/dienste/testplattform.sh` | `powershell -ExecutionPolicy Bypass -File tests\dienste\testplattform.ps1` |
| dazu alle Tests | `bash tests/dienste/testplattform.sh test` | `… testplattform.ps1 test` |
| dazu der Testhost für die Test-UI | `bash tests/dienste/testplattform.sh ui` | `… testplattform.ps1 ui` |
| beenden | `bash tests/dienste/testplattform.sh stopp` | `… testplattform.ps1 stopp` |

Danach: Mailpit unter http://localhost:8025 (SSL/TLS 8026), WireMock unter http://localhost:8080, PostgreSQL auf 5432.

### Test-UI für die Bausteine (#108)

Core hat keine eigene Oberfläche. Die Test-UI liegt in EduKSX-UI (Testseite, Gruppe «Core», EduKSX-UI #129) und spricht
die echten Endpunkte über den **Testhost** an: eine kleine Laravel-Anwendung (Orchestra Testbench, `tests/Testhost/`)
mit Core und Testwerten, Dienst `testhost` im Profil `ui` von `compose.test.yaml`.

1. In EduKSX-Core: `bash tests/dienste/testplattform.sh ui` (Windows: `… testplattform.ps1 ui`).
2. In EduKSX-UI: `./start.sh` (Windows: `.\start.ps1`), dann `http://127.0.0.1:4180/#/core-mail`, Daten «Core-Testhost».
   Der lokale Server leitet `/core/…` an `http://127.0.0.1:8000` weiter (`EDUKSX_CORE_URL`).
3. Testmails erscheinen in Mailpit (http://localhost:8025); Microsoft und Google gehen an die WireMock-Attrappe.

Der Testhost legt beim ersten Start drei Verbindungen an: «Mailpit (Testplattform)» als Standard, «Microsoft 365
(Attrappe)» und «Google Workspace (Attrappe)», beide inaktiv. Für eigene Google-Verbindungen liegt der Schlüssel eines
erfundenen Dienstkontos unter `build/testhost/dienstkonto-test.json`. Tabellen im PostgreSQL-Schema `testhost`, getrennt
von den Tests. Die Suite `integration` setzt WireMock zurück; danach `testplattform.sh ui` erneut ausführen.

`GET /admin/system-overview` liefert den Systemzustand in der Form der gemeinsamen Seite (`SystemOverview::page()`, #644), ohne
Werte der Umgebung. **Entscheid zu #644 Nr. 2:** Anmeldung, Konten, Rechte und Rollen, Einstellungen sowie Historie und
Sicherheitsprotokoll erhalten im Testhost keine JSON-Adressen, erfundene Konten braucht er darum nicht. Der Core liefert diese
Seiten selbst, hinter einer Anmeldung mit Sitzung und CSRF-Schutz. Eigene Adressen ohne Anmeldung zeigten nicht, wie der echte Core
antwortet, und wären eine Vorlage für offene Endpunkte mit Personendaten. EduKSX-UI zeigt diese Seiten mit Beispieldaten.

**Nur für Tests:** Die Endpunkte des Testhosts sind ohne Anmeldung (Middleware `api`) und nur auf `127.0.0.1:8000`
erreichbar. Nie auf einem Server starten.

### Einzelne Befehle

| Befehl | Was |
|---|---|
| `composer test` | `unit`, `feature`, `vertrag` mit SQLite |
| `DB_CONNECTION=pgsql composer test` | dasselbe mit PostgreSQL (`DB_HOST` usw.) |
| `composer dienste:start` / `dienste:stopp` | PostgreSQL 18, Mailpit, WireMock aus `compose.test.yaml` |
| `composer test:integration` | Suite `integration` gegen die laufenden Dienste |
| `composer test:alles` | wie `testplattform.sh test` |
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
| `testhost` (Profil `ui`) | 127.0.0.1:8000 | Core mit Testwerten für die Test-UI in EduKSX-UI (#108) |
| `pgbouncer` (Profil `pgbouncer`) | 127.0.0.1:6432 | Verbindungspool `transaction` für `PgBouncerTest` (#566); mit `EDUKSX_TEST_PGBOUNCER=pgbouncer:6432`, sonst übersprungen; in der CI startet ihn `tests.yml` (#619) |

Zertifikate erzeugt `tests/dienste/zertifikate.sh` (eigene Test-CA unter `build/test-tls/`, nicht im Repo). Core vertraut
ihr über `eduksx.mail.smtp_ca_file` (`EDUKSX_MAIL_SMTP_CA_FILE`, auch für interne Mailserver nutzbar). Die Adressen von
Microsoft und Google stehen in `eduksx.mail.endpoints` und werden nur in Tests umgestellt. Abweichende Adressen der
Dienste: `EDUKSX_TEST_SMTP_HOST`, `_SMTP_PORT`, `_SMTPS_HOST`, `_SMTPS_PORT`, `_MAILPIT_API`, `_MAILPIT_TLS_API`,
`_WIREMOCK`, `_TLS_CA`.

## CI

- **`tests`** (Pflichtprüfung, jeder Push und PR): `composer ci:check` mit SQLite (Version, Schemas, Pint, PHPStan Stufe 8
  mit Architekturregeln, Suiten `unit` bis `integration` mit Abdeckung je Bereich), danach dieselben Suiten mit
  PostgreSQL 18. Job `postgres-17` prüft PostgreSQL 17, `mutation-pr` die geänderten Dateien.
- **`tests-nacht`** (täglich 02:30 Uhr, von Hand, und wenn `VERSION` auf main ändert): `extern`, die Mutationstests
  (nicht bei `VERSION`) und `module` (Glossary, Ident, Registry gegen Core aus main, unter der Version, die das Modul verlangt). Ein
  Fehler in `module` ist ein Hinweis, keine Sperre. Ein fehlgeschlagener geplanter Lauf legt das Issue «Nachtlauf
  fehlgeschlagen» an. `release.yml` wartet auf `tests` und `tests-nacht` (`versionierung.release_nach`).

### Mutationstests im Nachtlauf (#370)

Ein einziger Infection-Lauf über ganz `src/` dauerte am 18.12.2026 86 Minuten (14 229 Mutationen); ein Bereich knapp
unter seiner Grenze machte danach alles rot, die Wiederholung kostete wieder die volle Zeit. Darum läuft die Mutation in
Teilen (Architektur 273, Variante A):

1. **`mutation (Vorlauf)`** misst die Abdeckung einmal (`--coverage-xml`, `--log-junit`, Artefakt `mutation-abdeckung`)
   und bildet die Gruppen mit `php bin/eduksx-msi gruppen --teile=20 --abdeckung=build/coverage`.
2. **`mutation (<Gruppe>)`** je Gruppe ein Job (`fail-fast` aus): Infection mit `--filter` auf die Pfade der Gruppe und
   `--coverage=build/coverage --skip-initial-tests --only-covering-test-cases`: je Mutation laufen nur die Tests, die ihre
   Zeile abdecken, nicht die ganzen Testklassen (#386). Der Job prüft die MSI-Grenze der ganzen Bereiche in seiner Gruppe
   selbst (`--pruefen=…`) und legt seinen Bericht als Artefakt `mutation-teil-<kennung>` ab.
3. **`mutation (MSI je Bereich)`** fasst alle Teilberichte zur Tabelle zusammen (`--vollstaendig`): prüft alle Grenzen,
   auch die geteilter Bereiche, und meldet einen Bereich ohne Bericht als «FEHLT».

**Gruppen nach gemessener Laufzeit (#386):** Der Schlussjob hält je Datei und Mutator fest, wie viele Sekunden die Testläufe
der Mutationen dauerten (`build/speicher/dauer.json`, im selben Actions-Cache wie der Speicher), umgerechnet auf die Zeit, die der Teil wirklich
brauchte (`laufzeit.txt` im Artefakt). Der nächste Vorlauf, auch
der Volllauf, bildet daraus Gruppen von höchstens 1500 Sekunden (`SEKUNDEN`), bei drei Prozessen gut 8 Minuten; langsame Runner brauchen bis zur Hälfte mehr. Eine
Datei, die allein schwerer ist, wird nach Mutatoren geteilt: Alle Teile bis auf den letzten nennen ihre Mutatoren
(`--mutators`), der letzte läuft mit einer Konfiguration ohne diese (`eduksx-msi konfiguration --ohne=…`). So fällt keine
Mutation weg, auch wenn Infection neue Mutatoren mitbringt. Neue Dateien zählen mit einer Schätzung aus der Abdeckung.
Vollläufe vom 25.12.2026: vorher brachen zwei Teile nach 40 Minuten ab; nach Messung geteilt (Ziel 1800 Sekunden) brauchte
der längste Teil 16 Minuten. Mit dem Ziel 1500 Sekunden waren es am 26.12.2026 noch 14,6 Minuten. Der Anteil in `Access` schwankt zwischen gleichen Läufen um gut
einen Prozentpunkt (74,3 bis 75,5 %).

Ohne Messung (erster Lauf, verfallener Cache): Jede Datei wird gewichtet mit der Laufzeit der Tests, die ihre Zeilen abdecken (aus `coverage-xml` und
`junit.xml` des Vorlaufs); so viel muss Infection je Mutation schlimmstenfalls laufen lassen. Eine zentrale Datei wie
`Access/Assignments.php` wiegt darum weit mehr als ihre Zeilenzahl. Ziel je Gruppe ist Gesamtgewicht / `--teile`.
Leichte Bereiche werden je Schicht (`basis`, `dienste`, `fach`, `einstieg`) zu möglichst wenigen, ausgeglichenen
Gruppen zusammengefasst und prüfen ihre Grenze im Teil. Ein schwererer Bereich (heute `Access`) wird nach Dateien geteilt;
seine Grenze prüft erst der Schlussjob. Die Gruppen passen sich dem Code von selbst an; eine Datei unter `src/` ohne
Bereich in `tests/bausteine.php` stoppt den Vorlauf. Ziel höchstens 15 Minuten je Teil (`TEILE` im Vorlauf anpassen).
Probeläufe vom 18.12.2026: nach Zeilen geteilt lagen die Teile zwischen 4 und 36 Minuten, gewichtet (18 Teile) zwischen
1 und 24 Minuten, gesamt 26 statt geschätzt über 120 Minuten.

**Nur Geändertes neu mutieren (#382, Variante B):** Der Vorlauf bildet je Bereich einen Schlüssel aus allem, was sein
Ergebnis ändern kann: Quellen des Bereichs und seiner Abhängigkeiten (`bin/bereiche.php`), Tests des Bereichs und aller
Bereiche, die ihn nutzen, gemeinsame Testhilfen unter `tests/` (z. B. `TestCase.php`, `Testhost/`, `dienste/`),
`composer.lock`, `infection.json5`, `phpunit.xml` sowie die Versionen von Infection und PHP. Steht derselbe Schlüssel
im Speicher des letzten Laufs (Actions-Cache `mutation-speicher-*`, Zähler je Bereich in `msi.json`), übernimmt der Vorlauf das
Ergebnis und der Bereich kommt in keine Gruppe. Der Schlussbericht zählt übernommene Bereiche mit (Vermerk
«übernommen»), prüft alle Grenzen und schreibt den Speicher neu; ein Bereich mit ausgefallenem Teil wird nicht
gespeichert und läuft das nächste Mal neu. `CoreServiceProvider.php` zählt nur für `Kern`, sonst würde jede neue
Registrierung alles neu auslösen.

Absicherung gegen einen zu engen Schlüssel: **sonntags** und von Hand mit **`voll`** läuft alles ohne übernommene Ergebnisse. Ein
Bereich unter seiner Grenze bleibt rot, bis sich sein Schlüssel ändert (Tests ergänzt) oder der nächste Volllauf kommt.

Ein roter Teil: im Lauf «Re-run failed jobs» wählt nur diesen Teil und den Schlussjob neu. Lokal eine Gruppe nachstellen:
`infection --filter=src/Service/ --threads=max --only-covering-test-cases` und `php bin/eduksx-msi build/infection.json --pruefen=Service`.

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
