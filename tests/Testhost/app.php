<?php

/**
 * Testhost für die Test-UI in EduKSX-UI (#108): eine kleine Laravel-Anwendung (Orchestra Testbench) mit Core und
 * Testwerten. Nur für die Testplattform (compose.test.yaml, Profil «ui»), nie auf einem Server: Endpunkte ohne
 * Anmeldung, fester Testschlüssel, Zugangsdaten sind Testwerte. Adressen über die Umgebung wie die Suite
 * «integration» (EDUKSX_TEST_*, DB_*); ohne DB_CONNECTION=pgsql eine SQLite-Datei unter build/testhost/.
 */

use EduKSX\Core\CoreServiceProvider;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\System\SystemOverview;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\StreamHandler;
use Orchestra\Testbench\Foundation\Application as Testbench;

$root = dirname(__DIR__, 2);
require_once $root.'/vendor/autoload.php';

$env = static function (string $name, string $default): string {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
};

$app = Testbench::create(
    basePath: null,
    // Werte erst vor dem Start der Provider setzen: dann ist die Konfiguration geladen und die Vorgaben von Core
    // (mergeConfigFrom) sind schon eingetragen
    resolvingCallback: static fn (Application $app) => $app->useLangPath(__DIR__.'/lang')->booting(static function (Application $app) use ($root, $env): void {
        $config = $app['config'];
        $config->set('app.locale', 'de');
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));   // nur Testwert
        $config->set('app.name', 'EduKSX-Core Testhost');
        $config->set('app.debug', false);
        $config->set('eduksx.module', 'demo');
        $config->set('cache.default', 'file');
        $config->set('cache.stores.file', ['driver' => 'file', 'path' => $root.'/build/testhost/cache']);
        $config->set('logging.default', 'stderr');
        $config->set('logging.channels.stderr', ['driver' => 'monolog', 'handler' => StreamHandler::class, 'with' => ['stream' => 'php://stderr']]);

        if ($env('DB_CONNECTION', 'sqlite') === 'pgsql') {
            $config->set('database.default', 'pgsql');
            $config->set('database.connections.pgsql', [
                'driver' => 'pgsql', 'host' => $env('DB_HOST', '127.0.0.1'), 'port' => $env('DB_PORT', '5432'),
                'database' => $env('DB_DATABASE', 'core_test'), 'username' => $env('DB_USERNAME', 'core'),
                'password' => $env('DB_PASSWORD', 'core'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'testhost',
            ]);
        } else {
            $config->set('database.default', 'sqlite');
            $config->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => $root.'/build/testhost/testhost.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]);
        }

        // E-Mail-Versand (#85): Endpunkte ohne Anmeldung (nur hier!), SMTP über Mailpit, Graph und Gmail über WireMock
        $wiremock = $env('EDUKSX_TEST_WIREMOCK', 'http://127.0.0.1:8080');
        $config->set('eduksx.mail.routes', true);
        $config->set('eduksx.mail.path', 'admin/mail-connections');
        $config->set('eduksx.mail.middleware', ['api']);
        $config->set('eduksx.mail.smtp_ca_file', $env('EDUKSX_TEST_TLS_CA', $root.'/build/test-tls/ca.crt'));
        // Mailpit läuft lokal: interne Adresse und Testports erlauben (#117)
        $config->set('eduksx.mail.smtp_private_hosts', true);
        $config->set('eduksx.mail.smtp_ports', [25, 465, 587, 2525, (int) $env('EDUKSX_TEST_SMTP_PORT', '1025'), (int) $env('EDUKSX_TEST_SMTPS_PORT', '1465')]);
        $config->set('eduksx.mail.endpoints', [
            'microsoft_login' => $wiremock.'/ms-login',
            'microsoft_graph' => $wiremock.'/graph',
            'google_token' => $wiremock.'/google/token',
            'gmail' => $wiremock.'/gmail',
        ]);
        $config->set('mail.default', 'log');
        $config->set('mail.from', ['address' => 'testhost@schule.example', 'name' => 'EduKSX-Core Testhost']);
    }),
    options: ['extra' => ['providers' => [CoreServiceProvider::class], 'dont-discover' => ['*']]],
);
// Systemzustand (#644): dieselben Daten wie die gemeinsame Seite, nie SystemOverview::toArray() mit Werten der Umgebung. Adressen für
// Konten, Rechte, Einstellungen und Protokolle gibt es hier bewusst nicht: Sie gehören hinter eine Anmeldung (docs/TESTEN.md).
$app->booted(static function (): void {
    Route::middleware('api')->get('admin/system-overview', static fn (): JsonResponse => new JsonResponse(SystemOverview::page(), headers: ['Cache-Control' => 'no-store']));
});
Problem::register(new Exceptions($app->make(ExceptionHandler::class)));   // Fehler als problem+json wie im Modul

return $app;
