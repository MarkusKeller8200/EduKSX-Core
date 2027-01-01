<?php

/**
 * Eingang des Testhosts (#108): `php -S 0.0.0.0:8000 -t tests/Testhost/public tests/Testhost/public/index.php`.
 * Startseite zeigt, was erreichbar ist; alles Weitere beantwortet Core.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

$app = require dirname(__DIR__).'/app.php';
$request = Request::capture();

if ($request->getPathInfo() === '/') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'testhost' => 'EduKSX-Core',
        'hinweis' => 'Nur für Tests (#108). Test-UI: EduKSX-UI, Bereich «Core».',
        'endpunkte' => ['mail' => '/admin/mail-connections', 'systemzustand' => '/admin/system-overview'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

    return;
}

$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
