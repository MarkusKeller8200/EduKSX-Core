<?php

namespace EduKSX\Core\Eloquent;

use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

/**
 * Jede Zeile gehört einer Organisation (DB-Standard B1; #592, Herkunft: Registry): beim Anlegen gesetzt, beim Lesen gefiltert, danach
 * unveränderlich. Massgebend ist {@see OrganizationContext::current()}; ohne Organisation wirft jeder Zugriff einen Fehler, statt
 * alle oder still keine Zeilen zu liefern. Die Tabelle braucht nur die Spalte `organization_id`.
 *
 *     final class Term extends Model { use BelongsToOrganization; }
 *
 * An der laufenden Organisation vorbei gibt es genau zwei benannte Wege: {@see scopeInOrganization()} und
 * {@see scopeAcrossOrganizations()}. `Testing\AssertsOrganizationScope` prüft, dass das Modul keinen anderen nimmt und jede Stelle mit
 * `acrossOrganizations()` begründet. Für eine andere Organisation schreiben: `OrganizationContext::run($id, …)`.
 *
 * Nicht erfasst sind `DB::table()`, `insert()`, `upsert()` und die Regeln `exists` und `unique`: dort `organization_id` selbst angeben. Die
 * zweite Schicht in PostgreSQL ist {@see RowSecurity}.
 *
 * @experimental
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', /** @param Builder<Model> $query */ function (Builder $query): void {
            $query->where($query->qualifyColumn('organization_id'), self::runningOrganization());
        });
        static::creating(function (Model $model): void {
            $own = $model->getAttribute('organization_id');
            $running = OrganizationContext::current();
            if ($own === null || $own === '') {
                $model->setAttribute('organization_id', self::runningOrganization());
            } elseif ($running !== null && (! is_string($own) || strcasecmp($own, $running) !== 0)) {
                throw new LogicException(class_basename($model).': neue Zeile für eine andere als die laufende Organisation. Dafür OrganizationContext::run() verwenden.');
            }
        });
        static::updating(function (Model $model): void {
            if ($model->isDirty('organization_id')) {
                throw new LogicException(class_basename($model).': Die Organisation einer Zeile ändert sich nie.');
            }
        });
    }

    /**
     * Ausdrücklich diese Organisation statt der laufenden, zum Lesen und Löschen: Der Filter wird ersetzt, nie ersatzlos entfernt. Die
     * Angabe stammt aus geprüften Daten, nie ungeprüft aus der Anfrage.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInOrganization(Builder $query, string $organizationId): void
    {
        if ($organizationId === '') {
            throw new InvalidArgumentException('inOrganization(): Organisation fehlt.');
        }
        $query->withoutGlobalScope('organization')->where($query->qualifyColumn('organization_id'), $organizationId);
    }

    /**
     * Alle Organisationen: nur für Läufe ohne Bezug zu einer Schule (Löschen nach Frist) und für die Suche nach einem geheimen,
     * eindeutigen Merkmal, aus dem die Organisation erst hervorgeht. Mit Row-Level Security liefert sie trotzdem nur die eigene.
     *
     * @param  Builder<static>  $query
     */
    public function scopeAcrossOrganizations(Builder $query): void
    {
        $query->withoutGlobalScope('organization');
    }

    /**
     * Modelle in einem Auftrag: Laravel lädt sie ohne Filter, hier nur aus der Organisation des Auftrags.
     *
     * @param  array<mixed>|int|string  $ids
     * @return Builder<static>
     */
    public function newQueryForRestoration($ids)
    {
        /** @var Builder<static> */
        return $this->newQueryWithoutScopes()->whereKey($ids)->where($this->qualifyColumn('organization_id'), self::runningOrganization());
    }

    private static function runningOrganization(): string
    {
        return OrganizationContext::current()
            ?? throw new LogicException(class_basename(static::class).': keine laufende Organisation (OrganizationContext). Anfrage: Middleware setzt sie; Befehl: OrganizationContext::run().');
    }
}
