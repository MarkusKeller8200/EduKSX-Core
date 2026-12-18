<?php

namespace EduKSX\Core\Tests\Fixtures\ServiceAccounts;

use EduKSX\Core\Service\ServiceAccountAudit;

/** Eigenes Protokoll-Modell eines Moduls (#291); `booted()` ohne parent: Die Regeln des Protokolls gelten trotzdem. */
final class ModuleServiceAccountAudit extends ServiceAccountAudit
{
    public static int $created = 0;

    protected static function booted(): void
    {
        static::created(function (): void {
            self::$created++;
        });
    }
}
