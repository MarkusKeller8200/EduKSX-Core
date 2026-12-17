<?php

namespace EduKSX\Core\Archive;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Archivangebot (DB-Standard B3, DB-E20): Unterlagen nach Ablauf der Frist, die zuerst dem Archiv angeboten werden.
 * Ändern nur über ArchiveOffers.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $kind Unterlagenart des Moduls, z. B. «protocols»
 * @property string $subject_type
 * @property list<string> $subject_ids
 * @property string $status offered, taken_over, not_archival
 * @property string|null $package_path
 * @property string $package_checksum SHA-256 über pruefsummen.sha256
 * @property int $file_count
 * @property Carbon $offered_at
 * @property Carbon|null $reminded_at
 * @property int $reminder_count
 * @property string|null $decided_by_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $deleted_records_at
 * @property string|null $created_by_id
 * @property string|null $updated_by_id
 * @property int $lock_version
 *
 * @experimental
 */
class ArchiveOffer extends Model
{
    use HasUuids, OptimisticLocking;

    public const STATUSES = ['offered', 'taken_over', 'not_archival'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'offered', 'reminder_count' => 0, 'lock_version' => 0];

    public function getTable(): string
    {
        return (string) config('eduksx.archive_offers.table', 'archive_offers');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subject_ids' => 'array',
            'offered_at' => 'datetime',
            'reminded_at' => 'datetime',
            'decided_at' => 'datetime',
            'deleted_records_at' => 'datetime',
            'reminder_count' => 'integer',
            'file_count' => 'integer',
            'lock_version' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === 'offered';
    }
}
