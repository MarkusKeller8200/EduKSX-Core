<?php

namespace EduKSX\Core\Testing;

use Closure;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\AbilityMatrix;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\ProtectedValues;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\Admin\Sitemap;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Data\Masking;
use EduKSX\Core\Data\ZhLevel;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\Module;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * Konformitätstest der EduKSX-Plattform (DB-Standard E5, API-Standard D8) für die CI jedes Moduls.
 *
 * Im Modul (tests/Feature/ConformanceTest.php):
 *
 *     final class ConformanceTest extends TestCase
 *     {
 *         use RefreshDatabase, \EduKSX\Core\Testing\AssertsConformance;
 *
 *         public function test_database(): void { $this->assertDatabaseConforms(); }
 *         public function test_api_basics(): void { $this->assertApiBasicsConform(); }
 *         public function test_openapi(): void { $this->assertOpenApiConforms(base_path('openapi/glossary-v1.json')); }
 *         public function test_platform(): void { $this->assertPlatformEndpointsConform(); }
 *         public function test_required_columns(): void { $this->assertRequiredColumnsConform(); }
 *         public function test_descriptions(): void { $this->assertDescriptionsComplete(); }
 *         public function test_data_classes(): void { $this->assertDataClassesComplete(); }
 *         public function test_personal_data(): void { $this->assertPersonalDataComplete(); }
 *         public function test_logging(): void { $this->assertLoggingMasksPersonalData(); }
 *         public function test_access_manifest(): void { $this->assertAccessManifestConforms(); }
 *         public function test_no_store(): void { $this->actingAs($this->person()); $this->assertAuthenticatedPagesNotStored(['/']); }
 *         public function test_admin_pages(): void { $this->assertAdminPagesConform(); }
 *         public function test_sitemap(): void { $this->assertSitemapComplete(['/export' => 'Download']); }
 *     }
 *
 * Core 0.1 prüft: Namen, STRICT (SQLite), Index auf Fremdschlüsseln; Fehlerformat, Request-ID,
 * Sicherheitskopfzeilen; Modulschlüssel und Abgleich Routen ↔ OpenAPI. Core 0.2: Steckbrief und /health gegen
 * spec/v1 (S5), Datenklasse für jede Spalte (DB B2). Core 0.6: Pflichtspalten je Tabellenart (DB A3a),
 * deutsche Beschreibungen (DB A8), Stufe Kanton ZH im Steckbrief.
 *
 * @api
 */
trait AssertsConformance
{
    /** Tabellen von Laravel selbst, die nicht dem Modul gehören. */
    protected function conformanceFrameworkTables(): array
    {
        return DataClasses::FRAMEWORK;
    }

