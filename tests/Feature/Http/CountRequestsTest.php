<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Http\Middleware\CountRequests;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Http\Request;

/** Art der Anfrage für die Messwerte (Qualität § 5, Core #161). */
final class CountRequestsTest extends TestCase
{
    public function test_class_follows_method_and_token(): void
    {
        $this->assertSame('read_public', CountRequests::classify(Request::create('/demo', 'GET')));
        $this->assertSame('read_public', CountRequests::classify(Request::create('/demo', 'HEAD')));
        $this->assertSame('write', CountRequests::classify(Request::create('/demo', 'POST')));
        $this->assertSame('write', CountRequests::classify(Request::create('/demo', 'DELETE')));
        $withToken = Request::create('/demo', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ein-dienst-token']);
        $this->assertSame('read', CountRequests::classify($withToken));
    }
}
