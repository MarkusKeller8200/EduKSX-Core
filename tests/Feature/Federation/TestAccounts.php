<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Identity;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Konten des Moduls als Ersatz im Speicher; alle Werte erfunden. */
class TestAccounts implements AccountResolver
{
    public ?string $provisionAs = null;

    /** @param  list<array<string, mixed>>  $accounts */
    public function __construct(private array $accounts) {}

    public function find(string $accountId): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['id'] === $accountId) {
                return new GenericUser($account);
            }
        }

        return $accountId === $this->provisionAs ? new GenericUser(['id' => $accountId]) : null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['login'] === $login) {
                return new GenericUser($account);
            }
        }

        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return (bool) ($account->locked ?? false);
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return isset($account->password) && hash_equals((string) $account->password, $password);
    }

    public function verifySecondFactor(Authenticatable $account, string $code): bool
    {
        return isset($account->code) && hash_equals((string) $account->code, $code);
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return $this->provisionAs !== null ? new GenericUser(['id' => $this->provisionAs]) : null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return redirect('/start/'.$account->getAuthIdentifier());
    }
}
