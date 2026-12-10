<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** Endpunkte des E-Mail-Versands: keine Voreinstellung ohne Rechteprüfung, Ändern mit eigener Middleware (#117). */
final class MailRoutesTest extends TestCase
{
    private ?string $variant = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.mail.routes', true);
        if ($this->variant === 'getrennt') {
            $app['config']->set('eduksx.mail.middleware', ['web', 'auth', 'can:mail.view']);
            $app['config']->set('eduksx.mail.middleware_write', ['web', 'auth', 'can:mail.manage']);
        } elseif ($this->variant === 'gleich') {
            $app['config']->set('eduksx.mail.middleware', ['web', 'auth', 'can:mail.manage']);
        }
    }

    protected function setUp(): void
    {
        $this->variant = match ($this->name()) {
            'test_lesen_und_aendern_mit_eigener_middleware' => 'getrennt',
            'test_ohne_middleware_write_gilt_middleware' => 'gleich',
            default => null,
        };
        if ($this->variant === null) {
            try {
                parent::setUp();
                $this->fail('Ohne eduksx.mail.middleware darf Core keine Endpunkte anlegen.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('eduksx.mail.middleware', $e->getMessage());
            }

            return;
        }
        parent::setUp();
    }

    public function test_ohne_middleware_bricht_der_start_ab(): void
    {
        $this->addToAssertionCount(1);
    }

    public function test_lesen_und_aendern_mit_eigener_middleware(): void
    {
        $this->assertContains('can:mail.view', Route::getRoutes()->getByName('eduksx.mail.index')?->gatherMiddleware() ?? []);
        foreach (['store', 'update', 'destroy', 'default', 'active', 'test'] as $name) {
            $middleware = Route::getRoutes()->getByName('eduksx.mail.'.$name)?->gatherMiddleware() ?? [];
            $this->assertContains('can:mail.manage', $middleware, $name);
            $this->assertNotContains('can:mail.view', $middleware, $name);
        }
    }

    public function test_ohne_middleware_write_gilt_middleware(): void
    {
        $this->assertContains('can:mail.manage', Route::getRoutes()->getByName('eduksx.mail.store')?->gatherMiddleware() ?? []);
    }
}
