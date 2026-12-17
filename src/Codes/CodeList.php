<?php

namespace EduKSX\Core\Codes;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Gemeinsame Hilfen für feste Codelisten als Enum (DB-Standard E4, DB-E17): Werte für die Datenbank und die API,
 * deutsche Labels nach A8, Validierung und CHECK-Regel für StrictSchema.
 *
 * @api
 */
trait CodeList
{
    abstract public function label(): string;

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => (string) $case->value, self::cases());
    }

    /** @return array<int|string, string> Wert → deutsches Label (PHP macht aus «0» bis «9» Zahlen als Schlüssel) */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[(string) $case->value] = $case->label();
        }

        return $options;
    }

    public static function rule(): In
    {
        return Rule::in(self::values());
    }

    /** CHECK-Regel «Spalte in (…)» für StrictSchema::harden(). */
    public static function check(string $column): string
    {
        return CodeLists::checkIn($column, self::values());
    }
}
