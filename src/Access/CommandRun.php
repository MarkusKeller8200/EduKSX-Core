<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ein heikler Befehl lief auf dem Server oder wurde abgewiesen (Architektur KONZEPT-ROLLEN §8o SB5; #555). Das Modul meldet es der
 * betroffenen Schule, wo sie es wissen muss: ohne `organizationId` allen, wenn der Schritt alle betrifft (`eduksx:ruheregister`,
 * Schritt `rest_everything`; MX6). Nennt weder Konto noch Kürzel.
 *
 * @experimental
 */
final class CommandRun
{
    use Dispatchable;

    /** @param  string  $outcome  `requested`, `executed`, `denied` oder `failed` */
    public function __construct(public readonly string $command, public readonly string $step, public readonly string $outcome, public readonly ?string $organizationId, public readonly ?string $reference) {}
}
