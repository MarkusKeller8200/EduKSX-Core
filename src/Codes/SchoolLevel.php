<?php

namespace EduKSX\Core\Codes;

/**
 * Schulstufe mit den Werten von Edulog `EdulogPersonLevel` (KONZEPT-IDENT; DB-Standard E4). Nur Information, kein Recht.
 *
 * @api
 */
enum SchoolLevel: string
{
    use CodeList;

    case Primary = 'primary';
    case Secondary1 = 'secondary1';
    case Secondary2 = 'secondary2';
    case Tertiary = 'tertiary';

    public function label(): string
    {
        return match ($this) {
            self::Primary => 'Primarstufe',
            self::Secondary1 => 'Sekundarstufe I',
            self::Secondary2 => 'Sekundarstufe II',
            self::Tertiary => 'Tertiärstufe',
        };
    }
}
