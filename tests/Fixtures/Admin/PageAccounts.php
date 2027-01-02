<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use DateTimeInterface;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\RoleRequestAccounts;
use EduKSX\Core\Accounts\AccountRank;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use Illuminate\Contracts\Auth\Authenticatable;

final class PageAccounts implements ManagedAccounts, RoleRequestAccounts
{
    public function find(string $id, bool $lock = false): ?Authenticatable
    {
        return PageUser::query()->find($id);
    }

    public function role(Authenticatable $account): string
    {
        return (string) $account->role;
    }

    public function assignRole(Authenticatable $account, string $role): void
    {
        $account->forceFill(['role' => $role])->save();
    }

    public function roleChangedAt(Authenticatable $account): ?DateTimeInterface
    {
        return null;
    }

    public function createdBy(Authenticatable $account): ?string
    {
        return null;
    }

    public function organizationId(Authenticatable $account): ?string
    {
        return $account->organization_id;
    }

    public function isActive(Authenticatable $account): bool
    {
        return $account->lock_reason === null;
    }

    public function hasRight(string $accountId, string $right, ?string $organizationId): bool
    {
        $user = PageUser::query()->findOrFail($accountId);

        return $user->organization_id === $organizationId && in_array($right, Abilities::forRoles(explode(',', $user->role)), true);
    }

    /** Liefert absichtlich zu viel: Die Organisation prüft auch der Core. */
    public function accounts(?string $organizationId): iterable
    {
        return PageUser::query()->orderBy('id')->get()->map(self::present(...))->all();
    }

    public function account(string $accountId, ?string $organizationId): ?ManagedAccount
    {
        $user = PageUser::query()->find($accountId);

        return $user === null ? null : self::present($user);
    }

    public function compareRights(Authenticatable $actor, string $accountId): int
    {
        return self::rank($actor) <=> self::rank(PageUser::query()->findOrFail($accountId));
    }

    public function isLastAdministrator(string $accountId, ?string $organizationId): bool
    {
        return false;
    }

    public function lock(string $accountId, string $reason): void
    {
        PageUser::query()->findOrFail($accountId)->forceFill(['lock_reason' => $reason])->save();
    }

    public function unlock(string $accountId): void
    {
        PageUser::query()->findOrFail($accountId)->forceFill(['lock_reason' => null])->save();
    }

    public function clearSecondFactor(string $accountId): void {}

    public function verifyPassword(string $accountId, string $password): bool
    {
        return false;
    }

    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface
    {
        return null;
    }

    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface
    {
        return null;
    }

    private static function rank(PageUser $user): int
    {
        return AccountRank::of($user->id, Abilities::forRoles(explode(',', $user->role)));
    }

    private static function present(PageUser $user): ManagedAccount
    {
        return new ManagedAccount($user->id, $user->organization_id, $user->name, $user->id.'@schule.example', [$user->role], $user->lock_reason !== null, $user->lock_reason,
            false, self::rank($user) > AccountRank::NORMAL, false, true);
    }
}
