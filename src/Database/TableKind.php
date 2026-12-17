<?php

namespace EduKSX\Core\Database;

/**
 * Tabellenart nach DB-Standard A3a (DB-E14); bestimmt die Pflichtspalten.
 *
 * @api
 */
enum TableKind: string
{
    /** Hauptobjekt der Fachdaten ohne Geltungsbereich Organisation oder Person (z. B. Plattformdaten). */
    case Main = 'main';
    /** Hauptobjekt mit Geltungsbereich Organisation: zusätzlich organization_id NOT NULL (B1). */
    case Organization = 'organization';
    /** Hauptobjekt mit Geltungsbereich persönlich: zusätzlich user_id NOT NULL. */
    case Personal = 'personal';
    /** Verknüpfung zweier Objekte. */
    case Link = 'link';
    /** Übersetzung `<objekt>_translations` (D1). */
    case Translation = 'translation';
    /** Protokoll, Historie, Ereignis: unveränderlich (A7). */
    case Log = 'log';
    /** Hilfstabelle (Cache, Warteschlange, Laravel-intern): nach Laravel, keine Fachdaten. */
    case Helper = 'helper';

    public function label(): string
    {
        return match ($this) {
            self::Main => 'Hauptobjekt',
            self::Organization => 'Hauptobjekt (Organisation)',
            self::Personal => 'Hauptobjekt (persönlich)',
            self::Link => 'Verknüpfung',
            self::Translation => 'Übersetzung',
            self::Log => 'Protokoll, Historie, Ereignis',
            self::Helper => 'Hilfstabelle',
        };
    }

    public function isMain(): bool
    {
        return in_array($this, [self::Main, self::Organization, self::Personal], true);
    }
}
