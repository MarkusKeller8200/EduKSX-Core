<?php

namespace EduKSX\Core\Service;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Abfragen auf das Protokoll der Servicekonten: lesen und anfügen. Ändern und Löschen über eine Abfrage umgehen die Ereignisse des
 * Modells, darum sperrt sie der Builder selbst (#301). Abgelaufene Einträge entfernt nur {@see ServiceAccessLog::prune()}.
 *
 * @template TModel of ServiceAccountAudit
 *
 * @extends Builder<TModel>
 *
 * @internal
 */
final class ServiceAccountAuditBuilder extends Builder
{
    public const REFUSED = 'Protokolleinträge lassen sich weder ändern noch von Hand löschen; abgelaufene entfernt der tägliche Lauf.';

    public function delete(): never
    {
        throw new LogicException(self::REFUSED);
    }

    public function forceDelete(): never
    {
        throw new LogicException(self::REFUSED);
    }

    /** @param  array<mixed>  $values */
    public function update(array $values): never
    {
        throw new LogicException(self::REFUSED);
    }

    /**
     * @param  array<mixed>  $values
     * @param  array<mixed>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new LogicException(self::REFUSED);
    }

    public function truncate(): never
    {
        throw new LogicException(self::REFUSED);
    }
}
