<?php

namespace EduKSX\Core\Access;

use EduKSX\Core\Data\RecordsDataChanges;
use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Antrag auf eine Rolle mit erweiterten Rechten nach dem Vier-Augen-Prinzip (#49, Quelle Registry #43, KONZEPT-ADMIN
 * AD6/AD7, U32): Antrag mit Auftragsreferenz, Bestätigung durch eine andere berechtigte Person, Verfall nach 30 Tagen,
 * Löschung höchstens 30 Tage nach Entscheid oder Verfall. Ändern nur über RoleRequests.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $target_user_id
 * @property string $requested_role
 * @property string $previous_role
 * @property string $mandate_reference
 * @property string|null $reason Schlüssel aus {@see REASONS}, nur solange der Antrag offen ist (#679)
 * @property string|null $requested_by_id
 * @property string $status pending, approved, rejected, expired
 * @property string|null $decided_by_id
 * @property Carbon|null $decided_at
 * @property Carbon $expires_at
 * @property int $lock_version
 *
 * @experimental
 */
class RoleRequest extends Model
{
    use HasUuids, OptimisticLocking, RecordsDataChanges;

    public const STATUSES = ['pending', 'approved', 'rejected', 'expired'];

    /** Auftragsreferenz: Geschäfts- oder Beschlussnummer, keine Namen. */
    public const REFERENCE_PATTERN = '/^[A-Za-z0-9.\/\- ]{1,50}$/';

    /** Gründe eines Antrags, ohne Freitext und ohne Gründe zu Gesundheit oder Familie (#679); Texte in `eduksx::admin.role_request_reasons`. */
    public const REASONS = ['deputy', 'new_function', 'entry', 'handover', 'temporary'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'pending', 'lock_version' => 0];

    public function getTable(): string
    {
        return (string) config('eduksx.role_requests.table', 'role_requests');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'expires_at' => 'datetime', 'lock_version' => 'integer'];
    }

    /** Offen und noch nicht verfallen. */
    public function isOpen(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }

    /** @internal Hat die Tabelle die Spalte für den Grund (Migration `add_reason_to_role_requests`)? */
    public static function keepsReason(): bool
    {
        return Schema::hasColumn((new self)->getTable(), 'reason');
    }

    /**
     * Grund festhalten oder löschen, am Modell vorbei: So gelangt er nie in die Historie (Adminseiten E2-2).
     *
     * @internal
     */
    public function keepReason(?string $reason): void
    {
        if (self::keepsReason()) {
            DB::table($this->getTable())->where('id', $this->id)->update(['reason' => $reason]);
            $this->setAttribute('reason', $reason);
            $this->syncOriginalAttribute('reason');
        }
    }
}
