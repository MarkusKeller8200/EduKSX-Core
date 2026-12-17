<?php

namespace EduKSX\Core\Codes;

/**
 * Zyklus nach Lehrplan 21 mit den Werten von Edulog `EdulogPersonCycle` (KONZEPT-IDENT; DB-Standard E4).
 *
 * @api
 */
enum SchoolCycle: string
{
    use CodeList;

    case NotApplicable = '0';
    case First = '1';
    case Second = '2';
    case Third = '3';

    public function label(): string
    {
        return match ($this) {
            self::NotApplicable => 'nicht zutreffend',
            self::First => '1. Zyklus',
            self::Second => '2. Zyklus',
            self::Third => '3. Zyklus',
        };
    }
}
