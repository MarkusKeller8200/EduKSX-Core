<?php

namespace EduKSX\Core\Accounts;

use EduKSX\Core\Eloquent\OptimisticLocking;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Offene oder kurz zuvor abgeschlossene Einladung bzw. Selbstregistrierung (#354, KONZEPT-ANMELDUNG §3b). Ändern nur
 * über {@see AccountRequests}. Adresse und Name liegen verschlüsselt (RG5); mit dem Abschluss werden sie samt beiden
 * Hashes geleert (RG6). Bewusst ohne Historie (`data_changes`): sie würde die Adresse über den Abschluss hinaus halten.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $kind invitation, registration
 * @property string $status unconfirmed, pending_approval, invited, accepted, rejected, revoked, expired
 * @property string|null $email
 * @property string|null $email_hash
 * @property string|null $display_name
 * @property string|null $role
 * @property list<string>|null $scopes
 * @property string|null $token_hash
 * @property string|null $requested_by_id
 * @property string|null $decided_by_id
 * @property Carbon|null $decided_at
 * @property string|null $privacy_notice_version
 * @property Carbon $expires_at
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @experimental
 */
class AccountRequest extends Model
{
    use HasUuids, OptimisticLocking;

    public const INVITATION = 'invitation';

    public const REGISTRATION = 'registration';

    /** Zustände, in denen die Anfrage Personendaten trägt. */
    public const OPEN = ['unconfirmed', 'pending_approval', 'invited'];

    public const CLOSED = ['accepted', 'rejected', 'revoked', 'expired'];

    /** @var array<string, mixed> */
    protected $attributes = ['lock_version' => 0];

    /** Nie in Arrays, JSON oder Protokolle (R12). */
    protected $hidden = ['email', 'email_hash', 'display_name', 'token_hash'];

    public function getTable(): string
    {
        return (string) config('eduksx.account_requests.table', 'account_requests');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'display_name' => 'encrypted',
            'scopes' => 'array',
            'decided_at' => 'datetime',
            'expires_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    /** Offen und nicht verfallen. */
    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->expires_at->isFuture();
    }
}
