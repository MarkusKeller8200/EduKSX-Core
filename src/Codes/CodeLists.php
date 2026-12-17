<?php

namespace EduKSX\Core\Codes;

use InvalidArgumentException;

/**
 * Feste Codelisten der Plattform (DB-Standard E4, DB-E17): versioniert mit eduksx/core, im Code statt in Tabellen.
 * Neue Werte kommen mit einer neuen Core-Version; entfernt wird nur in einer MAJOR-Version.
 *
 * @api
 */
final class CodeLists
{
    /** Codeliste → Klasse. */
    public const LISTS = [
        'languages' => Languages::class,
        'school_levels' => SchoolLevel::class,
        'school_cycles' => SchoolCycle::class,
        'cantons' => Canton::class,
    ];

    /**
     * Mehrwertige Angabe aus Edulog bzw. Ident lesen: je Wert ein Eintrag oder mit «##» getrennt (KONZEPT-IDENT),
     * unbekannte Werte fallen weg.
     *
     * @param  class-string<SchoolLevel|SchoolCycle|Canton>  $list
     * @param  string|list<string>|null  $raw
     * @return list<SchoolLevel|SchoolCycle|Canton>
     */
    public static function parseMulti(string $list, string|array|null $raw): array
    {
        $parts = [];
        foreach ((array) $raw as $value) {
            foreach (explode('##', (string) $value) as $part) {
                $case = $list::tryFrom(trim($part));
                if ($case !== null && ! in_array($case, $parts, true)) {
                    $parts[] = $case;
                }
            }
        }

        return $parts;
    }

    /** @param  list<string>  $values */
    public static function checkIn(string $column, array $values): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException("Ungültiger Spaltenname «{$column}».");
        }

        return $column.' in ('.implode(', ', array_map(fn (string $v): string => "'".str_replace("'", "''", $v)."'", $values)).')';
    }
}
