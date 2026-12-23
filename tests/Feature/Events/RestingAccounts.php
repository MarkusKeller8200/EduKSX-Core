<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\RestsAccounts;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;

/** Kontomodell ohne Organisation beim Konto; die Wege mit Organisation dürfen nie laufen. */
final class RestingAccounts extends LifecycleOnlyAccounts implements ManagesIdentityLinks, RestsAccounts
{
    /** @var list<string> */
    public array $fromIdent = [];

    /** @var array<string, CarbonImmutable> Konto → letzter Anlass zum Ruhen */
    public array $resting = [];

    public ?Closure $onRest = null;

    public ?Closure $onWakeResting = null;

    public function isLocked(Authenticatable $account): bool
    {
        return isset($this->resting[(string) $account->getAuthIdentifier()]);
    }

    public function createdFromIdent(array $accountIds): array
    {
        return array_values(array_intersect($accountIds, $this->fromIdent));
    }

    public function rest(string $accountId): void
    {
        $this->resting[$accountId] = CarbonImmutable::now();
        $this->calls[] = ['rest', $accountId];
        ($this->onRest ?? fn () => null)();
    }

    public function wakeResting(array $accountIds, CarbonImmutable $before): array
    {
        ($this->onWakeResting ?? fn () => null)();
        $woken = array_keys(array_filter(array_intersect_key($this->resting, array_flip($accountIds)), fn (CarbonImmutable $last): bool => $last->lessThan($before)));
        array_map($this->wake(...), $woken);

        return $woken;
    }

    public function wake(string $accountId): void
    {
        unset($this->resting[$accountId]);
        $this->calls[] = ['wake', $accountId];
    }

    public function endingLink(string $accountId, string $provider): void
    {
        $this->calls[] = ['endingLink', $accountId];
    }

    public function hasOtherLogin(Authenticatable $account, string $provider): bool
    {
        return true;
    }

    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool
    {
        return false;
    }

    public function linkChanged(Authenticatable $account, string $provider, string $change): void
    {
        $this->calls[] = ['linkChanged', (string) $account->getAuthIdentifier(), $change];
    }

    public function suspend(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['suspend', $accountId, (string) $organizationId];
    }

    public function release(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['release', $accountId, (string) $organizationId];
    }

    public function memberships(array $accountIds): array
    {
        throw new LogicException('Das Modul führt keine Zugehörigkeiten.');
    }

    public function hasLocalAssignment(string $accountId, string $organizationId): bool
    {
        throw new LogicException('Das Modul führt keine Zugehörigkeiten.');
    }
}
