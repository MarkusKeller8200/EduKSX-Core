<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

/**
 * Kern und Zusatz (#165): Ohne Schalter lädt Core weder Routen noch Zeitplan noch Migrationen der Zusatzbereiche
 * (E-Mail-Versand, Bestätigung, Archivangebot, Rollenanträge, Empfang von Ereignissen).
 */
final class ZusatzbereicheTest extends TestCase
{
    /** @return list<string> */
    private function routeNames(): array
    {
        $names = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (is_string($route->getName()) && str_starts_with($route->getName(), 'eduksx.')) {
                $names[] = $route->getName();
            }
        }
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function scheduled(): array
    {
        $names = array_map(fn ($event): string => (string) $event->description, $this->app->make(Schedule::class)->events());
        sort($names);

        return $names;
    }

    public function test_ohne_schalter_nur_kern_routen_und_kern_zeitplan(): void
    {
        $this->assertSame(['eduksx.health', 'eduksx.manifest', 'eduksx.metrics'], $this->routeNames());

        $scheduled = $this->scheduled();
        $this->assertContains('eduksx-security-checkpoint', $scheduled);
        // die Löschfrist des Mail-Protokolls läuft immer, auch wenn es ausgeschaltet wird
        $this->assertContains('eduksx-mail-log-prune', $scheduled);
        $this->assertNotContains('eduksx-archive-offers', $scheduled);
        $this->assertNotContains('eduksx-role-requests', $scheduled);
        $this->assertNotContains('eduksx-account-requests', $scheduled);
        $this->assertNotContains('eduksx-account-factor-resets', $scheduled);
        $this->assertNotContains('eduksx-access-state', $scheduled);
        $this->assertNotContains('eduksx-access-state-full', $scheduled);
        $this->assertNotContains('eduksx-assignment-review', $scheduled);
        $this->assertNotContains('eduksx-guest-access-prune', $scheduled);
        $this->assertNotContains('eduksx-events-prune', $scheduled);
        $this->assertNotContains('eduksx-auth-mode-reminder', $scheduled);
        $this->assertNotContains('eduksx-auth-mode-prune', $scheduled);
        $this->assertNotContains('eduksx-ident-reconciliation', $scheduled);
    }

    public function test_migrationen_der_zusatzbereiche_werden_nie_von_selbst_geladen(): void
    {
        $paths = $this->app->make('migrator')->paths();

        $this->assertSame([], array_values(array_filter($paths, fn (string $path): bool => str_contains($path, 'database/migrations/mail')
            || str_contains($path, 'database/migrations/archive') || str_contains($path, 'database/migrations/role-requests')
            || str_contains($path, 'database/migrations/account-requests') || str_contains($path, 'database/migrations/account-management')
            || str_contains($path, 'database/migrations/access-state') || str_contains($path, 'database/migrations/guest-access')
            || str_contains($path, 'database/migrations/access-assignments')
            || str_contains($path, 'database/migrations/federation')
            || str_contains($path, 'database/migrations/ident-reconciliation'))));
    }
}
