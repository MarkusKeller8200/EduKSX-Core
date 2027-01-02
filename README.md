# EduKSX-Core

Gemeinsame PHP-Bibliothek eduksx/core für alle Module der EduKSX-Plattform: Bausteine für Fehler, Sicherheitskopfzeilen, Abruflimits, Datenbank-Helfer, Pagination, ETag sowie Konformitätstests nach DB- und API-Standard – für Entwickler:innen der Module.

## Einsatz in einem Modul

Kurzanleitung mit allen Bausteinen: <https://markuskeller8200.github.io/EduKSX-Core/anleitung.html>. Übersicht mit Vorschau und
Pflicht-Angabe: <https://markuskeller8200.github.io/EduKSX-Core/bausteine.html>

```bash
composer require eduksx/core
```

`.env` des Moduls – Schlüssel aus dem [Modulregister](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/REGISTER-MODULE.md):

```dotenv
EDUKSX_MODULE=glossary
```

Fehler als `application/problem+json` in `bootstrap/app.php`:

```php
->withExceptions(fn (Exceptions $exceptions) => \EduKSX\Core\Http\Problem::register($exceptions))
```

Der Service-Provider wird automatisch geladen und setzt für alle Anfragen eine `X-Request-Id` und die
Sicherheitskopfzeilen und – solange das Modul keine eigene `config/cors.php` hat – die CORS-Voreinstellung; das Abruflimit heisst `api` (`throttle:api`, Standard 120/Min.). Seiten und Formulare drosselt ein Modul je Funktion, siehe «Drosselung je Funktion». Konfiguration anpassen:
`php artisan vendor:publish --tag=eduksx-config`.

| Baustein | Klasse | Regel |
|---|---|---|
| Fehler nach RFC 9457, modul-eigene Codes | `Http\Problem` (Ausgabe), `Problem\ProblemException` (Fehler werfen) | API A6 |
| Request-ID | `Http\Middleware\AssignRequestId` | API C7 |
| Sicherheitskopfzeilen | `Http\Middleware\SecurityHeaders` | API C6 |
| Suchmaschinen: `/robots.txt`, `/sitemap.xml` (nur Produktion, nur öffentliche Seiten), `X-Robots-Tag` (ausserhalb der Produktion immer `noindex`) | `Http\SearchIndex`, `Http\Middleware\SearchIndexHeaders` (`eduksx.search_index`, ab Werk aus; `public/robots.txt` des Gerüsts löschen) | Modulvorlage §4.5 S5/S6 |
| Abruflimit je Token bzw. Adresse | `RateLimiter` «api» | API C5 |
| STRICT-Tabellen und CHECK-Regeln | `Database\StrictSchema` | DB A4 |
| Optimistisches Sperren mit `lock_version` | `Eloquent\OptimisticLocking` (409 `conflict`) | DB A6, API B2 |
| Cursor-Pagination (`cursor`, `limit`, `sort`) | `Http\CursorPagination::paginate()` | API A5 |
| Objekt-ETag mit `If-Match` (428/412), Inhalts-ETag mit 304 | `Http\ETag` | API B2, B5 |
| CORS-Voreinstellung: öffentliches Lesen ohne Cookies | `config('eduksx.cors')` | API C6 |
| Gemeinsame OpenAPI-Schemas (`Problem`, `CursorMeta`, Parameter) | `resources/openapi/components.json` | API D3 |
| Spectral-Regelsatz `eduksx` (vorerst Warnungen) | `resources/spectral/eduksx.yaml` | API D3 |
| Konformitätstest für die CI des Moduls | `Testing\AssertsConformance` | DB E5, API D8 |
| Testmatrix für jede Route: ohne Anmeldung, mit fremder Kennung und mit zu tiefer Rolle; das Modul gibt nur Routen, Konten und begründete Ausnahmen an | `Testing\RouteMatrix`, `Testing\AssertsRouteMatrix` | API C10 Nr. 5 |
| Steckbrief `/.well-known/eduksx-module.json` | `Platform\Manifest` (aus `eduksx.manifest`) | Plattform S5 |
| Bereitschaft `/health` (200/503), eigene Prüfungen | `Platform\Health`, `Platform\HealthResult` | Plattform S5, API D6 |
| Empfang von S4-Ereignissen mit Signatur und Idempotenz | `Http\Controllers\ReceivePlatformEvent`, `Events\PlatformEventReceived` | Plattform S4, SP6 |
| Signieren und Prüfen `EduKSX-Signature` (Absender und Empfänger) | `Events\Signer`, `Events\CloudEvent` | SP6 |
| Historie `data_changes` mit Datenklassen | `Data\RecordsDataChanges`, `Data\DataChanges`, `Data\DataClasses` | DB A7, B2 |
| Codelisten Sprachen, Schulstufen, Zyklen, Kantone (Werte, Labels, Regel, CHECK) | `Codes\Languages`, `Codes\SchoolLevel`, `Codes\SchoolCycle`, `Codes\Canton` | DB E4 |
| Stufe Kanton ZH je Datenklasse, höchste Stufe des Moduls | `Data\ZhLevel`, `DataClasses::highestLevel()` | DB B2 |
| Archivangebot «anbieten, dann löschen» (PDF/A + CSV, Prüfsummen, Erinnerung) | `Archive\ArchiveOffers`, `Archive\ArchivePackage` | DB B3 |
| Deutsche Beschreibungen je Tabelle, Spalte und Wert, Kommentar in PostgreSQL | `Data\Descriptions`, `StrictSchema::comment()` | DB A8 |
| Plattform-Schemas aus `spec/` und Prüfung dagegen | `Spec\Schemas`, `resources/spec/` | Core C11 |
| Excel und CSV lesen und schreiben, Download, Schutz gegen Formeln | `Spreadsheet\SpreadsheetReader`, `Spreadsheet\SpreadsheetWriter`, `Spreadsheet\Download` | #96 |
| Text aus PDF lesen, Scan erkennen | `Pdf\PdfText`, `Pdf\PdfDocument`, `Pdf\PdfUnreadable` | #650 |
| Wiederholte API-Anfragen erkennen (`Idempotency-Key`) | `Http\Middleware\HandleIdempotency`, `Http\IdempotencyKeys` | API B3, #655 |
| MCP-Server für KI-Assistenten, nur lesend | `Mcp\McpServer`, `Mcp\ReadTool`, `Mcp\UntrustedContent` | API D5, #651 |
| KI-Aufrufe mit festem Antwortformat, Filter für Personenangaben | `Ai\ModelCall`, `Ai\Provider`, `Ai\ForeignText`, `Ai\PersonalHints` | Core 4.3a, #576 |
| Sicherer Abruf fremder Adressen, nie ins interne Netz | `Fetch\SafeFetch`, `Fetch\FetchRefused`, `Fetch\Addresses` | API G3, #652 |
| Spam-Schutz für öffentliche Formulare (Honeypot oder Turnstile) | `Spam\SpamGuard` | #97 |
| Systemseite: Prüfungen, Umgebung, Versionen | `System\SystemOverview`, `System\SystemChecks`, `System\EnvironmentOverview`, `System\UpdateCheck` | #93 |

### Kern und Zusatz

