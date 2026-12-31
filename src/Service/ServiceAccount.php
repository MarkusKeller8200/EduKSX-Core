<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\RecordsDataChanges;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Servicekonto (#51, Quelle Glossary #47): technische Integration ohne Login. Ändern nur über ServiceAccounts.
 *
 * @property string $id
 * @property string $name
 * @property string $purpose
 * @property string|null $responsible_user_id
 * @property string|null $organization_id
 * @property string $status active | disabled
 * @property list<string> $scopes
 * @property CarbonImmutable|null $responsible_lost_at Beginn der Frist nach MX15 ({@see ServiceResponsibles})
 * @property string|null $responsible_proposed_id
 * @property CarbonImmutable|null $responsible_proposed_at
 * @property CarbonImmutable|null $responsible_locked_since Beginn der laufenden vorübergehenden Sperre (MX15 b)
 * @property CarbonImmutable|null $responsible_lock_ended_at
 * @property CarbonImmutable|null $rests_since Ruht seither, bis die Sperre endet (MX15 b, c)
 * @property string|null $deputy_user_id Zweite verantwortliche Person
 * @property bool $responsible_proposed_as_deputy
 * @property-read Collection<int, ServiceAccountToken> $tokens
 *
 * @experimental
 */
class ServiceAccount extends Model
{
    use HasUuids;
    use RecordsDataChanges;

    public const STATUSES = ['active', 'disabled'];

    /** @var list<string> */
    protected $fillable = ['name', 'purpose', 'responsible_user_id', 'status', 'scopes', 'organization_id'];

    final public function getTable(): string
    {
        return (string) config('eduksx.service_accounts.tables.accounts', 'service_accounts');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scopes' => 'array', 'responsible_lost_at' => 'immutable_datetime', 'responsible_proposed_at' => 'immutable_datetime',
            'responsible_locked_since' => 'immutable_datetime', 'responsible_lock_ended_at' => 'immutable_datetime', 'rests_since' => 'immutable_datetime', 'responsible_proposed_as_deputy' => 'boolean',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<ServiceAccountToken, $this> */
    final public function tokens(): HasMany
    {
        return $this->hasMany(ServiceAccounts::tokenModel(), 'service_account_id');
    }

    final public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Ruht, weil die verantwortliche Person vorübergehend gesperrt ist (MX15 b, c)? Endet von selbst; `status` bleibt `active`. */
    final public function isResting(): bool
    {
        return ($this->getAttributes()['rests_since'] ?? null) !== null;
    }

    final public function hasScope(string $scope): bool
    {
        return in_array($scope, ServiceAccounts::expand($this->scopes), true);
    }
}
