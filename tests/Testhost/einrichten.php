<?php

/**
 * Testhost einrichten (#108): Tabellen anlegen, Antworten der WireMock-Attrappe für Microsoft Graph und Gmail-API
 * hinterlegen, beim ersten Start drei Beispiel-Verbindungen anlegen (Mailpit als Standard, Microsoft und Google als
 * Attrappe, inaktiv). Wird vom Dienst «testhost» vor dem Start aufgerufen und darf wiederholt laufen.
 * Nur erfundene Daten; alle Zugangsdaten sind Testwerte.
 */

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$app = require __DIR__.'/app.php';
$app->make(Kernel::class)->bootstrap();
$root = dirname(__DIR__, 2);
$env = static function (string $name, string $default): string {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
};

@mkdir($root.'/build/testhost/cache', 0777, true);
if (DB::getDefaultConnection() === 'pgsql') {
    DB::statement('CREATE SCHEMA IF NOT EXISTS testhost');   // getrennt von den Tests (Schema public)
} elseif (! is_file($root.'/build/testhost/testhost.sqlite')) {
    touch($root.'/build/testhost/testhost.sqlite');
}

Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => [
    $root.'/database/migrations/history',
    $root.'/database/migrations/mail',
    $root.'/database/migrations/mail-connections',
]]);
echo trim(Artisan::output()).PHP_EOL;

// Attrappe: Token und Versand für Microsoft und Google immer erfolgreich (die Suite «integration» setzt WireMock
// zurück; dann den Testhost neu starten: testplattform.sh ui)
$wiremock = $env('EDUKSX_TEST_WIREMOCK', 'http://127.0.0.1:8080');
$token = ['status' => 200, 'jsonBody' => ['access_token' => 'testhost-token', 'expires_in' => 3600, 'token_type' => 'Bearer']];
$stubs = [
    [['method' => 'POST', 'urlPathPattern' => '/ms-login/[^/]+/oauth2/v2.0/token'], $token],
    [['method' => 'POST', 'urlPathPattern' => '/graph/v1.0/users/[^/]+/sendMail'], ['status' => 202]],
    [['method' => 'POST', 'urlPath' => '/google/token'], $token],
    [['method' => 'POST', 'urlPath' => '/gmail/gmail/v1/users/me/messages/send'], ['status' => 200, 'jsonBody' => ['id' => 'testhost-1', 'labelIds' => ['SENT']]]],
];
try {
    $admin = Http::baseUrl($wiremock.'/__admin')->acceptJson()->timeout(5);
    $admin->post('/mappings/remove-by-metadata', ['matchesJsonPath' => ['expression' => '$.quelle', 'equalTo' => 'testhost']]);
    foreach ($stubs as [$request, $response]) {
        $admin->post('/mappings', ['request' => $request, 'response' => $response, 'priority' => 10, 'metadata' => ['quelle' => 'testhost']])->throw();
    }
    echo 'WireMock: Antworten für Microsoft und Google hinterlegt'.PHP_EOL;
} catch (Throwable $e) {
    echo "WireMock nicht erreichbar ({$wiremock}): Microsoft und Google lassen sich nicht testen".PHP_EOL;
}

// Schlüssel eines erfundenen Google-Dienstkontos (zum Einfügen in der Test-UI)
$dienstkonto = $root.'/build/testhost/dienstkonto-test.json';
if (! is_file($dienstkonto)) {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key !== false && openssl_pkey_export($key, $pem)) {
        file_put_contents($dienstkonto, json_encode(['type' => 'service_account', 'client_email' => 'versand@testhost.iam.gserviceaccount.com', 'private_key' => $pem], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

if (MailConnection::query()->count() === 0) {
    MailConnections::create([
        'name' => 'Mailpit (Testplattform)', 'provider' => 'smtp', 'host' => $env('EDUKSX_TEST_SMTP_HOST', '127.0.0.1'),
        'port' => (int) $env('EDUKSX_TEST_SMTP_PORT', '1025'), 'encryption' => 'starttls', 'username' => 'eduksx',
        'password' => 'test-passwort', 'from_address' => 'noreply@schule.example', 'from_name' => 'Schule Beispiel',
        'reply_to' => 'sekretariat@schule.example', 'signature' => "Freundliche Grüsse\nSekretariat Schule Beispiel",
    ]);
    $microsoft = MailConnections::create([
        'name' => 'Microsoft 365 (Attrappe)', 'provider' => 'microsoft', 'tenant_id' => 'schule.example',
        'client_id' => '11111111-2222-4333-8444-555555555555', 'client_secret' => 'test-secret',
        'from_address' => 'verwaltung@schule.example',
    ]);
    MailConnections::setActive($microsoft->id, false);
    if (is_file($dienstkonto)) {
        $google = MailConnections::create([
            'name' => 'Google Workspace (Attrappe)', 'provider' => 'google', 'service_account' => (string) file_get_contents($dienstkonto),
            'from_address' => 'info@schule.example',
        ]);
        MailConnections::setActive($google->id, false);
    }
    echo 'Beispiel-Verbindungen angelegt'.PHP_EOL;
}
echo 'Testhost eingerichtet'.PHP_EOL;
