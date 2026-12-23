<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\WakesMemberships;
use RuntimeException;

/** Kontomodell im Speicher, das ein Konto nach dem Ende der Zugehörigkeit sperrt und bis zur Prüfung aufbewahrt (GR11, #502). */
final class LockingAccounts extends ReconciledAccounts implements WakesMemberships
{
    /** @var array<string, array<string, CarbonImmutable>> Konto → Organisation → letzter Anlass */
    public array $locked = [];

    public bool $failWaking = false;

    public function removeMembership(string $accountId, string $organizationId): void
    {
        parent::removeMembership($accountId, $organizationId);
        $this->memberships[$accountId] = array_values(array_diff($this->memberships[$accountId] ?? [], [$organizationId]));
        $this->locked[$accountId][$organizationId] = CarbonImmutable::now();
    }

    public function lockedMemberships(array $accountIds): array
    {
        return array_map(array_keys(...), array_intersect_key($this->locked, array_flip($accountIds)));
    }

    public function wakeMemberships(string $organizationId, array $accountIds, CarbonImmutable $before): array
    {
        if ($this->failWaking) {
            throw new RuntimeException('Fehler mit sub-geheim-0001 im Text');
        }
        $woken = [];
        foreach ($accountIds as $accountId) {
            $since = $this->locked[$accountId][$organizationId] ?? null;
            if ($since !== null && $since->lessThan($before)) {
                unset($this->locked[$accountId][$organizationId]);
                $this->memberships[$accountId][] = $organizationId;
                $this->calls[] = ['wakeMemberships', $accountId, $organizationId];
                $woken[] = $accountId;
            }
        }

        return $woken;
    }
}
