<?php

namespace EduKSX\Core\Data;

/**
 * Datenklasse einer Spalte (DB-Standard B2; herausgelöst aus dem Glossary). Daraus folgen Historie, Export und Löschung.
 *
 * @api
 */
enum DataClass: string
{
    case Public = 'public';
    case Internal = 'internal';
    case Personal = 'personal';
    case Sensitive = 'sensitive';
    case Secret = 'secret';

    public function label(): string
    {
        return match ($this) {
            self::Public => 'öffentlich',
            self::Internal => 'intern',
            self::Personal => 'personenbezogen',
            self::Sensitive => 'besonders schützenswert',
            self::Secret => 'geheim',
        };
    }

    /** In der Historie (changes) mit altem und neuem Wert? Sonst nur «changed». */
    public function keepsValues(): bool
    {
        return $this === self::Public || $this === self::Internal;
    }

    /** Stufe Kanton Zürich (DB-Standard B2, DB-E19; KONZEPT-DATENSCHUTZ-ZH §2). */
    public function zhLevel(): ZhLevel
    {
        return match ($this) {
            self::Public => ZhLevel::Public,
            self::Internal, self::Personal => ZhLevel::Internal,
            self::Sensitive, self::Secret => ZhLevel::Confidential,
        };
    }

    /** Was beim Löschen der Person geschieht. */
    public function onPersonDeleted(): string
    {
        return match ($this) {
            self::Public, self::Internal => 'bleibt',
            self::Personal => 'Bezug pseudonymisieren',
            self::Sensitive => 'sofort löschen',
            self::Secret => 'löschen',
        };
    }
}
