<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\RecordsDataChanges;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Token eines Servicekontos (#51): nur der SHA-256-Hash wird gespeichert, der Klartext einmal angezeigt.
 *
 * @property string $id
 * @property string $service_account_id
 * @property string $name
 * @property string $token_hash
 * @property string $prefix
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $revoked_at
 * @property-read ServiceAccount $account
 *
 * @experimental
 */
class ServiceAccountToken extends Model
{
    use HasUuids;
    use RecordsDataChanges;

    /** @var list<string> */
    protected $fillable = ['name', 'token_hash', 'prefix', 'expires_at'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    final public function getTable(): string
    {
        return (string) config('eduksx.service_accounts.tables.tokens', 'service_account_tokens');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime', 'last_used_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ServiceAccount, $this> */
    final public function account(): BelongsTo
    {
        return $this->belongsTo(ServiceAccounts::accountModel(), 'service_account_id');
    }

    final public function isUsable(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
