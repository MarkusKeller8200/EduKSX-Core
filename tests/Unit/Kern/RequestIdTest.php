<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use EduKSX\Core\RequestId;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/** request_id als gemeinsamer Grundbaustein (API-Standard C7, #123). */
final class RequestIdTest extends TestCase
{
    public function test_eingehende_id_mit_sicherem_format_wird_uebernommen(): void
    {
        $request = Request::create('/api/v1/x', 'GET', server: ['HTTP_X_REQUEST_ID' => 'req-4711-abc']);

        $this->assertSame('req-4711-abc', RequestId::forRequest($request));
        $this->assertSame('req-4711-abc', RequestId::forRequest($request), 'Zweiter Aufruf liefert dieselbe ID.');
    }

    public function test_unsichere_id_wird_durch_ulid_ersetzt(): void
    {
        $request = Request::create('/api/v1/x', 'GET', server: ['HTTP_X_REQUEST_ID' => '<script>']);

        $this->assertMatchesRegularExpression('/^[0-9A-Z]{26}$/', RequestId::forRequest($request));
    }

    public function test_current_nur_bei_gesetzter_anfrage(): void
    {
        $this->assertNull(RequestId::current(), 'Ohne Middleware (z. B. Befehl) keine request_id.');

        $request = Request::create('/api/v1/x', 'GET', server: ['HTTP_X_REQUEST_ID' => 'req-12345678']);
        RequestId::forRequest($request);
        $this->app->instance('request', $request);

        $this->assertSame('req-12345678', RequestId::current());
    }

    public function test_from_context(): void
    {
        $this->assertNull(RequestId::fromContext());

        Context::add(RequestId::CONTEXT_KEY, 'req-87654321');
        $this->assertSame('req-87654321', RequestId::fromContext());
    }
}
