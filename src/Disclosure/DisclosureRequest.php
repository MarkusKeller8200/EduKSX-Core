<?php

namespace EduKSX\Core\Disclosure;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Gesuch um Auskunft (#681, KONZEPT-ADMINSEITEN E4-1 bis E4-5): nur der Ablauf, nie Inhalt. Ändern nur über {@see DisclosureRequests}.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $account_id
 * @property string $case_reference Geschäftsnummer, nie ein Name
 * @property string $identity_check wie die Identität geprüft wurde, `RequestCheck`
 * @property bool $represented Vertretung, z. B. ein Elternteil (AS5)
 * @property string $status pending (wartet auf die zweite Person), ready, exported (Entscheid offen), closed, rejected, expired
 * @property string|null $requested_by_id
 * @property string|null $confirmed_by_id
 * @property string|null $decision open (Teil «zur Herausgabe»), complete (auch Zurückgehaltenes), refused
 * @property string|null $handover in_person, registered, encrypted
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @internal
 */
final class DisclosureRequest extends Model
{
    use HasUuids;

    public const TABLE = 'disclosure_requests';

    public const OPEN = ['pending', 'ready', 'exported'];

    protected $table = self::TABLE;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['represented' => 'boolean', 'expires_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->expires_at->isFuture();
    }
}
