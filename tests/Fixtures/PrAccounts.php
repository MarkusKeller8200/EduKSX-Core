<?php

namespace EduKSX\Core\Tests\Fixtures;

use DateTimeInterface;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\PasskeyAccount;
use EduKSX\Core\Accounts\PasskeyAccounts;
use Illuminate\Contracts\Auth\Authenticatable;

/** Kontomodell eines Moduls für die Tests zur Passkey-Pflicht (#424). */
class PrAccounts implements PasskeyAccounts
{
    public function passkeyAccount(string $accountId): ?PasskeyAccount
    {
        $user = PrUser::query()->find(strtolower($accountId));

        return $user instanceof PrUser ? self::duty($user) : null;
    }

    public function passkeyAccounts(): iterable
    {
        foreach (PrUser::query()->orderBy('id')->get() as $user) {
            yield self::duty($user);
        }
    }

    public function verifyCode(string $accountId, string $code): bool
    {
        return $this->user($accountId)->totp === $code;
    }

    public function forgetCode(string $accountId): void
    {
        $this->user($accountId)->forceFill(['totp' => null])->save();
    }

    public function recoveryCodes(string $accountId): array
    {
        return array_values((array) json_decode((string) $this->user($accountId)->codes, true));
    }

    public function storeRecoveryCodes(string $accountId, array $hashes): void
    {
        $this->user($accountId)->forceFill(['codes' => json_encode($hashes)])->save();
    }

    public function setPassword(string $accountId, string $password): void
    {
        $this->user($accountId)->forceFill(['password' => $password])->save();
    }

    public function endSessions(string $accountId): void
    {
        $this->user($accountId)->forceFill(['sessions' => 0])->save();
    }

    public function organizationId(Authenticatable $actor): ?string
    {
        return $actor instanceof PrUser ? $actor->organization_id : null;
    }

    public function isActive(Authenticatable $actor): bool
    {
        return $actor instanceof PrUser && $actor->lock_reason === null;
    }

    public function hasRight(string $accountId, string $right, ?string $organizationId): bool
    {
        return $this->user($accountId)->role === 'admin';
    }

    public function accounts(?string $organizationId): iterable
    {
        return [];
    }

    public function account(string $accountId, ?string $organizationId): ?ManagedAccount
    {
        $user = PrUser::query()->find(strtolower($accountId));

        return $user instanceof PrUser ? new ManagedAccount($user->id, $user->organization_id, 'Person', $user->email, [$user->role], $user->lock_reason !== null, $user->lock_reason,
            $user->totp !== null, $user->privileged, $user->emergency, true) : null;
    }

    public function compareRights(Authenticatable $actor, string $accountId): int
    {
        return $actor instanceof PrUser ? (int) ($actor->role === 'admin') <=> (int) ($this->user($accountId)->role === 'admin') : -1;
    }

    public function isLastAdministrator(string $accountId, ?string $organizationId): bool
    {
        return $this->user($accountId)->role === 'admin' && ! PrUser::query()->where('role', 'admin')->where('organization_id', $organizationId)->whereNull('lock_reason')->whereKeyNot($accountId)->exists();
    }

    public function lock(string $accountId, string $reason): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => $reason, 'sessions' => 0])->save();
    }

    public function unlock(string $accountId): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => null])->save();
    }

    public function clearSecondFactor(string $accountId): void
    {
        $this->user($accountId)->forceFill(['totp' => null, 'codes' => null, 'sessions' => 0])->save();
    }

    public function verifyPassword(string $accountId, string $password): bool
    {
        return hash_equals($this->user($accountId)->password, $password);
    }

    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('password_link_at');
    }

    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('address_changed_at');
    }

    protected function user(string $id): PrUser
    {
        return PrUser::query()->findOrFail($id);
    }

    private static function duty(PrUser $user): PasskeyAccount
    {
        return new PasskeyAccount($user->id, $user->organization_id, $user->email, array_values(array_filter(explode(',', $user->groups))), $user->self_registered, $user->privileged, $user->role === 'admin',
            $user->emergency, $user->lock_reason !== null, $user->totp !== null ? $user->getAttribute('code_since') ?? $user->getAttribute('created_at') : null, $user->getAttribute('own_address_at'),
            $user->getAttribute('created_at'), $user->getAttribute('duty_since'), $user->getAttribute('privileged_since'), $user->getAttribute('unlocked_at'));
    }
}
