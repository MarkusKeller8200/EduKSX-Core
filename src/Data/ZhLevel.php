<?php

namespace EduKSX\Core\Data;

/**
 * Stufe nach der Informationsklassifizierung des Kantons Zürich (KONZEPT-DATENSCHUTZ-ZH §2, DZ1; DB-Standard B2,
 * DB-E19). Die Stufe «geheim» des Kantons wird in EduKSX nicht bearbeitet. Werte wie `classification` im Steckbrief.
 *
 * @api
 */
enum ZhLevel: string
{
    case Public = 'public';
    case Internal = 'internal';
    case Confidential = 'confidential';

    public function label(): string
    {
        return match ($this) {
            self::Public => 'öffentlich',
            self::Internal => 'intern',
            self::Confidential => 'vertraulich',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Public => 0,
            self::Internal => 1,
            self::Confidential => 2,
        };
    }

    /** Wert aus dem Steckbrief lesen; das veraltete `highly_sensitive` gilt als vertraulich. */
    public static function fromClassification(?string $value): ?self
    {
        return $value === 'highly_sensitive' ? self::Confidential : self::tryFrom((string) $value);
    }

    /** @param  iterable<self>  $levels */
    public static function highest(iterable $levels): self
    {
        $highest = self::Public;
        foreach ($levels as $level) {
            if ($level->rank() > $highest->rank()) {
                $highest = $level;
            }
        }

        return $highest;
    }
}
