<?php

namespace EduKSX\Core\Tests\Fixtures;

use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\PasskeyEnforcementAccounts;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Kontomodell ohne Notfallkonten über den Core: Es nennt nur, wie viele bereit sind. */
final class PrResolver implements AccountResolver, PasskeyEnforcementAccounts
{
    public static int $ready = 2;

    public function readyEmergencyAccounts(): int
    {
        return self::$ready;
    }

    public function emergencyAccountsReady(): bool
    {
        return self::$ready >= 2;
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return $account instanceof PrUser && $account->emergency;
    }

    public function isExternal(Authenticatable $account): bool
    {
        return false;
    }

    public function revokeLocalSessions(Authenticatable $except): void {}

    public function activeAccountIds(): iterable
    {
        return [];
    }

    public function deactivate(string $accountId): void {}

    public function find(string $accountId): ?Authenticatable
    {
        return PrUser::query()->find($accountId);
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return $account instanceof PrUser && $account->privileged;
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return new Response;
    }
}
