# Lizenzen

Eigene Einschätzungen (Rechte am Code, Dienste, Vorlagen) gehören hierher; beim Neuerzeugen ersetzt `third_party.py --lizenzen` nur den markierten Block unten.

## Komponenten und Lizenzen

<!-- third-party:liste -->

Erzeugt aus `docs/third-party.json` mit `python3 .github/blueprint/third_party.py --lizenzen`. Die Spalte «Vermarkten» sagt, ob ein vermarktetes bzw. kostenpflichtiges Angebot die Komponente so einsetzen darf.

### Dieses Projekt

| Komponente                                                     | Verwendung     | Lizenz | Vermarkten |
| -------------------------------------------------------------- | -------------- | ------ | ---------- |
| [EduKSX-Core](https://github.com/MarkusKeller8200/EduKSX-Core) | Dieses Projekt | MIT    | ❔ offen   |

### Im Programm bzw. auf dem Server enthalten

| Komponente                                                | Verwendung                                                                                                | Lizenz       | Vermarkten |
| --------------------------------------------------------- | --------------------------------------------------------------------------------------------------------- | ------------ | ---------- |
| [Laravel Framework](https://github.com/laravel/framework) | Grundlage aller Bausteine (^13)                                                                           | MIT          | ❔ offen   |
| [PHP-JWT](https://github.com/firebase/php-jwt)            | Prüfung der Signatur von ID-Tokens beim Anmelden über OIDC (Entscheid A, #217)                            | BSD-3-Clause | ❔ offen   |
| [Opis JSON Schema](https://github.com/opis/json-schema)   | Prüfung gegen die Plattform-Schemas aus spec/ (JSON Schema 2020-12): Steckbrief, Ereignisse, Claims (#16) | Apache-2.0   | ❔ offen   |
| [Opis String](https://github.com/opis/string)             | Abhängigkeit von opis/json-schema                                                                         | Apache-2.0   | ❔ offen   |
| [Opis URI](https://github.com/opis/uri)                   | Abhängigkeit von opis/json-schema                                                                         | Apache-2.0   | ❔ offen   |

### Von Plugins bzw. Modulen bei Bedarf installiert

| Komponente                                                                    | Verwendung                                                                                                                                                                                                                                                                            | Lizenz           | Vermarkten |
| ----------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------- | ---------- |
| [WebAuthn Framework (webauthn-lib)](https://github.com/web-auth/webauthn-lib) | Passkeys zur Anmeldung und als zweiter Faktor (Auth\Passkeys, #351); optional, nur in Modulen mit Passkeys installiert (composer suggest), mit rund 17 weiteren Paketen (Symfony Serializer, CBOR, COSE, PKI); ohne Netzwerkzugriff (PK8)                                             | MIT              | ❔ offen   |
| [Anthropic PHP SDK](https://github.com/anthropics/anthropic-sdk-php)          | KI-Aufrufe mit Claude (Ai\ModelCall, #576); optional, nur in Modulen mit Claude installiert (composer suggest), ab 1.25, mit 4 weiteren Paketen (OpenTelemetry API und Context, HTTP Discovery, Standard Webhooks); ruft nur api.anthropic.com auf, und nur wenn das Modul es auslöst | Apache-2.0       | ❔ offen   |
| [Laravel MCP](https://github.com/laravel/mcp)                                 | MCP-Server für KI-Assistenten (Mcp\ReadTool, #651); optional, nur in Modulen mit MCP-Server installiert (composer suggest), ab 1.2; ruft von sich aus keine fremden Adressen auf                                                                                                      | MIT              | ❔ offen   |
| [Poppler (pdftotext)](https://poppler.freedesktop.org/)                       | Text aus PDF lesen (Pdf\PdfText, #650); optional, eigenes Programm auf dem Server (Systempaket poppler-utils), wird nicht mitgeliefert und nur als Befehl aufgerufen                                                                                                                  | GPL-2.0-or-later | ❔ offen   |
| [Scalar](https://github.com/scalar/scalar)                                    | Darstellung der API-Beschreibung (API D4, #606); vom Modul mit ausgeliefert, sicher eingestellt durch resources/js/api-console.js                                                                                                                                                     | MIT              | ❔ offen   |
| [Swagger UI](https://github.com/swagger-api/swagger-ui)                       | Zweite Darstellung der API-Beschreibung (#606); vom Modul mit ausgeliefert, sicher eingestellt durch resources/js/api-console.js                                                                                                                                                      | Apache-2.0       | ❔ offen   |

### Bau, Tests und Entwicklung (nicht ausgeliefert)

| Komponente                                                             | Verwendung                                                                                                        | Lizenz       | Vermarkten |
| ---------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- | ------------ | ---------- |
| [Orchestra Testbench](https://github.com/orchestral/testbench)         | Tests des Pakets in einer Laravel-Umgebung                                                                        | MIT          | ❔ offen   |
| [PHPUnit](https://github.com/sebastianbergmann/phpunit)                | Tests                                                                                                             | BSD-3-Clause | ❔ offen   |
| [Laravel Pint](https://github.com/laravel/pint)                        | Formatierung                                                                                                      | MIT          | ❔ offen   |
| [PHPStan](https://github.com/phpstan/phpstan)                          | Statische Analyse Stufe 8 in ci:check (KONZEPT-QUALITAET QZ3, #61)                                                | MIT          | ❔ offen   |
| [Larastan](https://github.com/larastan/larastan)                       | Erweiterung von PHPStan für Laravel (Eloquent, Fassaden)                                                          | MIT          | ❔ offen   |
| [pcov (PHP-Erweiterung)](https://github.com/krakjoe/pcov)              | Messung der Testabdeckung im Workflow tests                                                                       | PHP-3.01     | ❔ offen   |
| [setup-php (GitHub Action)](https://github.com/shivammathur/setup-php) | PHP 8.4 im Workflow tests                                                                                         | MIT          | ❔ offen   |
| [PostgreSQL (Container-Image)](https://www.postgresql.org)             | Tests gegen PostgreSQL im Workflow tests                                                                          | PostgreSQL   | ❔ offen   |
| [Spectral CLI](https://github.com/stoplightio/spectral)                | Linter für OpenAPI mit dem Regelsatz eduksx (in der CI der Module und von Core)                                   | Apache-2.0   | ❔ offen   |
| [PHPat](https://github.com/carlosas/phpat)                             | Architekturregeln als PHPStan-Erweiterung (#99)                                                                   | MIT          | ❔ offen   |
| [Infection](https://github.com/infection/infection)                    | Mutationstests im Nachtlauf und im PR, nur CI über setup-php (#99)                                                | BSD-3-Clause | ❔ offen   |
| [Mailpit](https://github.com/axllent/mailpit)                          | SMTP-Testserver in compose.test.yaml (Docker-Image, #99)                                                          | MIT          | ❔ offen   |
| [PgBouncer](https://github.com/pgbouncer/pgbouncer)                    | Verbindungspool für den Test der Trennung in PostgreSQL, compose.test.yaml (Docker-Image edoburu/pgbouncer, #566) | ISC          | ❔ offen   |
| [WireMock](https://github.com/wiremock/wiremock)                       | Attrappe für Microsoft Graph und Gmail-API in compose.test.yaml (Docker-Image, #99)                               | Apache-2.0   | ❔ offen   |

### Vorlagen, Formatbeschreibungen und Texte

| Komponente                                                                                               | Verwendung                                                                                        | Lizenz                  | Vermarkten |
| -------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- | ----------------------- | ---------- |
| [Plattform-Schemas spec/v1 (EduKSX-Architektur)](https://github.com/MarkusKeller8200/EduKSX-Architektur) | Unverändert ausgeliefert unter resources/spec/ (Core C11), Herkunft in resources/spec/SOURCE.json | GPL-3.0-or-later OR MIT | ❔ offen   |

**Noch zu klären (Vermarkten):** Laravel Framework, PHP-JWT, Opis JSON Schema, Opis String, Opis URI, WebAuthn Framework (webauthn-lib), Anthropic PHP SDK, Laravel MCP, Poppler (pdftotext), Scalar, Swagger UI, Orchestra Testbench, PHPUnit, Laravel Pint, PHPStan, Larastan, pcov (PHP-Erweiterung), setup-php (GitHub Action), PostgreSQL (Container-Image), Spectral CLI, PHPat, Infection, Mailpit, PgBouncer, WireMock, Plattform-Schemas spec/v1 (EduKSX-Architektur)

<!-- /third-party:liste -->
