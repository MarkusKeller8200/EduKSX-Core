<?php

namespace EduKSX\Core\Trash;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Eloquent\StaleModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Papierkorb für Hauptobjekte (DB-Standard B3, A3a; #657, Herkunft: Glossary, Planner und Intranet). Die Tabelle braucht `deleted_at`
 * (mit Index) und `deleted_by_id`.
 *
 *     final class Term extends Model { use Trashable; }
 *
 * - **Löschen** hält Zeitpunkt und Konto fest. Wer schon im Papierkorb liegt, bleibt unverändert: Die Frist beginnt nicht neu.
 * - **`lock_version` steigt** beim Löschen und beim Wiederherstellen. Wer den Eintrag gerade bearbeitet, erhält einen Konflikt
 *   ({@see StaleModel}), statt in den Papierkorb zu schreiben; auch gelöscht wird nur der gelesene Stand.
 * - **`updated_at` bleibt stehen**: Es nennt die letzte Änderung am Inhalt.
 * - **Wiederherstellen** entfernt den Bezug zur löschenden Person. Ist der Eintrag inzwischen endgültig gelöscht, gibt es einen Konflikt.
 *
 * Löschen über die Abfrage (`Term::query()->delete()`) hält die Person nicht fest und löst keine Ereignisse aus; dafür je Eintrag `delete()`.
 * Was mit Unterdaten geschieht, bestimmt das Modul über die Ereignisse `deleted` und `restored`.
 *
 * @property CarbonImmutable|null $deleted_at
 * @property string|null $deleted_by_id
 *
 * @phpstan-require-extends Model
 *
 * @experimental
 */
trait Trashable
{
    use SoftDeletes;

    public static function bootTrashable(): void
    {
        static::deleting(fn (self $model): ?bool => ! $model->isForceDeleting() && $model->trashed() ? false : null);
    }

    /** Konto für `deleted_by_id`; null, wenn keine Person löscht. Das Modul kann es überschreiben. */
    protected function trashedBy(): ?string
    {
        $actor = DataChanges::actor();

        return in_array($actor->type, ['service', 'module', 'guest', 'operator', 'console', 'system'], true) ? null : $actor->id;
    }

    protected function runSoftDelete(): void
    {
        $column = $this->getDeletedAtColumn();
        $time = $this->freshTimestamp();
        $values = [$column => $this->fromDateTime($time), 'deleted_by_id' => $this->trashedBy()];
        $query = $this->setKeysForSaveQuery($this->newModelQuery())->whereNull($column);
        if ($this->hasLockVersion()) {
            $current = (int) $this->getOriginal('lock_version');
            $query->where('lock_version', $current);
            $values['lock_version'] = $current + 1;
        }
        if ($query->toBase()->update($values) === 0) {   // toBase(): Eloquent setzte sonst updated_at
            throw new StaleModel($this);
        }
        foreach ([...$values, $column => $time] as $name => $value) {
            $this->setAttribute($name, $value);
        }
        $this->syncOriginalAttributes(array_keys($values));
        $this->fireModelEvent('trashed', false);
    }

    /** Aus dem Papierkorb holen; false, wenn ein Ereignis es verhindert. */
    public function restore(): bool
    {
        if ($this->fireModelEvent('restoring') === false) {
            return false;
        }

        return $this->getConnection()->transaction(function (): bool {
            $column = $this->getDeletedAtColumn();
            // sperren: Der Löschlauf könnte den Eintrag gerade endgültig löschen
            $row = $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->lockForUpdate()->first([$column]);
            if ($row === null || $row->{$column} === null) {
                throw new StaleModel($this);
            }
            $this->setAttribute($column, null);
            $this->setAttribute('deleted_by_id', null);
            if ($this->hasLockVersion() && ! method_exists($this, 'assertLockVersion')) {
                $this->setAttribute('lock_version', (int) $this->getOriginal('lock_version') + 1);   // sonst zählt OptimisticLocking
            }
            $this->exists = true;
            $timestamps = $this->timestamps;
            $this->timestamps = false;
            try {
                $saved = $this->save();
            } finally {
                $this->timestamps = $timestamps;
            }
            if ($saved) {
                $this->fireModelEvent('restored', false);
            }

            return $saved;
        });
    }

    private function hasLockVersion(): bool
    {
        return array_key_exists('lock_version', $this->getAttributes());
    }
}
