<?php

namespace EduKSX\Core\Federation\Events;

use Carbon\CarbonImmutable;

/**
 * Anmeldemodus gewechselt (Core #189). Das Modul informiert die Betroffenen (Entscheid 18.12.2026: Core stösst an, das
 * Modul meldet); `graceEndsAt` ist das Ende der Übergangsfrist (AN5), bei `local` null.
 *
 * @experimental
 */
final class AuthModeChanged
{
    public function __construct(public readonly string $from, public readonly string $to, public readonly ?CarbonImmutable $graceEndsAt) {}
}