    /**
     * DB-Standard A1, A4, E5: Tabellen- und Spaltennamen snake_case (ASCII), SQLite-Tabellen STRICT, jeder
     * Fremdschlüssel mit Index.
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertDatabaseConforms(array $ignoreTables = []): void
    {
        $ignore = array_merge($this->conformanceFrameworkTables(), $ignoreTables);
        $driver = DB::getDriverName();
        $problems = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, $ignore, true) || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            if (preg_match('/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/', $name) !== 1) {
                $problems[] = "Tabelle «{$name}»: Name nicht in snake_case (A1).";
            }
            foreach (Schema::getColumnListing($name) as $column) {
                if (preg_match('/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/', $column) !== 1) {
                    $problems[] = "Spalte «{$name}.{$column}»: Name nicht in snake_case (A1).";
                }
            }
            if ($driver === 'sqlite') {
                $sql = (string) DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$name]);
                if (preg_match('/\)\s*strict\s*$/i', $sql) !== 1) {
                    $problems[] = "Tabelle «{$name}»: nicht STRICT (A4, StrictSchema::harden).";
                }
            }
            $indexes = Schema::getIndexes($name);
            foreach (Schema::getForeignKeys($name) as $foreign) {
                $columns = implode(',', $foreign['columns']);
                if (! $this->conformanceForeignKeyIndexed($foreign['columns'], $indexes)) {
                    $problems[] = "Tabelle «{$name}»: Fremdschlüssel ({$columns}) ohne Index (E5).";
                }
            }
        }

        $this->assertSame([], $problems, "DB-Konformität:\n- ".implode("\n- ", $problems));
    }

    /**
     * DB-Standard A3a (DB-E14): Pflichtspalten je Tabellenart (TableKinds::define). Gilt erst, wenn das Modul den
     * DB-Standard ab 1.4 übernommen hat (E5; eduksx.manifest.standards.db, ohne Angabe 1.2.1), sonst
     * übersprungen. Tabellen von Core (TableKinds::CORE) sind ausgenommen.
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertRequiredColumnsConform(array $ignoreTables = []): void
    {
        $standard = Module::standard('db');
        if (! TableKinds::appliesTo($standard)) {
            $this->markTestSkipped("Modul arbeitet nach DB-Standard {$standard}; Pflichtspalten (A3a) gelten ab ".TableKinds::SINCE.'.');
        }
        $ignore = array_merge($this->conformanceFrameworkTables(), TableKinds::CORE, $ignoreTables);
        $problems = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, $ignore, true) || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            array_push($problems, ...TableKinds::problems($name));
        }

        $this->assertSame([], $problems, "Pflichtspalten (A3a):\n- ".implode("\n- ", $problems));
    }

    /**
     * DB-Standard B1 Regel 4 (DB-E5, #566): Jede Tabelle «Organisation» hat Richtlinie, ENABLE und FORCE ({@see RowSecurity}).
     * Pflicht für zentrale Dienste ab «vertraulich»; isolierte Instanzen rufen die Prüfung nicht auf. Nur mit PostgreSQL, sonst
     * übersprungen. Tabellen des Core nach {@see RowSecurity::CORE_EXEMPT} sind ausgenommen.
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertRowSecurityConforms(array $ignoreTables = []): void
    {
        if (! RowSecurity::supported()) {
            $this->markTestSkipped('Row-Level Security gibt es nur mit PostgreSQL.');
        }
        $problems = [];
        foreach (Schema::getTables() as $table) {
            if (TableKinds::of($table['name']) === TableKind::Organization && ! in_array($table['name'], [...RowSecurity::CORE_EXEMPT, ...$ignoreTables], true)) {
                array_push($problems, ...RowSecurity::problems($table['name']));
            }
        }
        // Kinder, Partitionen und Tabellen ohne Art: Hilfstabellen und Protokolle nennt nur `eduksx:trennung-pruefen`
        foreach (array_diff(RowSecurity::open(), $this->conformanceFrameworkTables(), TableKinds::CORE, $ignoreTables) as $table) {
            if (in_array(TableKinds::of($table), [null, TableKind::Link, TableKind::Translation], true)) {
                $problems[] = "Tabelle «{$table}» hat organization_id, aber keine Richtlinie.";
            }
        }

        $this->assertSame([], $problems, "Trennung der Organisationen (B1):\n- ".implode("\n- ", $problems));
    }

    /**
     * DB-Standard A8 (DB-E13): deutsche Beschreibung je Tabelle (Kurzbeschreibung, Geltungsbereich, Herkunft bzw.
     * Verwendung), je Spalte (Begriff, Herkunft bzw. Verwendung bei Spalte oder Tabelle) und Label je festgelegtem
     * Wert (Descriptions::define). Gilt ab DB-Standard 1.3 des Moduls (E5), sonst übersprungen.
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertDescriptionsComplete(array $ignoreTables = []): void
    {
        $standard = Module::standard('db');
        if (version_compare($standard, Descriptions::SINCE, '<')) {
            $this->markTestSkipped("Modul arbeitet nach DB-Standard {$standard}; deutsche Beschreibungen (A8) gelten ab ".Descriptions::SINCE.'.');
        }
        $ignore = array_merge($this->conformanceFrameworkTables(), $ignoreTables);
        $problems = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, $ignore, true) || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            array_push($problems, ...Descriptions::problems($name, Schema::getColumnListing($name)));
        }

        $this->assertSame([], $problems, "Deutsche Beschreibungen (A8):\n- ".implode("\n- ", $problems));
    }

    /**
     * API-Standard A6, C6, C7: unbekannter Endpunkt liefert problem+json mit den Pflichtfeldern, Request-ID und
     * Sicherheitskopfzeilen.
     */
    public function assertApiBasicsConform(string $unknownPath = '/api/v1/__eduksx_conformance__'): void
    {
        $response = $this->getJson($unknownPath);

        $response->assertStatus(404);
        $this->assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'), 'Fehler nicht als application/problem+json (A6).');
        foreach (['type', 'title', 'status', 'code', 'request_id'] as $field) {
            $this->assertNotNull($response->json($field), "Fehlerfeld «{$field}» fehlt (A6).");
        }
        $this->assertSame($response->json('request_id'), $response->headers->get('X-Request-Id'), 'X-Request-Id fehlt oder weicht ab (C7).');
        foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Content-Security-Policy', 'Referrer-Policy'] as $header) {
            $this->assertTrue($response->headers->has($header), "Sicherheitskopfzeile «{$header}» fehlt (C6).");
        }
    }

    /**
     * Angemeldete Seiten bewahrt der Browser nicht auf (#656). Das Modul meldet vorher eine Person an (`actingAs()`) und nennt
     * einige ihrer Seiten; jede muss gelingen, denn eine Umleitung auf die Anmeldung belegt nichts.
     *
     * @param  list<string>  $paths  z. B. ['/', '/profil']
     */
    public function assertAuthenticatedPagesNotStored(array $paths): void
    {
        $this->assertNotSame([], $paths, 'Mindestens eine Seite angeben.');
        foreach ($paths as $path) {
            $response = $this->get($path);
            $this->assertTrue($response->isSuccessful(), "Seite «{$path}» ist mit Anmeldung nicht erreichbar.");
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), "Seite «{$path}» darf der Browser aufbewahren: Cache-Control: no-store fehlt (#656).");
        }
    }

    /**
     * API-Standard D3: Modulschlüssel in info.x-eduksx-module, Version des Standards angegeben, jede Route unter
     * /api/v<n> steht in der Beschreibung und umgekehrt (Pfade relativ zur ersten servers-URL), operationId eindeutig.
     *
     * @param  list<string>  $ignoreRoutes  z. B. ['GET /api/v1/openapi.json']
     */
    public function assertOpenApiConforms(string $specPath, array $ignoreRoutes = []): void
    {
        $this->assertFileExists($specPath, 'OpenAPI-Beschreibung fehlt (D3, Vertrag zuerst).');
        /** @var array<string, mixed> $spec */
        $spec = json_decode((string) file_get_contents($specPath), true, flags: JSON_THROW_ON_ERROR);

        $this->assertMatchesRegularExpression('/^3\.1\./', (string) ($spec['openapi'] ?? ''), 'OpenAPI 3.1 erwartet (D3).');
        $this->assertSame(Module::key(), $spec['info']['x-eduksx-module'] ?? null, 'info.x-eduksx-module passt nicht zum Modulschlüssel (D3, G2).');
        $this->assertNotEmpty($spec['info']['x-eduksx-api-standard'] ?? null, 'info.x-eduksx-api-standard fehlt (D3).');

        // Präfix aus der ersten servers-URL (z. B. https://glossary.eduksx.ch/api + /v1/terms)
        $prefix = rtrim((string) parse_url((string) ($spec['servers'][0]['url'] ?? ''), PHP_URL_PATH), '/');

        $documented = [];
        $operationIds = [];
        foreach ((array) ($spec['paths'] ?? []) as $path => $operations) {
            $path = $prefix.'/'.ltrim((string) $path, '/');
            foreach ((array) $operations as $method => $operation) {
                if (! in_array($method, ['get', 'put', 'post', 'patch', 'delete'], true)) {
                    continue;
                }
                $documented[] = strtoupper($method).' '.$this->normalizeApiPath((string) $path);
                $operationIds[] = (string) ($operation['operationId'] ?? '');
            }
        }

        $routes = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $uri = '/'.ltrim($route->uri(), '/');
            // Routen von Core selbst (eduksx.*, z. B. Empfang S4) beschreibt spec/, nicht die OpenAPI des Moduls
            if (preg_match('#^/api/v[0-9]+(/|$)#', $uri) !== 1 || str_starts_with((string) $route->getName(), 'eduksx.')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $key = $method.' '.$this->normalizeApiPath($uri);
                if (! in_array($key, $ignoreRoutes, true)) {
                    $routes[] = $key;
                }
            }
        }

        $missingInSpec = array_values(array_diff(array_unique($routes), $documented));
        $missingInCode = array_values(array_diff($documented, $routes, $ignoreRoutes));
        sort($missingInSpec);
        sort($missingInCode);
        $this->assertSame([], $missingInSpec, "Routen ohne Beschreibung (D3):\n- ".implode("\n- ", $missingInSpec));
        $this->assertSame([], $missingInCode, "Beschriebene Operationen ohne Route (D3):\n- ".implode("\n- ", $missingInCode));
        $this->assertNotContains('', $operationIds, 'operationId fehlt (D3).');
        $this->assertSame(count($operationIds), count(array_unique($operationIds)), 'operationId nicht eindeutig (D3).');
    }

    /**
     * Ein Fremdschlüssel gilt als indiziert, wenn ein Index mit seinen Spalten beginnt oder ein eindeutiger Index
     * (auch der Primärschlüssel) aus seinen ersten Spalten besteht – z. B. (id, published_revision_id) über den
     * Primärschlüssel id.
     *
     * @param  list<string>  $columns
     * @param  list<array{columns: list<string>, unique: bool, primary: bool}>  $indexes
     */
    private function conformanceForeignKeyIndexed(array $columns, array $indexes): bool
    {
        foreach ($indexes as $index) {
            $cols = $index['columns'];
            if (array_slice($cols, 0, count($columns)) === $columns) {
                return true;
            }
            if (($index['unique'] || $index['primary']) && array_slice($columns, 0, count($cols)) === $cols) {
                return true;
            }
        }

        return false;
    }

    /** Pfadparameter vereinheitlichen: /terms/{term} und /terms/{term_id} gelten als gleich. */
    private function normalizeApiPath(string $path): string
    {
        return (string) preg_replace('/\{[^}]+\}/', '{}', rtrim($path, '/'));
    }

    /**
     * Plattform S5: Steckbrief und /health antworten und entsprechen den Schemas aus spec/v1 (Core #13, #16).
     */
    public function assertPlatformEndpointsConform(): void
    {
        $manifest = $this->get('/.well-known/eduksx-module.json');
        $manifest->assertOk();
        $this->assertSame([], Schemas::errors('module-manifest', json_decode((string) $manifest->getContent())),
            'Steckbrief entspricht nicht spec/v1/module-manifest.schema.json (config/eduksx.php, Abschnitt manifest).');
        $this->assertSame(Module::key(), $manifest->json('module'));

        $health = $this->get('/health');
        $this->assertContains($health->getStatusCode(), [200, 503]);
        $this->assertSame([], Schemas::errors('health', json_decode((string) $health->getContent())),
            '/health entspricht nicht spec/v1/health.schema.json.');
    }

    /**
     * KONZEPT-PROTOKOLLIERUNG §6: Der Standardkanal des Moduls maskiert Personendaten (tap UseEduksxFormat).
     * Schreibt Beispiel-Personendaten in den Kanal und prüft die Ausgabe; auch eine Ausnahme mit einem Namen im Text (#649).
     */
    public function assertLoggingMasksPersonalData(?string $channel = null): void
    {
        $file = tempnam(sys_get_temp_dir(), 'eduksx-log-');
        $this->assertIsString($file);
        $name = 'eduksx_conformance';
        $base = (array) config('logging.channels.'.($channel ?? config('logging.default')), []);
        config(['logging.channels.'.$name => ['driver' => 'single', 'path' => $file, 'level' => 'debug', 'tap' => $base['tap'] ?? []]]);
        try {
            Log::channel($name)->info('Konformität anna.muster@example.org 079 123 45 67', [
                'email' => 'anna.muster@example.org', 'name' => 'Anna Muster', 'note' => 'IBAN CH93 0076 2011 6238 5295 7',
            ]);
            $exception = new RuntimeException('Duplicate entry: Nora Beispielname', 0, new RuntimeException('values (Beispielname)'));
            Log::channel($name)->error($exception->getMessage(), ['exception' => $exception]);   // wie Laravel eine Ausnahme meldet
            $output = (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
        foreach (['anna.muster@example.org', 'Anna Muster', '079 123 45 67', 'CH93 0076 2011 6238 5295 7'] as $value) {
            $this->assertStringNotContainsString($value, $output,
                "Protokoll enthält Personendaten ({$value}) – tap EduKSX\\Core\\Logging\\UseEduksxFormat im Kanal fehlt (KONZEPT-PROTOKOLLIERUNG §6).");
        }
        $this->assertStringContainsString(Masking::MASK, $output);
        $this->assertStringNotContainsString('Beispielname', $output, 'Protokoll enthält den Text einer Ausnahme (KONZEPT-PROTOKOLLIERUNG §6): tap EduKSX\\Core\\Logging\\UseEduksxFormat im Kanal prüfen.');
        $this->assertStringContainsString('RuntimeException', $output, 'Art der Ausnahme fehlt im Protokoll.');
    }

    /**
     * DB-Standard B13 EB7 und EB8 (DB-E30, #338, #346): Reihenfolge der Prüfung bei eingeschränkter Bearbeitung. Das
     * Modul gibt Schreibversuche auf denselben Datensatz; jeder setzt oder entfernt die Einschränkung nach dem
     * Argument und liefert die Antwort.
     *
     * - Ohne Lese- und ohne Schreibrecht ist die Antwort mit und ohne Einschränkung dieselbe: Status, Inhalt ohne
     *   `request_id` und alle Kopfzeilen (u. a. `ETag`, `Location`) ausser jenen aus
     *   {@see processingRestrictionVolatileHeaders()}; nie `processing_restricted`.
     * - Mit Leserecht und ungültigen Angaben antwortet ein eingeschränkter Datensatz mit `403 processing_restricted`,
     *   vor Validierung, `If-Match` und Eindeutigkeit, ohne `ETag` und `Location`.
     * - Nur mit Schreibrecht, ohne Leserecht (Import, Servicekonto; `$writeOnly`, gültige Angaben): eingeschränkt
     *   `403 processing_restricted` ohne `ETag` und `Location`, ohne Einschränkung nie dieser Code.
     * - Sammelaufruf (`$bulk`): je Element zählt das Leserecht. Der Aufruf enthält ein Element, das die Person nicht
     *   sehen darf, und eines, das sie sehen darf; das erste Argument schränkt das verborgene, das zweite das sichtbare
     *   Element ein. Das verborgene Element verändert die Antwort nie; das sichtbare meldet `processing_restricted`.
     *   Ohne Einschränkung muss der Aufruf gelingen. Scheitert er im Modul schon am verborgenen Element (alles oder
     *   nichts), bleibt `$bulk` weg; dann gilt der Fall «ohne Lese- und Schreibrecht» für den ganzen Aufruf.
     *
     * Module ohne Schreibzugriff nur mit Schreibrecht bzw. ohne Sammelaufrufe lassen `$writeOnly` bzw. `$bulk` weg.
     * Nicht prüfbar sind das Zeitverhalten und dass wirklich nichts geschrieben wurde; das belegt das Modul selbst.
     *
     * @param  Closure(bool): TestResponse  $withoutRead
     * @param  Closure(bool): TestResponse  $withReadInvalid
     * @param  (Closure(bool): TestResponse)|null  $writeOnly
     * @param  (Closure(bool, bool): TestResponse)|null  $bulk
     */
    public function assertProcessingRestrictionOrderConforms(Closure $withoutRead, Closure $withReadInvalid, ?Closure $writeOnly = null, ?Closure $bulk = null): void
    {
        $plain = $withoutRead(false);
        $restricted = $withoutRead(true);
        $this->assertNotSame('processing_restricted', $restricted->json('code'), 'Ohne Leserecht nie processing_restricted (B13 EB7, DB-E30).');
        $this->assertProcessingRestrictionHidden($plain, $restricted, 'Ohne Leserecht');

        $refused = $withReadInvalid(true);
        $this->assertProcessingRestrictionRefused($refused, 'Mit Leserecht, vor der Validierung');
        $this->assertNotSame('processing_restricted', $withReadInvalid(false)->json('code'), 'Ohne Einschränkung nie processing_restricted.');

        if ($writeOnly !== null) {
            $this->assertProcessingRestrictionRefused($writeOnly(true), 'Nur mit Schreibrecht (Import, Servicekonto)');
            $this->assertNotSame('processing_restricted', $writeOnly(false)->json('code'), 'Nur mit Schreibrecht, ohne Einschränkung nie processing_restricted.');
        }

        if ($bulk !== null) {
            $free = $bulk(false, false);
            $this->assertStringNotContainsString('processing_restricted', (string) $free->getContent(), 'Sammelaufruf ohne Einschränkung nie processing_restricted.');
            $this->assertProcessingRestrictionHidden($free, $bulk(true, false), 'Sammelaufruf, Element ohne Leserecht');
            $this->assertLessThan(400, $free->getStatusCode(), 'Sammelaufruf: Ohne Einschränkung muss der Aufruf gelingen; das verborgene Element darf ihn nicht scheitern lassen.');
            $visible = $bulk(false, true);
            $this->assertStringContainsString('processing_restricted', (string) $visible->getContent(), 'Sammelaufruf: Das sichtbare, eingeschränkte Element meldet processing_restricted (B13 EB7).');
            $this->assertProcessingRestrictionHidden($visible, $bulk(true, true), 'Sammelaufruf, Element ohne Leserecht neben einem abgewiesenen Element');
        }
    }

    /**
     * Kopfzeilen (klein geschrieben), die zwischen zwei gleichen Aufrufen zu Recht abweichen und deshalb nicht
     * verglichen werden. Alle übrigen müssen mit und ohne Einschränkung gleich sein (B13 EB7). Ein Modul, dessen
     * Middleware weitere Kopfzeilen je Aufruf ändert, überschreibt die Methode in der Testklasse.
     *
     * @return list<string>
     */
    protected function processingRestrictionVolatileHeaders(): array
    {
        return ['date', 'x-request-id', 'set-cookie', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'ratelimit-remaining', 'ratelimit-reset', 'ratelimit'];
    }

    /** Zwei Antworten verraten die Einschränkung nicht: Status, Kopfzeilen und Inhalt (ohne `request_id`) sind gleich. */
    private function assertProcessingRestrictionHidden(TestResponse $plain, TestResponse $restricted, string $case): void
    {
        $this->assertSame($plain->getStatusCode(), $restricted->getStatusCode(), "{$case}: Der Status verrät die Einschränkung (B13 EB7).");
        $volatile = array_fill_keys($this->processingRestrictionVolatileHeaders(), true);
        $names = array_keys(array_diff_key($plain->headers->all() + $restricted->headers->all(), $volatile));
        sort($names);
        foreach ($names as $header) {
            // Einmalwert für Skripte (#530): je Antwort neu, der Rest der Kopfzeile wird verglichen
            $values = fn (TestResponse $r): array => preg_replace("/'nonce-[^']*'/", "'nonce-'", array_map(strval(...), $r->headers->all((string) $header)));
            $this->assertSame($values($plain), $values($restricted), "{$case}: Die Kopfzeile {$header} verrät die Einschränkung (B13 EB7).");
        }
        $strip = fn (mixed $body): mixed => is_array($body) ? array_diff_key($body, ['request_id' => true]) : $body;
        $this->assertSame($strip($plain->json()), $strip($restricted->json()), "{$case}: Die Antwort verrät die Einschränkung (B13 EB7).");
    }

    /**
     * Abgewiesener Schreibversuch: `403 processing_restricted`, nichts ausgeführt, also weder `ETag` noch `Location`;
     * die Antwort trägt nur die Felder des Fehlerformats (API A6), keine Geschäftsnummer und keinen Grund.
     */
    private function assertProcessingRestrictionRefused(TestResponse $refused, string $case): void
    {
        $this->assertSame(403, $refused->getStatusCode(), "{$case}: Ein eingeschränkter Datensatz antwortet mit 403 (B13 EB7).");
        $this->assertSame('processing_restricted', $refused->json('code'), "{$case}: erwartet processing_restricted (B13 EB3, EB7).");
        $extra = array_diff(array_keys((array) $refused->json()), ['type', 'title', 'status', 'detail', 'instance', 'code', 'request_id', 'errors']);
        $this->assertSame([], array_values($extra), "{$case}: Die Abweisung nennt nur Code und gesendete ID, keine weiteren Felder (B13 EB7).");
        foreach (['ETag', 'Location'] as $header) {
            $this->assertFalse($refused->headers->has($header), "{$case}: Die Abweisung trägt keine Kopfzeile {$header}; der Schreibzugriff wird nie ausgeführt (B13 EB7).");
        }
    }

    /**
     * KONZEPT-ROLLEN RO1–RO3: Standardrollen reader ⊆ editor ⊆ admin, Rechte nach Schema, keine «system»-Rechte in
     * Rollen, besonders schützenswerte Rechte nicht in reader/editor; die Matrix docs/ROLLEN-RECHTE.md ist aktuell.
     */
    public function assertRolesConform(?string $matrixPath = null): void
    {
        $problems = Abilities::problems();
        $this->assertSame([], $problems, "Rollen und Rechte:\n- ".implode("\n- ", $problems));
        $path = $matrixPath ?? base_path(AbilityMatrix::DEFAULT_PATH);
        $this->assertFileExists($path, 'Rollen-Rechte-Matrix fehlt: php artisan eduksx:rollen-rechte (KONZEPT-ROLLEN §8).');
        $this->assertSame(AbilityMatrix::markdown(), (string) file_get_contents($path), 'Rollen-Rechte-Matrix ist veraltet: php artisan eduksx:rollen-rechte');
    }

    /**
     * Core-KONZEPT-ROLLEN E21, Architektur RO18: Das Berechtigungsmanifest nach Schema 2 ist gültig. Dazu gehört, dass keine
     * Modulrolle Fachrechte mit Rechten der Technik oder der Rechteverwaltung mischt. Ersetzt {@see assertRolesConform()}.
     *
     * @param  array<array-key, mixed>|null  $manifest  ohne Angabe `eduksx.access`; vor dem Umschalten das vorbereitete Manifest
     */
    public function assertAccessManifestConforms(?array $manifest = null): void
    {
        $problems = AccessManifest::problems($manifest ?? (array) config('eduksx.access', []));
        $this->assertSame([], $problems, "Berechtigungsmanifest:\n- ".implode("\n- ", $problems));
    }

    /**
     * DB-Standard B2: Jede Spalte jeder Tabelle des Moduls hat eine Datenklasse (DataClasses::define).
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertDataClassesComplete(array $ignoreTables = []): void
    {
        $ignore = array_merge($this->conformanceFrameworkTables(), $ignoreTables);
        $missing = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (in_array($name, $ignore, true) || str_starts_with($name, 'sqlite_')) {
                continue;
            }
            foreach (Schema::getColumnListing($name) as $column) {
                if (! DataClasses::has($name, $column)) {
                    $missing[] = "{$name}.{$column}";
                }
            }
        }
        $this->assertSame([], $missing, 'Spalten ohne Datenklasse (DataClasses::define, DB-Standard B2): '.implode(', ', $missing));
    }

    /**
     * DB-Standard B8 (#658): Jede Tabelle mit Personenbezug steht in der Auskunft «alle Daten einer Person» oder ist begründet ausgenommen,
     * und jeder Abschnitt sagt zu jeder Spalte etwas ({@see PersonalData}).
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertPersonalDataComplete(array $ignoreTables = []): void
    {
        $problems = PersonalData::problems(array_values(array_diff(array_column(Schema::getTables(), 'name'), $ignoreTables)));
        $this->assertSame([], $problems, "Auskunft unvollständig (DB-Standard B8):\n- ".implode("\n- ", $problems));
    }

    /**
     * KONZEPT-DATENSCHUTZ-ZH §2 (DZ1), DB-Standard B2: `classification` im Steckbrief ist mindestens die höchste Stufe
     * Kanton Zürich der Spalten in den Tabellen des Moduls.
     *
     * @param  list<string>  $ignoreTables  weitere Tabellen ohne Prüfung (mit Eintrag im Ausnahmeregister)
     */
    public function assertClassificationConforms(array $ignoreTables = []): void
    {
        $ignore = array_merge($this->conformanceFrameworkTables(), $ignoreTables);
        $tables = [];
        foreach (Schema::getTables() as $table) {
            if (! in_array($table['name'], $ignore, true) && ! str_starts_with($table['name'], 'sqlite_')) {
                $tables[] = $table['name'];
            }
        }
        $required = DataClasses::highestLevel($tables);
        $declared = ZhLevel::fromClassification(config('eduksx.manifest.classification'));

        $this->assertNotNull($declared, "classification im Steckbrief fehlt (eduksx.manifest.classification); nach den Datenklassen mindestens «{$required->value}».");
        $this->assertGreaterThanOrEqual($required->rank(), $declared->rank(),
            "classification «{$declared->value}» ist tiefer als die höchste Stufe der Felder «{$required->value}» ({$required->label()}, KONZEPT-DATENSCHUTZ-ZH §2).");
    }

    /** Einstellungen der Servicekonten (#301): alte Scope-Namen, mitgespeicherte Aliase und eigene Modellklassen stimmen. */
    public function assertServiceAccountsConform(): void
    {
        $problems = ServiceAccounts::configurationProblems();
        $this->assertSame([], $problems, "Servicekonten:\n- ".implode("\n- ", $problems));
    }

    /** Geschützte Werte (#556): Rechte, Felder und Zwecke in `eduksx.protected_values` passen zum Manifest. */
    public function assertProtectedValuesConform(): void
    {
        $problems = ProtectedValues::configurationProblems();
        $this->assertSame([], $problems, "Geschützte Werte:\n- ".implode("\n- ", $problems));
    }

    /**
     * Architektur KONZEPT-ADMINSEITEN §4.4 (#600): Jede eingeschaltete gemeinsame Seite hat ein Recht aus dem Manifest, eine Route,
     * die Anmeldung und dieses Recht prüft, einen Menüeintrag mit demselben Recht und, mit eingeschalteter Sitemap, einen Platz
     * darin. Ohne eingeschaltete Seite ist nichts zu prüfen.
     */
    public function assertAdminPagesConform(): void
    {
        $problems = AdminPages::problems();
        $entries = [];
        foreach (Navigation::entries(request()) as $entry) {
            $entries[(string) ($entry['id'] ?? '')] = $entry;
        }
        foreach (AdminPages::enabled() as $page) {
            $route = RouteFacade::getRoutes()->getByName(AdminPages::routeName($page));
            if ($route === null) {
                $problems[] = "Seite «{$page}»: keine Route.";
            } else {
                $middleware = $route->gatherMiddleware();
                if (! in_array('eduksx.admin-page:'.$page, $middleware, true) || array_diff(AdminPages::middleware(), $middleware) !== []) {
                    $problems[] = "Seite «{$page}»: Die Route prüft Anmeldung oder Recht nicht.";
                }
                if (AdminPages::needsStepUp($page) && RouteFacade::getRoutes()->getByName('eduksx.step-up') === null) {
                    $problems[] = "Seite «{$page}» verlangt eine frische Bestätigung, aber die Route «eduksx.step-up» fehlt (eduksx.step_up.routes).";
                }
            }
            if (($entries['eduksx.'.$page]['ability'] ?? null) !== AdminPages::ability($page)) {
                $problems[] = "Seite «{$page}»: Der Menüeintrag fehlt oder nennt ein anderes Recht.";
            }
        }

        $this->assertSame([], $problems, "Administrationsseiten:\n- ".implode("\n- ", $problems));
    }

    /**
     * Architektur KONZEPT-MODULVORLAGE §4.5 S7 (#602): Jede GET-Route, die eine Seite zeigt, steht im Menü ({@see Navigation}) oder
     * als Seite ohne Menüpunkt in der {@see Sitemap}, oder sie hat hier eine Ausnahme mit Grund (Weiterleitung, Download, JSON).
     * Umgekehrt gehört zu jeder Adresse in der Sitemap eine Route. Geprüft werden Routen mit der Middleware-Gruppe `web`.
     *
     * @param  array<string, string>  $exceptions  Adresse wie in der Route → Grund; ein `*` am Ende gilt für alles darunter
     */
    public function assertSitemapComplete(array $exceptions = []): void
    {
        $known = [];
        $menus = [];
        foreach (Navigation::entries(request()) as $entry) {
            $menus[(string) ($entry['id'] ?? '')] = true;
            $href = $entry['href'] ?? null;
            if (is_string($href) && ! isset($entry['external']) && ($entry['planned'] ?? false) !== true) {
                $known[$this->conformancePagePath((string) parse_url($href, PHP_URL_PATH))] = $href;
            }
        }
        $problems = [];
        foreach (Sitemap::pages() as $page) {
            $known[$this->conformancePagePath($page['path'])] = $page['path'];
            if (! isset($menus[$page['menu']])) {
                $problems[] = "Seite «{$page['path']}»: Den Menüpunkt «{$page['menu']}» gibt es nicht.";
            }
        }
        $used = [];
        $routes = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $path = $this->conformancePagePath($route->uri());
            $routes[$path] = true;
            if (isset($known[$path]) || ! in_array('web', $route->gatherMiddleware(), true) || $this->conformanceCorePage((string) $route->getName())) {
                continue;
            }
            $exception = null;
            foreach ($exceptions as $pattern => $reason) {
                $prefix = $this->conformancePagePath(rtrim($pattern, '*'));
                if (trim($reason) !== '' && ($path === $prefix || (str_ends_with($pattern, '*') && str_starts_with($path, rtrim($prefix, '/').'/')))) {
                    $exception = $pattern;
                }
            }
            if ($exception === null) {
                $problems[] = 'Seite «/'.ltrim($route->uri(), '/').'» fehlt in der Sitemap (Navigation, Sitemap::page() oder Ausnahme mit Grund).';
            } else {
                $used[$exception] = true;
            }
        }
        foreach (array_diff_key($known, $routes) as $path) {
            $problems[] = "Adresse «{$path}» in der Sitemap hat keine Route.";
        }
        foreach (array_keys(array_diff_key($exceptions, $used)) as $pattern) {
            $problems[] = "Ausnahme «{$pattern}» trifft keine Route oder nennt keinen Grund.";
        }

        $this->assertSame([], $problems, "Sitemap (S7):\n- ".implode("\n- ", $problems));
    }

    /** Adressen mit verschieden benannten Platzhaltern gelten als gleich. */
    private function conformancePagePath(string $path): string
    {
        return '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '{}', trim($path, '/')), '/');
    }

    /**
     * Seiten des Core ausserhalb des Menüs: Schritte der Anmeldung und Unterseiten der Rechteverwaltung mit eigener Navigation.
     */
    private function conformanceCorePage(string $name): bool
    {
        return preg_match('/^eduksx\.(federation\.|step-up$|access\.|manifest$|health$|metrics$|robots$|sitemap$)/', $name) === 1;
    }
}
