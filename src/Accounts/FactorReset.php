<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Zurücksetzen eines zweiten Faktors (#95, KONZEPT-ANMELDUNG §3c). Ändern nur über {@see AccountManagement}.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $account_id
 * @property string $status pending (wartet auf die zweite Person), issued (Link verschickt), used, rejected, expired
 * @property string|null $requested_by_id
 * @property string|null $confirmed_by_id
 * @property string|null $token_hash
 * @property string|null $code_hash
 * @property int $attempts
 * @property Carbon|null $reset_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @experimental
 */
class FactorReset extends Model
{
    use HasUuids;

    public const TABLE = 'account_factor_resets';

    public const OPEN = ['pending', 'issued'];

    protected $table = self::TABLE;

    /** @var array<string, mixed> */
    protected $attributes = ['attempts' => 0];

    /** Nie in Arrays, JSON oder Protokolle. */
    protected $hidden = ['token_hash', 'code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attempts' => 'integer', 'reset_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function isOpen(string $status): bool
    {
        return $this->status === $status && $this->expires_at->isFuture();
    }
}
