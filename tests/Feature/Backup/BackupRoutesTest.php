<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** Seite «Sicherungen»: ab Werk keine Route, eingeschaltet nur mit Middleware des Moduls (#277). */
final class BackupRoutesTest extends TestCase
{
    private bool $routes = false;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($this->routes) {
            $app['config']->set('eduksx.backups.routes', true);
        }
    }

    protected function setUp(): void
    {
        $this->routes = $this->name() === 'test_ohne_middleware_bricht_der_start_ab';
        if ($this->routes) {
            try {
                parent::setUp();
                $this->fail('Ohne eduksx.backups.middleware darf Core die Seite nicht anlegen.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('eduksx.backups.middleware', $e->getMessage());
            }

            return;
        }
        parent::setUp();
    }

    public function test_ab_werk_keine_route(): void
    {
        $this->assertFalse(Route::has('eduksx.backups.index'));
        $this->getJson('/admin/sicherungen')->assertNotFound();
    }

    public function test_ohne_middleware_bricht_der_start_ab(): void
    {
        $this->addToAssertionCount(1);
    }
}
