<?php

namespace EduKSX\Core\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Abfragen auf Modelle mit {@see BelongsToOrganization}: Eine Änderung über die Abfrage löst keine Ereignisse im Modell aus. Darum weist
 * sie hier ab, was eine Zeile in eine andere Organisation verschöbe (#592).
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 *
 * @internal
 */
class OrganizationBuilder extends Builder
{
    public function update(array $values)
    {
        self::assertStays(array_keys($values));

        return parent::update($values);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        self::assertStays(array_keys($extra));

        return parent::increment($column, $amount, $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return int
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        self::assertStays(array_keys($extra));

        return parent::decrement($column, $amount, $extra);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $columns = $update ?? array_keys(is_array(reset($values)) ? reset($values) : $values);
        self::assertStays(array_map(fn (int|string $key, mixed $value): string => is_int($key) ? (string) $value : $key, array_keys($columns), $columns));

        return parent::upsert($values, $uniqueBy, $update);
    }

    /** @param  array<int|string>  $columns */
    private static function assertStays(array $columns): void
    {
        foreach ($columns as $column) {
            if (preg_match('/(^|[.>"`])organization_id["`]?$/', (string) $column) === 1) {
                throw new LogicException('Die Organisation einer Zeile ändert sich nie. Bei upsert() die Spalten nennen, die sich ändern dürfen.');
            }
        }
    }
}
