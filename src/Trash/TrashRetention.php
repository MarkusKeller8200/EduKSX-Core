<?php

namespace EduKSX\Core\Trash;

use Carbon\CarbonImmutable;
use EduKSX\Core\Retention\RetentionCategory;
use EduKSX\Core\Retention\RetentionItem;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Eine Art des Papierkorbs als Kategorie im Löschlauf (#657, #595).
 *
 * @internal
 */
final class TrashRetention extends RetentionCategory
{
    public function __construct(private readonly TrashKind $kind) {}

    public function key(): string
    {
        return 'trash_'.$this->kind->key();
    }

    public function label(): string
    {
        return 'Papierkorb: '.$this->kind->label();
    }

    public function deadline(): string
    {
        $days = Trash::days();

        return $days === 1 ? '1 Tag nach dem Löschen' : $days.' Tage nach dem Löschen';
    }

    public function resource(): ?string
    {
        return $this->kind->resource();
    }

    public function perOrganization(): bool
    {
        return Trash::perOrganization($this->kind);
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        $column = Trash::column($this->kind);
        foreach (Trash::query($this->kind)->where($column, '<=', $asOf->subDays(Trash::days()))->orderBy($column)->get() as $entry) {
            $organization = $entry->getAttribute('organization_id');
            yield new RetentionItem((string) $entry->getKey(), Trash::purgeAt($entry)->setTimezone($asOf->getTimezone())->toDateString(), $organization === null ? null : (string) $organization);
        }
    }

    public function stillDue(RetentionItem $item, CarbonImmutable $asOf): bool
    {
        $entry = Trash::query($this->kind)->whereKey($item->id)->lockForUpdate()->first();

        return $entry !== null && Trash::purgeAt($entry)->lte($asOf);
    }

    public function held(RetentionItem $item): bool
    {
        $entry = $this->find($item);

        return $entry !== null && $this->kind->held($entry);
    }

    public function delete(RetentionItem $item): bool
    {
        $entry = $this->find($item);
        if ($entry === null) {
            return false;
        }
        $this->kind->purge($entry);
        if ($this->find($item) !== null) {
            throw new LogicException('Papierkorb: purge() hat den Eintrag nicht endgültig gelöscht.');   // sonst zählte der Nachweis ihn als gelöscht
        }

        return true;
    }

    private function find(RetentionItem $item): ?Model
    {
        return Trash::query($this->kind)->whereKey($item->id)->first();
    }
}
