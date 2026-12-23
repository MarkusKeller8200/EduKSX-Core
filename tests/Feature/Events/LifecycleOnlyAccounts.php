<?php

namespace EduKSX\Core\Tests\Feature\Events;

use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Identity;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/** Kontomodell ohne Bestandsabgleich: nur Ereignisse. */
class LifecycleOnlyAccounts implements AccountLifecycle, AccountResolver
{
    public function find(string $accountId): ?Authenticatable
    {
        return new GenericUser(['id' => $accountId]);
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
        return false;
    }

    public function verifyPassword(Authenticatable $account, #[\SensitiveParameter] string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, #[\SensitiveParameter] string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return new RedirectResponse('/start');
    }

    /** @var list<list<string>> */
    public array $calls = [];

    public function lock(string $accountId): void
    {
        $this->calls[] = ['lock', $accountId];
    }

    public function delete(string $accountId): void
    {
        $this->calls[] = ['delete', $accountId];
    }

    public function removeMembership(string $accountId, string $organizationId): void
    {
        $this->calls[] = ['removeMembership', $accountId, $organizationId];
    }

    public function removeOrganization(string $organizationId): void
    {
        $this->calls[] = ['removeOrganization', $organizationId];
    }
}
