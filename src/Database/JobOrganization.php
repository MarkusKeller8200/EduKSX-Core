<?php

namespace EduKSX\Core\Database;

use EduKSX\Core\OrganizationContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Organisation während eines Auftrags (#592, Herkunft: Registry `JobOrganization`). Laravel gibt dem Auftrag den Kontext mit, aus dem er
 * eingereiht wurde, und setzt ihn vor jedem Versuch, bevor die Modelle geladen werden. Hier gilt danach wieder die vorherige
 * Organisation: nach Erfolg, nach jedem Fehler und bei Aufträgen, die innerhalb einer Anfrage laufen.
 *
 * Auf `JobFailed` hört die Klasse nicht: Ruft ein Auftrag `fail()` auf, läuft sein Code danach weiter.
 *
 * @internal
 */
final class JobOrganization
{
    /** @var list<array{job: int, previous: string|null}> laufende Aufträge, der innerste zuletzt */
    private static array $frames = [];

    public static function listen(Dispatcher $events): void
    {
        self::$frames = [];
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            self::enter($event->job);
        });
        $events->listen([JobProcessed::class, JobExceptionOccurred::class], function (JobProcessed|JobExceptionOccurred $event): void {
            self::leave($event->job);
        });
    }

    private static function enter(Job $job): void
    {
        self::$frames[] = ['job' => spl_object_id($job), 'previous' => OrganizationContext::current()];
    }

    private static function leave(Job $job): void
    {
        $top = array_key_last(self::$frames);
        if ($top === null || self::$frames[$top]['job'] !== spl_object_id($job)) {
            return;
        }
        OrganizationContext::set(self::$frames[$top]['previous']);
        array_pop(self::$frames);
    }
}
