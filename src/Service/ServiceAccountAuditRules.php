<?php

namespace EduKSX\Core\Service;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;

/**
 * Regeln des Protokolls der Servicekonten: `event_id` (UUID v7) beim Anlegen, Einträge unveränderlich und nicht
 * von Hand löschbar (#301). Als Trait mit
 * eigener Boot-Methode, damit eine Modellklasse des Moduls (#291) sie mit `booted()` nicht abschaltet.
 *
 * @experimental
 */
trait ServiceAccountAuditRules
{
    public static function bootServiceAccountAuditRules(): void
    {
        static::creating(function (ServiceAccountAudit $audit): void {
            $audit->event_id ??= (string) Str::uuid7();
        });
        static::updating(fn (): never => throw new LogicException('Protokolleinträge sind unveränderlich.'));
        static::deleting(fn (): never => throw new LogicException(ServiceAccountAuditBuilder::REFUSED));
    }

    /**
     * @param  Builder  $query
     * @return ServiceAccountAuditBuilder<static>
     */
    public function newEloquentBuilder($query): ServiceAccountAuditBuilder
    {
        /** @var ServiceAccountAuditBuilder<static> $builder */
        $builder = new ServiceAccountAuditBuilder($query);

        return $builder;
    }
}
