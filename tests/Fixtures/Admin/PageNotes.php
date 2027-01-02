<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use EduKSX\Core\Trash\TrashKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class PageNotes extends TrashKind
{
    public function key(): string
    {
        return 'notes';
    }

    public function label(): string
    {
        return 'Notizen';
    }

    public function model(): string
    {
        return PageNote::class;
    }

    public function title(Model $entry): string
    {
        return (string) $entry->getAttribute('text');
    }

    public function allowed(): bool
    {
        return Gate::allows('notes.trash');
    }

    public function resource(): ?string
    {
        return null;
    }
}
