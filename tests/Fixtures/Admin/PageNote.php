<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use EduKSX\Core\Eloquent\BelongsToOrganization;
use EduKSX\Core\Trash\Trashable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Erfundene Notiz eines Kontos für Papierkorb, Auskunft und Löschfristen (#681). */
final class PageNote extends Model
{
    use BelongsToOrganization, HasUuids, Trashable;

    protected $table = 'page_notes';

    protected $guarded = [];
}
