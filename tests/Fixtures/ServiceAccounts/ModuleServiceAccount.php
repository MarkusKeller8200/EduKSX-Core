<?php

namespace EduKSX\Core\Tests\Fixtures\ServiceAccounts;

use EduKSX\Core\Service\ServiceAccount;

/** Eigenes Modell eines Moduls (#291), z. B. mit eigenem Änderungsverlauf und Beziehungen. */
final class ModuleServiceAccount extends ServiceAccount
{
    /** @var list<string> im eigenen Ereignis gesehene Konten (Ersatz für den Änderungsverlauf des Moduls) */
    public static array $created = [];

    protected static function booted(): void
    {
        parent::booted();
        static::created(function (self $account): void {
            self::$created[] = $account->id;
        });
    }
}
