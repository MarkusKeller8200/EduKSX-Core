<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;

/** Kern und Zusatz (#165): Mit ausgeschaltetem Mail-Protokoll fehlt auch dessen Eintrag im Zeitplan. */
final class ZusatzbereicheAusTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.mail_log.enabled', false);
    }

    public function test_mail_protokoll_aus_heisst_kein_eintrag_im_zeitplan(): void
    {
        $names = array_map(fn ($event): string => (string) $event->description, $this->app->make(Schedule::class)->events());

        $this->assertNotContains('eduksx-mail-log-prune', $names);
        $this->assertContains('eduksx-security-checkpoint', $names);
    }
}
