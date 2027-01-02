<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\FailedJobs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Seite «Warteschlange» (S5, E3-6, E3-7; #680): wie viele Aufträge warten und welche fehlgeschlagen sind, nur mit Zeitpunkt, Art und
 * Fehlerklasse. Wiederholen und Verwerfen mit eigenem Recht (`manage_ability`) nach den Regeln von {@see FailedJobs}.
 *
 * @internal
 */
final class QueuePage extends PageContent
{
    public const MANAGED = true;

    public static function steps(): array
    {
        return ['retry', 'discard'];
    }

    public function data(Request $request): array
    {
        try {
            $waiting = Queue::size();
        } catch (Throwable) {
            $waiting = null;   // Treiber nicht erreichbar: Das meldet «Systemzustand»
        }

        return ['queue' => [
            'waiting' => $waiting,
            'failed' => FailedJobs::all(),
            'can' => ['manage' => AdminPages::allows((string) AdminPages::manageAbility('queue'))],
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        $id = self::text($request, 'id', 64);
        $step === 'retry' ? FailedJobs::retry($id, self::account($request)) : FailedJobs::discard($id, self::account($request));

        return null;
    }
}