Core bleibt ein Paket (#165). Der **Kern** gilt immer: Fehlerformat, Listen, ETag, Kopfzeilen, Steckbrief, `/health`,
`/metrics`, Datenklassen, StrictSchema, Rechte, Einstellungen, Sicherheitsprotokoll, Konformitätstest. Ein **Zusatz**
wirkt erst, wenn das Modul ihn einschaltet: Ohne Schalter gibt es keine Routen und keinen eigenen Eintrag im
Zeitplan (Ausnahme Mail-Protokoll, siehe Tabelle), und Migrationen werden nie von selbst geladen, sondern je Bereich
veröffentlicht. Eigene Pakete je Zusatz werden erst mit Core 1.0 geprüft.

| Zusatz | Einschalten | Migrationen (`vendor:publish --tag=`) | Lädt dann |
| --- | --- | --- | --- |
| E-Mail-Versand | `eduksx.mail.routes` mit `eduksx.mail.middleware` | `eduksx-mail-connection-migrations` | Routen `eduksx.mail.*` |
| Mail-Protokoll | `eduksx.mail_log.enabled` (Vorgabe an, schreibt nur mit Tabelle) | `eduksx-mail-migrations` | Listener; der Zeitplan `eduksx-mail-log-prune` läuft immer, damit die Löschfrist auch nach dem Ausschalten gilt |
| Bestätigung mit zweitem Faktor | `eduksx.step_up.routes` | – | Routen `eduksx.step-up*` |
| Auskunft auf Gesuch | `eduksx.admin_pages.pages.disclosure` | `eduksx-disclosure-migrations` | Zeitplan `eduksx-disclosure-requests` |
| Archivangebot | `eduksx.archive_offers.enabled` | `eduksx-archive-migrations` | Zeitplan `eduksx-archive-offers` |
| Rollenanträge | Rollen unter `eduksx.role_requests.roles` | `eduksx-role-request-migrations` | Zeitplan `eduksx-role-requests` |
| Registrierung mit Einladung (#354) | `eduksx.auth.local`, Einstellung `auth.registration` mit Version des Datenschutzhinweises; `AccountProvisioning` binden | `eduksx-account-request-migrations` | Zeitplan `eduksx-account-requests` (stündlich, erst mit Tabelle) |
| Benutzerverwaltung (#95) | `ManagedAccounts` binden, `EDUKSX_ACCOUNT_CONTACT` setzen | `eduksx-account-management-migrations` | Zeitplan `eduksx-account-factor-resets` (alle 10 Minuten, erst mit Tabelle) |
| Passkey-Pflicht für lokale Konten (#424) | Benutzerverwaltung und Passkeys einrichten, `PasskeyAccounts` binden; schaltet sich danach von selbst ein, ausser mit `EDUKSX_PASSKEY_REQUIRED=false` | `eduksx-account-passkey-migrations` | Zeitplan `eduksx-passkey-requirement` (täglich 03:30, erst mit Tabelle) |
| Passkey-Pflicht für Lernende (#424) | `StudentPasskeyAccounts` unter `PasskeyAccounts` binden; die Schule schaltet die Pflicht ein | `eduksx-student-passkey-migrations` | läuft im Zeitplan `eduksx-passkey-requirement` mit |
| Vergessene Passwörter von Lernenden (#677) | `StudentPasskeyAccounts` unter `PasskeyAccounts` binden; die Schule schaltet je Klasse ein | `eduksx-student-password-migrations` | Zeitplan `eduksx-student-passwords` (täglich, erst mit Tabellen) |
| Sperrstand (Rollenmodell, im Aufbau) | `eduksx.access_state.enabled`; Abgleich mit `EDUKSX_IDENT_URL` und `EDUKSX_IDENT_TOKEN` | `eduksx-access-state-migrations` | Listener für `ident.access.changed`; mit Adresse und Token die Zeitpläne `eduksx-access-state` (jede Minute) und `eduksx-access-state-full` (täglich) |
| Zugang ohne Konto (Rollenmodell, im Aufbau) | `eduksx.guest_access.enabled` (`EDUKSX_GUEST_ACCESS`) | `eduksx-guest-access-migrations` | Zeitplan `eduksx-guest-access-prune` (täglich); Erfassung besonders schützenswerter Angaben nur mit `EDUKSX_GUEST_SENSITIVE_ENTRY` |
| Lokale Zuweisungen (Rollenmodell, im Aufbau) | Sperrstand im lokalen Betrieb (`EDUKSX_ACCESS_STATE_LOCAL`) | `eduksx-access-assignment-migrations` (Tabellen `access_assignments`, `access_mappings`, `access_manifest_releases`, `access_custom_roles`) | Zeitplan `eduksx-assignment-review` (täglich, Überprüfung zum Schuljahreswechsel) |
| Empfang von S4-Ereignissen | `EDUKSX_EVENTS_KEYS` | `eduksx-events-migrations` | Route `eduksx.events`, Zeitplan `eduksx-events-prune` |
| Löschlauf (#595) | `eduksx.retention.enabled`, Arten mit `RetentionRun::register()` | keine | Zeitplan `eduksx-retention` (täglich) |
| Senden von S4-Ereignissen (#591) | `eduksx.outbox.enabled` mit Empfängern | `eduksx-outbox-migrations` | Zeitplan `eduksx-outbox`, `eduksx-outbox-prune` |
| Wiederholte Anfragen (#655) | Middleware `eduksx.idempotency` an der Route | `eduksx-idempotency-migrations` | Zeitplan `eduksx-idempotency-prune` (alle 10 Minuten, erst mit Tabelle) |
| MCP-Server (#651) | Paket `laravel/mcp` ab 1.2, `eduksx.mcp.available`, Route mit `McpServer::route()`; danach Einstellung `mcp.enabled` | – | Einstellung `mcp.enabled` |
| PDF lesen (#650) | Paket `poppler-utils` auf dem Server; `eduksx.pdf.enabled` für die Systemseite | – | nichts von selbst |
| Referenzlisten (#676) | Migration installieren, Datenpaket mit `eduksx:referenzdaten` einlesen | `eduksx-reference-migrations` | nichts von selbst |
| Servicekonten | Nutzung von `ServiceAccounts` | `eduksx-service-account-migrations` | nichts von selbst |
| Passkeys (im Aufbau, #351) | Paket `web-auth/webauthn-lib` ab 5.3.18 installieren (optional, `suggest`), Herkunft unter `eduksx.auth.passkeys` | `eduksx-passkey-migrations` | nichts von selbst: das Modul ruft `Auth\Passkeys` aus eigenen Routen auf (Optionen als JSON an den Browser, Antwort zurück), setzt vor der Anmeldung die Organisation des Kontos für das Sicherheitsprotokoll (`OrganizationContext::set()` in `$active` bei `login()` und vor `verifySecondFactor()`) und löscht die Passkeys mit dem Konto (`Passkeys::forgetAccount`) |
| Anmeldung über OIDC (im Aufbau, #216–#220) | `eduksx.federation.routes` mit Anbietern unter `eduksx.federation.providers` | `eduksx-federation-migrations` | Routen `eduksx.federation.*` unter `eduksx.federation.prefix`, Einstellungen `federation.{anbieter}.client_secret` |

Immer geladen und ohne Wirkung, solange nichts sie nutzt: die Artisan-Befehle aller Bereiche, der Mail-Transport
`eduksx`, die Middleware-Namen `eduksx.step-up` und `eduksx.service-token`, das Abruflimit `eduksx-events`. Zum Kern
gehören der Zeitplan für Debug-Ablauf, Notfallzugriff, Sicherheitsprotokoll und Protokollpaket (abschaltbar mit
`eduksx.schedule`) sowie die Migrationen `eduksx-settings-migrations`, `eduksx-security-migrations` und
`eduksx-history-migrations`. `tests/Unit/Kern/ZusatzbereicheTest.php` hält Routen, Zeitplan und Migrationen fest.

### Steckbrief und /health (S5)

Mit gesetztem `EDUKSX_MODULE` antworten `GET /.well-known/eduksx-module.json` und `GET /health`. Die Werte des
Steckbriefs stehen in `config/eduksx.php` → `manifest` (Rollen, Scopes, abonnierte Ereignisse …); die Version kommt aus
`EDUKSX_VERSION` bzw. der Datei `VERSION`. Unter `standards.core` steht die installierte Version von `eduksx/core`
(aus Composer, #140). `/health` prüft `database` und `migrations` (bei Fehler 503) sowie
`queue` und `storage` (bei Fehler `degraded`). Eigene Prüfung, nur mit Namen aus dem Schema:

```php
Health::register('ident', fn () => $ok ? HealthResult::ok() : HealthResult::fail('Ident nicht erreichbar.'));
```

### Laufende Version anzeigen (#593)

`Platform\AppVersion` liefert Version, Stufe und Build in allen Modulen gleich, nach dem Schema in
[`docs/GITHUB-ABLAUF.md`](docs/GITHUB-ABLAUF.md) («Stufe in der Anwendung anzeigen»):

```php
AppVersion::current();   // ['version' => '1.4.0', 'stage' => 'stabil', 'build' => 'abcdef0']
```

| Umgebung | Bedeutung |
| --- | --- |
| `APP_STUFE` | `dev`, `beta`, `rc` oder `stabil`; fehlt sie oder ist sie unbekannt, gilt `dev` |
| `APP_VERSION` | künftige Version aus dem Build (`X.Y.Z-dev.N`), nur auf `dev` angezeigt |
| `APP_COMMIT` | Commit des Builds, angezeigt werden sieben Zeichen |

Sonst gilt die Datei `VERSION`. Eine Vorabversion oder eine unbekannte Version läuft nie als `stabil`. Beim Start des Containers
schreibt `php artisan eduksx:version-json` dieselben Werte nach `public/version.json`; daraus macht `@eduksx/ui` den Hinweis «Neue
Version verfügbar».

**Nicht im Core:** die Versionshinweise aus dem CHANGELOG und der Link auf den Quellcode. Nur Glossary und Codex zeigen sie an, mit
eigener Darstellung; die Stufe «Developer» aus `git describe` (Glossary) ersetzt `APP_VERSION`.

### Mikrofon und Standort (#531, #562)

Der Browser darf ab Werk auf keiner Seite nach Mikrofon oder Standort fragen. Ein Modul öffnet einzelne Seiten, mit dem Pfad oder
der Adresse der Route:

```php
// config/eduksx.php → security_headers
'microphone_paths' => ['/diktat', '/sitzungen/{sitzung}/aufnahme'],
'geolocation_paths' => ['/stempeln'],
```

Es gilt nur für die eigene Herkunft (`self`); `*`, fremde Adressen und Einträge, die mit einem Parameter beginnen, öffnen nichts. Die
Kamera bleibt gesperrt. Die Systemprüfung `browser_permissions` zeigt die geöffneten Seiten. **Wichtig mit Inertia:** Massgebend
ist die zuletzt vollständig geladene Seite. Links auf und von einer solchen Seite darum als gewöhnlichen Link (`<a href>`)
setzen, nicht als `<Link>`; sonst bleibt das Mikrofon gesperrt oder auf der nächsten Seite offen.

### Inhaltsregeln des Browsers (#530, #659)

Core setzt die ganze Content Security Policy: Skripte, Stile, Bilder, Schriften, Verbindungen, Rahmen und Formulare nur vom Modul selbst, aus genannten
Quellen oder mit dem Einmalwert (Nonce) der Antwort. So läuft ein eingeschleustes Skript nicht. Ab Werk **meldet** der Browser Verstösse nur in seiner Konsole;
Core sammelt diese Meldungen nicht.

| Schritt | Was tun | Status |
| --- | --- | --- |
| 1 | Eigene Kopfzeile `Content-Security-Policy` und eigene Meldeadresse des Moduls entfernen. Eine eigene Kopfzeile `…-Report-Only` verdrängt die des Core ganz | Offen (je Modul) |
| 2 | Alle Seiten öffnen und die Konsole ansehen. `@vite` und `@viteReactRefresh` tragen den Einmalwert von selbst | Offen (je Modul) |
| 3 | Eigene `<script>` und `<style>` im HTML mit `nonce="{{ Vite::cspNonce() }}"` ergänzen; `onclick="…"` in eine Datei verschieben. `style="…"` im HTML braucht `style_attributes` | Offen (je Modul) |
| 4 | Fremde Quellen unter `security_headers` nennen, als https-Adresse ohne `*`: `script_src`, `style_src`, `img_src`, `font_src`, `connect_src`, `media_src`, `worker_src`, `manifest_src`, `frame_src`, `form_action`. Turnstile und die Anmeldung beim Anbieter kommen von selbst dazu | Offen (je Modul) |
| 5 | Bleibt die Konsole leer: `EDUKSX_CONTENT_POLICY=enforce` blockiert Verstösse | Offen (je Modul) |

- **Formulare:** Browser prüfen `form-action` auch nach einer Umleitung. Liegt die Anmeldeseite eines Anbieters auf einer anderen Adresse als sein Aussteller, gehört
  sie unter `form_action`.
- **Trusted Types** (`EDUKSX_TRUSTED_TYPES`, ab Werk `report`): Text wird nur über eine genannte Regel zu HTML. Eigene Regeln stehen unter `trusted_type_policies`, z. B. `dompurify`.
- **Einbetten:** Unter `embeddable_paths` nennt das Modul Seiten und die Websites, die sie in einem Rahmen zeigen dürfen. Nur zum Lesen; alle übrigen Seiten bleiben gesperrt.
- **Früherer Schalter:** Mit `EDUKSX_SCRIPT_POLICY=enforce` blockiert der Browser fremde Skripte weiter, bis der neue Schalter auf `enforce` steht.
- `off` schaltet die Regeln aus. Die Systemprüfung `content_policy` zeigt den Stand (bei eigener Liste `eduksx.system.checks` ergänzen). HTML mit Einmalwert nicht
  zwischenspeichern: Er gilt nur für eine Antwort. Die Fehlerseiten von Laravel haben Stile im HTML; eigene Fehlerseiten verwenden.

### Modulliste für die Kopfzeile (S7, Stufen 1 und 2)

`config/eduksx.php` → `modules` nennt die Module (`module`, `name`, `url`, optional `icon`, alles https).
`Platform\ModuleList::build()` liefert sie nach `spec/v1/me-modules` sortiert, `forSwitcher()` in der Form des Bausteins
`ModuleSwitcher` (`key`, `name`, `url`, `icon`); ungültige und doppelte Einträge fallen weg, `problems()` nennt sie. Nur
Angaben zum Modul, keine zur Person. `@experimental`.

Über die Umgebung (#522), zum Beispiel aus EduKSX-Suite: `EDUKSX_MODULES` enthält dieselben Angaben als JSON. Gesetzt gilt nur
diese Liste, `modules` nicht. http ist nur für `localhost` erlaubt. Ungültige Angaben fallen weg, die Anwendung läuft weiter und
die Systemprüfung `modules` nennt den Fehler (bei eigener Liste `eduksx.system.checks` ergänzen).

```dotenv
EDUKSX_MODULES='[{"module":"glossary","name":"Glossary","url":"https://glossary.example.ch"}]'
```

Stufe 2 (#232): Mit `eduksx.federation.ident_provider` und `eduksx.modules_from_ident.url` holt Core die Liste bei jeder
Anmeldung über den Ident-Anbieter einmal bei Ident (`GET /api/v1/me/modules?organization=…` mit dem Access-Token dieser
Anmeldung, höchstens 2 Sekunden) und legt sie in der Sitzung der Person ab (`Platform\IdentModules`). Das Token wird
nicht gespeichert; die Organisation kommt aus `eduksx_roles.organization_id`. Die Liste gilt bis zum Ende der Sitzung
oder bis zur nächsten Anmeldung, ein Entzug zeigt sich also erst dann (Entscheid 18.12.2026, EduKSX-Architektur
`PLAN-S3-S6-S7` §3). Fällt Ident aus oder ist die Antwort ungültig, gilt die Liste aus `modules`. Voraussetzung beim
Anbieter: Zielgruppe der Ident-API anfordern, bei Zitadel mit dem Scope
`urn:zitadel:iam:org:project:id:<Ident-Projekt>:aud` in `scopes` (Ausnahme zu P2, nur für diesen Zweck). Symbole in der
Kopfzeile mit `referrerpolicy="no-referrer"` laden. Die Liste gilt nur, wenn `OrganizationContext` die Organisation des
Tokens nennt; in der Sitzung steht die Organisation nur als Hash. Längste Verzögerung eines Entzugs in der Kopfzeile ist
die Lebensdauer der Sitzung (`session.lifetime` des Moduls). Werkzeuge, die ausgehende Anfragen aufzeichnen (Telescope,
Debugbar), sehen Token und Organisation: im Betrieb nicht einschalten.

### /metrics (S5)

Mit `EDUKSX_MODULE` und `EDUKSX_METRICS_TOKEN` antwortet `GET /metrics` im Textformat von Prometheus (#161). Ohne Token
gibt es den Pfad nicht (404) und es wird nichts gezählt; mit falschem oder fehlendem Token antwortet er mit 401. Das
Token ist ein Geheimnis (mindestens 32 zufällige Zeichen, kürzere gelten als nicht gesetzt) und gehört nur dem Betrieb. Die Namen sind in allen Modulen
gleich, das Modul steht im Label `module`:

| Messwert | Art | Labels | Bedeutung |
| --- | --- | --- | --- |
| `eduksx_build_info` | gauge | `version`, `core` | Version des Moduls und von `eduksx/core` |
| `eduksx_http_requests_total` | counter | `class`, `status` | Anfragen nach Art (`read_public`, `read`, `write`, `export`) und Statusklasse (`2xx` …) |
| `eduksx_http_request_duration_seconds` | histogram | `class`, `le` | Antwortzeit, Grenzen 0.05 bis 5 s |
| `eduksx_logins_total` | counter | `result` | Anmeldungen `ok` und `failed` (Ereignisse `Login`, `Failed`) |
| `eduksx_queue_jobs` | gauge | `state` | Aufträge `pending` und `failed`, sofern die Tabellen bestehen |
| `eduksx_<modul>_<name>` | gauge | – | eigene Bestandszahlen des Moduls |

```php
// AppServiceProvider des Moduls: eigene Bestandszahl, nur Zahlen, nie Personendaten
Metrics::gauge('terms_published', 'Veröffentlichte Begriffe', fn () => Term::published()->count());
// Art einer Route festlegen, wenn die Methode nicht reicht
Route::get('/api/v1/terms/export', ['eduksx_class' => 'export', 'uses' => ExportTerms::class]);
```

Die Art folgt sonst der Methode: Lesen ohne Anmeldung `read_public`, mit Anmeldung oder Token `read`, alles andere
`write`. `/metrics`, `/health` und `/up` werden nicht gezählt. Die Zähler liegen im Cache der Anwendung; er muss
`increment` über Prozesse hinweg können (Datenbank, Redis, nicht `array`). Abschalten: `eduksx.routes.metrics` auf
`false`. Im Steckbrief trägt das Modul den Pfad unter `manifest.urls.metrics` ein.

Regeln für eigene Bestandszahlen (Datenschutz): nur Summen über das ganze Modul; keine Zahlen je Person, Klasse oder
Organisation, auch nicht im Namen; nichts über besondere Personendaten (Massnahmen, Absenzen, Disziplinarfälle); kleine
Bestände (unter 10) nicht ausweisen; der Hilfetext ist fest, ohne Laufzeitdaten.

Vorgaben an den Betrieb: Abruf nur über TLS und aus dem Betriebsnetz, ein eigenes Token je Modul und Instanz, Token
bei Verdacht und bei Personalwechsel ersetzen, Aufbewahrung der Zeitreihen festlegen. Restrisiko: Bei kleinen Schulen
und kurzem Abrufintervall zeigen die Anmeldezähler den Zeitpunkt einzelner Anmeldungen; der Zugriff bleibt deshalb auf
den Betrieb beschränkt. Abgewiesene Abrufe stehen im Protokoll (`eduksx.metrics.unauthorized`).

Ein Modul mit eigener Route `/metrics` (Glossary) überschreibt die von Core; es stellt auf Core um oder schaltet
`eduksx.routes.metrics` aus.

### S4-Ereignisse empfangen

```bash
php artisan vendor:publish --tag=eduksx-events-migrations   # Tabelle received_events (Idempotenz)
```

```dotenv
EDUKSX_EVENTS_KEYS=<Schlüssel von Ident, ≥ 32 Zeichen>[,<neuer Schlüssel beim Wechsel>]
EDUKSX_EVENTS_SOURCES=https://ident.eduksx.ch     # Pflicht: erlaubte Absender, mit Komma getrennt
```

Danach nimmt `POST /api/v1/platform-events` signierte CloudEvents an (ohne Token; 401 bei falscher, fehlender oder
über 300 s alter Signatur, 422 bei Verstoss gegen `event.schema.json`, 403 bei einem Absender, der nicht in
`EDUKSX_EVENTS_SOURCES` steht, 204 sonst – auch bei Wiederholung). Ohne `EDUKSX_EVENTS_SOURCES` wird jedes Ereignis
abgewiesen; `*` lässt ausdrücklich jeden Absender zu. Ein Schlüssel unter 32 Zeichen weist ebenfalls alles ab (im Protokoll
`eduksx.events.signature_rejected` mit `reason: weak_key`). Die Arten,
die Ident zustellen soll, stehen im Steckbrief unter `events_consumed`. Verarbeiten:

```php
Event::listen('eduksx:ident.user.deleted', function (PlatformEventReceived $e) {
    // $e->data['user_id'] … – wirft der Listener, gilt das Ereignis als nicht verarbeitet (500, Ident wiederholt)
});
```

Bereits verarbeitete Ereignis-IDs räumt Core täglich auf (`eduksx.events.retention_days`, Standard 30). Tests:
Trait `Testing\SendsPlatformEvents` (`$this->postPlatformEvent('ident.user.deleted', [...])`). Absender (Ident)
nutzen `CloudEvent::make()`, `CloudEvent::encode()` und `Signer::header()`.

### S4-Ereignisse senden (#591)

```bash
php artisan vendor:publish --tag=eduksx-outbox-migrations   # Tabelle event_outbox
```

```php
// config/eduksx.php
'outbox' => ['enabled' => true, 'recipients' => [
    'connect' => ['url' => env('CONNECT_EVENTS_URL'), 'keys' => [env('CONNECT_EVENTS_KEY')], 'types' => ['registry.*']],
]],

DB::transaction(function () use ($learner): void {          // Änderung und Ereignis gelingen oder scheitern zusammen
    $learner->save();
    EventOutbox::record('registry.learner.updated', $learner->id, ['learner_id' => $learner->id]);
});
```

- Welche Ereignisse es gibt und wer sie erhält, legt das Modul fest, auch aus einer Tabelle (`EventOutbox::recipientsUsing()`).
- `data` trägt nur Kennungen: Schlüssel auf `_id` mit einer UUID oder `subject`. Anderes lehnt der Core ab, dann scheitert auch die Änderung.
- Der Zeitplan stellt jede Minute zu, als signiertes CloudEvent über https. Je Empfänger und Datensatz bleibt die Reihenfolge erhalten.
  Scheitert eine Zustellung, folgt der nächste Versuch nach 1, 2, 4 … höchstens 360 Minuten. Nach 12 Versuchen gibt der Core auf
  (`events.delivery_failed` im Sicherheitsprotokoll); `eduksx:ereignisse-senden --erneut` versucht es wieder, `--stand` zeigt die Anzahlen.
- Ein Empfänger kann ein Ereignis zweimal erhalten und erkennt es an der ID (`received_events` macht das schon).
- `subject` ist eine technische Kennung mit mindestens acht Zeichen und einer Ziffer, nie ein Name, eine Adresse oder eine AHV-Nummer.
- `--erneut` lässt Ereignisse weg, zu deren Datensatz der Empfänger schon ein neueres hat. Ist das Senden ausgeschaltet, legt `record()` nichts ab.
- Protokoll und Systemprüfung `outbox` nennen nur Kennungen, Anzahlen und feste Fehlercodes. Zugestellte Ereignisse löscht der Core nach
  30 Tagen (`retention_days`), aufgegebene und wartende nach 90, auch wenn das Senden ausgeschaltet ist.

### Historie data_changes

```bash
php artisan vendor:publish --tag=eduksx-history-migrations   # besteht die Tabelle schon, bleibt sie unverändert
```

```php
DataClasses::define(['notes' => ['id' => DataClass::Internal, 'title' => DataClass::Public, 'author_email' => DataClass::Personal]]);
DataChanges::resolveActorUsing(fn () => new Actor('editor', auth()->id()));   // optional

class Note extends Model { use \EduKSX\Core\Data\RecordsDataChanges; }
```

Jede Änderung landet mit Feldern, `request_id`, Transaktion und handelnder Person in `data_changes`; Werte der Klassen
personenbezogen, besonders schützenswert und geheim nur als `changed`. Quelle für Importe:
`DataChanges::withSource('import', fn () => …)`; Kontolöschung: `DataChanges::forget($personId)`.

`DataClasses::FRAMEWORK` listet die Tabellen des Frameworks (Sitzungen, Warteschlange, Zwischenspeicher), die weder
Datenklasse noch Zweck brauchen. Für das Verzeichnis der Bearbeitungen hält `Purposes` die Zwecke des Moduls
(`Purposes::define([...])` mit Zweck, Grundlage, Geltungsbereich, Betroffenen, Empfängern, Löschfrist, Tabellen und
Operationen); `of($table)`, `problems($tables)` (Tabellen ohne oder mit mehreren Zwecken) und `highestClass($table)`
helfen beim Prüfen. Die Zwecke selbst bleiben im Modul. `@experimental`.

### Einstellungen und Feature-Schalter

Werte, die in der Administration einstellbar sind (EduKSX-Architektur KONZEPT-STACK ST5). Vorrang: Umgebungsvariable
(sperrt die Einstellung) → Administration → Vorgabe. Gespeichert werden nur Abweichungen, Geheimnisse verschlüsselt,
jede Änderung in `data_changes`.

```bash
php artisan vendor:publish --tag=eduksx-settings-migrations
```

```php
// config/eduksx.php
'settings' => ['definitions' => [
    'mcp.enabled' => ['type' => 'bool', 'label' => 'MCP-Server', 'default' => false, 'env' => 'APP_MCP'],
    'retention.months' => ['type' => 'int', 'label' => 'Löschfrist', 'default' => 24, 'min' => 6, 'max' => 60],
]],

$settings = app(\EduKSX\Core\Settings\Settings::class);
$settings->enabled('mcp.enabled');                       // Feature-Schalter
$settings->set(['retention.months' => 36], $actorId);    // Recht prüft das Modul (z. B. settings.admin)
$settings->source('mcp.enabled')->label();               // Umgebung | Administration | Vorgabe
```

### Erscheinungsbild der Schule (#597)

Mit `eduksx.appearance.enabled` gibt die Administration vor, wie die Oberfläche startet: Stil, Modul-Symbole, Theme, Dichte,
Ausrichtung, Animationen und Transparenz. Sie bestimmt auch, welche Themes zur Wahl stehen; «eduksx» und das vorgegebene Theme
stehen immer zur Wahl.

```php
'appearance' => SchoolAppearance::current(),      // geteilte Angabe für @eduksx/ui: stil, theme, themes, density …
```

```blade
<html lang="de" {{ \EduKSX\Core\Settings\SchoolAppearance::htmlAttributes() }}>
```

Die Wahl der Person liegt nur in ihrem Browser und geht der Vorgabe vor. Die Vorgabe gilt für die ganze Installation, nicht je
Organisation. Eigene Vorgaben ab Werk setzt das Modul unter `eduksx.appearance.defaults`. Lassen sich die Einstellungen nicht
lesen, gelten die Vorgaben ab Werk.

### Protokollierung

Nach EduKSX-Architektur KONZEPT-PROTOKOLLIERUNG: JSON je Zeile, Personendaten maskiert, `request_id` und `trace_id` in
jedem Eintrag und in Aufträgen der Warteschlange.

```php
// config/logging.php des Moduls
'stderr' => [..., 'tap' => [\EduKSX\Core\Logging\UseEduksxFormat::class]],

// Aufruf an ein anderes Modul (S2): Trace und request_id weitergeben
Http::withHeaders(\EduKSX\Core\Logging\TraceContext::headers())->get($url);
```

Im Konformitätstest: `$this->assertLoggingMasksPersonalData();`

**Ausnahmen (#649):** Im Protokoll stehen nur Klasse, Code, Datei und Zeile. Der Text fehlt, denn bei einem Datenbankfehler enthält er die Werte der Abfrage. Läuft befristetes
Debug für die Organisation, steht er maskiert und gekürzt dabei; Namen in freiem Text erkennt die Maskierung nicht zuverlässig. Immer die Ausnahme selbst mitgeben,
sonst ist ihr Text nicht als solcher zu erkennen: `Log::error('Import gescheitert', ['exception' => $e])`. Die Tabelle `failed_jobs` schreibt Laravel selbst, dort
steht der ganze Text.

**Befristetes Debug je Organisation (§5):** Einträge unter der Stufe des Kanals (z. B. `LOG_LEVEL=info`) kommen nur
durch, solange für die Organisation der Anfrage Debug läuft – höchstens 60 Minuten, mit Grund, danach automatisch aus.
Das Modul setzt nach der Anmeldung `OrganizationContext::set($id)`; schalten darf nur der Super-Admin
(`OrganizationDebug::enable($org, 30, $grund, $actor)` hinter dem Recht des Moduls) oder die Konsole:

```bash
php artisan eduksx:debug <organisation> --minutes=30 --reason="Ticket 42"   # --off schaltet vorzeitig aus
```

Gespeichert in der Einstellung `eduksx.logging.debug` (braucht die Tabellen `settings` und `data_changes`).

**Protokollpaket für den Support (§9):** maskierte Protokolle eines Zeitraums (Vorgabe `storage/logs`), Version,
Steckbrief und /health, verschlüsselt für den öffentlichen Schlüssel des Supports (`EDUKSX_SUPPORT_PUBLIC_KEY`,
libsodium). Der Kunde sendet die Datei selbst; nach 30 Tagen wird sie gelöscht.

```bash
php artisan eduksx:protokollpaket --from="2026-11-26 08:00" --to="2026-11-26 12:00" --reason="Fall 7"
php artisan eduksx:protokollpaket --keypair   # nur beim Support: Schlüsselpaar erzeugen
```

### Rechte und Rollen

Nach EduKSX-Architektur KONZEPT-ROLLEN: Rechte `<ressource>.<aktion>`, Rollen `reader`, `editor`, `admin` (plus
Fachrollen) bündeln Rechte; geprüft wird immer das Recht. Definiert in `config/eduksx.php` unter `access`; Steckbrief
(`roles`, `abilities`) und Matrix kommen daraus.

```php
// AppServiceProvider des Moduls: Rollen der Person (Datenbank oder Claim eduksx_roles), optional Scopes des Tokens
Abilities::registerGates(fn ($user) => $user->roleNames(), fn ($user) => $user->currentTokenScopes());
Gate::authorize('terms.publish');
```

**Super-Admin (#52):** drittes Argument von `registerGates`. Er darf alles (`Gate::before`) ausser Rechten mit
`'sensitive' => true` (KONZEPT-ROLLEN RO3); dafür braucht auch er eine normale Rolle. Ein Token-Scope begrenzt auch ihn.
Die Matrix zeigt diese Ausnahme mit «–» in der Spalte «Super-Admin».

```php
Abilities::registerGates(fn ($user) => $user->roleNames(), null, fn ($user) => $user->isDeveloper());
```

`php artisan eduksx:rollen-rechte` schreibt `docs/ROLLEN-RECHTE.md`; `--check` in der CI bzw.
`$this->assertRolesConform()` im Konformitätstest. Geltungsbereiche (`unit`, `group`, `self`) folgen, sobald ein Modul
sie braucht.

#### Neues Rollenmodell (Etappe 2a, im Aufbau)

Nach [docs/KONZEPT-ROLLEN.md](docs/KONZEPT-ROLLEN.md) (#148). Das bisherige Modell oben gilt unverändert, solange
`eduksx.access.schema` fehlt (E32). Diese Bausteine sind da, **durchgesetzt wird Schema 2 noch nicht**:

| Baustein | Inhalt | Status |
| --- | --- | --- |
| `Access\RoleCatalog` | Katalog der Funktionsrollen: 101 Einträge, 84 zuweisbar, Elternkette, Bereich, «Grundlage Pflicht» (E49); Schlüsselprüfung S1–S10, eigene Rollen `org.<bereich>.<rolle>`. Als Daten: `RoleCatalog::export()` und `resources/access/function-roles.json` | Im Test |
| `Access\ScopeTypes` | 15 Typen der Geltungsbereiche mit «enthält» (E34), je Schuljahr (E35), nie im Token (E45) | Im Test |
| `Access\AccessManifest` | Prüft das Manifest nach Schema 2 (`problems()`), Version als Fingerabdruck (`fingerprint()`) | Im Test |
| `Access\RoleClaim`, `Access\ClaimEntry` | Liest den Claim `eduksx_roles` nach `spec/v2/oidc-claims` und weist im Zweifel ab (`InvalidRoleClaim`): Form, Empfänger, Zeit, höchstens 5 Minuten Laufzeit (R18), Zielorganisation (R22), nur das eigene Modul (E22), `pupil`/`relation` nie im Token (E45), nur als Verweis (`scopesByReference`, #561), Quellrolle (R20). Signatur und Aussteller prüft vorher der OIDC-Baustein (#162) | Im Test |
| `Access\AccessState` | Lokaler Sperr- und Sicherheitsversionsstand (R38, E52): übernimmt Meldungen `ident.access.changed` (`applyEvent()`) und Antworten des Abgleichs (`applyState()`), im lokalen Betrieb `record()`. `isBlocked()` gilt immer, `isStale()` nach 2 Minuten ohne Abgleich oder bei einer Lücke, `allowed($claim)` lässt gesperrte Einträge weg und gibt nichts frei, wenn Konto, Modul oder Gastsitzung gesperrt sind oder die Version im Claim nicht der bekannten Konfigurationsversion entspricht (E56). Aufgehobene Sperren und Einträge gelöschter Konten und Organisationen fallen von selbst weg (E57). Lokaler Betrieb ohne Ident (`EDUKSX_ACCESS_STATE_LOCAL`) gilt in Produktion nur mit `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION` (E59). Rollen aus Ident geben nur Rechte, die die Schule in Ident freigegeben hat (E113, #468); den Stand holt der Abgleich bei jeder neuen Version. Einschalten mit `eduksx.access_state.enabled`, Tabellen `eduksx-access-state-migrations` | Im Test |
| `Access\IdentAccessClient`, Befehl `eduksx:zugriffsstand` | Abruf bei Ident mit dem Dienst-Token des Moduls (S2): Abgleich des Sperrstands jede Minute und sofort bei einer Lücke (`AccessState::sync()`, E52), Herkunft einer Zuweisung (`assignment()`, E53). Antworten werden gegen `spec/v2` geprüft; misslingt der Abruf, wird nichts freigegeben. Organisationen nimmt `AccessState::track()` in den Abgleich auf. Die Gegenstelle in Ident folgt mit Ident #36 | Im Test |
| `Access\AccessCheck`, `Access\AccessRequest`, `Access\AccessDecision`, `Access\AccessResolver` | Einheitliche Prüfung: `AccessCheck::decide($claim, $request)` entscheidet für ein Objekt, `scopes()` liefert dieselben Wege für die Einschränkung von Abfragen. Das Modul nennt in `AccessRequest` alle Geltungsbereiche des Objekts (Typ → IDs); fehlt einer, den die Zuweisung verlangt, wird verweigert (R34). Geprüft wird je Weg: Modulrolle enthält das Recht, vererbbar (R27), delegierbar (E38), Befristung, zulässige Geltungsbereiche (R16), alle Geltungsbereiche treffen das Objekt (R17, R21); davor Schutzklasse `system` (R8), Akteur, Step-up, veralteter Sperrstand bei privilegierten und besonders schützenswerten Rechten (R38). Die Art des Akteurs (`actor` im Claim, E60) und Step-up (zweiter Faktor, höchstens 15 Minuten alt, R7) liest die Prüfung aus dem Token, nie vom Modul. `scopes()` verlangt die Typen, die das Modul in die Abfrage übersetzt, und lässt Wege mit anderen Typen weg. `AccessDecision::explain()` nennt Herkunft und Gründe ohne Namen und ist nur für den Inspektor der Rechteverwaltung; ins Protokoll gehört `forLog()`, als JSON geht nur «erlaubt» oder «verweigert» hinaus | Im Test |
| `Access\AccessAudit` | Protokollpflicht der Zugriffsprüfung (E33, E68): `AccessAudit::required()` sagt, welche Entscheide ins Sicherheitsprotokoll gehören (Ablehnungen, privilegierte und besonders schützenswerte Rechte, `audit`, `access.*`, Plattformkontext, Gäste und Servicekonten); `AccessDecision->audit` kennzeichnet sie. `AccessAudit::toSecurityLog()` schliesst das Sicherheitsprotokoll an (`AccessAudit::using($schreiber)` ein eigenes); der Eintrag nennt Recht, Entscheid, Grund, Zuweisungen, Art und Referenz des Akteurs, Organisation, Konfigurationsversion und Kontext – keine Namen, Rollen oder Geltungsbereiche. **Ohne angeschlossenes Protokoll verweigert `AccessCheck` protokollpflichtige Zugriffe** (Grund `audit_unavailable`) | Im Test |
| `Access\Assignment`, `Access\AssignmentRules` | Etappe 2b, erster Teil: lokale Zuweisung als Wertobjekt (Person mit Funktionsrolle oder Servicekonto mit Modulrollen, Geltungsbereiche, Gültigkeit in UTC mit exklusivem Ende, Grundlage, Stellvertretung) und die Regeln der Vergabe als reine Prüfung: `problems()` (Rolle, Bereiche, Enddatum Pflicht R9, Grundlage E49), `combinationProblems()` (Funktionstrennung E47), `grantProblems()` (zweite Person, E36, R32). Vergabebefugnis folgt | Im Test |
| `Access\Assignments`, `Access\AssignmentRefused` | Etappe 2b, zweiter Teil: lokale Zuweisungen speichern (Tabelle `access_assignments`, nur im lokalen Betrieb ohne Ident). `request()` macht eine zulässige Zuweisung wirksam oder speichert sie als Antrag, wenn sie eine zweite Person braucht (eigene Person, sensibel, Servicekonto); `approve()` nur durch eine unabhängige zweite Person, `reject()`, `suspend()` und `resume()` (sofort im Sperrstand, entsperren nie durch die begünstigte Person), `revoke()` (nicht für den letzten wirksamen Organisations-Admin, E37; sperren lässt er sich, mit Ereignis `Access\LastOrgAdminSuspended` für die Meldung, E69); `effective()` liefert, was für ein Konto jetzt gilt. Funktionstrennung (E47) gegen den Bestand, Schritte im Sicherheitsprotokoll nur mit der ID der Zuweisung. Jeder Schritt braucht das Recht der Rechteverwaltung und die Befugnis (`GrantAuthority`); den ersten Organisations-Admin setzt `php artisan eduksx:erster-admin <organisation> <konto>`; sind alle Organisations-Admins gesperrt, entsperrt das Schulpräsidium oder als letzter Weg `php artisan eduksx:admin-entsperren <zuweisung> --auftrag=<referenz>` (E72); Tabelle `eduksx-access-assignment-migrations` | Im Test |
| `Access\AccessAdministration`, `Access\GrantAuthority` | Etappe 2b, dritter Teil: die 18 Rechte der Rechteverwaltung (`access.*`) mit ihrer Vorlage je Funktionsrolle (E27; bis Etappe 2c fest) und die Vergabebefugnis als reine Prüfung (R26): Recht aus einer wirksamen Zuweisung, dieselbe Organisation, eigener Geltungsbereich steht im Ziel; Servicekonten erfasst nur die Systemadministration und gibt nur die ADV frei (E36) | Im Test |
| `Access\RestRegister`, Befehl `eduksx:ruheregister` | Ruheregister ausserhalb der Datenbank (F108 m bis F108 o, #442): Eine zurückgespielte Sicherung weckt keine ruhende Zuweisung und keine gelöste Verknüpfung. `--einrichten`, `--anwenden`, `--freigeben`, `--alles-ruhen` (nicht umkehrbar), `--schluessel`; ohne Angabe Prüfung. Der tägliche Lauf kürzt es nach dem Alter der ältesten Sicherung (`EDUKSX_REST_REGISTER_BACKUP_DAYS`, mindestens 30 Tage, #559). Ablauf: `docs/ANLEITUNG-ROLLENMODELL.md` |
| `Access\EmergencyRole`, Befehl `eduksx:notfallkonto-rolle` | feste Plattformrolle eines Notfallkontos neben Ident (F108 p, #442), nur per Befehl mit Auftrag; Rolle in `eduksx.access_platform.emergency_role`, nur technische Rechte |
| `Access\LocalClaim` | Etappe 2b, vierter Teil: lokaler Claim für Module ohne Ident. `LocalClaim::forAccount($organizationId, $konto, $zweiterFaktorUm)` stellt aus den wirksamen Zuweisungen dieselbe Struktur aus wie Ident (höchstens 5 Minuten, bei jeder Anfrage neu) und liest sie mit `RoleClaim::read()`; `AccessCheck` und `AccessGates` arbeiten damit unverändert. Modulrollen aus `function_roles` des Manifests, die der Elternrollen als geerbt. `forGuest()` für Gastsitzungen (Etappe 5). Noch ohne Wirkung: Zuweisungen mit `pupil`/`relation`, eigene Rollen der Schule, Servicekonten | Im Test |
| `Access\AccessLocks`, `Access\AssignmentReview`, `Access\ReviewCycle` | Etappe 2b, fünfter Teil: Rollen und Konten im lokalen Betrieb sofort sperren und kontrolliert entsperren (`suspendRole()`, `resumeRole()`, `suspendAccount()`, `resumeAccount()`; die Sperre einer Rolle gilt auch für die Rollen darunter, `org_admin` lässt sich nicht als Rolle sperren) und Überprüfung zum Schuljahreswechsel: `Assignments::review()` bestätigt, `AssignmentReview::due()` nennt Offenes, der tägliche Lauf `eduksx:zuweisungen-pruefen` erinnert ab 1. Juni (`AssignmentReviewsDue`), sperrt nicht Bestätigtes 30 Tage nach Schuljahresbeginn und meldet den letzten Organisations-Admin und die letzte genehmigende Stelle, statt sie zu sperren (`AssignmentReviewOverdue`). Eine Zuweisung zählt erst ab ihrem Beginn und hat dann mindestens 30 Tage Frist. Derselbe Lauf meldet bestehende Zuweisungen, die gegen eine Regel der Vergabe verstossen (`AssignmentRuleViolated`, `Assignments::violations()`), ohne sie zu ändern. Konzept F25–F29, F125. |
| `Assignments::delegate()`, `AssignmentRules::sensitive()` | Etappe 2b, sechster Teil: Ob eine Zuweisung sensibel ist, leitet der Core aus dem Manifest des Moduls ab (Recht mit `sensitive` oder `approval`; E43). Delegation durch die Inhaberin bzw. den Inhaber: `delegate($quelle, $an, $von, $bis, $wer)` legt einen Antrag an, wirksam nach `approve()` durch eine zweite Person mit `access.delegations.manage` (E73); nur delegierbare Rechte, innerhalb der Laufzeit der Quelle, endet mit ihr. Konzept F30–F32. |
| `LocalClaim::origin()` | Etappe 2b, siebter Teil: lokale Herkunft. `AccessOrigin::of()` und `AccessOrigin::scopes()` liefern im lokalen Betrieb dieselbe Struktur wie mit Ident (`spec/v2/access-assignment`) aus den lokalen Zuweisungen: Funktionsrolle, Geltungsbereiche, Gültigkeit, Zustand, Freigabe, Delegation und Modulrollen mit Quellrolle. Nur für Zuweisungen des vorgelegten Claims; nichts wird vorgehalten. Konzept F33. |
| `Assignments::prune()`, Abschluss Etappe 2b | Etappe 2b, achter Teil: Ohne eingerichtetes Sicherheitsprotokoll ändert die lokale Rechteverwaltung nichts. `php artisan eduksx:erster-admin <organisation> <konto> --auftrag=<referenz> --kuerzel=<kürzel>` verlangt Auftragsreferenz, Kürzel und ausserhalb von Test eine zweite Person (F136). Rechte der Rechteverwaltung gelten nie aus einer Delegation; als letzter Organisations-Admin zählt nur eine Zuweisung für die ganze Organisation. Eine gesperrte Rolle nimmt keine neuen Zuweisungen an. Beendete Zuweisungen löscht `Assignments::prune()` nach der Aufbewahrungsfrist (`eduksx.access_assignments.retention_years`, ab Werk 5 Jahre, E40), täglich mit `eduksx:zuweisungen-pruefen`. Festlegungen F34–F39. |
| `Access\RoleMapping` | Etappe 2c, erster Teil: anpassbare Zuordnung Funktionsrolle → Modulrollen als reine Regeln. Die Anpassung einer Organisation nennt nur die Abweichung von der Vorlage (`['pedagogy.teacher' => ['reader']]`, leere Liste = keine Zuordnung). `problems()` prüft sie, `effective()` liefert die geltende Zuordnung, `abilities()` die Rechte einer Rolle samt geerbten, `impact()` die Wirkungsanalyse (wer gewinnt, wer verliert, braucht es eine zweite Person), `fingerprint()` bindet eine Freigabe an den Inhalt. Speichern und Veröffentlichen folgen. Festlegungen F40, F41. |
| `Access\RoleMappings`, `Access\MappingRefused` | Etappe 2c, zweiter Teil: Anpassung je Organisation speichern, freigeben und veröffentlichen (Tabelle `access_mappings`, nur lokal, einschalten mit `EDUKSX_ACCESS_MAPPINGS=true`). `draft()` → `validate()` (Wirkungsanalyse) → bei Bedarf `submit()` und `approve()` durch eine zweite Person → `publish()`; `change()` setzt einen Entwurf zurück, `reject()` lehnt ab. `current()` und `manifest()` liefern, was gilt; `LocalClaim` und die Vergabe arbeiten damit. Unzulässige veröffentlichte Zuordnungen meldet der tägliche Lauf (`MappingRuleViolated`). Festlegungen F42–F44, F126. |
| `Access\ManifestRelease`, `Access\ManifestReleases`, Befehl `eduksx:manifest-freigeben` | Etappe 2c, dritter Teil: Lebenszyklus des Moduls im lokalen Betrieb (Tabelle `access_manifest_releases`, gleicher Schalter `EDUKSX_ACCESS_MAPPINGS`). Je Organisation gilt nur der freigegebene Stand des Manifests: Neue oder geänderte Rechte eines Updates wirken erst nach `ManifestReleases::release()` (geschützte Rechte nach `approve()` durch eine zweite Person), entfernte sind sofort weg. `pending()` ist die Vorschau, `effective()` das geltende Manifest. Den ersten Stand hält `eduksx:erster-admin` fest, für bestehende Organisationen `php artisan eduksx:manifest-freigeben <organisation> --auftrag=<referenz>`. Mit «von selbst freigeben» (`release(…, autoRelease: true)`, zweite Person) macht `sync()` normale Rechte wirksam und löst `ManifestRightsReleased` aus. Wechselt ein Recht von `*_protected` zu `*_sensitive`, meldet `RightsReclassified` die betroffenen Rollen vor der Freigabe; danach enden deren Delegationen (F131). Zum Stand gehören auch die Vorlage der Zuordnung und die Elternrollen des Katalogs: Ändert ein Update geerbte Rechte, wartet das unter `@template` bzw. `@parents` auf die Freigabe durch eine zweite Person (R11, E74). Festlegungen F45–F47, F54. |
| `Access\CustomRole`, `Access\CustomRoles`, `Access\CustomRoleRefused` | Etappe 2c, vierter Teil: eigene Rollen der Schule im lokalen Betrieb (Tabelle `access_custom_roles`, gleicher Schalter `EDUKSX_ACCESS_MAPPINGS`). `CustomRoles::create($organisation, 'org.pedagogy.cycle3_head', 'pedagogy.teacher', 'Stufenleitung Zyklus 3', $wer)` legt eine Rolle unter genau einer Elternrolle an (höchstens drei eigene Ebenen, im Bereich der Grundrolle). Sie erbt die vererbbaren Rechte ihrer Elternkette; eigene Modulrollen gibt nur eine veröffentlichte Zuordnung (`RoleMappings`). `rename()`, `impact()` (Wirkung vor dem Archivieren), `archive()` (nur ohne offene Zuweisungen, abgeleitete Rollen und Zuordnung). Sperren über `AccessLocks`. Festlegungen F48–F51. |
| `Access\RoleMatrix`, `Access\MatrixExport`, `AccessLocks::suspendModule()` | Etappe 2c, fünfter Teil. `MatrixExport::create($organisation, $wer)` liefert die Rollen-Rechte-Matrix der Organisation (Rollen und Rechte, keine Personen; verlangt `access.matrix.export`, steht im Sicherheitsprotokoll); `RoleMatrix::HEADER` und `RoleMatrix::table($matrix['rows'])` passen zu `Spreadsheet\Download::table()`. `AccessLocks::suspendModule()` und `resumeModule()` deaktivieren das Modul für eine Organisation (alle Zugriffe sofort verweigert, nichts gelöscht). Festlegungen F52, F53. |
| `Access\AccessInspector` | Etappe 8 (#152), lokal: `AccessInspector::explain($organisation, $konto, new AccessRequest(…), $wer)` erklärt, warum ein Konto ein Recht hat oder nicht (Wege mit Herkunft und Geltungsbereich, verworfene Wege mit Grund, Bedingungen, Stand jeder Zuweisung). `AccessInspector::affected($organisation, $wirkung['roles'], $wer)` nennt zur Wirkungsanalyse einer Zuordnung (`RoleMappings::validate()`) oder einer Freigabe (`ManifestReleases::impact()`) die betroffenen Konten. Verlangt `access.inspector.use`; jeder Aufruf steht im Sicherheitsprotokoll. Festlegung F61. |
| `Access\AccessAdmin` | Etappe 10 (#154), lokal: gemeinsame Seiten für Matrix und Zuordnung, eigene Rollen der Schule, Zuweisungen mit Kontosperre, jährliche Überprüfung, Rechte-Inspektor und Export der Matrix. `'access_admin' => ['enabled' => true]` und `AccessAdmin::using(fn (Request $r) => ['organization' => …, 'account' => …])`; Pfad `/rechte`, Middleware über `eduksx.access_admin.middleware`, Ansichten `eduksx::access.*` |
| `Access\AssignmentDesk`, `Testing\AssertsAssignmentDesk` | Vertrag der Rechteverwaltung für Zuweisungen und Anträge (F138, #516): Die Seiten sprechen nur mit ihm. Ab Werk mit den Tabellen des Core; wer selbst führt, bindet eine eigene Umsetzung (`$this->app->bind(AssignmentDesk::class, …)`) und prüft sie mit dem Trait. Noch `@experimental` | Im Test |
| `Access\ReviewDesk`, `Testing\AssertsReviewDesk` | Derselbe Vertrag für die jährliche Überprüfung (F138, Schritt 2, #516); wer eine eigene Umsetzung bindet, bindet beide | Im Test |
| Befehl `eduksx:ident-wechsel`, Seite «Plattformbetrieb» | Wechsel zu Ident freigeben (F139 i bis o, #563): zwei Personen bestätigen ihre Betriebsrolle aus Ident (seit mindestens 7 Tagen, frischer zweiter Faktor), zwei geben auf dem Server frei, danach schaltet `AuthMode::switchTo()` um. Sonst `AuthModeRefused` mit `operators_missing`, `release_missing` oder `services_unannounced`; den Text dazu zeigt das Modul. Migration mit `--tag=eduksx-access-assignment-migrations` | Im Test |
| `Access\PlatformRoleRested`, `Service\ServicePlatformRoleEnding` | Ereignisse beim Anschluss an Ident (F139, #563): Eine lokale Plattformrolle ruht, bzw. Rolle und Tokens eines Servicekontos enden bald. Das Modul meldet es der Person bzw. der verantwortlichen Person; nur Kennungen, keine Namen | Im Test |
| `Database\RowSecurity`, Middleware `eduksx.organization`, `Database\OrganizationJob`, Befehle `eduksx:datenbank-zugaenge`, `eduksx:trennung-pruefen` | Trennung der Organisationen in PostgreSQL mit Row-Level Security (DB-Standard B1, B5, #566), zweite Schicht hinter dem Scope im Code; vom Modul einzuschalten, siehe [Anleitung](docs/ANLEITUNG-MANDANTENTRENNUNG.md) | Im Test |
| `Access\AccessGates`, `Access\AccessScoped` | Gates von Laravel für Schema 2: `AccessGates::register($claimOf)` legt je Recht ein Gate an, das über `AccessCheck` entscheidet. `Gate::allows('pupils.read', $pupil)` nimmt die Geltungsbereiche aus `AccessScoped::accessScopes()` oder aus einer Liste; ohne Objekt gelten nur Wege für die ganze Organisation. Kein `Gate::before`, kein Super-Admin an der Prüfung vorbei (F8). `AccessGates::shows('pupils.update', $pupil)` sagt nur für die Anzeige, ob ein Knopf sichtbar sein soll: ohne Eintrag im Protokoll, gibt nie einen Zugriff frei (E107) | Im Test |
| `Access\RightsOverview`, `Access\DescribesRights` | Rechteübersicht der angemeldeten Person (E119, #506): `RightsOverview::current()` liefert eigene Rollen mit wirksamen Rechten, nicht wirksame lokale Rollen mit Grund und ausgegraute Rollen aus `overview_roles`; Texte liefert das Modul, die Darstellung EduKSX-UI | Im Test |
| `Access\ModuleRoles`, `Access\ListsModulePeople` | Rollen im Modul vergeben, entziehen und aussetzen (E121, #509): gespeichert und bestätigt in Ident; Rollen kennzeichnet `assignable_roles` im Manifest, Personen nennt das Modul, Seite `rechte/rollen-vergeben` | Im Test |
| `Access\RoleHandover` | Lokal geführte Rollen als Vorschläge an Ident übergeben (F135, #528): Seite `rechte/uebergabe` mit Vorschau und Auswahl, bestätigt in Ident; ab Werk aus, je Schule eingeschaltet (`eduksx.access_handover`), Namen nennt das Modul. Nicht in Modulen ohne Schule beim Konto (#633) | Im Test |
| `Access\PlatformClaim`, `Access\PlatformEntry`, `AccessCheck::decidePlatform()` | Plattformkontext (R45, E61, E62): liest den eigenen Claim `eduksx_platform` (Modulrolle, Zuweisung, Ablauf; keine Organisation, keine Geltungsbereiche) und prüft Rechte mit Kontext `platform` nur gegen ihn; `eduksx_roles` gilt dafür nie und umgekehrt. Der Sperrstand der Plattform je Modul liegt unter `AccessState::PLATFORM` (Meldung und Abgleich mit `context: platform`); ist er veraltet, werden alle Plattformrechte verweigert. Ein Plattformrecht ist mindestens `privileged` und verlangt Step-up (E65); Gäste erhalten keines (E64), Servicekonten sind vom Step-up ausgenommen. `eduksx:zugriffsstand` gleicht ihn ab, sobald das Manifest Rechte der Plattform kennt; `AccessGates::register($claimOf, $platformClaimOf)` schliesst die Gates an | Im Test |
| `Access\AccessOrigin` | Vollständige Herkunft einer Zuweisung aus dem Claim (E53): `AccessOrigin::of($claim, $assignment)` holt sie für den Inspektor immer frisch bei Ident; `scopes()` liefert die Geltungsbereiche, auch `pupil` und `relation` (E45), und hält nur diese kurz und verschlüsselt vor (höchstens bis zum Ablauf des Tokens und der Zuweisung, getrennt nach Modul, Organisation, Akteur, Zuweisung und Konfigurationsversion; jeder Treffer wird erneut gegen den Claim geprüft). Nur für geltende, nicht gesperrte Zuweisungen des Claims und nur bei aktuellem Sperrstand; passt die Antwort nicht zum Claim (bei Gästen zur Gastsitzung) oder ist Ident nicht erreichbar, gibt es `null` und der Aufrufer verweigert. Einträge des Tokens mit `scopes_by_reference` löst `AccessCheck` hier selbst auf (F134, #561); ohne Auflösung geben sie kein Recht. Eigener Cache-Store mit `EDUKSX_ACCESS_ORIGIN_STORE` (`eduksx.access_state.origin_store`). Im lokalen Betrieb folgt die Herkunft mit Etappe 2b | Im Test |
| `Access\GuestAccess`, `Access\GuestSession` | Zugang ohne Konto per Link und Einmalcode (R13, E38, E44, #149): `issue()` stellt einen befristeten Zugang (höchstens 90 Tage) mit Funktionsrolle, Geltungsbereichen und Grundlage aus und gibt den Link einmal zurück; `code()` liefert einen Einmalcode für einen anderen Kanal als den des Links; `requestCode($token, $channel)` bereitet ihn auf Anforderung in der laufenden Anmeldung vor, `draw($codeId)` erzeugt ihn erst im Auftrag, der ihn verschickt, damit er nie in einer Warteschlange liegt (F145 c); er geht dann auch über denselben Kanal und für höchstens 10 Minuten (E70, nur für Zugänge, die mit `$codeOnDemand` ausgestellt sind); `accessCode()` stellt stattdessen einen Zugangscode aus, der bis zur Frist mehrfach gilt und nur per Brief oder persönlich hinausgeht (E71); `redeem($token, $code)` beginnt eine Sitzung oder liefert null, ohne den Grund zu verraten; `session($sid, $org)` prüft bei jeder Anfrage Sperre, Widerruf, Ablauf und Untätigkeit; `replaceLink()` tauscht den Link, der Zugangscode aus dem Brief bleibt (F145 a); `endAccessCode()` stellt Eltern auf den Weg ohne Brief um; `typo()` meldet einen Tippfehler im Zugangscode, ohne ihn zu zählen (F145 f); `revoke()`, `revokePurpose()`, `lock()`, `unlock()`, `forget()`, `forgetOrganization()`, `purge()`, alle an die Organisation gebunden und mit `$actor` für das Protokoll. Fristen und Grenzen je Zweck stehen unter `eduksx.guest_access.purposes`, nie lockerer als die Obergrenzen. Gespeichert sind nur Hashes, keine Adresse; mit Widerruf und Ablauf fallen Funktionsrolle, Geltungsbereiche und Grundlage weg. Braucht das Sicherheitsprotokoll. Der Baustein verschickt nichts: Das Modul stellt über zwei verschiedene Empfangswege zu, begrenzt die Anfragen je Adresse, hält den Link aus Protokollen und Referrern heraus, bietet Abmelden an und ruft beim Abschluss `revokePurpose()` auf. Der Claim eines Gastes im lokalen Betrieb folgt mit Etappe 2b | Im Test |
| `Access\GuestStep`, `Access\GuestEntries` | Zugang ohne Konto, Zusätze (#570, F145 e und h; Architektur UT9). `GuestStep` verlangt in der laufenden Sitzung nochmals einen Code: `request()`/`draw()` zum Senden oder `issue()` für Telefon und persönlich, `confirm()`, `confirmedUntil()`; gilt höchstens 15 Minuten und nur in dieser Sitzung. `GuestEntries` ist die einzige Ausnahme für besonders schützenswerte Angaben, nur für abgebende Lehrpersonen und ab Werk aus: `request()` schaltet gekennzeichnete Rechte (`guest_entry` im Manifest) für Zugänge einer Klasse ein, `confirm()` bestätigt eine zweite Person, jede Lehrperson einzeln ablehnbar, `end()` beendet sofort. Beide Personen brauchen das Recht `guest_access.sensitive_entry`. Die Prüfung verlangt genau ein Kind je Anfrage und einen frischen Code über einen zweiten Kanal. Rechte enden auf `create` oder `_own` (selbst Erfasstes), `read_class` oder `print_class` (Angaben der abgebenden Lehrpersonen derselben Klasse, #690). Pflicht des Moduls: Herkunft prüfen, keine Liste, kein Export, nie Ergänzungen der Schule oder gesperrte Angaben; gedruckt wird nur die Rückseite, ein Blatt je Kind (Einzelheiten bei `GuestEntries`) | Im Test; mit echten Daten erst nach O55 |
| `Access\PlatformAssignments`, `LocalClaim::forPlatform()`, Befehl `eduksx:plattformbetrieb` | Plattformrollen ohne Ident (#292, E82): Betriebsrolle auf schriftlichen Auftrag, solange weniger als zwei bestehen; jede weitere Plattformrolle als Antrag mit zweiter Person, frischem zweitem Faktor, höchstens 12 Monaten und halbjährlicher Überprüfung; lokaler Claim der Plattform für `AccessGates::register()` | Im Test |
| `Access\RoleProposals`, `Access\RoleTakeoverSource`, Befehl `eduksx:rollen-uebernehmen` | Übernahme bestehender Rollen als Vorschlag (#292, E83): nichts wird von selbst wirksam; der Organisations-Admin bestätigt und wählt den Geltungsbereich, Plattformrollen bestätigt der Plattformbetrieb mit zweiter Person. Anleitung: [docs/ANLEITUNG-ROLLENMODELL.md](docs/ANLEITUNG-ROLLENMODELL.md) | Im Test |
| `Access\CommandRun`, `EDUKSX_COMMAND_CONTACT` | Nachweis heikler Befehle (#555, F136): Auftrag, Kürzel und zweite Person; das Ereignis nennt Befehl, Schritt, Ergebnis und Organisation, damit das Modul die Schule informiert. Schritte mit zwei Personen verlangen in der Produktion einen Mailversand, der die Meldung hinausgibt (#667). Migration in `eduksx-security-migrations` |
| Anschluss an die Anmeldung (#162: Claim aus dem geprüften Token der Sitzung) | eigene Issues nach `docs/PLAN-OIDC-CLIENT-2026-12.md` | Offen |

```php
AccessManifest::problems(config('eduksx.access'));     // [] = gültig; sonst Liste der Verstösse mit Regel
RoleCatalog::ancestors('pedagogy.class_teacher');      // ['pedagogy.teacher', 'pedagogy', 'staff', 'person']
RoleCatalog::keyProblems('org.pedagogy.cycle3_head');  // [] – gültiger Schlüssel einer eigenen Rolle

$claim = RoleClaim::read($claims, 'registry', $organizationId, audience: 'registry');   // wirft InvalidRoleClaim; rohe Token-Claims nur über IdentClaims (prüft `second_factor`, #402)
foreach ($claim->entriesAt(now()) as $entry) { /* $entry->role, ->scopes, ->inherited, ->assignment, ->sourceRole */ }

$request = new AccessRequest('pupils.read', $organizationId, ['class' => ['class-3a'], 'site' => ['site-nord']]);
AccessCheck::decide($claim, $request)->allowed;                        // ein Objekt; ->explain() für die Rechteverwaltung
AccessCheck::scopes($claim, new AccessRequest('pupils.read', $organizationId), ['class', 'site']);   // [['class' => 'class-3a'], …] für die Abfrage
AccessGates::register(fn ($user): ?RoleClaim => $claim);               // danach: Gate::allows('pupils.read', $pupil)
AccessCheck::decidePlatform(PlatformClaim::read($claims, 'registry', audience: 'registry'), 'tenants.manage')->allowed;   // Plattformkontext
Log::info('zugriff', $decision->forLog());                             // Recht, Entscheid, Grund, Zuweisungen; nie explain()
```

Module setzen `schema` produktiv erst, wenn Etappe 2a abgeschlossen ist: Mit `schema` registriert
`Abilities::registerGates()` keine Gates und wirft (Default Deny, R34), und `assertRolesConform()` meldet es. Für Schema 2 gilt
`assertAccessManifestConforms()` im Konformitätstest; vor dem Umschalten mit dem vorbereiteten Manifest als Argument (#389).

**Vier-Augen-Vergabe (#49, optional):** Rollen in `role_requests.roles` nur über einen Antrag mit Auftragsreferenz und
Bestätigung durch eine zweite berechtigte Person (nie sich selbst, nicht frisch ernannt, nicht von der antragstellenden
Person angelegt); Verfall nach 30 Tagen, Löschung 30 Tage nach Entscheid oder Verfall (`eduksx:rollenantraege`, stündlich); der Grund aus fester Auswahl (`RoleRequest::REASONS`) endet mit dem Entscheid, jeder Schritt im
Sicherheitsprotokoll und als Ereignis `RoleRequestChanged` (Mails schickt das Modul). Tabelle:
`php artisan vendor:publish --tag=eduksx-role-request-migrations`.

```php
$this->app->bind(RoleRequestAccounts::class, UserRoleRequestAccounts::class);   // Brücke zu den Konten des Moduls
$antrag = app(RoleRequests::class)->request($admin, $person, 'school_head', 'RRB 2026/17');
app(RoleRequests::class)->approve($schulleitung, $antrag);                      // reject() lehnt ab bzw. zieht zurück
```

**Notfallzugriff (#66):** Besonders schützenswerte Rechte erhält der Super-Admin sonst nur über eine Rolle. Im Notfall
schaltet er sie mit frischem Step-up und Grund für eine Organisation frei, höchstens 60 Minuten; danach endet der Zugriff
von selbst (Zeitplan jede Minute). Beginn, Ende, Ablauf und die erste Nutzung jedes Rechts stehen im Sicherheitsprotokoll;
das Ereignis `EmergencyAccessChanged` nutzt das Modul, um die Admins der Organisation zu benachrichtigen. Die Organisation
der Anfrage setzt das Modul mit `OrganizationContext::set(…)`.

```php
Route::post('/admin/notfall', fn (Request $r) => EmergencyAccess::start($r, $r->user(), $orgId, $r->string('reason')))
    ->middleware(['auth', 'eduksx.step-up']);
Event::listen(EmergencyAccessChanged::class, NotifyOrganizationAdmins::class);
```

### Anmeldung über OIDC (im Aufbau)

Baustein `EduKSX\Core\Federation` nach [docs/PLAN-OIDC-CLIENT-2026-12.md](docs/PLAN-OIDC-CLIENT-2026-12.md) (#162,
Etappen #216 bis #220), alle Klassen `@experimental`. Das lokale Login bleibt Standard (AN1).

| Teil | Stand | Status |
| --- | --- | --- |
| `Federation\Provider`, `ProviderKind`: Anbieter `entra` (feste Mandanten-ID, «common» verboten), `google` (fester Aussteller, `hd` nur aus `domains`, #353) und `generic`; Scopes nur `openid`, `profile`, `email`; Geheimnis nur in den Einstellungen (`federation.{anbieter}.client_secret`, Typ `secret`) | #216 | In Arbeit |
| Tabelle `identity_links` (Aussteller, Subjekt, Konto, bei Entra `tid`/`oid`, Zeitpunkt der Verknüpfung; kein Name, keine E-Mail-Adresse, keine Tokens) | #216 | In Arbeit |
| `Federation\Discovery` (Aussteller genau wie eingerichtet, nur https, 1 Stunde vorgehalten), `Federation\Jwks` (1 Stunde, bei unbekannter `kid` ein Neuabruf mit Sperrfrist 60 Sekunden), `Federation\IdTokenVerifier` (nur RS256/ES256, `kid` Pflicht, `iss`, `aud`, `azp`, `exp`, `iat`, `nbf`, `nonce`, bei Entra `tid`/`oid`; Toleranz höchstens 60 Sekunden). Ergebnis ist nur eine `Federation\Identity`, alle übrigen Claims werden verworfen; Fehler als `FederationFailed` mit festem Code | #217 | In Arbeit |
| `Federation\AuthorizationRequest` (PKCE S256, `state` und `nonce` nur in der Sitzung, einmalig, höchstens 5 offen und 10 Minuten), `Federation\TokenClient` (vertraulicher Client, Geheimnis aus den Einstellungen, Access- und Refresh-Token verworfen), `FederationController` mit Routen `eduksx.federation.redirect` (`GET {präfix}/{anbieter}`) und `eduksx.federation.callback` (`GET {präfix}/{anbieter}/rueck`): prüft `state`, Rücksprungadresse und `iss`, erneuert die Sitzungs-ID und übergibt die `Identity` an `Federation::completeUsing()` des Moduls (bis #219); ohne belegten zweiten Faktor weist es mit `FederationFailed::because('factor_missing')` ab (#479) | #218 | In Arbeit |
| Verknüpfung mit dem Konto: Schnittstelle `Federation\AccountResolver` setzt das Modul um und bindet sie mit `Federation::accountsUsing()` ein; `Federation\IdentityLinks` (nachschlagen, anlegen, lösen, `forgetAccount()` Pflicht beim Löschen eines Kontos), `Federation\LinkPolicy` (einmalige Bestätigung mit lokalem Passwort, bei Verwaltungsrechten zusätzlich zweiter Faktor, gleiche Antwort für jede Ablehnung), `Federation\FederatedLogin`, Bestätigungsseite `eduksx.federation.link` (`{präfix}/verknuepfen`, Ansicht `eduksx::federation-link`, 5 Versuche in 5 Minuten). Neue Konten nur über `AccountResolver::provision()` mit Zuweisung | #219 | In Arbeit |
| Abmelden `POST {präfix}/abmelden` (`eduksx.federation.logout`): zuerst endet die Sitzung im Modul, dann RP-initiated Logout beim Anbieter mit `client_id` und `post_logout_redirect_uri` (`eduksx.federation.after_logout`); antwortet der Anbieter nicht, bleibt es dabei. `Federation\FederationAudit` schreibt `login.succeeded`, `login.failed`, `identity.linked`, `identity.unlinked`, `identity.link_refused` mit Anbieter, interner Konto-ID und Fehlercode ins Sicherheitsprotokoll, nie Subjekt, E-Mail-Adresse oder Token. Befehl `php artisan eduksx:anmeldung-pruefen {anbieter}` prüft Einstellungen, Discovery, Schlüssel und Geheimnis und nennt die Adresse für die Anmeldung im Browser | #220 | In Arbeit |
| Anmeldemodus `auth.mode` (`local`, `federated`, `mixed` nur mit `eduksx.federation.mixed_allowed`): `Federation\AuthMode::switchTo()` verlangt Verwaltungsrecht, frischen zweiten Faktor und in Richtung Anbieter die Probeanmeldung desselben Kontos (höchstens 10 Minuten, einmalig) sowie zwei bereite Notfallkonten (siehe «Notfallkonten»); beim Umschalten enden lokale Sitzungen normaler Konten. Das Modul setzt dazu `Federation\ModeAccounts` um und ruft im lokalen Login `AuthMode::attemptLocal()` und danach `AuthMode::localLoginSucceeded()` auf – ohne diesen Aufruf gibt es keine Sperre. Konto-IDs sind UUIDs; wer den Resolver später nicht mehr einbindet, sperrt auch die Notfallkonten (zuerst `eduksx:anmeldemodus local`). Tabelle `auth_mode_changes` (ohne Konto-ID, 1 Jahr). Ereignisse `AuthModeChanged`, `BreakGlassLogin`, `FederationGraceEnding` (7 Tage vor Fristende), `UnlinkedAccountsDeactivated`; das Modul informiert die Betroffenen. Befehl `php artisan eduksx:anmeldemodus` (Stand, `--deaktivieren` als Probelauf, mit `--bestaetigt` wirksam, Notfall zurück: `local --konto=<id>` mit Auftrag und zwei Personen, #617). Module ohne Rückweg von Ident brauchen dafür `--feststellung` und `--ausfall-seit` oder `--eingestellt`; danach sind verknüpfte Konten gesperrt bis `--freigeben=<id>` (#645) | #189, #645 | In Arbeit |
| Ausfall des Anmeldedienstes (AU3): Antwortet der Anbieter nicht oder meldet er einen Fehler, erscheint eine eigene Meldung. `EDUKSX_SIGN_IN_SUPPORT` nennt die Stelle der Schule, keine Person. Bei einem dauerhaften Ausfall führt `eduksx:ident-rueckweg` eine Organisation geordnet auf die lokale Anmeldung zurück (AU4), siehe [Anleitung](docs/ANLEITUNG-ROLLENMODELL.md#rückweg-nach-einem-dauerhaften-ausfall-von-ident-632-konzept-anmeldung-au4) | #627, #632 | Im Test |
| Konten aus Ident (S3): Mit `eduksx.federation.ident_provider` (Schlüssel des Anbieters) gibt Core die S4-Ereignisse `ident.user.disabled` (sperren, Sitzungen beenden), `ident.user.deleted` (löschen nach Löschkonzept, danach Verknüpfung und Konto-ID im Sicherheitsprotokoll entfernt), `ident.membership.removed` (Zugehörigkeit entziehen, #302; ohne `subject` keine Wirkung) und `ident.organization.deleted` an `Federation\AccountLifecycle` des Moduls weiter. Zuordnung über Aussteller und Subjekt in `identity_links`; unbekanntes Subjekt ohne Wirkung; Fehler im Modul → 500, Ident wiederholt; Methoden müssen idempotent sein. Sicherheitsprotokoll `account.locked_by_ident`, `account.deleted_by_ident`, `membership.removed_by_ident`, `organization.removed_by_ident` | #184, #302 | In Arbeit |
| Bestandsabgleich mit Ident (KONZEPT-BESTANDSABGLEICH, BA1–BA16): `eduksx:bestandsabgleich` holt verpasste Löschungen und Entzüge nach. Schalter `eduksx.ident_reconciliation.enabled` (ab Werk aus), Kontomodell mit `Federation\AccountReconciliation` (Zugehörigkeiten, lokale Zuweisung, `suspend`/`release`), Tabellen `--tag=eduksx-ident-reconciliation-migrations`. Fragt mit den eigenen Paaren (Subjekt, Organisation) in Blöcken zu 500 `POST /api/v1/accounts/status`; Schritt 1 sofort (sperren bzw. ruhen lassen), Schritt 2 nach 24 Stunden mit gleicher Stand-Kennung (Löschung bzw. Entzug über denselben Weg wie die Ereignisse, Herkunft `reconciliation`). Notbremse mit Freigabe/Verwerfen (`--freigeben`, `--verwerfen` mit `--lauf`, `--grund` und zweimal `--person`; alle Entscheide mit Auftrag und zwei Personen, #617), Aufräumen nach dem Ausschalten (`--vermerke-aufheben`), Schwellen bis zum Vierfachen, Pflichtlauf nach dem Zurückspielen (Anmeldung über Ident bis dahin gesperrt), Systemprüfung `ident_reconciliation`, Kennzahlen `ident_reconciliation_*`. Löschung bei `unknown` erst mit `delete_unknown` (Auflage C10); Konten, die länger als `unresolved_days` (60) ungeklärt gesperrt sind, meldet die Systemprüfung als Anzahl (#494). Ausnahmen des Moduls: Zugehörigkeiten, für die nur `unknown` zählt (`Federation\IgnoresDepartures`, BA19, #484), und Konten, die es absichtlich nicht sperrt (`throw new Federation\SuspensionDeclined` in `suspend()`, BA20, #496); beides nennt die Systemprüfung als Anzahl. Module prüfen `IdentReconciliation::isSuspended()` bzw. `loginBlocked()` bei Sitzung und «Angemeldet bleiben». Speichert das Modul die Schule nicht beim Konto, fragt es je Konto (`per_account`, `Federation\RestsAccounts`, BA17): Das Konto ruht, Löschung oder Lösen der Verknüpfung nach 30 Tagen, `isResting()` | #310, #488 | Im Test |
| Faktor des Anbieters (KONZEPT-ANMELDUNG FA1–FA7): `second_factor` je Anbieter (ab Werk aus, bei Google nicht möglich); `Federation\ProviderFactor` erkennt `mfa` in `amr` (Entra v2.0: `amr` und `auth_time` als optionale Claims eintragen), `acr` zählt nicht. In der Sitzung nur das Ergebnis, an das Konto gebunden: `Federation::providerFactor($request)`; ohne Beleg verlangt das Modul seinen eigenen Faktor. Frische Bestätigung über den Anbieter `GET {präfix}/{anbieter}/bestaetigen` (`eduksx.federation.step-up`, `prompt=login`, `max_age=0`, `auth_time` nach dem Start, dasselbe Konto), danach gilt `Auth\StepUp`. Sicherheitsprotokoll zusätzlich `logout.succeeded`, `step_up.succeeded`, `step_up.failed`, bei Erfolg `factor: provider` | #353 | Im Test |
| Passkey-Pflicht mit Ident (KONZEPT-ANMELDUNG §3d PM1–PM8, PD1–PD12): `Federation\PasskeyEnforcement`, Stand `off` → `ready` (höchstens 7 Tage) → `on`, ab Werk `off`, nur im Modus `federated` oder `mixed`. Bei `on` braucht ein Konto mit `eduksx_passkey_required` = `true` bei Anmeldung und Bestätigung den Passkey-Beleg; der Wert wird nie gespeichert. Im Modul: `prepare()`, danach Bestätigung über `eduksx.federation.step-up`, dann `enable()`; `disable()` aus `on` nur mit frischem Passkey. Der Resolver setzt `PasskeyEnforcementAccounts` um; Listener für `PasskeyEnforcementChanged` und `PasskeyEnforcementDisrupted` melden an die Funktionsadresse; nach einer Abweisung steht die Adresse der Einrichtung in `session(Federation::PASSKEY_SETUP)` (`EDUKSX_PASSKEY_SETUP_URL`; Module mit eigenem Block `federation` in der Konfiguration ergänzen `passkey_setup_url` und `passkey_alert_after`). `eduksx.step_up.home` nie hinter `eduksx.step-up` legen (Kreis bei gestörter Bestätigung). Stand im Steckbrief als `auth.passkey_enforcement`. Befehl `eduksx:passkey-durchsetzung` (Stand; Notfall `off --konto=<id>` mit Auftrag und zwei Personen, #617). **Vor der Erprobung (PM7) ausserhalb von test nicht einschalten** | #396, #413 | Im Test |
| Profilabgleich (S3, F2): `eduksx.federation.profile_claims` (Standard leer; erlaubt `email`, `given_name`, `family_name`, `name`, `locale`, Zweck je Feld in der `DATENSCHUTZ.md` des Moduls) gibt bei jeder Anmeldung über den Ident-Anbieter nur diese Claims an `ProfileSync::syncProfile()` (eigene, optionale Schnittstelle), fehlende als null; nie in Sitzung oder Protokoll; nach der Bestätigung einer Verknüpfung erst bei der nächsten Anmeldung. Das gilt nur, wenn der Anbieter die Scopes `profile`/`email` verlangt (Art `ident`: nur auf test, sonst siehe #489 unten); er fordert dann genau die nötigen an, sonst melden `eduksx:anmeldung-pruefen` und die Anmeldung einen Fehler. `Identity::$organizationId` nennt bei der ersten Anmeldung die Zielorganisation. Eine E-Mail-Adresse, die Ident nicht als bestätigt nennt, fehlt ganz (#414) | #184 | In Arbeit |
| Verknüpfen aus «Mein Konto» und neue Anmeldung: `Federation::startLink($request, 'ident')` verknüpft das angemeldete Konto, verlangt beim Anbieter immer eine neue Anmeldung, legt nie ein Konto an und wechselt nie die Person. `Federation::start($request, 'ident', freshLogin: true)` verlangt die neue Anmeldung ohne angemeldetes Konto; ohne Beleg (`auth_time`) scheitert sie mit `login_not_fresh`. Beide ruft das Modul aus einem eigenen Controller auf. Auch über die Anmeldeseite verlangt Core vor jeder Bestätigung eines bestehenden Kontos eine neue Anmeldung, wenn beim Anbieter nur eine schon offene Sitzung galt; `auth_time` muss dafür im Token stehen (bei Entra als optionalen Claim eintragen). Google kennt keine erzwungene Anmeldung, dort wählt die Person das Konto ausdrücklich | #419, #426 | Im Test |
| Anmeldung ohne lokales Konto, z. B. für ein Portal: `AuthorizationRequest::start()` beginnt, `Federation::receive($request, $provider)` wertet den Rücksprung mit denselben Prüfungen wie Core aus und liefert `Federation\ProviderLogin` (Identität, Passkey-Beleg, Zeitpunkt der Anmeldung, Claims, ID-Token zum Abmelden). Ein Refresh-Token wird sofort widerrufen. Sitzungs-ID erneuern, Zugang entscheiden und protokollieren macht die Anwendung | #514 | Im Test |
| Ident-Konto beim Verknüpfen anzeigen: `eduksx.federation.link_label` = `email` (ab Werk aus) fordert die bestätigte E-Mail-Adresse an, nur beim Anbieter der Art `ident` aus `ident_provider` und nur bei `startLink()` oder `start(…, linkLabel: true)`, immer mit neuer Anmeldung. Die Bestätigungsseite zeigt sie; eigene Seiten lesen `FederatedLogin::pendingLabel($request)` und brechen mit `FederatedLogin::cancel()` oder `POST {präfix}/verknuepfen/abbrechen` ab, ein eigener Abschluss (`completeUsing()`) liest das Anfrage-Attribut `Federation::LINK_LABEL`. Nur anzeigen, nie speichern. Zweck in der `DATENSCHUTZ.md` des Moduls nennen; in Zitadel braucht die Anwendung «User Info inside ID Token» | #455 | Im Test |
| Höchstens eine Verknüpfung je Konto und Anbieter: Migration mit `--tag=eduksx-federation-migrations`, vorher `eduksx:verknuepfungen-pruefen` (`--loesen` und `--geklaert` mit Auftrag und zwei Personen, #617). Konten mit mehreren ruhen (`link_ambiguous`), bis geklärt ist, welche gilt; Ident-Löschungen entfernen dann nur die Verknüpfung, und das Konto ruht bis zur Klärung. Nach dem Einspielen alle Sitzungen und «Angemeldet bleiben» beenden. Lösen: `Access\LinkManagement` (`unlinkOwn()`, für die Kontoverwaltung `links()`, `unlinkFor()`, `release()`, 7 Tage gültig, `ambiguous()`, `clarify()`), das Modul setzt `Federation\ManagesIdentityLinks` um, beendet darin die Sitzungen und benachrichtigt die Person | #453 | Im Test |
| Abmelden bei Ident ohne Rückfrage: `POST {präfix}/abmelden` beendet auch die Sitzung bei Ident, von Server zu Server mit dem verschlüsselt aufbewahrten ID-Token. Die Seite nach dem Abmelden zeigt `status` an. Sonst Seite mit Hinweis `eduksx::federation-logout` | #456 | Im Test |
| Organisation der Anmeldung (nur Art `ident`): `Federation::start($request, 'ident', organizationId: $id)` und `startLink()` fordern sie an, die Auswahl zeigt das Modul und schickt sie per POST (Laravel merkt sich GET-Adressen in der Sitzung). Eine Instanz je Schule gibt sie im ServiceProvider fest vor: `Federation::organizationUsing(fn (): ?string => …)`; ohne gültige ID ist dann keine Anmeldung über Ident möglich, auch nicht für Personen nur mit Plattformrollen. Eine andere oder fehlende Organisation im Token scheitert mit `organization_mismatch`, vor dem Anlegen, Verknüpfen und Anmelden. Die Vorgabe gilt für neue Anmeldungen; nach dem Setzen oder Ändern beendet der Betrieb alle Sitzungen. Grenze: Personen mit Rollen in mehreren Organisationen werden abgewiesen, bis Ident die Anforderung auswerten kann (Plan OIDC AM12). In Tests: `FakeIdent::$memberships` | #439 | Im Test |
| Konto mit Profilangaben anlegen: Setzt der Resolver zusätzlich `Federation\ProvisionsWithProfile` um, erhält er die freigegebenen Angaben und die `Federation\ModuleAssignment` (Organisation, Modulrollen, Plattformrollen), und nur wenn Ident eine geltende Zuweisung zum Modul nennt. Anlegen und Verknüpfen laufen in einer Transaktion auf der Standardverbindung. Ein eigener Abschluss (`completeUsing()`) erhält Angaben und Zuweisung als dritten und vierten Wert und reicht sie nur an `FederatedLogin::complete()` weiter | #414 | Im Test |
| Konto erst nach einem Hinweis: Verlangt der Anbieter `ident` die Scopes `profile` und `email` nicht, setzt das Kontomodell `Federation\OffersAccount` um. `accountNotice()` liefert die Texte der Hinweisseite (`Federation\AccountNotice`) oder null, wenn kein Konto entstehen darf, z. B. weil die Installation die Organisation nicht führt. Core fordert Name und Adresse erst nach der Bestätigung an, nie die Sprache, und zeigt danach die Angaben aus `accountProfile()`. Eigene Seiten: `eduksx.federation.account_view` (`$notice`, `$claims`, `$action`, `$cancel`, `$link`) und `account_created_view` (`$profile`, `$correction`, `$continue`) oder `--tag=eduksx-views` | #489 | Im Test |
| Geänderte Namen und Adressen nachführen: Setzt das Kontomodell `Federation\RefreshesProfile` um (`applyProfile()`, `profileCorrection()`), merkt sich Core nach `ident.user.updated` nur «Angaben prüfen» und fragt Ident nach der nächsten Anmeldung in einer zweiten Anfrage. Weicht etwas ab, zeigt `eduksx::federation-profile` bisher und neu; erst die Person übernimmt. «Später» fragt frühestens nach 7 Tagen wieder, höchstens dreimal. Kontoseite: Knopf auf `eduksx.federation.profile.start`, wenn `ProfileRefresh::available($id)`. Eine neue Adresse verlangt einen frischen Faktor, ab Rang 2 zuerst `ProfileRefresh::releaseAddress()` der Kontoverwaltung. **Im Modul:** bei jeder eigenen Änderung `ProfileRefresh::maintained($id, ['email'])` bzw. `['name']` aufrufen; vor jedem Link, der ein Konto öffnet (auch «Passwort vergessen»), `mayRecover($id)` und vor Mails mit Inhalt `addressUsable($id)` fragen; `addressChangedAt($id)` nach der Anmeldung anzeigen; Konten, die schon aus Ident stammen, einmal mit `fromIdent($id, [...])` kennzeichnen. Tabelle `identity_profile_refreshes` (`--tag=eduksx-federation-migrations`) | #686 | Im Test |
| Nur Anmeldung: `EDUKSX_FEDERATION_LOGIN_ONLY=true`, wenn das Modul über Ident nur anmeldet und bestehende Konten verknüpft; Rollen bleiben lokal, `access_state.ident_url` bleibt leer, es entsteht nie ein Konto. Ein eigener Block `federation` ergänzt `login_only`; Ident führt die Anwendung ebenfalls als «nur Anmeldung». Ohne diesen Eintrag braucht jede Anmeldung über Ident eine Rolle für das Modul. Wechselt die Organisation bei einer Erneuerung, endet die Sitzung mit Hinweis | #487 | Im Test |
| Abmeldung vom Anbieter (Back-Channel-Logout): `eduksx.federation.backchannel_logout` (ab Werk aus), Adresse beim Anbieter `POST {präfix}/{anbieter}/abmeldung`, Tabelle `federation_logout_marks` (`--tag=eduksx-federation-migrations`, nur HMAC-Werte, 24 Stunden). Core hängt die Prüfung an die Gruppe `web`; **andere Gruppen mit Sitzung brauchen die Middleware `eduksx.federation.session`**. Die Sitzung endet bei ihrer nächsten Anfrage, spätestens nach 24 Stunden. Kein «Angemeldet bleiben» für Anmeldungen über den Anbieter. Ein eigener Abschluss (`completeUsing()`) ruft `FederatedSessions::begin()` selbst auf. Eigene Spuren ausserhalb der Sitzung räumt das Modul mit `Federation\EndsFederatedSessions` auf. Sicherheitsprotokoll `logout.by_provider`, `logout.rejected` | #415 | Im Test |

### Anmeldung (Stufe 1)

Nach EduKSX-Architektur KONZEPT-ANMELDUNG §3 (Quelle Glossary). Masken und Controller bleiben vorerst im Modul; Core
liefert die Regeln. Einschalten mit `EDUKSX_AUTH_LOCAL=true` (Einstellungen `auth.*` nach AN5, Sicherheitsprotokoll).
`LoginThrottle` bildet die Schlüssel im Cache als HMAC-SHA-256 mit `APP_KEY` (#305), damit sich Konten und Adressen
aus dem Cache nicht durchprobieren lassen (eigener, von `APP_KEY` abgeleiteter Teilschlüssel); ohne App-Schlüssel
bricht die Prüfung mit `LogicException` ab. Der Schutz hängt am Geheimhalten von `APP_KEY`: Jede Umgebung
(Entwicklung, Test, Produktion) braucht ihren eigenen. Dieselbe Bildung (`Security\PseudonymousKey::of($zweck, $wert)`) gilt
für die Drosselung von API und Ereignissen (#309).

```php
$request->validate(['password' => ['required', 'confirmed', PasswordRules::rule($user->hasTwoFactor())]]);
if ($wait = LoginThrottle::blockedFor($email, $request->ip())) { /* generischer Text, «in $wait Sekunden» */ }
LoginThrottle::hit($email, $request->ip(), $user?->id);                  // nach falschem Passwort; Konto-ID nur, wenn das Konto besteht
$step = Totp::verify($secret, $code, $user->two_factor_last_step);       // null = falsch oder schon verwendet
['plain' => $show, 'hashes' => $store] = RecoveryCodes::generate();
LocalLogin::log('login.succeeded', $organizationId, new Actor('user', $user->id));

// bootstrap/app.php: Sitzung 30 Min. Leerlauf in der Administration, 8 Std. sonst, absolut 12 Std.
$middleware->web(append: [\EduKSX\Core\Http\Middleware\SessionTimeout::class]);
```

Endet eine über EduKSX-Ident angemeldete Sitzung, ohne dass Ident die Abmeldung bestätigt hat, verlangt die nächste Anmeldung im selben
Browser dort die Angaben neu, auch am eigenen Gerät (#538). Der Core merkt sich das im Cookie `eduksx_open_login` (nur der Name des Anbieters,
verschlüsselt, 30 Tage). Das Modul nennt es in seinem Datenschutzhinweis als technisch nötiges Cookie.

Liste bekannter Passwörter: `EDUKSX_PASSWORD_BLOCKLIST=/pfad/liste.txt` (ein Passwort je Zeile). Externer Abgleich
nur mit der Einstellung `auth.password_breach_check` (Vorgabe aus).

**Kontosperre (#385):** Nach 10 Fehlanmeldungen in 15 Minuten nimmt `LoginThrottle` für diese Eingabe 15 Minuten lang kein Passwort an, egal von
welcher Adresse (`eduksx.auth.lock`). Die Sperre endet von selbst. `blockedFor()` nur vor der Prüfung eines Passworts fragen: Passkey und EduKSX-Ident
bleiben offen. Notfallkonten sind ausgenommen, solange sie den Anmeldenamen des Core behalten. Eine Antwort nennt nie, ob ein Konto besteht.

### Auffällige Zugriffe melden

`Security\Alerts` (#298, #385, Rollenkonzept F141 g bis i) meldet vier Muster an eine Funktionsadresse, höchstens einmal je Stunde, Muster und Konto. Der Text
nennt nie Person, Konto, IP-Adresse oder Datensatz; die Einzelheiten stehen im Sicherheitsprotokoll (`alert.*`, 12 Monate). Ab Werk aus. **Vor dem
Einschalten informiert die Schule ihre Mitarbeitenden** ([Musterinformation](docs/MUSTERINFORMATION-PROTOKOLLIERUNG.md)). Alle Schwellen sind
vorläufig, bis die Fachperson Datenschutz sie beurteilt hat.

| Muster | Schwelle ab Werk (`eduksx.alerts`) | Geht an | Status |
| --- | --- | --- | --- |
| Fehlanmeldungen | in 15 Minuten 10 je Konto, 30 je Adresse, 100 im Modul | Betrieb | Im Test |
| Geschützte Datensätze | in 60 Minuten je Konto 200 mit erhöhtem Schutz oder 50 besonders schützenswerte; Exporte zählen nicht | Schule | Im Test |
| Abgelehnte Zugriffe | in 60 Minuten je Konto 20 gleiche oder 10 verschiedene Datensätze | Schule, bei der Plattform Betrieb | Im Test |
| Neue erhöhte Rechte | jede wirksame Zuweisung; Zuweisungen in Ident meldet Ident | Schule, bei der Plattform Betrieb | Im Test |
| Ungewohnte Umgebung | erste Anmeldung in einem Browser oder aus einem Land, höchstens eine Mail je Tag | nur die Person | Im Test |

```php
// Service-Provider des Moduls
Alerts::schoolUsing(fn (string $organizationId): ?string => School::find($organizationId)?->security_contact);   // Funktionsadresse, nie persönlich
SignInNotices::addressUsing(fn (string $accountId): ?string => User::find($accountId)?->email);

// nach vollständig geprüfter Anmeldung mit Passwort; Passkey und andere Anbieter meldet der Core selbst
SignInEnvironment::succeeded($request, (string) $user->id);
```

- **Im Betrieb:** `EDUKSX_ALERTS=true`, `EDUKSX_ALERT_CONTACTS` (Funktionsadressen, mit Komma getrennt), Tabelle mit
  `php artisan vendor:publish --tag=eduksx-sign-in-environment-migrations`. Was fehlt, zeigt der Systemzustand (Prüfung `alerts`).
- **Land:** `EDUKSX_ALERT_COUNTRY_HEADER` nennt die Kopfzeile, in die der eigene Proxy den Ländercode schreibt; sie gilt nur von einem
  vertrauenswürdigen Proxy. Oder das Modul bestimmt es mit `SignInEnvironment::countryUsing()`. Der Core fragt keinen externen Dienst und speichert
  nur den Code. Ohne Quelle zählt nur der Browser.
- **Auskunft:** `SignInEnvironment::describe($accountId)` nennt der Person, was gespeichert ist (Art, Land, Monat der letzten Anmeldung).
- **Referenzen:** Beim Öffnen geschützter Datensätze `records` mitgeben. Ohne Referenz zählt jede lesende Anfrage als ein Datensatz, Speichern nicht.
- **Cookie:** `eduksx_browser`, eine Zufallszahl, 180 Tage. Das Modul nennt es im Datenschutzhinweis als technisch nötiges Cookie.
- **Nur Prüfungen zählen, die im Protokoll stehen.** Für Menüs und Knöpfe `AccessCheck::shows()` verwenden, sonst lösen verborgene Einträge Meldungen aus.

### Drosselung je Funktion

`throttle:30,1` von Laravel zählt alle so gedrosselten Routen einer Person zusammen: Wer auf einer Seite zügig arbeitet, sperrt sich auch die
anderen. Die Middleware `eduksx.throttle:<name>,<je Minute>` (#525) führt je Name einen eigenen Zähler je Konto, ohne Anmeldung je Adresse,
und legt nur pseudonyme Schlüssel in den Cache. Ohne Zahl gelten 30 je Minute.

```php
Route::post('begriffe/import', …)->middleware('eduksx.throttle:glossary-import,10');
```

Der Name beginnt mit dem Schlüssel des Moduls; `eduksx-…` gehört dem Core. Routen mit demselben Namen teilen den Zähler. Die Routen des Core
verwenden sie ebenfalls (`eduksx-access-assignments`, `eduksx-step-up`, `eduksx-mail-test` usw., siehe `CoreServiceProvider`); der Betrieb passt
eine Grenze unter `eduksx.rate_limit.functions` an, z. B. `['eduksx-access-assignments' => 60]`.

Liegt der Zwischenspeicher in der Datenbank, entfernt der Zeitplan `eduksx-cache-prune` täglich abgelaufene Zeilen aus `cache` und `cache_locks`.
Ein eigener Lauf dafür im Modul ist nicht mehr nötig.

**Erlaubte E-Mail-Domains (#55):** Einstellung `accounts.allowed_domains` (Domains durch Komma, leer = alle, Vorgabe
leer; mit `EDUKSX_ALLOWED_EMAIL_DOMAINS` gesperrt). Das Modul prüft beim Anlegen, Einladen und Ändern der E-Mail-Adresse,
in der Administration und im Befehl zum Anlegen. Verglichen wird die Domain exakt, ohne Subdomains.

```php
$request->validate(['email' => ['required', 'email', AllowedDomains::rule()]]);
if (! AllowedDomains::allows($email)) { $this->error(AllowedDomains::message()); return self::FAILURE; }
**Step-up (#50):** frische Bestätigung mit TOTP (höchstens 10 Minuten alt) vor heiklen Aktionen; optional, das
Modul wählt die Aktionen. `step_up.routes => true` legt die Bestätigungsseite an (`/bestaetigen`, schlichte Ansicht
`eduksx::step-up`, eigene mit `--tag=eduksx-views` bzw. `step_up.view`); API-Anfragen erhalten 423 als problem+json. Eine Bestätigung
gilt nur für das Konto, das sie abgegeben hat; beim Abmelden und beim Wechsel der Person verfällt sie (#435).

```php
Route::middleware('eduksx.step-up')->post('/admin/konten', …);   // geschützte Aktion
StepUp::confirmed($request);                                     // nach Anmeldung mit zweitem Faktor
PasskeyEnforcement::stepUpProvider($request);                    // nicht null: bei Ident bestätigen, eigenen Code nicht annehmen (#396)
StepUp::verifyUsing(fn ($user, $code) => …);                     // andere Ablage des Geheimnisses, Testmodus
```

Eine Bestätigung bei Ident oder einem anderen Anbieter genügt ab Werk auch hier. Mit `'step_up' => ['own_factor' => true]`
verlangt das Modul danach zusätzlich den eigenen Faktor, wenn das Konto einen hat (`two_factor_secret` oder Passkey;
mit `StepUp::verifyUsing()` ist `StepUp::ownFactorUsing(fn ($user) => …)` Pflicht, sonst bricht die Bestätigung ab, #427).

- Die Einstellung wirkt auf Prüfungen über `Auth\StepUp`, also Routen mit `eduksx.step-up`. Was der Core im Betrieb mit Ident am
  Token prüft, bleibt beim Faktor von Ident: Rechte mit `step_up`, Halt, Notfallzugriff, Protokoll der Plattform und
  eingeschränkte Bearbeitung.
- Die mitgelieferte Bestätigungsseite nimmt nur Codes an. Haben Konten nur einen Passkey, braucht das Modul vor dem Einschalten
  eine eigene Ansicht mit `Passkeys::stepUpOptions()` und `Passkeys::confirmStepUp()`; sonst kommen sie nicht weiter.

**Zweiter Faktor für lokale Konten (#594):** `Auth\TwoFactor` führt den ganzen Ablauf, Seiten und Texte bleiben im Modul. Das Konto braucht die Felder aus
`TwoFactor::FIELDS`; was das Modul beachten muss, steht an der Klasse.

```php
['secret' => $s, 'uri' => $uri] = TwoFactor::begin($request, $user, $user->email);   // QR-Code zeigen
$codes = TwoFactor::confirm($request, $user, $code);                                 // Wiederherstellungscodes einmal zeigen
$method = TwoFactor::challenge($request, $user, $code);                              // nach dem Passwort, vor dem Anmelden
```

**Bestätigung für einen Abruf (#594):** `Auth\PurposeConfirmation` öffnet genau einen Abruf, z. B. einen Export: für einen Zweck und ein Ziel, einmal, 2 Minuten.

```php
PurposeConfirmation::confirmed($request, 'students.export', $exportId);                 // in der Anfrage, die den Faktor geprüft hat
abort_unless(PurposeConfirmation::take($request, 'students.export', $exportId), 423);   // beim Abruf
```

**Einstiegsseiten (#573):** Seiten für Zugangslinks trägt das Modul in `eduksx.auth.entry_paths` ein (z. B. `zugang`). Eine abgelaufene Sitzung endet auch dort, aber
der Core leitet nicht um; sonst ginge der Teil des Links nach `#` verloren.

### Notfallkonten

Zwei Konten ohne Person für den Ausfall des Anbieters (`Federation\EmergencyAccess`, KONZEPT-ANMELDUNG NK1 bis NK6). Ohne zwei bereite
Notfallkonten lässt sich der Anmeldemodus nicht auf `federated` oder `mixed` umschalten.

- **Im Modul:** Der `AccountResolver` setzt `Federation\EmergencyAccounts` um (Speichern, Sperren, Löschen im Kontomodell). Nach jeder
  Anmeldung, auch mit Passkey, `AuthMode::localLoginSucceeded()`; nach richtigem Passwort und falschem zweitem Faktor
  `EmergencyAccess::codeFailed()`. Kein anderer Weg im Modul ändert diese Konten.
- **Einrichten:** `EDUKSX_EMERGENCY_CONTACTS` nennt zwei Funktionsadressen, mit Komma getrennt. Danach auf dem Server
  `php artisan eduksx:notfallkonto anlegen 1 --auftrag=<nummer> --kuerzel=<kürzel>` und dasselbe für 2; ausserhalb von Test bestätigt eine zweite
  Person (Anleitung Rollenmodell, Abschnitt 6). Zugangsdaten erscheinen nur einmal; gespeichert wird erst
  nach dem richtigen Code aus der App. Passwort und Schlüssel getrennt und versiegelt hinterlegen.
- **Weitere Schritte:** `status`, `zuruecksetzen`, `sperren`, `entfernen`. Die feste Rolle (`eduksx:notfallkonto-rolle`) setzt und entzieht der Befehl
  mit, wo der Core sie führt. Andere Rollen erhält ein Notfallkonto nie, mit und ohne Ident; bestehende Zuweisungen wirken nicht (#544).
- **Meldung:** Anlegen, Zurücksetzen, Sperren, Entfernen, Anmeldung und falscher zweiter Faktor gehen an beide Adressen. Dafür eine echte
  Warteschlange einrichten: Mit `sync` wartet die Anmeldung, bis der Mailserver antwortet. Fehler zeigen die Systemprüfung
  `emergency_accounts` und das Sicherheitsprotokoll (`breakglass.notice_failed`).
- **Gestörtes Protokoll:** Anmelden und Sperren gehen trotzdem, die Meldung auch; der Fehler steht als `critical` im Log.
- **Protokoll und Meldung zugleich gestört (#549):** Im Log steht `critical` `eduksx.emergency.unnoticed`; die Systemprüfung `emergency_accounts`
  und die Kennzahl `emergency_unnoticed` zeigen es 30 Tage lang. Der Zeitpunkt liegt dafür in `storage/app/eduksx/notfallkonto-ausfall`, je Server und
  ohne Personendaten. Den Vorgang danach von Hand nachführen (NK4).

### Benutzerverwaltung

Konten der eigenen Organisation ansehen, sperren, entsperren und den zweiten Faktor zurücksetzen (`Accounts\AccountManagement`, #95,
KONZEPT-ANMELDUNG ZF1 bis ZF7 und PP6). Einladen und Freigeben laufen über `AccountRequests`, Rollen über die Rechteverwaltung.
Links in allen Mails dazu beginnen mit `APP_URL`, nie mit der Adresse der Anfrage: Ein Modul unter mehreren Adressen verschickt immer diese (#520).

- **Rechte:** `accounts.view`, `accounts.lock` und `accounts.reset_factor`, alle privilegiert, im Manifest des Moduls. Sperren, Entsperren und
  Zurücksetzen verlangen einen frischen zweiten Faktor. Das eigene Konto ist ausgenommen.
- **Rang des Kontos (#554, ZF8 bis ZF10):** Massgebend ist, wie geschützt ein Konto ist, nicht, wer mehr Rechte hat:

  | Rang | Konto | Sperren und entsperren | Zweiten Faktor zurücksetzen |
  | --- | --- | --- | --- |
  | 1 | ohne privilegiertes Recht | eine Person | eine Person |
  | 2 | geschützt, z. B. Schulleitung, Sonderpädagogik | eine Person; nach einem Verdacht entsperrt nur eine andere | zwei Personen, Link und Code |
  | 3 | Konto- oder Rechteverwaltung, auch genehmigend | wie Rang 2, nie das letzte Verwaltungskonto | nur auf dem Server |
  | 4 | Plattformrolle, Notfallkonto | nur auf dem Server | nur auf dem Server |

  Konten mit Rechten in mehreren Organisationen verwaltet immer der Betrieb. Eine Abweisung sagt nur, dass es hier nicht geht. Im Modul:
  `compareRights()` gibt `AccountRank::of($person, $rechte) <=> AccountRank::of($konto, $rechteDerLetzten7Tage)` zurück. Zuweisungen, Plattformrollen
  und Verknüpfungen mit Ident rechnet der Core selbst mit. `ManagedAccount::$privileged` aus denselben Rechten ableiten:
  `AccountRank::of($konto, $rechteDerLetzten7Tage) > AccountRank::NORMAL`; nur daran erkennt der Core Rang 2.
- **Im Modul anschliessen:** `ManagedAccounts` umsetzen und im ServiceProvider binden; die Pflichten stehen an der Schnittstelle. `EDUKSX_ACCOUNT_CONTACT`
  nennt die Funktionsadresse für die Kontrolle, ohne sie ist das Zurücksetzen gesperrt. `APP_URL` muss stimmen, daraus entsteht der Link.
- **Zurücksetzen:** `resetFactor()` löscht alle Faktoren samt Passkeys und beendet die Sitzungen. Der Link (60 Minuten, einmal) geht an die Adresse
  der Person; einrichten kann sie nur mit Link **und** Passwort oder Code. Mit `withCode: true` erscheint der Code einmal auf dem
  Bildschirm und wird persönlich übergeben, nie per Mail. Wurde das Passwort in den letzten 7 Tagen per Mail zurückgesetzt, geht es nur
  mit Code; nach einer fremden Änderung der Adresse 7 Tage lang gar nicht.
- **Auf dem Server:** Geht es in der Benutzerverwaltung nicht, setzt `php artisan eduksx:zweiter-faktor <konto> --organisation=<id> --auftrag=<nummer> --kuerzel=<kürzel>`
  zurück, immer mit Code und einer zweiten Person, die mit `--bestaetigen` ausführt (#555). Sperren geht mit `eduksx:konto-sperre <konto> --grund=<grund>` allein, entsperren mit
  `--aufheben` nur zu zweit.
- **Zweite Person:** Bei einem geschützten Konto wartet der Antrag 7 Tage (`pendingResets()`, `confirmReset()`, `rejectReset()`). Den Code zeigt das
  Modul der zweiten Person; sie übergibt ihn persönlich.
- **Prüfweg (#626, ZF11):** Bei einem geschützten Konto verlangen `resetFactor()` und `unlock()` einen `Accounts\RequestCheck` (persönlich oder Rückruf auf eine
  schon bekannte Nummer), sonst scheitern sie. Das Modul zeigt die Auswahl mit `RequestCheck::cases()` und `label()`. Vor einer eigenen Änderung von
  Adresse oder Passwort ruft es `requestChecked()` auf.
- **Meldungen:** Sperren und Entsperren melden sich bei der Person, ab Rang 2 auch bei der Funktionsadresse. Je Person sind höchstens 50 solche Vorgänge in
  24 Stunden möglich (`eduksx.account_management.locks_per_day`).
- **Seite hinter dem Link** (`eduksx.account_management.link`): `inspect()` sagt, was die Person eingeben muss, `completeReset()` prüft und ruft den
  Abschluss des Moduls auf, der den neuen Faktor speichert.
- **Bei jeder Anmeldung** und vor jedem Einrichten eines Faktors `AccountManagement::mustUseLink($id)` fragen: Bei `true` öffnet das Passwort keine
  Sitzung. **Vor jeder Änderung** von Adresse oder Passwort durch eine andere Person `AccountManagement::mayChangeCredentials($person, $id)`.

### Passkey-Pflicht für lokale Konten

Wer sich lokal anmeldet, braucht nach einer Frist einen Passkey (`Accounts\PasskeyRequirement`, #424, KONZEPT-ANMELDUNG §3d PP1 bis PP3, PP6, PP7,
PP9 bis PP11, PP13). Ausgenommen sind Lernende, selbst registrierte Externe und Notfallkonten; im Modus `federated` ruht die Pflicht, im
Modus `mixed` gilt sie für die Konten, die sich weiter lokal anmelden. Für Lernende gilt eine eigene Pflicht, siehe unten.

- **Einschalten:** Der tägliche Lauf schaltet die Pflicht ein, sobald alles bereit ist; `problems()` nennt, was fehlt: die Funktionsadresse
  `EDUKSX_ACCOUNT_CONTACT`, zwei bereite Notfallkonten und ein Verwaltungskonto, das sich schon einmal mit Passkey angemeldet hat. Mit
  `EDUKSX_PASSKEY_REQUIRED=false` geschieht das nur von Hand mit `enable()`. Ausschalten: `disable()` mit frischem Passkey, im Notfall auf
  dem Server `php artisan eduksx:passkey-pflicht off --auftrag=<nummer> --kuerzel=<kürzel>`, danach dasselbe mit `--bestaetigen` durch eine zweite Person. Nach dem Ausschalten bleibt sie aus.
- **Fristen:** 30 Tage (`auth.passkey_grace_days`, 7 bis 90), für privilegierte Konten höchstens 7. Sie beginnen mit dem Einschalten, für spätere
  Konten mit dem Anlegen, nach einer Rückkehr von `federated` neu. 90 Tage nach der Frist sperrt der tägliche Lauf das Konto (Grund `no_passkey`), nie
  das letzte der Verwaltung. Zurück führen Entsperren und danach Zurücksetzen.
- **Im Modul anschliessen:** `PasskeyAccounts` umsetzen (erweitert `ManagedAccounts`) und **beide** Schnittstellen binden. Die Pflichten stehen an
  der Schnittstelle, die wichtigste: nach jedem richtigen Passwort `afterPassword()` fragen und nur bei `Open` und `Prompt` eine Sitzung öffnen.
- **Einrichten** (`PasskeySetup`): mit Passwort und einem Einmalcode, der schon vor der Pflicht bestand (`startWithCode()`), sonst mit Passwort und
  Link per Mail (`requestLink()`, `openLink()`, 60 Minuten, einmal). Danach `options()` und `complete()`. Ein Passwort unter 15 Zeichen wird
  dabei ersetzt. Die Person erhält acht Wiederherstellungscodes, der Einmalcode fällt weg.
- **Gerät verloren:** Link per Mail und Wiederherstellungscode führen zu einem neuen Passkey, nie direkt zu einer Sitzung. Ohne Code setzt die
  Verwaltung zurück (`openReset()`). Wurde die Adresse in den letzten 7 Tagen geändert, geht kein Link dorthin.
- **Ausnahmen** (`PasskeyExceptions`, Recht `accounts.passkey_exception`): höchstens 90 Tage, nur für Konten mit Rang 1. **Es gibt kein Feld für
  den Grund**; auch das Modul fragt nicht danach, er liesse auf die Gesundheit schliessen.
- **Information:** Auf `PasskeyRequirementChanged` hören und die Betroffenen informieren (PP12).
- **Einmalig prüfen:** Neue Passkeys verlangen immer die Prüfung der Person am Gerät. Ein älterer Passkey, der noch nie benutzt wurde, zählt nicht.
- **Verknüpfen mit einem Anbieter (PP8):** Unter der Pflicht bestätigt die Person mit dem Passkey, in der Frist ohne Passkey noch mit dem Passwort. Die
  mitgelieferte Seite zeigt beides; eine eigene Ansicht braucht den Knopf aus `eduksx::federation-link`.

### Passkey-Pflicht für Lernende

`Accounts\StudentPasskeys` (#424, KONZEPT-ANMELDUNG §3e PL1 bis PL13), ab Werk aus. Die Administration der Schule schaltet sie für die ganze Organisation oder
einzelne Klassen ein und bestätigt dabei, dass alle betroffenen Lernenden ein geeignetes Gerät haben (`enable()`, Recht `accounts.student_passkey_duty`). Danach
haben diese Lernenden weder Passwort noch Wiederherstellungscodes. Nicht betroffen sind Konten mit weiterer Personengruppe oder mit privilegierten Rechten und
Lernende, die sich über einen Anbieter anmelden.

```php
$kennzahl = $students->request($request, $eingabe, $konto?->id, $passwort);   // am Gerät: erste Einrichtung; ohne Passwort: Zurücksetzen
$students->waiting($request);                                                 // Ansicht der Lehrperson, nur eigene Klassen
$students->confirm($request, $kontoId, $kennzahl);                            // Lehrperson, mit frischem eigenem Faktor
$students->status($request);                                                  // am Gerät: waiting, confirmed oder expired
$students->start($request);                                                   // danach PasskeySetup::options() und complete()
```

- **Im Modul anschliessen:** statt `PasskeyAccounts` die Schnittstelle `StudentPasskeyAccounts` umsetzen und unter `PasskeyAccounts` binden; Pflichten stehen dort.
  Rechte `accounts.student_passkey_duty` und `accounts.student_passkey_confirm` ins Manifest, Migration `eduksx-student-passkey-migrations`.
- **Antworten verraten kein Konto:** immer eine Kennzahl, auch ohne Konto. `$eingabe` ist die eingegebene Kennung, sie dient nur der Bremse. Die Kennzahl
  gilt 15 Minuten; nach drei falschen beginnt die lernende Person neu. Am Gerät steht bis zum Ablauf «waiting».
- **Grenzen:** 10 Rücksetzungen und 100 erste Einrichtungen je Lehrperson und Tag. Je Konto 30 Anfragen in der Stunde, davon 8 je Adresse; ist die Grenze
  erreicht, steht es im Sicherheitsprotokoll.
- **Nur gerätegebundene Passkeys** zählen; synchronisierte löscht der tägliche Lauf nach der Frist. Den ersten lehnt der Core auf der üblichen Seite «Passkey
  hinzufügen» ab (`confirmation_required`).
- **Zusammenfassung:** täglich an `studentPasskeyContact()`, nur Anzahl und Vorgangsnummern, nie Namen. `resets()` zeigt der lernenden Person, wann zurückgesetzt wurde.

### Vergessene Passwörter von Lernenden

`Accounts\StudentPasswords` (#677, KONZEPT-ANMELDUNG §3e PL-O4), je Klasse einschaltbar und ab Werk aus. Für Lernende **ohne** Passkey-Pflicht, die sich
lokal anmelden: Die Lehrperson gibt das Zurücksetzen am Gerät frei, das Kind setzt das neue Passwort selbst.

```php
$passwords->enable($request, $gruppe);                          // Recht accounts.student_password_switch, frischer Faktor
$kennzahl = $passwords->request($request, $konto?->id);         // am Gerät, auch ohne Konto eine Kennzahl
$passwords->waiting($request);                                  // Ansicht der Lehrperson, nur eigene Klassen
$passwords->confirm($request, $kontoId, $kennzahl);             // Recht accounts.student_password_confirm, frischer Faktor
$passwords->status($request);                                   // am Gerät: waiting, confirmed oder expired
$passwords->complete($request, $passwort, $wiederholung);       // dasselbe Gerät, einmal je Freigabe, mindestens 15 Zeichen
```

- **Im Modul anschliessen:** dieselbe Schnittstelle `StudentPasskeyAccounts` wie bei den Passkeys, Migration `eduksx-student-password-migrations`, beide Rechte
  als privilegiert ins Manifest, nie für Lernende oder Eltern. Die Routen am Gerät sperren die Sitzung (`->block()`) und sind je Adresse gedrosselt. `resets()` dauerhaft im Konto der lernenden Person zeigen.
- **Vor dem Einschalten** die Folgenabschätzung des Moduls nachführen.
- **Geteiltes Schulgerät:** Die Schule schaltet das Speichern von Passwörtern in den verwalteten Browsern aus; die Seite sagt dem Kind, dass es nicht speichern soll.
  Ein Attribut im Formular allein verhindert das nicht.
- **Bleibt gleich:** zweiter Faktor, Passkeys und das bisherige Passwort, bis das Kind fertig ist. Danach enden alle Sitzungen; das Kind meldet sich normal an.
- **Grenzen und Zusammenfassung** wie bei den Passkeys: 15 Minuten, drei falsche Kennzahlen, 10 Freigaben je Lehrperson und Tag, täglich eine Mail an die Funktionsadresse.

### AHV-Nummer prüfen

Format (`756.XXXX.XXXX.XX`, Trenner Punkt, Leerzeichen oder Bindestrich) und Kontrollziffer nach EAN-13 (#119). Die
Regel meldet «Format» und «Prüfziffer» getrennt (de/en/fr/it) und nennt nie den eingegebenen Wert. Die Nummer nie in
Meldungen, Protokollen oder Logs ausgeben und nie als Schlüssel, Suche oder Dublettenprüfung verwenden; verschlüsselt
speichern ist Sache des Moduls. Die gleiche Prüfung in der Oberfläche gehört zu `@eduksx/ui`; massgebend ist der Server.

```php
$request->validate(['ahv' => ['required', 'string', new SocialSecurityNumberRule]]);
$digits = SocialSecurityNumber::normalize($eingabe);        // '7561234567897' oder null
SocialSecurityNumber::format($eingabe);                      // '756.1234.5678.97'
// Import: falsche Prüfziffer nur als Hinweis, Zeile bleibt
$rule = new SocialSecurityNumberRule(checkDigit: false);
$hinweis = SocialSecurityNumber::problem($eingabe) === SocialSecurityNumber::CHECK_DIGIT;
```

### Excel und CSV

Aus dem Glossary übernommen (#96), ohne Zusatzpaket; für Excel braucht PHP die Erweiterung `zip`.

- **Lesen:** `SpreadsheetReader::read($pfad, $originalname, $spalten, $maxZeilen = 5000)` liest das erste Blatt einer
  `.xlsx` oder eine CSV (UTF-8 oder Windows-1252, Trenner `;`, `,` oder Tab). Zurück kommen nur die verlangten Spalten (auch im
  Kopf); alle anderen werden verworfen. Grenzen: Zeilen, CSV höchstens 50 MB, `.xlsx` entpackt höchstens 50 MB, 1000
  Einträge und Spalten bis XFD. Fehler als `SpreadsheetException` mit festem Text, der in der Oberfläche erscheinen darf.
- **Importe mit Fehlerliste:** `SpreadsheetReader::table($pfad, $originalname, $spalten, sheet: 'Klassenliste')` liefert dazu die
  Zeilennummern der Datei (`lines`) und Datumszellen als `2026-08-17`. Gelesen wird das erste sichtbare oder das genannte Blatt, nie ein ausgeblendetes;
  die Namen nennt `sheets()` (#571). Für Importe ist `table()` die bessere Wahl, `read()` liest immer das erste Blatt.
- **Schreiben:** `SpreadsheetWriter::csv()` (UTF-8 mit BOM, Semikolon, wie Excel Schweiz) und `::xlsx()` (Texte,
  erste Zeile fett und fixiert, Filter). In CSV bekommen Werte mit `=`, `+`, `-`, `@`, Tab oder Wagenrücklauf am Anfang
  ein «'» davor (`SpreadsheetWriter::safe()`); in `.xlsx` sind alle Zellen Text.
- **Ohne Ablage:** PHP erzeugt jede Datei im Arbeitsspeicher (#572); `X-Accel-Buffering: no` hält auch nginx davon ab, sie
  zwischenzulagern. Mit `singleLine: true` ersetzt CSV Zeilenumbrüche in Zellen durch Leerzeichen.
- **Herunterladen:** `Download::table('xlsx'|'csv', $kopf, $zeilen, 'faecher')` liefert die Datei mit
  `Cache-Control: private, no-store` und meldet `Spreadsheet\TableExported` (Format, Dateiname, Zahl der Zeilen, nie
  Inhalte). Das Modul protokolliert den Export mit eigenem Kontext; `Download::file()` und `SpreadsheetWriter`
  allein melden nichts. Der Dateiname beschreibt den Inhalt und nennt nie
  eine Person; Core kürzt ihn auf Buchstaben, Ziffern, `.`, `-` und `_`.

```php
['rows' => $zeilen] = SpreadsheetReader::read($datei->getRealPath(), $datei->getClientOriginalName(), ['Name', 'Kürzel']);
return Download::table('xlsx', ['Name', 'Kürzel'], $faecher, 'faecher', sheet: 'Fächer');
```

### Sicherer Abruf fremder Adressen

Für jede Adresse, die jemand erfasst hat, z. B. Webhook, Steckbrief oder Quelle (#652). So landet kein Aufruf im internen Netz.

```php
$seite = SafeFetch::get($adresse);                                       // FetchedPage oder FetchRefused
Http::withOptions(SafeFetch::options($adresse))->timeout(10)->post($adresse, $meldung);   // eigener Aufruf; die Optionen gelten nur für diese Adresse, nicht mit `stream`
```

- **Erlaubt** sind nur HTTPS auf Port 443 und öffentliche Adressen, auch nach jeder Weiterleitung. Der Aufruf geht genau an die geprüfte Adresse.
- **Meldung:** Der Text von `FetchRefused` ist fest und darf in der Oberfläche erscheinen; `reason` nennt den Grund.
- **Interne Hosts:** gibt nur der Betrieb frei, mit `EDUKSX_FETCH_INTERNAL_HOSTS`, am besten mit Port, z. B. `modell.intern:11434`. Die Freigabe gilt für jeden
  Abruf des Moduls, auch für Adressen, die jemand in der Oberfläche erfasst. In der Entwicklung öffnet `EDUKSX_FETCH_ALLOW_INTERNAL=true` alle internen Ziele;
  bei `APP_ENV=production` wirkt das nicht. Auf einer Testumgebung mit echten Daten bleibt der Schalter aus. Metadatendienste der Cloud-Anbieter bleiben immer gesperrt.
- **Proxy:** nur aus `EDUKSX_FETCH_PROXY` (http oder https). Er erhält die geprüfte IP-Adresse statt des Namens; ein Proxy, der nur Namen zulässt, passt nicht. `HTTPS_PROXY` wird nicht benutzt.
- **Ereignisse (#591):** `new EventRecipient(…, entered: true)`, wenn die Adresse des Empfängers in der Oberfläche erfasst wurde.
- **Tests:** `SafeFetch::resolveUsing()` für die Namen, `SafeFetch::clientUsing()` mit einem Guzzle-Client für `get()`. `Http::fake()` wirkt dort nicht, weil `get()` absichtlich keine
  Ereignisse von Laravel auslöst; bei eigenen Aufrufen mit `options()` wirkt es.

### KI-Aufrufe

Gemeinsame Technik für Module, die ein Sprachmodell aufrufen (#576). Der Core bringt weder Routen noch Tabellen noch Zeitpläne mit und speichert keine Schlüssel.
Prompts, Auswahl der Daten, Moderation, Kennzeichnung und Grenzen je Lauf bleiben im Modul.

```php
$anbieter = Provider::from('claude', ['kind' => Provider::CLAUDE, 'contract' => 'Vertrag 2027-03', 'data_location' => 'USA',
    'training_excluded' => true, 'retention' => '30 Tage']);              // fehlt eine Angabe: kein Anbieter
$seite = SafeFetch::get($adresse);                                       // nur öffentliche Adressen, auch nach Weiterleitungen
$antwort = ModelCall::ask($anbieter, $schluessel, 'claude-opus-5-6', $auftrag.' '.ForeignText::RULE, ForeignText::wrap($seite->body), $schema);
if (! ForeignText::quoted($antwort['zitat'], $seite->body)) { /* erfunden: verwerfen */ }
```

- **Anbieter:** Claude (Paket `anthropic-ai/sdk` ab 1.25, das Modul installiert es selbst) oder ein Dienst mit der Schnittstelle von OpenAI (`Provider::COMPATIBLE` mit `base_url`).
  Zusätzliche Felder der Anfrage nur aus `Provider::EXTRA`; Werkzeuge erhält das Modell nie. Lehnt ein Claude-Modell aus Sicherheitsgründen ab, darf ein anderes Modell von Anthropic antworten.
- **Personendaten:** Vor jedem Aufruf prüft `PersonalHints` den ganzen Text auf E-Mail, Telefon, AHV-Nummer, Geburtsdatum und Anrede oder Funktion mit Name. Ein Treffer
  verhindert den Aufruf, abschalten lässt sich das nicht. Es ist ein Hinweis, keine Garantie: Namen ohne Anrede erkennt die Prüfung nicht.
- **Antwort:** muss dem Schema entsprechen, sonst `AiException`. Deren Text ist fest und darf in der Oberfläche erscheinen. Im Protokoll stehen nur Anbieter, Grund und Status.
- **Interne Hosts, Proxy und Tests:** wie beim sicheren Abruf oben; auch `Http::fake()` wirkt hier nicht.

### PDF lesen

Text und Lage der Wörter aus einem PDF (#650), mit dem Programm `pdftotext` auf dem eigenen Server (Systempaket `poppler-utils`). Kein Dokument verlässt den Server, kein Inhalt steht im Protokoll.

```php
try {
    $pdf = PdfText::read($request->file('dokument')->getRealPath());
} catch (PdfUnreadable $e) {
    return back()->withErrors(['dokument' => $e->getMessage()]);   // fester Text, `reason` nennt den Grund
}
$pdf->isScan();                  // mehr als die Hälfte der Seiten ohne lesbaren Text
$pdf->text();                    // ganzer Text, Absätze mit Leerzeile getrennt
$pdf->pages[0]->lines();         // Zeilen mit Wörtern: text, left, top, right, bottom in Punkten
```

- **Grenzen** unter `eduksx.pdf`: Dateigrösse, Seiten, Ausgabe, Zeit und Speicher. Wird eine überschritten, gibt es eine Meldung und keinen Text, nie nur einen Teil.
- **Programm fehlt:** Das Modul läuft weiter, `PdfText::available()` ist `false`. Mit `eduksx.pdf.enabled` warnt die Systemseite. Anderer Pfad: `EDUKSX_PDFTOTEXT`.
- **Grosse Dateien** gehören in die Warteschlange. Texterkennung für Scans ist nicht enthalten (#687).

### Wiederholte API-Anfragen

Sendet ein Programm dieselbe Anfrage nochmals, weil die Antwort ausblieb, soll nichts doppelt entstehen (#655, API-Standard B3). Migration: `eduksx-idempotency-migrations`.

```php
Route::post('orders', …)->middleware(['eduksx.service-token:demo:orders.write', 'eduksx.idempotency:required']);   // Kopfzeile ist Pflicht
Route::post('notes', …)->middleware(['auth', 'can:create,App\Models\Note', 'eduksx.idempotency']);                  // Kopfzeile ist freiwillig
```

- **Kopfzeile:** `Idempotency-Key` mit einer UUID. Die Wiederholung erhält 24 Stunden lang dieselbe Antwort mit `Idempotent-Replayed: true`.
- **Reihenfolge:** nach Anmeldung und Rechten, auch nach dem Recht auf den einzelnen Datensatz. Bei der Wiederholung läuft der Controller nicht mehr: Was er prüft oder protokolliert, fehlt dann.
- **Gespeichert** ist die Antwort verschlüsselt, alles andere nur als Prüfwert. Antworten mit besonders schützenswertem Scope bewahrt der Core nie auf. Enthält eine Antwort ein Geheimnis, z. B. ein
  neues Token, ruft der Controller `IdempotencyKeys::withoutAnswer($request)` auf. Die Wiederholung erhält dann 409 `idempotent_response_unavailable` und löst nichts aus.
- **Grenze:** Bricht der Server mitten in der Anfrage ab, ist der Schlüssel nach `eduksx.idempotency.lock_seconds` wieder frei. Wo das nicht genügt, hält eine Regel der Datenbank Doppeltes auf.

### MCP-Server für KI-Assistenten

Grundgerüst, damit Assistenten Inhalte eines Moduls lesen (#651, API-Standard D5). Das Modul installiert `laravel/mcp` ab 1.2 und setzt `eduksx.mcp.available`; eingeschaltet wird mit der Einstellung `mcp.enabled`, ab Werk aus.

```php
McpServer::route('mcp', GlossaryServer::class);                  // routes/ai.php
McpServer::route('mcp', RegistryServer::class, token: true);     // nur mit Token eines Servicekontos oder Dienstes

final class ListTerms extends ReadTool
{
    protected string $name = 'glossary_list_terms';              // beginnt mit dem Modulschlüssel

    public function dataClasses(): array { return [DataClass::Public]; }

    protected function read(Request $request): array { return app(Terms::class)->list($request->get('q')); }   // derselbe Service wie die API
}
```

- **Personendaten:** nur mit `scope()` und nur für Werkzeuge in `eduksx.mcp.personal_tools`. Jeder Zugriff steht im Protokoll der Servicekonten, ohne Eingabe. Besonders schützenswerte Daten nie.
- **Fremde Texte:** mit `UntrustedContent::mark()` kennzeichnen, damit der Assistent sie nicht als Anweisung liest.
- **Resources und Prompts** von `laravel/mcp` prüft der Core nicht; nur für feste, öffentliche Texte verwenden.
- **PostgreSQL mit Zeilenschutz:** zusätzlich `->middleware('eduksx.organization')`.
- **Noch nicht enthalten:** Anmeldung von Personen und Werkzeuge, die schreiben.

### Spam-Schutz

Für öffentliche Formulare wie Registrierung, Kontakt oder Vorschläge (#97). Das Modul ruft den Schutz nur dort auf, wo
er nötig ist; der Anbieter steht in `eduksx.spam.provider` (`EDUKSX_SPAM_PROVIDER`):

| Anbieter | Prüft | Daten an Dritte |
| --- | --- | --- |
| `honeypot` (Vorgabe) | verstecktes Feld leer, Formular frühestens nach 3 s und spätestens nach 2 h abgesendet (`EDUKSX_SPAM_MIN_SECONDS`, `EDUKSX_SPAM_MAX_SECONDS`) | keine, keine Cookies |
| `turnstile` | Token des Widgets bei Cloudflare (Siteverify), nur mit `TURNSTILE_SITE_KEY` und `TURNSTILE_SECRET_KEY`, sonst `honeypot` | Server sendet nur das Token; das Widget im Browser lädt direkt von Cloudflare (IP-Adresse, Browserangaben). Bearbeiten im Auftrag durch US-Anbieter: nur nach Freigabe je Instanz, Hinweis in der Datenschutzerklärung |
| `none` | nichts | keine |

```php
return Inertia::render('kontakt', ['spam' => SpamGuard::fields()]);  // Felder bzw. Site-Key fürs Formular
SpamGuard::check($request);   // ValidationException am Feld «form» mit festem Text
```

Bei `honeypot` sendet das Formular beide Felder versteckt mit: `honeypot_field` leer (mit `aria-hidden="true"`,
`tabindex="-1"`, `autocomplete="off"`) und `time_field` mit dem Wert `time`. Bei aktivem Turnstile ergänzen die
Sicherheitskopfzeilen `frame-src` selbst um `https://challenges.cloudflare.com`; bei einem Ausfall von Cloudflare wird
abgewiesen. Der Honeypot hält einfache Bots ab, nicht gezielte Angriffe (der Zeitpunkt ist nicht einmalig); die Route
zusätzlich mit einem Abruflimit schützen. Die Anzeige im Formular gehört zu `@eduksx/ui`.
### Systemseite

Daten für die Seite «System» der Administration (#93, aus dem Glossary). Die Seite gehört hinter ein Recht für
Administrator:innen (Pflicht im Modul); die Anzeige baut das Modul bzw. `@eduksx/ui`. Hinweise eigener Prüfungen sind
feste Texte ohne Personendaten oder Geheimnisse.

```php
return Inertia::render('admin/system', SystemOverview::page());
SystemChecks::register('backup', fn () => SystemCheck::ok('Daten', 'Sicherung', 'zuletzt 18.12.2026 03:00'));
```

- **Prüfungen** (`SystemChecks::run()`): Liste aus Bereich, Name, Status `ok`/`warning`/`error` und Hinweis.
  Eingebaut (Auswahl in `eduksx.system.checks`): APP_KEY, APP_DEBUG und APP_URL im Betrieb, sichere Cookies,
  Datenbank, Speicher, Mail-Versand, Warteschlange und alle Prüfungen von `/health`. Wirft eine Prüfung, erscheint ein
  Fehler mit festem Text; Einzelheiten nur im Protokoll.
- **Umgebung** (`EnvironmentOverview::items()`): gemeinsame Werte, ergänzt um `eduksx.system.environment`. Geheimnisse
  nur «gesetzt / nicht gesetzt»; als geheim gilt auch jeder Name mit KEY, SECRET, PASS, PWD, TOKEN, DSN, CREDENTIAL,
  PRIVATE, AUTH, SALT oder COOKIE. Zugangsdaten in Adressen (`user:pass@`) werden ausgeblendet. Bei `NAME_FILE` nur
  «aus Datei».
- **Seite im Browser:** `SystemOverview::page()` statt `toArray()` verwenden: ohne Werte der Umgebung; Hinweise nennen nie den eingestellten Wert.
  Nennt der Hinweis einer eigenen Prüfung einen Wert, gehört dieselbe Aussage ohne ihn in `publicHint`.
- **Umgebung der Instanz:** `SystemOverview::stage()` → `dev`, `test` oder `prod` aus `APP_ENV`. Als Betrieb gelten `production` und `prod`, überall gleich (`Module::isProduction()`, #463).
- **Neuere Version** (`UpdateCheck::status()`): fragt höchstens täglich die Releases auf GitHub ab (nur die
  Versionsnummer; GitHub sieht die Adresse des Servers), nach einem Fehlschlag wieder nach 15 Minuten. Opt-in je
  Instanz: nur mit `EDUKSX_UPDATE_CHECK=true` und `EDUKSX_UPDATE_REPO` (`owner/name`).
- **Update anstossen** (`UpdateJobs`, #98): nur beim Selbst-Hosting und ab Werk aus. Mit `EDUKSX_UPDATE_JOBS=true` und `EDUKSX_UPDATE_JOBS_PATH` (gemeinsamer
  Ordner) legt `UpdateJobs::request($request, $version)` einen Auftrag ab; das Update macht der Update-Dienst der EduKSX-Suite. Nötig sind das Recht `system.update`
  (im Manifest privilegiert) und ein frischer Faktor. Angenommen wird nur die Version aus `UpdateCheck`, eine neue Hauptversion nur mit `major: true`.
  Den Stand liefert `UpdateJobs::current()`. Solange der Update-Dienst der Suite fehlt, den Schalter aus lassen.

### Seiten für Administration, System und Entwickler

`Admin\AdminPages` (#600 bis #606, EduKSX-Architektur KONZEPT-ADMINSEITEN) liefert Route, Prüfung des Rechts, Daten und Menüeintrag; die Oberfläche baut das
Modul, z. B. mit `@eduksx/ui`. Jede Seite ist ab Werk aus und verlangt ein eigenes Recht aus dem Manifest. Fehlt Recht, Ansicht oder Anmeldung in der
Middleware, hält der Start an.

| Seite | Adresse ab Werk | Besonderes | Status |
| --- | --- | --- | --- |
| `access` Navigation, Rollen und Rechte | `/admin/zugriff` | zeigt je Seite Recht und Rollen | Im Test |
| `sitemap` | `/sitemap` | nur, was die Person öffnen darf | Im Test |
| `system` Systemzustand | `/admin/system` | Daten aus `SystemOverview::page()`, ohne Werte der Umgebung | Im Test |
| `environment` Umgebungsvariablen | `/admin/umgebungsvariablen` | eigenes Recht, frische Bestätigung, Eintrag je Aufruf; Geheimnisse nie | Im Test |
| `schema` Datenbankschema | `/admin/datenbankschema` | öffentlich nur einzeln genannte Tabellen (`public_tables`) | Im Test |
| `api` API-Beschreibung | `/admin/api` | Scalar und Swagger UI; ohne Anmeldung nur öffentliche Operationen | Im Test |

```php
// config/eduksx.php
'admin_pages' => ['middleware' => ['web', 'auth', 'eduksx.ident-claims'], 'pages' => [
    'system' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'admin/system'],
]],

// Service-Provider des Moduls
AdminPages::renderUsing(fn (string $view, array $data) => Inertia::render($view, $data));   // ohne Angabe gilt Blade
Navigation::add(AdminPages::ADMINISTRATION, ['id' => 'ferien', 'label' => 'Ferien', 'href' => '/admin/ferien', 'ability' => 'holidays.manage']);
Navigation::groups($request);   // Menü dieser Person
```

Seiten zur ganzen Instanz (`system`, `environment`, `schema`) verlangen ein Recht im Kontext `platform`. Nur wenn die Instanz genau eine Organisation führt,
genügt mit `single_organization` ein Recht der Organisation. Tests im Modul: `assertAdminPagesConform()` und `assertSitemapComplete()`.

**Seiten mit Schritten (#679, Etappen 2 bis 4):** Jede hat ihr eigenes Recht, das keine andere Seite öffnet. Schritte gehen als `POST <Adresse>/<Schritt>` (Route
`eduksx.admin.<Seite>.<Schritt>`) und verlangen eine frische Bestätigung. Mit `Accept: application/json` kommt `{"done": true, "result": …}`, sonst führt der Schritt auf die
Seite zurück. Was nur einmal erscheint (Token, Code), steht allein in dieser Antwort. Die Organisation nimmt der Core aus `OrganizationContext`; fehlt sie auf einer Instanz mit
mehreren Organisationen, antwortet die Seite mit 403.

| Seite | Recht | Schritte |
| --- | --- | --- |
| `accounts` Benutzer und Konten | `accounts.view`, dazu `accounts.lock` und `accounts.reset_factor`; braucht `ManagedAccounts` | `lock`, `unlock`, `reset`, `confirm`, `reject` |
| `role_requests` Rollenanträge | `role_requests.request_ability` oder `confirm_ability`; braucht `RoleRequestAccounts` und die Migration für den Grund | `request`, `approve`, `reject` |
| `service_accounts` Servicekonten | `service_accounts.ability` | `create`, `token`, `rotate`, `revoke`, `scopes`, `enable`, `disable`, `responsible`, `deputy`, `deputy-remove`, `accept` |
| `settings` Einstellungen (ganze Instanz) | eigenes Recht des Moduls | `save`, `secret` |
| `disclosure` Auskunft | eigenes Recht, dazu `PersonalData::authorizeUsing()`; braucht `ManagedAccounts`, `eduksx.disclosure.assessed_on`, `account_management.contact` und die Migration | `find`, `create`, `release`, `reject`, `export`, `decide` |
| `archive` Archivangebote | eigenes Recht **und** Leserecht am Original (`ArchiveOffers::readUsing()`) | `file`, `decide` |
| `trash` Papierkorb | eigenes Recht, dazu das Recht der Art; Wiederherstellen mit `eduksx.trash.restore_ability` | `restore` |
| `backups` Sicherungen (ganze Instanz) | eigenes Recht des Moduls | keine; weder Download noch Dateinamen |
| `mail` Mail (ganze Instanz) | eigenes Recht, Schritte mit `manage_ability`, Adressen maskiert nur mit `mail_recipients.read` | `create`, `update`, `default`, `activate`, `deactivate`, `delete`, `test` |
| `security_log` Sicherheitsprotokoll | fest `access.audit.read` der Rechteverwaltung, nur im lokalen Betrieb mit `AccessAdmin`; kein `ability` nötig | `entries`, `subject`, `export` (Recht `access.audit.export`), je mit `purpose` und `case` |
| `queue` Warteschlange (ganze Instanz) | eigenes Recht, Schritte mit `manage_ability` | `retry`, `discard` |
| `retention` Löschfristen | eigenes Recht | keine; 1 bis 4 als «< 5», ältestes Datum nur als Monat und Jahr ab 5 Personen |
| `runtime` Laufzeit (ganze Instanz) | eigenes Recht | keine; nie Werte der Umgebung |

**Warteschlange (#680):** Das Modul meldet in `boot()`, was sich wiederholen lässt, und prüft davor Konto und Datensatz. Lösch- und Sperraufträge nennt es mit `protect()`; ohne diesen
Aufruf lässt sich nichts verwerfen.

```php
FailedJobs::repeatable(SendInvitation::class, fn (SendInvitation $job): bool => Invitation::open()->whereKey($job->invitation)->exists());
FailedJobs::protect([DeleteAccount::class, LockAccount::class]);   // leere Liste, wenn es keine gibt
```

**Auskunft (#681):** Ohne gültiges Datum in `eduksx.disclosure.assessed_on` gibt es weder Seite noch Route, und `PersonalData::forAdministration()` bricht ab. Ablauf:

1. `create` mit Konto, Geschäftsnummer und Prüfung der Identität (`in_person` oder `call_back`). Gesuche einer Vertretung (`represented`), z. B. eines Elternteils, weist die Seite ab:
   Sperren gegenüber der Vertretung kennt der Core nicht.
2. `release` durch eine zweite Person, wenn das Konto ab Rang 2 geschützt ist oder die Auskunft besonders schützenswerte oder zurückgehaltene Angaben enthält. Der Abruf prüft das
   nochmals.
3. `export` liefert die Datei direkt in der Antwort, nur an die Person, die das Gesuch erfasst hat. Auf dem Server bleibt nichts. Zurückgehaltenes kommt nur
   mit dem Recht dazu und getrennt (`withheld`). Die Funktionsadresse erhält eine Meldung ohne Namen.
4. `decide` hält fest, ob und wie die Angaben nach der Prüfung herausgehen: `open`, `complete` (auch Zurückgehaltenes, nur mit dem Recht dazu) oder `refused`, dazu `handover`.

Die Seite ist der vorgesehene Weg. Wer `forAdministration()` direkt aufruft, baut Prüfung der Identität, zweite Person, Entscheid und Meldung selbst.

```php
ArchiveOffers::readUsing('protocols', fn ($by, array $ids): bool => Protocol::whereKey($ids)->get()->every(fn ($p) => Gate::forUser($by)->allows('view', $p)));
yield new RetentionItem($row->id, $row->due_on, $row->organization_id, personId: $row->pupil_id);   // ohne personId nennt «Löschfristen» kein Datum
```

### Sicherheitsprotokoll

Nach DB-Standard A7: unveränderlich und hash-verkettet (`security_events`, Migration `eduksx-security-migrations`),
Frist 1 Jahr. Angaben werden maskiert, jeder Eintrag geht als Kopie ins Protokoll.

```php
SecurityLog::record('roles.changed', $organizationId, ['user_id' => $id, 'role' => 'editor'], 'Antrag 12');
SecurityLog::step('access.assignment.revoked', ['type' => 'assignment', 'id' => $id], 'ok', $organizationId);
SecurityLog::forget($actorId);   // Kontolöschung: Pseudonym hält die Kette gültig; Einträge mit dem Konto in den Angaben werden zur leeren Hülle
SecurityLog::prune();            // Fristen je Kategorie (1 Jahr, Rechteverwaltung 5 Jahre): leere Hülle statt Löschen (DB-Standard A7a)
$hold = SecurityHolds::place($organizationId, 'ISV-2026-014', SecurityHolds::INCIDENT, ['actor_id' => $accountId], now()->addMonths(3));
SecurityHolds::release($organizationId, $hold);   // Halt bei Vorfall, Gesuch oder Verfahren: nur auf einer Auswahl, mit Geschäftsnummer
$zweck = new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014');   // Zweckkategorie und Geschäftsnummer, Pflicht bei jeder Abfrage (#436)
$seite = AuditLog::entries($organizationId, $wer, $zweck, ['action' => 'access.assignment.']);   // lesen: `access.audit.read`, jede Abfrage steht im Protokoll
$export = AuditLog::export($organizationId, $wer, $zweck, ['from' => $von], 'Auftrag der Aufsicht');   // eigenes Recht `access.audit.export`; An-, Abmeldungen und Bestätigungen nur mit `signIns: true`
$datensatz = AuditLog::record($organizationId, $referenz, $wer, $zweck);   // Auskunft zu einem Datensatz (UUID oder ULID), ohne Inhalt und ohne handelnde Person (#299)
$dienste = AuditLog::services($organizationId, $wer, $zweck);   // Zugriffe von Diensten auf die Daten dieser Schule (#558)
$seite = AuditLog::platformEntries($plattformClaim, PlatformAudit::INCIDENT, 'ISV-2026-0042', ['action' => 'auth.']);   // nur ohne Organisation, feste Rechte des Core (#343), ab Werk aus
$auskunft = AuditLog::platformSubject($plattformClaim, PlatformAudit::SUBJECT_ACCESS, 'ISV-2026-0043', $konto);   // Teil ohne Organisation, geht an die Schule, die Auskunft gibt
$vorgang = PlatformAudit::requestDisclosure($betrieb1, $konto, 'ISV-2026-0044');   // ohne dritte Person: Auskunft zu zweit (PP6)
$auskunft = PlatformAudit::confirmDisclosure($betrieb2, $vorgang);
$antrag = AuditHolds::request($organizationId, $wer, AuditHolds::RELEASE, ['hold_id' => $hold]);   // Recht `access.audit.hold`
AuditHolds::confirm($organizationId, $antrag, $zweitePerson);   // wirkt erst mit der Bestätigung einer zweiten Person (E76)
```

**Export der Plattform (#683):** `AuditLog::platformExport()` nennt in `delete_by`, bis wann die Datei gelöscht sein muss. Der Core legt sie nirgends ab; das Modul zeigt das Datum beim Herunterladen an.

**Geschützten Wert einzeln anzeigen (#556):** `Access\ProtectedValues` prüft das Leserecht der Feldgruppe (`read_protected` oder
`read_sensitive`), schreibt genau einen Eintrag mit Feld und Zweck und liest erst dann den Wert. Lässt sich der Eintrag nicht schreiben,
gibt es keinen Wert. Besonders schützenswerte Felder verlangen einen zweiten Faktor, höchstens 15 Minuten alt, und einen Zweck aus der festen
Liste in `eduksx.protected_values`. Datensatz, Feld und Zweck stehen im Inhalt der Anfrage (POST), nie in der Adresse:

```php
Route::post('/lernende/geschuetzt', function (Request $request) {
    $lernende = Pupil::findOrFail($request->input('record'));   // zuerst Mandant und Leserecht prüfen
    return ProtectedValues::respond($request, $claim, 'pupils.read_protected', 'ahv_number', $lernende->id, $lernende->scopes(), fn () => $lernende->ahv_number);
});
$feld = ProtectedValues::describe($claim, 'pupils.read_protected', 'ahv_number', $id, $bereiche);   // Knopf ja oder nein; nie, ob ein Wert vorhanden ist
```

Test im Modul: `assertProtectedValuesConform()`. Den Knopf liefert `@eduksx/ui`.

**Gelöschte Schule (#437, KONZEPT-ROLLEN AI8):** Vor der Löschung bestimmt die Schule schriftlich, ob sie ihr Protokoll erhält oder ob es gelöscht wird. Der Betrieb
führt das zu zweit aus: `php artisan eduksx:schulprotokoll <organisation> weisung-herausgabe|weisung-loeschen`, nach der Löschung `herausgeben --ordner=<leerer Ordner>`
bzw. `loeschen`. Ohne Schritt zeigt der Befehl den Stand. Mit Ident schliesst das Ereignis `ident.organization.deleted` das Protokoll von selbst, sonst der Schritt
`schliessen`. Danach liest es niemand mehr, jede Abfrage endet mit `Security\AuditClosed`. Ohne Weisung bleiben nur Auskunft und Herausgabe zu zweit durch die
Informationssicherheit der Plattform (`Access\AuditSuccession`). Migrationen: `eduksx-security-migrations`, `eduksx-access-assignment-migrations`.

**Auskunft an eine Person (#434):** Die Schule gibt sie. `AuditLog::subject()` liefert ihre Einträge und nennt in `scope` den
Umfang; den Teil ohne Organisation liefert der Plattformbetrieb zu (`platformSubject()`), Einträge anderer Schulen sieht sie
nie. Mit `unlinked` meldet die Auskunft, dass zu Konto oder Kennung aus Ident die Verknüpfung fehlt und Einträge fehlen können.

Im Betrieb mit Ident liest das Modul selbst. `SecurityLogReader` prüft kein Recht und protokolliert nichts: vorher
`access.audit.read` für die Organisation mit `AccessCheck` prüfen und jede Abfrage festhalten, auch die abgewiesene (`denied`):

```php
$p = IdentAccounts::of($konto);   // Konto und Kennung zusammen; `linked` false: Hinweis anzeigen
$zweck = new AuditPurpose($request->input('zweck'), $request->input('geschaeftsnummer'));   // vorher mit AuditPurpose::problems() prüfen
$auskunft = SecurityLogReader::subject($organizationId, $zweck, $p['account'], $p['subjects']);
SecurityLog::step('access.audit.disclosed', ['type' => 'account', 'id' => $konto], 'ok', $organizationId, [...$zweck->details(), 'entries' => count($auskunft['entries'])], null, $actor);
```

Gleich lesen `SecurityLogReader::record()` und `Security\ServiceAuditReader` (Auskunft zu einem Datensatz, Zugriffe von Diensten). `bulk` nennt
Massenabrufe, in denen der Datensatz enthalten sein kann: Die Auskunft weist darauf hin.

**Handlungen des Betriebs (#515):** `SecurityLogReader::page($organizationId, $zweck, ['actor_type' => 'operator'])` liefert nur, was der
Betrieb im Bereich dieser Schule getan hat. Erlaubte Werte: `SecurityLogReader::ACTOR_TYPES`; ein anderer Wert wirft
`InvalidArgumentException` (im Modul mit 422 beantworten).

`step()` hält zusätzlich das Ziel (Art und ID) und das Ergebnis fest (`ok`, `denied`, `failed`; #188). Beide gehören zur
Kette (Hash-Version 2, Migration `2026_12_18_000500`); ältere Einträge bleiben mit ihrem bisherigen Hash gültig. Beim
Vergessen eines Kontos fällt auch die Ziel-ID weg, das Pseudonym bleibt. `Actor::console()` steht für Befehle auf der
Konsole.

`php artisan eduksx:sicherheitsprotokoll` prüft die Kette und schreibt den Prüfpunkt (letzter Hash) ins Protokoll –
der Zeitplan von Core macht das täglich, zusammen mit dem Ablauf des Debugs (jede Minute) und dem Löschen alter
Protokollpakete. Abschalten mit `eduksx.schedule => false`.

### Eingeschränkte Bearbeitung

Nach Rollenkonzept E84 und DB-Standard B13 (#318): Ein Modul schränkt die Bearbeitung eines Datensatzes auf Gesuch
oder bei bestrittener Richtigkeit ein. Dafür steht im Manifest das Recht `<ressource>.restrict_processing` mit fester
Kombination (privilegiert, Step-up, Protokoll, nie vererbbar, delegierbar, sensibel oder erhöht, nur Personen) neben
`<ressource>.read`; ab Werk erhält es nur `governance.subject_access`, nie `org_admin` oder `ict.system_admin`.
Tabelle mit `php artisan vendor:publish --tag=eduksx-processing-restriction-migrations`.

```php
$id = ProcessingRestrictions::restrict($claim, 'pupils', $schuelerId, ['class' => ['class-3a']], 'DS-2026-031', '2027-03-01');
// Schreibzugriff: nach Anmeldung und Mandant (404), vor Sperre, Schreibrecht, 422, 412 und 409 (EB7, DB-E30)
ProcessingRestrictions::assertWritable($claim, 'pupils', $schuelerId, $bereiche, 'pupils.update');   // 403 processing_restricted
$abgewiesen = ProcessingRestrictions::refusedForWrite($organisation, 'pupils', [$id1 => true, $id2 => false], false);   // Sammelaufruf
ProcessingRestrictions::requestLift($claim, $id, $bereiche);       // Antrag
ProcessingRestrictions::confirmLift($zweitePerson, $id, $bereiche);   // wirkt erst mit einer zweiten Person (E84 d)
$rechte = ProcessingRestrictions::inspect($claim, $id, $bereiche, ProcessingRestrictions::PURPOSE_SUBJECT);   // Einsicht mit Zweck (E84 e)
ProcessingRestrictions::review($claim, $id, $bereiche, '2027-09-01', 'dispute_open');   // überprüft, weiterhin nötig: Grund aus REVIEW_REASONS
ProcessingRestrictions::forgetRecord($organisation, 'pupils', $schuelerId);   // beim Löschen des Datensatzes (EB6)
```

**Löschung wartet (B13 EB6, #523):** Vor **jedem** Löschen fragt das Modul nach, unmittelbar davor und in derselben Transaktion, auch bei einem
zum Löschen vorgemerkten Konto:

```php
if (RestrictedDeletions::check($organisation, 'pupils', $schuelerId, $fristAbgelaufenAm)->waits) {
    continue;   // eingeschränkt oder in der Nachfrist; der nächste Lauf fragt wieder
}
```

- Solange die Einschränkung gilt, wird nicht gelöscht; die Löschfrist läuft weiter. War sie beim Aufheben abgelaufen, folgt einmal eine
  Nachfrist von 30 Tagen. Das Ereignis `DeletionGraceStarted` nennt das Datum der Löschung für die Mitteilung an die Person.
- Nach Fristablauf braucht eine neue Einschränkung eine neue Geschäftsnummer, die nächste Überprüfung liegt höchstens 90 Tage voraus, und jede
  Verlängerung bestätigt eine zweite Person (`confirmReview()`, `rejectReview()`). `reviewState()` sagt der Seite mit `only_restricted`, dass die
  Daten nur noch wegen der Einschränkung bestehen.
- Der Löschlauf fragt täglich: Erst durch die Nachfrage weiss der Core, dass eine Löschfrist abgelaufen ist.
- Verlangt die Person die Löschung: aufheben, dann `ProcessingRestrictions::waiveGrace()`.
- Ein eigenes Merkmal des Moduls (z. B. ruhendes Konto) schiebt keine Löschung auf. Ein Halt geht vor und wird hier nicht geprüft.

- Fehlt eine zweite Person mit dem Recht, bestätigt das Schulpräsidium (E84 h): `openForAuthority()` zeigt nur Antrag,
  Geschäftsnummer und Datum, `confirmLiftAsApprovingAuthority()` verlangt einen frischen zweiten Faktor: Das
  Modul übergibt die Anfrage, der Core liest ihn aus der Sitzung (`StepUp`), in der die bestätigende Person angemeldet
  sein muss. Ein Zeitpunkt (Unix-Zeit) wird seit 0.11.0 nicht mehr angenommen. Nur im lokalen
  Betrieb und nur, wenn in den letzten 30 Tagen niemandem das Recht entzogen wurde, über die Zuweisung (beendet,
  gesperrt) oder über eine neue Zuordnung. Noch nicht erkannt wird ein Entzug über die Freigabe des Manifests, über
  eigene Rollen oder durch Abschalten der anpassbaren Zuordnung (#340). Mit Ident ist dieser Weg noch offen.

```php
ProcessingRestrictions::confirmLiftAsApprovingAuthority($organisation, $id, $konto, $request);   // zweiter Faktor aus der Sitzung
```
- Abgewiesene Schreibversuche (B13 EB8, DB-E33, #373) protokolliert der Core selbst als
  `access.processing.write_refused` (12 Monate): Konto bzw. Servicekonto, Ressource, Einschränkung, Recht und die
  Datensatz-Referenz, ohne Nutzdaten und ohne Freitext; nur im Zweig, der abweist, nie ohne Lese- und Schreibrecht.
  Gleiche Versuche stehen je Zeitfenster (`eduksx.security_log.denied_window_minutes`) einmal im Protokoll, ein
  Sammelaufruf einmal mit der Anzahl. Das Modul protokolliert den Versuch **nicht** zusätzlich und übergibt bei
  `assertWritableFor()` und `refusedForWrite()` Akteur und Recht (`new Actor('service', $id)`, `'pupils.import'`).
  Zweck ist der Nachweis, dass die Einschränkung gewirkt hat, keine Auswertung von Verhalten oder Leistung.
  `assertWritable()` vor einer eigenen Datenbank-Transaktion aufrufen: Ein Rollback nähme sonst den Eintrag mit.
- Nach `forgetRecord()` nennt kein Eintrag `access.processing.*` den Datensatz mehr (DB-E32, #372), auch nicht aus
  früher aufgehobenen Einschränkungen; Geschäftsnummer, wer und wann bleiben. Die Referenz steht dafür als leerbare
  Angabe neben der Kette (DB-Standard A7a Regel 10: im Hash nur ein Verweis mit Salz). Ein Halt geht vor. Sicherungen
  und bereits erstellte Exporte des Protokolls folgen ihren eigenen Fristen; nach einer Wiederherstellung holt das
  Löschregister das Leeren nach, wenn das Modul die Löschung dort einträgt. Alte Zeilenversionen, Write-Ahead-Log und
  Replikate räumt der Betrieb nach seinen Fristen auf. Migration neu veröffentlichen:
  `php artisan vendor:publish --tag=eduksx-security-migrations`.
- Offene Anträge verfallen nach 30 Tagen; am Datum der Überprüfung meldet der Zeitplan das Ereignis
  `ProcessingRestrictionReviewDue`, nach 30 weiteren Tagen ein zweites Mal. Die Einschränkung endet nie von selbst.
- Ereignisse `ProcessingRestricted` und `ProcessingRestrictionLifted` tragen nur IDs. Das Modul blendet eingeschränkte
  Datensätze in Listen aus (`restricted()`) und liefert bei der Einsicht nur Felder der genannten Leserechte.
- Reihenfolge der Prüfung (B13 EB7, DB-E30, #338): Wer den Datensatz nicht sehen darf und kein Schreibrecht hat,
  erhält die Antwort wie ohne Einschränkung, nie `processing_restricted`. Mit Leserecht, oder mit Schreibrecht ohne
  Leserecht (Import, Servicekonto), wird ein eingeschränkter Datensatz nie geschrieben, auch nicht bei ungültigen
  Angaben. Das Modul fragt die Einschränkung vorher nicht selbst ab (`isRestricted()` nur für Anzeige und Listen),
  sonst verraten Zeitverhalten oder Protokoll, was die Antwort verbirgt. `assertWritableFor()` nimmt die Ergebnisse
  der eigenen Rechteprüfung (ohne Claim). Der Konformitätstest
  `assertProcessingRestrictionOrderConforms()` belegt die Reihenfolge an einem Endpunkt: Ohne Lese- und Schreibrecht
  sind Status, Inhalt und alle Kopfzeilen (`ETag`, `Location` usw.; ohne `Date`, `X-Request-Id`, Cookies und Zähler
  der Ratenbegrenzung) mit und ohne Einschränkung gleich; eine Abweisung trägt weder `ETag` noch `Location` und nur
  die Felder des Fehlerformats. Zeitverhalten und «nichts geschrieben» belegt das Modul selbst. Zwei weitere, freiwillige Angaben prüfen den Schreibzugriff nur mit Schreibrecht
  (Import, Servicekonto) und einen Sammelaufruf je Element (#346):
```php
$this->assertProcessingRestrictionOrderConforms(
    fn (bool $eingeschraenkt) => $this->schreibenOhneLeserecht($eingeschraenkt),
    fn (bool $eingeschraenkt) => $this->schreibenMitLeserechtUngueltig($eingeschraenkt),
    fn (bool $eingeschraenkt) => $this->schreibenNurMitSchreibrecht($eingeschraenkt),
    fn (bool $verborgenes, bool $sichtbares) => $this->sammelaufruf($verborgenes, $sichtbares),   // ein verborgenes, ein sichtbares Element
);
```
- Protokoll `access.processing.*`: wer, wann, Geschäftsnummer, Ressource und Datensatz-ID, bei der Einsicht der Zweck;
  jede Ablehnung. Fristen gestuft (E84 g, #338): Setzen, Überprüfen, Antrag, Bestätigung, Ablehnung des Antrags,
  Verfall, Einsicht und Entfernen 5 Jahre (`sensitive`); abgewiesene Versuche, Erinnerungen (`review_due`,
  `review_escalated`) und die Übersicht des Schulpräsidiums (`authority_viewed`) 12 Monate (`security`).
  `access.processing.removed` nennt nur Einschränkung und Ressource, nicht den gelöschten Datensatz. Datensätze nur mit
  technischer ID (UUID oder Zahl), Geschäftsnummern mit mindestens einer Ziffer.

### Löschregister nach dem Zurückspielen (#276, #653)

Das Löschregister hält endgültige Löschungen ausserhalb der Datenbank fest. Kommt eine ältere Datenbank zurück, ohne dass `eduksx:wiederherstellen` lief, bemerkt es
der Core und hält das Modul an: `/health` meldet `deletion_register`, Anfragen erhalten 503, Zeitplan und Warteschlange warten.

```bash
php artisan vendor:publish --tag=eduksx-erasure-migrations && php artisan migrate   # einmalig
php artisan eduksx:loeschregister                            # Zustand
php artisan eduksx:loeschregister --anwenden --probelauf     # zählt, was gelöscht würde
php artisan eduksx:loeschregister --anwenden                 # löscht nach, danach läuft das Modul weiter
php artisan eduksx:loeschregister --notfall=<Geschäftsnummer>   # Register fehlt oder ist beschädigt
```

- **Nach dem Update** mit bestehendem Löschregister einmal `--anwenden` ausführen, noch im Wartungsmodus. Vorher mit `--probelauf` prüfen.
- **Notfallweg:** Er wendet an, was lesbar ist, legt das alte Register beiseite und beginnt ein neues. Ältere Sicherungen lassen sich danach nicht mehr zurückspielen. Löschungen, die
  im Register fehlten, gleicht eine Person mit Ident und den Gesuchen ab. Ist der Schlüssel verloren, zusätzlich `--schluessel-verloren` angeben.
- **Ausnahmen** unter `eduksx.erasure_guard` (`paths`, `tasks`, `queue`): nur aufnehmen, was keine Personendaten zeigt oder ändert. Von Hand gestartete Befehle hält der Core nicht an.
- **Eigene Datenbankrolle:** Sie braucht auf `erasure_register_state` Lesen, Einfügen und Ändern, sonst hält das Modul an.
- Nicht bemerkt wird eine Sicherung, seit der nichts gelöscht wurde. Mit ihr kommt auch niemand zurück. Ebenso nicht ein Register, das zusammen mit der
  Datenbank zurückgespielt wurde; deshalb liegt es auf einem eigenen Datenträger.

### Tage in Schweizer Zeit (#654)

```php
$from = Days::from($request->input('gueltig_ab'));     // leer oder heute: ab sofort
$until = Days::until($request->input('gueltig_bis'));   // «bis und mit»: endet um Mitternacht danach
Days::lastDay($until);                                  // für die Anzeige
```

Gespeichert wird in UTC, gerechnet in der Zeitzone aus `EDUKSX_TIMEZONE` (Vorgabe Europe/Zurich).

### Alle Sitzungen beenden (#596)

```bash
php artisan eduksx:sitzungen-beenden                                             # zählt nur
php artisan eduksx:sitzungen-beenden --ausfuehren --auftrag=<nummer> --kuerzel=<kürzel>   # alle melden sich neu an
```

Für den Verdacht auf gestohlene Sitzungen, nach dem Wechsel von Schlüsseln oder nach einem Umzug. Beendet sind Sitzungen von Konten und Gästen,
«Angemeldet bleiben» und angefangene Anmeldungen. Tokens von Servicekonten und Zugangslinks bleiben gültig, der Befehl sagt es. Eigene Sitzungen, z. B.
am Gerät im Schulzimmer, meldet das Modul an: `AllSessions::alsoEnd($name, $label, $count, $end)`. Im Protokoll steht `system.sessions_ended` mit Anzahlen.

### Referenzlisten (#676)

Länder, Sprachen, Kantone, Gemeinden und Ortschaften mit PLZ als Tabellen (DB-Standard E4a). Den Inhalt liefert ein
Datenpaket, das EduKSX-Suite baut; der Core liest es ein:

```bash
php artisan vendor:publish --tag=eduksx-reference-migrations && php artisan migrate   # einmalig
php artisan eduksx:referenzdaten /pfad/referenzdaten-2027.01.json --sha256=<Prüfsumme>   # -v nennt die Codes
```

- Alles läuft in einer Transaktion; bei einem Fehler bleibt der alte Stand. Mehrfaches Einlesen ändert nichts, ein älteres
  Paket als das letzte wird je Liste übergangen.
- Geändert werden nur mitgelieferte Einträge (`entry_source = delivered`). Eigene Einträge und die Aktivierung je
  Organisation (`reference_entry_states`) bleiben. Gelöscht wird nichts: Was im Paket fehlt, erhält als `valid_until` das Datum der Quelle.
- Der Bericht steht je Liste in `reference_releases`, zusammen mit Quelle und Stand für die Quellenangabe.
- `ReferenceLists::suggestions($organizationId)` nennt eigene Einträge, zu denen es inzwischen einen mitgelieferten gibt.
  Die Schule entscheidet; das Modul setzt dann `successor_id`.
- **Im Modul:** Eigene Einträge tragen `organization_id`, `entry_source = own` und einen eindeutigen Code mit Präfix `x-`, am
  besten mit einer UUID. Auswahllisten zeigen nur aktive und am Stichtag gültige Einträge. Beim Löschen einer Organisation ihre eigenen Einträge und Zeilen in `reference_entry_states` mitnehmen.
- Der Core prüft die Prüfsumme. Die Signatur des Pakets prüft der Update-Dienst vor dem Auftrag, wie bei einem Image.

Format des Pakets (`eduksx-reference/1`, Version Jahr.Monat); `code` und `name` sind Pflicht, `active` (Vorgabe `true`),
`valid_from`, `valid_until` und `successor` freiwillig:

```json
{
  "format": "eduksx-reference/1",
  "version": "2027.01",
  "lists": {
    "municipalities": {
      "source": "Bundesamt für Statistik", "version": "Stand 1.1.2027", "published_on": "2027-01-01",
      "entries": [{"code": "9999", "name": "Musterdorf", "canton": "ZH", "valid_until": null, "successor": null}]
    }
  }
}
```

| Liste | Code | Weitere Felder |
| --- | --- | --- |
| `countries` | ISO-Ländercode | `nationality_name` |
| `languages` | Sprachcode | – |
| `cantons` | Kürzel | `country` (Pflicht) |
| `municipalities` | BFS-Nummer | `canton` (Pflicht) |
| `localities` | Code der Quelle | `postal_code`, `country` (Pflicht), `municipality` |

Jede enthaltene Liste ist vollständig. Eine Liste, die fehlt, bleibt unverändert.

### Umzug von SQLite nach PostgreSQL (#596)

```bash
php artisan down                                            # niemand schreibt mehr
# .env: DB_CONNECTION=pgsql und Zugang zur neuen, leeren Datenbank
php artisan migrate --force
php artisan eduksx:datenbank-umziehen <datei.sqlite> --probelauf
php artisan eduksx:datenbank-umziehen <datei.sqlite> --auftrag=<nummer> --kuerzel=<kürzel>
php artisan up
```

- Kopiert alles oder nichts, in einer Transaktion. Zum Schluss vergleicht der Befehl die Anzahl je Tabelle. Sitzungen, Zwischenspeicher und «Angemeldet
  bleiben» kommen nicht mit: Alle melden sich neu an.
- Bricht ab bei verschiedenem Stand der Migrationen, bei Werten, die PostgreSQL ablehnt, und wenn die Quelle sich währenddessen ändert. Die Ausgabe
  nennt Tabellen und Anzahlen, nie Inhalte.
- Hat das Ziel schon Daten, geht es nur mit `--ersetzen` und zwei Personen. Das ersetzt auch das Sicherheitsprotokoll im Ziel.
- Die Rolle in der Datenbank muss die Prüfung der Fremdschlüssel aussetzen dürfen; fehlt das Recht, nennt der Befehl die nötige Zeile. Nach dem Umzug
  wieder entziehen.
- Danach die alte SQLite-Datei und ihre Sicherungen nach den Fristen der Schule löschen. Der Befehl löscht sie nicht.

### Löschlauf nach Fristen (#595)

Arten, Fristen und fachliche Sperren bestimmt das Modul, den Ablauf der Core:

```php
final class LeftPupils extends RetentionCategory      // key(), label(), deadline(), resource(), due(), stillDue(), delete(), bei Bedarf held()

// ServiceProvider::boot()
RetentionRun::register(new LeftPupils);
RetentionRun::organizationsUsing(fn (): array => School::query()->pluck('id')->all());
```

```bash
php artisan eduksx:loeschlauf --vorschau --tage=30   # zählt nur: jetzt fällig und in den nächsten 30 Tagen
php artisan eduksx:loeschlauf                        # löscht; täglich im Zeitplan mit eduksx.retention.enabled
```

- Vorschau und Lauf gehen denselben Weg, nennen also dieselben Zahlen. Die Vorschau schreibt und protokolliert nichts.
- Gesperrte Datensätze bleiben: zuerst die fachliche Sperre, dann die [eingeschränkte Bearbeitung](#eingeschränkte-bearbeitung) mit
  ihrer Nachfrist. Fehlt deren Tabelle, löscht der Lauf nichts.
- `stillDue()` fragt unmittelbar vor dem Löschen nochmals, ob die Frist abgelaufen ist. `RetentionItem` nennt die Organisation des Datensatzes; gehört er
  nicht zur laufenden, scheitert er.
- Ohne Sicherheitsprotokoll löscht der Lauf nichts.
- Jeder Datensatz hat eine eigene Transaktion. Ein Fehler hält weder andere Datensätze noch andere Arten auf; der Befehl endet dann mit
  einem Fehlercode.
- Nachweis im Sicherheitsprotokoll: `retention.started`, `retention.deleted` mit Art und Anzahl je Organisation, `retention.failed` mit der Klasse des Fehlers,
  `retention.run` mit den Summen. Was wartet, steht nur als Summe über alle Arten.
- `eduksx.retention.paused`: Arten, die der Lauf nur zählt, z. B. solange die Frist nicht bestätigt ist. Ein unbekannter Schlüssel
  hält Lauf und Vorschau an.

### Papierkorb (#657)

Gelöschtes bleibt 30 Tage wiederherstellbar (`EDUKSX_TRASH_DAYS`), danach löscht es der [Löschlauf](#löschlauf-nach-fristen-595) endgültig.

```php
final class Term extends Model { use BelongsToOrganization, Trashable; }   // Spalten deleted_at, deleted_by_id (UUID) und, wenn vorhanden, lock_version

final class TrashedTerms extends TrashKind       // key(), label(), model(), title(), allowed(), resource(); bei Bedarf allowedFor(), held(), purge()

// ServiceProvider::boot()
Trash::register(new TrashedTerms);

$seite = Trash::page();                          // alle Arten mit Recht, zuletzt Gelöschtes zuerst
Trash::restore('terms', $id);                    // verlangt dazu eduksx.trash.restore_ability; fehlt ein Recht, ist die Antwort 404
```

- **Ansehen und Wiederherstellen getrennt (#681):** `allowed()` öffnet die Liste. Wiederherstellen darf nur die Administration, mit dem Recht aus `eduksx.trash.restore_ability`. Es ist
  `sensitive`, steht allein in seiner Rolle, und keine Vorlage vergibt es; sonst hält der Start an. Ohne diese Angabe stellt niemand etwas wieder her.
- Nennt die Tabelle eine Organisation, braucht das Modell `BelongsToOrganization`; sonst bricht die Abfrage ab.
- Bei eingeschränkter Bearbeitung steht `restricted` auf true. Wiederherstellen gibt dann `processing_restricted`, endgültig gelöscht wird erst danach.
- Ohne `eduksx.retention.enabled` löscht niemand endgültig. Die Systemprüfung `trash` weist darauf hin.

### Auskunft «alle Daten einer Person» (#658)

Der Core liefert die Angaben aus seinen eigenen Tabellen, das Modul meldet seine dazu. Nur gemeldete Felder erscheinen.

```php
// ServiceProvider::boot()
PersonalData::register(new DisclosureSection('accounts', 'Konto', 'users', person: ['id'],
    fields: ['name', 'email', 'created_at'], omitted: ['updated_at' => 'nur technisch'], checked: ['name'], accountWide: true));
PersonalData::exempt('imports', 'nur Dateinamen, ohne Bezug zu einem Konto');
PersonalData::authorizeUsing(fn ($by, string $organizationId, string $account): bool => …);   // Recht, und das Konto gehört zur Organisation
PersonalData::withheldUsing(fn ($by, string $organizationId, string $account): bool => …);    // Recht, Sperrvermerke zu lesen

return PersonalData::response(PersonalData::forPerson($request->user()), 'meine-daten');                  // hinter das Step-up der Anmeldung
$auskunft = PersonalData::forAdministration($organizationId, $konto, $request->user(), 'AUS-2027-0007');   // auf ein Gesuch
```

- **Andere Personen:** Verweise wie `user_id` oder `…_by_id` ersetzt der Core durch «andere Person», weitere nennt `others`, Namen `names`. Freie Texte und JSON prüft er
  nicht: weglassen oder mit `map` bereinigen und mit `checked` bestätigen.
- **Zwei Fassungen:** `personOnly` und `administrationOnly`. Was fehlt, nennt die Auskunft mit Grund. `concealed` nennt sie nicht, wenn schon der Hinweis etwas über andere verriete.
- **Sperren zum Schutz anderer:** `withheld` je Abschnitt und `PersonalData::withholdEvents()` für das Sicherheitsprotokoll. Die Person erfährt davon nichts; jede Auskunft trägt
  denselben Hinweis.
- **Organisation:** Die Administration erhält nur Zeilen ihrer Organisation. Tabellen ohne `organization_id` brauchen `accountWide` oder fehlen dort. Mit Row-Level Security nennt
  `forPerson()` alle Organisationen der Person, auch frühere.
- Jede Ausgabe steht als `personal_data.disclosed` im Sicherheitsprotokoll, ohne Inhalt. Niemand erstellt als Administration eine Auskunft über sich selbst.
- Solange offen ist, wem ein Konto gehört, enthält die Auskunft für die Person keine Abschnitte.
- **Bleibt im Modul:** Namen in Texten suchen, der Verlauf weiterer Datensätze über die Person, Auskunft über ein Kind.
- `assertPersonalDataComplete()` im [Konformitätstest](#konformitätstest-im-modul) meldet Tabellen und Spalten, zu denen nichts gemeldet ist.

### Mail-Protokoll

Ohne Inhalt (#53, KONZEPT-ADMIN AD11, Quelle Glossary): Zeit, Art, maskierte Adresse (`l***@schule.ch`), Ergebnis,
Versandweg und bei Fehlern nur die Art des Fehlers – nie Inhalt, Betreff, Links oder Fehlermeldungen. Core hört auf
`MessageSent` und fehlgeschlagene Mail-Aufträge, sobald die Tabelle angelegt ist
(`php artisan vendor:publish --tag=eduksx-mail-migrations`); Frist 90 Tage (`eduksx:mailprotokoll --prune`, täglich).

```php
'mail_log' => ['kinds' => ['InvitationMail' => 'Einladung']],   // config/eduksx.php: Bezeichnungen der Arten
MailLog::overview();               // Systemseite: wartend, fehlgeschlagen, versendet (Empfänger nur mit Recht, siehe unten)
MailLog::isFailedMail($uuid);      // vor Wiederholen/Verwerfen eines fehlgeschlagenen Auftrags
```

Der Empfänger ist auch maskiert ein Personendatum (#390, KONZEPT-MODULVORLAGE MV3): `overview()` liefert `an` nur, wenn das angemeldete
Konto das Recht `mail_recipients.read` hat (`MailLog::RECIPIENTS`), sonst fehlt das Feld ganz und `empfaenger` ist `false`. Das Modul
nimmt das Recht einzeln ins Berechtigungsmanifest auf, nie zusammen mit `administration.access`:

```php
'mail_recipients.read' => ['scope_action' => 'admin', 'label' => 'Empfänger im Mail-Protokoll sehen'],
```

### E-Mail-Versand

Gemeinsamer Baustein (#85, Quelle Glossary `MailSettings`, `MailSetup`, `TestMail`): mehrere **Verbindungen**, genau
eine ist **Standard**, weitere sind aktiv oder inaktiv (#88). Anbieter: **SMTP** (Server, Port, Verschlüsselung keine,
STARTTLS oder SSL/TLS, Benutzer, Passwort; #89), **Microsoft 365** nur über Microsoft Graph mit OAuth (Mandant,
Client-ID, Client-Secret; Anwendungsberechtigung `Mail.Send`, auf das Absenderpostfach beschränkt; #91; oder Anmeldung des
Versandkontos, siehe «Mit Microsoft anmelden»; #695) und
**Google Workspace** nur über die Gmail-API mit OAuth (Dienstkonto mit domänenweiter Delegation, Bereich `gmail.send`;
#92). Je Verbindung Absender, Absendername, **Antwortadresse** und **Signatur** als Text oder HTML (HTML bereinigt, Textfassung
automatisch; #90). Zugangsdaten verschlüsselt mit APP_KEY, nie ausgegeben, in der Historie nur «changed».

Jede aktive Verbindung ist ein Mailer `eduksx-<id>` mit eigenem Absender, die Standard-Verbindung wird `mail.default` –
übernommen erst, wenn Mail gebraucht wird; Zugangsdaten kommen nie in die Konfiguration. Jede Änderung setzt «geprüft»
zurück, erst eine erfolgreiche Testmail macht den Versand «eingerichtet» und die Standard-Verbindung zu `mail.default`
(#117, `default_requires_test`); bis dahin und nach dem Löschen gilt der Mailer der Umgebung. `EDUKSX_MAIL_ENVIRONMENT=true` (bzw.
`eduksx.mail.environment`) heisst: Versand über die Umgebung (`MAIL_*`), die Administration ist gesperrt. Nach
Änderungen die Warteschlange neu starten (`php artisan queue:restart`), damit der Worker sie lädt.

```php
// php artisan vendor:publish --tag=eduksx-mail-connection-migrations
// config/eduksx.php: Endpunkte (JSON) einschalten; middleware ist dann Pflicht (keine Voreinstellung, #117)
'mail' => ['routes' => true, 'path' => 'admin/mail-connections',
    'middleware' => ['web', 'auth', 'can:mail.view'],                              // Lesen
    'middleware_write' => ['web', 'auth', 'can:mail.manage', 'eduksx.step-up']],   // Ändern, Löschen, Testmail
// GET / · POST / · PUT /{id} · DELETE /{id} · POST /{id}/default · POST /{id}/active · POST /{id}/test (5 je Minute)

MailConnections::overview();       // Systemseite: Verbindungen ohne Zugangsdaten, Vorlagen, gesperrt, eingerichtet
MailConnections::configured();     // Standard-Verbindung aktiv, geprüft und sendend (z. B. Selbstregistrierung)
MailConnections::test($id, $an);   // Testmail sofort; Fehler mit festem Grund (422 mail_test_failed, #598)
MailConnections::serverProblems($server, $port);   // Formular: Meldung je Feld (host, port), leer = in Ordnung (#609)
Mail::mailer($verbindung->mailer())->to($an)->send(new Einladung);   // bestimmte Verbindung statt Standard
```

Das Mail-Protokoll vermerkt die Bezeichnung der verwendeten Verbindung. Das Formular gehört in `@eduksx/ui` bzw. ins Modul.

**Mit Microsoft anmelden (#695):** Mit `auth_method` = `account` meldet sich das Versandkonto einmal bei Microsoft an. Die Verbindung
darf danach nur als dieses Konto senden (delegiertes Recht `Mail.Send`), eine Beschränkung in Exchange ist nicht nötig. Der Weg mit
Client-Secret und eigenem Zugriff der App (`auth_method` = `app`) bleibt.

1. In Microsoft Entra ID eine eigene App-Registrierung nur für diesen Zweck anlegen (Plattform «Web», delegiertes Recht `Mail.Send`).
   Umleitungs-URI ist `overview()['microsoft']['redirect_uri']`, eine je Installation. Die App gilt für alle Verbindungen
   (`EDUKSX_MAIL_MICROSOFT_CLIENT_ID`, `EDUKSX_MAIL_MICROSOFT_CLIENT_SECRET`; für mehrere Mandanten als mandantenfähige App) oder steht
   in der Verbindung (`client_id`, `client_secret`, bei einer App nur für die eigene Organisation auch `tenant_id`).
2. `POST /{id}/microsoft` liefert `url`; dorthin wechselt die Seite. Mit `admin_consent: true` stimmt zuerst ein Microsoft-Admin für den
   ganzen Mandanten zu, danach folgt gleich die Anmeldung mit dem Versandkonto.
3. Microsoft leitet auf `GET /microsoft/callback` zurück, von dort geht es nach `eduksx.mail.microsoft_return_path` mit
   `?mail_sign_in=<Ergebnis>&connection=<ID>`. Ergebnisse und Texte: `MicrosoftSignInResult` (`connected`, `admin_consent_required`,
   `denied`, `wrong_account`, `expired`, `unavailable`, `failed`).
4. Testmail senden. `DELETE /{id}/microsoft` trennt das Konto.

Gespeichert wird nur, wenn sich der Absender selbst angemeldet hat; geteilte Postfächer und Aliasse gehen damit nicht. Das Refresh-Token
liegt verschlüsselt in `credentials`. Jeder Versand verlängert die
Anmeldung; nach 90 Tagen ohne Versand läuft sie ab. Sie endet auch, wenn jemand die Sitzungen des Kontos widerruft oder ein Admin das
Passwort im Microsoft 365 Admin Center zurücksetzt. Wechselt das Konto sein Passwort selbst, bleibt sie gültig
([Microsoft](https://learn.microsoft.com/en-us/entra/identity-platform/refresh-tokens)). Nimmt Microsoft sie nicht mehr an, gehen keine Mails
hinaus: `sign_in_required` ist true, die Systemseite warnt, das Ereignis `MicrosoftSignInExpired` kommt einmal. Eine neue Anmeldung
desselben Kontos genügt. Die Middleware zum Ändern gilt auch für den Rücksprung und braucht eine Sitzung (`web`). Ein Modul mit eigenen
Routen ruft `MicrosoftSignIn::start()` und `finish()` hinter demselben Recht auf und nennt seine Route in `eduksx.mail.microsoft_callback`.
Im Zugriffsprotokoll des Webservers `code` und `state` des Rücksprungs nicht aufzeichnen.

**Härtungen (#117):** Testmail bei gesperrter Administration 409. Änderungen und Testmails im Sicherheitsprotokoll
(`mail.connection_created|updated|default_set|activated|deactivated|deleted|tested|test_failed|signed_in|signed_out|sign_in_failed|sign_in_expired|admin_consent_reported`, nur ID, Anbieter und
Namen geänderter Felder). SMTP: Name einmal auflösen, jede Adresse prüfen und genau diese verwenden (kein
DNS-Rebinding); interne Adressen nur mit `EDUKSX_MAIL_SMTP_PRIVATE_HOSTS=true` (eigener Mailserver im Schulnetz), Ports
nur aus `eduksx.mail.smtp_ports` (25, 465, 587, 2525). Dieselbe Regel gilt schon beim Speichern, mit Meldung am Feld; ein Name ohne
DNS-Eintrag ist dort zulässig. `EDUKSX_MAIL_SMTP_NAMES_ONLY=true` verlangt vollständige Servernamen statt IP-Adressen (#609).
Eine gescheiterte Testmail nennt den Grund in festem Text (`TestMailFailure`: Verbindung, Verschlüsselung, Anmeldung, Absender oder
Empfänger; #598). Antwort und Protokolle enthalten nie die Rohmeldung des Servers, Adressen oder Zugangsdaten. OAuth-Token verschlüsselt je Verbindung zwischengespeichert, beim Ändern und Löschen verworfen.
Anbieter `log` nur in `local` und `testing`.

**Umleitung auf dev und test (#648):** Ausserhalb der Produktion erhalten nur erlaubte Adressen Mails, alle andern gehen an eine Testadresse. Das gilt von selbst für jede Mail
über Laravel, auch in Cc und Bcc.

```bash
EDUKSX_MAIL_REDIRECT_TO=test@schule.example            # ohne diese Angabe entfallen die Mails
EDUKSX_MAIL_ALLOWED_DOMAINS=.example,informatik@schule.example   # «.example» alle darunter, «schule.example» genau diese
```

Umgeleitete Mails nennen im Namen die maskierte ursprüngliche Adresse; Inhalt und Links bleiben. Das Testpostfach darum schützen wie echte Mails. Als
Produktion gilt `APP_ENV=production` oder `prod`, jede andere Angabe leitet um. Eigene Listener dürfen danach keine Empfänger mehr ergänzen.

### Servicekonten

Technische Integrationen ohne Login (#51, KONZEPT-ADMIN AD16, Quelle Glossary): Token `<modul>_sa_…` nur einmal im
Klartext, gespeichert als SHA-256-Hash, höchstens 365 Tage, einzeln widerrufbar; Scopes nur innerhalb der eigenen
Rechte; jede Änderung und jeder abgewiesene Zugriff im Protokoll `service_account_audit`. Tabellen:
`php artisan vendor:publish --tag=eduksx-service-account-migrations`.

```php
// config/eduksx.php: 'service_accounts' => ['scopes' => ['glossary:terms.read' => 'Begriffe lesen'],
//     'ability' => 'service_accounts.admin', 'manage_all_ability' => 'users.admin']
$accounts = app(ServiceAccounts::class);
$account = $accounts->create($user, 'Intranet', 'Begriffe anzeigen', ['glossary:terms.read']);
['plain' => $einmalAnzeigen] = $accounts->createToken($user, $account, 'prod', 365);
Route::middleware('eduksx.service-token:glossary:terms.read')->get('/api/v1/terms', …);   // 401/403 als problem+json
ServiceAccounts::denyTokensUsing(fn ($user) => TestMode::isPersona($user) ? 'Testpersonen erhalten keine Tokens.' : null);
```

**Verantwortliche Person (#442, F108 s):** Mit `EDUKSX_SERVICE_ACCOUNTS_CHECK_RESPONSIBLE=true` prüft der Core täglich und bei
jedem Aufruf die verantwortliche Person. Verliert sie den Zugang, ist das Servicekonto nach 30 Tagen gesperrt, mit Scopes aus
`privileged_scopes` nach 7 Tagen (ohne Liste gelten alle als privilegiert); ist ihr Konto gesperrt, sofort. Wechsel:
`proposeResponsible($wer, $account, $neu)`, dann nimmt die neue Person innert 14 Tagen mit `acceptResponsibility($neu, $account)`
an; bisherige Tokens werden widerrufen. Das Ereignis `ServiceAccountResponsibleLost` meldet Beginn und Sperre, nur mit IDs.
Entsteht Zugang im Modul ohne Zuweisung im Core, etwa für Admins allein aus der Mitgliedschaft, setzt der `AccountResolver` zusätzlich
`Service\ReportsModuleAccess` um (#545); sonst gilt die Person neben Ident als ohne Zugang.

**Vorübergehende Sperre (#560, F132):** Setzt der `AccountResolver` auch `Service\ReportsTemporaryLock` um und nennt den Beginn einer rein
automatischen Sperre, etwa nach zu vielen Fehlversuchen, läuft das Servicekonto weiter. Nach 24 Stunden oder bei einer weiteren Sperre innert
7 Tagen ruht es (`isResting()`, Aufrufe erhalten 401) und läuft nach dem Ende der Sperre von selbst weiter. Mit Scopes aus `privileged_scopes`
oder `sensitive_scopes` und ohne Organisation ruht es sofort; fehlt eine der beiden Listen, gilt das für alle. Eine Stellvertretung verhindert
das Ruhen: `proposeDeputy($wer, $account, $person)`, annehmen mit `acceptResponsibility()`, beenden mit `removeDeputy()`. Das Ereignis
`ServiceAccountResponsibleLocked` meldet Sperre und Ruhen, nur mit IDs und ohne Grund. Beim Sperren und Entsperren einer Person ruft das
Modul `ServiceResponsibles::lockChanged($id)` auf, sonst bleibt eine kurze Sperre zwischen zwei Aufrufen unbemerkt. Sperren der Verwaltung und solche unbekannter Art
sperren das Servicekonto weiterhin sofort.

**Eigene Modelle und alte Scope-Namen (#291):** Ein Modul kann eigene Modellklassen einsetzen, die von
`ServiceAccount`, `ServiceAccountToken` bzw. `ServiceAccountAudit` erben (z. B. für eigenen Änderungsverlauf und
Beziehungen zu Konten und Organisationen); andere Klassen weist Core ab. Alte Scope-Namen gelten über die ganze Kette
(`propose` → `proposals.create` → `proposals.write`). `stored_aliases` speichert bisherige Namen mit (Rücksprung auf
die Vorversion); angezeigt wird mit `ServiceAccounts::current()` nur der heutige Name, denn `$account->scopes` enthält
auch die mitgespeicherten. Das Protokoll nennt nur die heutigen Namen.

- Tabellen kommen immer aus `eduksx.service_accounts.tables`; `$table` in der Unterklasse wirkt nicht.
- Regeln bleiben bei Core: `hasScope()`, `isActive()`, `isUsable()`, `tokens()`, `account()` und `getTable()` sind
  `final`; Unveränderlichkeit und `event_id` des Protokolls gelten auch mit eigenem `booted()`.
- Ein eigener Trait `RecordsDataChanges` des Moduls ersetzt den von Core (Laravel bootet je Methodenname einmal): Der
  Änderungsverlauf läuft dann nur über das Modul.
- Ein angebotener Scope darf kein Schlüssel in `legacy_scopes` sein, und ein Alias muss über `legacy_scopes` auf den
  neuen Namen führen, ohne weitere Rechte; sonst `LogicException`.

```php
// config/eduksx.php
'service_accounts' => [
    'models' => ['account' => App\Models\ServiceAccount::class, 'token' => App\Models\ServiceAccountToken::class],
    'legacy_scopes' => ['propose' => ['glossary:proposals.create', 'glossary:proposals.read'],
        'glossary:proposals.create' => ['glossary:proposals.write']],
    'stored_aliases' => ['glossary:proposals.write' => 'glossary:proposals.create'],   // bis 1.0
],
```

**Token wechseln ohne Unterbruch (#163):** `rotateToken()` stellt ein Nachfolge-Token aus; das alte gilt noch für die
Übergangszeit (Vorgabe 24 Stunden, höchstens 7 Tage) und läuft dann von selbst ab. Verlängert wird das alte nie.
`expiringTokens($tage)` liefert gültige Tokens aktiver Konten, die bald ablaufen, für Hinweise an die
Verantwortlichen. «Zuletzt verwendet» (`last_used_at`) wird höchstens einmal pro Minute nachgeführt.
Bei Verdacht auf Missbrauch nicht wechseln, sondern widerrufen (`revokeToken()`) oder `overlapHours: 0` wählen: sonst
lebt das alte Token die Übergangszeit weiter. Ein Token lässt sich nur einmal wechseln; `token.rotated` nennt im
Protokoll altes und neues Token (`successor_id`).

```php
['plain' => $neu] = $accounts->rotateToken($user, $token, 365, overlapHours: 24);   // im Protokoll: token.rotated
$bald = $accounts->expiringTokens(30)->with('account')->get();
```

**Zugriffstoken von Ident (#417, KONZEPT-PLATTFORM S2):** Mit `eduksx.service_accounts.ident.enabled` nimmt
`eduksx.service-token` zusätzlich Zugriffstoken an, die ein Dienst bei Ident mit Client Credentials holt; Anbieter ist
`eduksx.federation.ident_provider`, `audience` die Zielgruppe der API dieses Moduls. Scopes und Fehler sind dieselben,
dazu kommt ein Abruflimit je Dienst (`per_minute`, 429); ist Ident nicht erreichbar, antwortet die API mit 503.

- Das Token gilt höchstens 5 Minuten und muss von einem Dienst stammen: `actor` = `service` in `eduksx_roles` oder
  `eduksx_platform`. Die Rechte stehen im Claim `scope`; Ident stellt nur zugewiesene aus. Ohne beides kein Zugang.
- Wer aufruft, steht bei beiden Arten unter `$request->attributes->get(ServiceCaller::ATTRIBUTE)`: Art, Kennung, Scopes
  und Organisation. `service_token` gibt es nur bei Servicekonten. Ohne Organisation (null) gibt ein Endpunkt keine Daten
  einer Organisation heraus.
- **Organisationen der Instanz (#445):** `EDUKSX_IDENT_SERVICE_ORGANIZATIONS` nennt die IDs, mit Komma getrennt. Führt eine Instanz viele
  Organisationen, bestimmt sie das Modul im Service-Provider:
  `IdentServiceTokens::organizationsUsing(fn (string $id): bool => Organisation::aktiv($id))`. Ohne Angabe gilt kein Token. Tokens des
  Plattformkontexts gelten nur mit `eduksx.service_accounts.ident.platform` = `true`. Ob ein Datensatz zur Organisation gehört, prüft
  weiterhin der Endpunkt.
- **Sperrstand (#454):** Eine Sperre in Ident gilt sofort. Voraussetzung ist der Abgleich (`eduksx.access_state.enabled`, `ident_url`,
  `eduksx:zugriffsstand` im Zeitplan). Ohne aktuellen Stand antwortet die API mit 503; der erste Aufruf für eine neue Organisation nimmt
  sie in den Abgleich auf und erhält darum 503. Gelten lokale Zuweisungen neben Ident, beginnt damit deren Übergang wie bei der ersten
  Anmeldung einer Person (F108).
- `eduksx:anmeldung-pruefen` meldet, was davon fehlt.

**Zugriffe im Protokoll (#446, Rollenkonzept F118 d), gleich bei Servicekonten und Diensten mit Token von Ident:** Jeder Zugriff mit einem
Fachrecht ist ein Eintrag `service.access` in `service_account_audit` (Dienst, Organisation, Scope), mit einem besonders
schützenswerten Recht `service.access_sensitive`. Technische Zugriffe stehen als `service.used` einmal je Dienst und Stunde. Technisch ist ein Scope, wenn das Manifest (Schema 2) alle Rechte dahinter als `category: technical` führt. Ohne ein
solches Manifest nennt das Modul seine technischen Scopes selbst: `'technical_scopes' => ['ident:access.state']`. Fehlende Scopes und
Abweisungen stehen ebenfalls im Protokoll, nie das Token. Empfohlen bei vielen Aufrufen: Migration
`2026_12_23_000600_add_action_index_to_service_account_audit`.

**Welche Datensätze (#558, DT7):** Ein Endpunkt mit einem besonders schützenswerten Scope nennt vor der Antwort, was er ausliefert.
Ohne diese Angabe wird die Antwort zurückgehalten (`500`), damit kein Zugriff ohne Nachweis bleibt:

```php
ServiceAccessLog::records($request, $dossiers->pluck('id')->all());                          // höchstens 100 Referenzen, nur UUID oder ULID; mehr in Blöcken, jeder Aufruf zählt
ServiceAccessLog::records($request, [], count: $anzahl, selection: 'dossiers.by_school_year');   // Massenabruf: Auswahl und Anzahl statt Referenzen
```

**Löschschutz und Fristen (#301):** Einträge in `service_account_audit` lassen sich nicht einzeln ändern oder löschen; das übernimmt nur `prune()`
im täglichen Lauf. Zugriffe bleiben 12 Monate, besonders schützenswerte 5 Jahre, Einträge der Verwaltung 5 Jahre ab dem Ende des Servicekontos bzw.
Tokens (höchstens 10 Jahre), eigene Aktionen des Moduls 12 Monate. Eigene Fristen für eigene Aktionen stehen in
`eduksx.service_accounts.audit_months`. Ein Halt (`SecurityHolds`) gilt auch hier. Test: `assertServiceAccountsConform()`.

### Plattform-Schemas

`resources/spec/v1/` und `resources/spec/v2/` enthalten die Schemas aus `spec/` des Repos EduKSX-Architektur
unverändert (Herkunft und Prüfsummen in `resources/spec/SOURCE.json`). Prüfen: `Schemas::errors('event', $daten)` bzw.
`Schemas::assertValid()`. Ohne Angabe gilt `v1`; die Verträge des Rollenkonzepts liegen in `v2`:
`Schemas::errors('oidc-claims', $claims, 'v2')` (`Schemas::VERSIONS` nennt die Schemas je Version).
Leere JSON-Objekte als `(object) []` übergeben. Aktualisieren nur mit
`php bin/spec.php update <Pfad zum Architektur-Repo> [<Referenz>]`; die CI prüft mit `php bin/spec.php check`.

### Modul-Grundgerüst

`php artisan eduksx:module-init` legt nach der Modulvorlage 4.2
([KONZEPT-MODULVORLAGE](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-MODULVORLAGE.md))
an, was fehlt: `docs/NACHWEIS-ISMS.md`, `docs/DATENSCHUTZ-VERZEICHNIS.md`, `docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md`,
`openapi/<modul>-v1.json`, `tests/Feature/ConformanceTest.php`, `.spectral.yaml`, `phpstan.neon` (Stufe 8, Larastan) und die
Skripte `lint`, `analyse`, `test`, `test:coverage`, `ci:check` in `composer.json`. Bestehende Dateien und Skripte bleiben, Abweichungen
von der Vorlage werden gemeldet; der Befehl ist wiederholbar, `--dry-run` zeigt nur an.

In einem neuen Laravel-Projekt ist der Konformitätstest danach ohne Handarbeit grün (#567). Der Befehl legt zusätzlich
`config/eduksx.php` (Modulschlüssel, Klassifizierung, Standards, Standardrollen), `app/Providers/EduksxServiceProvider.php`
(Art, Datenklassen und Beschreibung der Tabelle `users`) und `docs/ROLLEN-RECHTE.md` an und passt an:
`bootstrap/app.php` (`Problem::register()`), `config/logging.php` (Maskierung am Kanal `stack`), die Migration von `users`
(UUID, Bearbeitungsstand, `StrictSchema::harden()`), `app/Models/User.php` und `bootstrap/providers.php`. Danach
`php artisan migrate:fresh` ausführen, weil Laravel die lokale Datenbank schon angelegt hat. Hat das Modul bereits eigene
Migrationen, bleibt `users` unberührt; was sich nicht anpassen lässt, nennt der Befehl mit «von Hand ergänzen».
Herkunft der Vorlagen: `resources/stubs/module/SOURCE.json`.

### Archivangebot

Module mit Geschäftsunterlagen (Codex, Intranet, Sign, Staffing) löschen nach Ablauf der Frist nicht direkt:

```php
ArchiveOffers::deleteUsing('protocols', fn (array $ids) => Protocol::whereKey($ids)->forceDelete());   // + Löschregister
$skip = $offers->pendingIds('protocols');
$package = (new ArchivePackage)->addPdf('protokoll-1.pdf', $pdfA)->addCsv('protokolle.csv', ['id' => 'ID', 'title' => 'Titel'], $rows);
$offers->offer('protocols', 'protocol', $ids, $package, $organizationId);
// später, Entscheid der Schule:
$offers->decide($offer, 'taken_over', $userId);   // bzw. 'not_archival'
```

Tabelle: `php artisan vendor:publish --tag=eduksx-archive-migrations`; Erinnerungen mit `eduksx.archive_offers.enabled`.

### Testen von Core

Suiten, Testdienste und Pflicht je Baustein: [docs/TESTEN.md](docs/TESTEN.md). Module können `vendor/bin/eduksx-coverage`
(Abdeckung je Pfad oder Bereich) und `vendor/bin/eduksx-msi` (Mutationen je Bereich) nutzen.

### Konformitätstest im Modul

```php
final class ConformanceTest extends TestCase
{
    use RefreshDatabase, \EduKSX\Core\Testing\AssertsConformance;

    public function test_database(): void { $this->assertDatabaseConforms(); }
    public function test_api_basics(): void { $this->assertApiBasicsConform(); }
    public function test_openapi(): void { $this->assertOpenApiConforms(base_path('openapi/glossary-v1.json')); }
    public function test_platform(): void { $this->assertPlatformEndpointsConform(); }   // Steckbrief, /health
    public function test_data_classes(): void { $this->assertDataClassesComplete(); }    // jede Spalte mit Datenklasse
    public function test_personal_data(): void { $this->assertPersonalDataComplete(); }   // B8, Auskunft vollständig
    public function test_required_columns(): void { $this->assertRequiredColumnsConform(); }   // A3a, ab DB-Standard 1.4
    public function test_descriptions(): void { $this->assertDescriptionsComplete(); }      // A8, ab DB-Standard 1.3
    public function test_classification(): void { $this->assertClassificationConforms(); } // Stufe Kanton ZH im Steckbrief
    public function test_row_security(): void { $this->assertRowSecurityConforms(); }      // B1, nur mit Row-Level Security (PostgreSQL)
}
```

Für die Pflichtspalten legt das Modul die Art jeder Tabelle fest: `TableKinds::define(['terms' => TableKind::Organization,
'term_tag' => TableKind::Link, 'term_translations' => TableKind::Translation])`.

Linter in der CI des Moduls:

```bash
npx --yes @stoplight/spectral-cli@6.17.1 lint openapi/glossary-v1.json --ruleset vendor/eduksx/core/resources/spectral/eduksx.yaml
```

Umfang und Plan: [KONZEPT-CORE.md](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-CORE.md)
im Repo EduKSX-Architektur. Core setzt DB-Standard 1.5 und API-Standard 1.1.1 um (`composer.json` → `extra.eduksx`). Ein Modul arbeitet nach
der Version, die es in `eduksx.manifest.standards` angibt (ohne Angabe DB 1.2.1); die Prüfungen für Pflichtspalten (ab
1.4) und deutsche Beschreibungen (ab 1.3) gelten erst danach (DB-Standard E5).

## Entwicklung

Voraussetzungen: PHP 8.5, Composer, für die Testabdeckung pcov oder Xdebug. `composer install`, dann
`composer ci:check`: Version und CHANGELOG, Plattform-Schemas, Format (Pint), statische Analyse (PHPStan Stufe 8 mit
Larastan, `phpstan.neon`) und Tests mit SQLite samt Abdeckung von mindestens 80 % in `src/` (KONZEPT-QUALITAET QZ3).
Ohne pcov laufen die Tests lokal ohne Abdeckung; die CI misst sie immer. Module prüfen ihre Abdeckung mit
`vendor/bin/eduksx-coverage --run --min=80 --path=app/Services --path=app/Policies`; `eduksx:module-init` nimmt nur
die Ordner, die es gibt, und ohne beide ganz `app/`.
Mit PostgreSQL: `DB_CONNECTION=pgsql DB_DATABASE=core_test DB_USERNAME=core DB_PASSWORD=core composer test`.

Schichten der Bereiche unter `src/` (#127): Jeder Bereich hat in `tests/bausteine.php` eine `schicht` (basis, dienste,
fach, einstieg) und verweist nur auf gleiche oder tiefere Schichten, nie im Kreis (`composer bereiche:check`). Nach
Änderungen unter `src/` die Daten des Schichtenbilds mit `composer bereiche` nachführen – sonst scheitert die CI.

### Öffentliche Schnittstelle

Jede Klasse unter `src/` trägt im Docblock genau eine Stufe (#164). `composer schnittstelle` listet sie auf.

| Stufe | Marke | Zusage |
| --- | --- | --- |
| stabil | `@api` | Öffentliche Methoden, Konstanten, Eigenschaften und Enum-Fälle bleiben, wie sie sind. Was wegfällt, trägt zuerst mindestens ein Release lang `@deprecated` mit dem Ersatz und wird frühestens im Release danach entfernt. |
| experimentell | `@experimental` | Für Module nutzbar, darf sich aber in jedem Release ändern; Änderungen stehen im CHANGELOG unter «Übernahme nötig». |
| intern | `@internal` | Nicht für Module; darf sich jederzeit ändern oder entfallen. |

`composer schnittstelle:check` (Teil von `composer ci:check`) vergleicht die stabilen Klassen mit dem letzten Release-Tag
und scheitert bei einem Bruch: Klasse entfernt oder herabgestuft, öffentliches Mitglied entfernt oder mit anderer
Signatur, Elternklasse geändert, Interface oder Trait entfernt, neu `final`, `abstract` oder `readonly`, neue Methode in
einem Interface oder neue abstrakte Methode. Neue Klassen, neue Methoden in Klassen und zusätzliche Interfaces sind kein Bruch. Die Prüfung braucht die Tags (`git fetch --tags`).

- **Etwas ablösen:** neues Mitglied ergänzen, altes mit `@deprecated seit X.Y, ersetzt durch …` kennzeichnen, im CHANGELOG
  nennen. Entfernt wird es frühestens ein Release später.
- **Gewollter Bruch:** Eintrag mit Begründung und Issue in `tests/schnittstelle-ausnahmen.php`, dazu «Übernahme nötig» im
  CHANGELOG. Nach dem Release wird die Liste geleert.
- **Neue Klasse:** beginnt als `@experimental` und wird `@api`, sobald ein Modul sie produktiv nutzt.
- **Grenzen:** Geprüft werden Klassen. Routen, Schlüssel in `config/eduksx.php`, Tabellen und Befehle gehören ebenfalls zur
  Schnittstelle, sind aber nur über Tests und CHANGELOG geschützt. Geschützte (`protected`) Mitglieder zählen nicht.
  Signaturen werden als Text verglichen: Ein neuer Parameter mit Vorgabewert oder `?int` statt `int|null` wird gemeldet
  (dann Ausnahme eintragen), ein Typ mit gleichem Kurznamen aus einem anderen Namensraum nicht. Eine Methode, die in ein
  Trait oder eine Elternklasse wandert, gilt als entfernt.

Der Nachtlauf prüft zusätzlich, ob Core mit den niedrigsten Versionen läuft, die `composer.json` erlaubt
(`composer update --prefer-lowest`).

## Mitmachen

Fehler, Verbesserungen und Ideen bitte über die Issue-Formulare melden. Wie Meldungen freigegeben und umgesetzt
werden, steht in [CONTRIBUTING.md](CONTRIBUTING.md) und [docs/GITHUB-ABLAUF.md](docs/GITHUB-ABLAUF.md).
Sicherheitslücken bitte nicht öffentlich melden, sondern wie in [SECURITY.md](SECURITY.md) beschrieben.

## Versionen

Änderungen stehen im [CHANGELOG.md](CHANGELOG.md). Releases entstehen nach Freigabe automatisch (`VERSION`,
Workflow `release.yml`).
