<?php

namespace EduKSX\Core\Tests\Feature\Events;

use EduKSX\Core\Federation\AccountReconciliation;

/** Kontomodell im Speicher mit Bestandsabgleich: Zugehörigkeiten, lokale Zuweisungen, Aufrufe. */
final class ReconciledAccounts extends LifecycleOnlyAccounts implements AccountReconciliation
{
    /** @var array<string, list<string>> */
    public array $memberships = [];

    /** @var array<string, true> Konto|Organisation */
    public array $local = [];

    public function memberships(array $accountIds): array
    {
        return array_intersect_key($this->memberships, array_flip($accountIds));
    }

    public ?string $failOn = null;

    public function hasLocalAssignment(string $accountId, string $organizationId): bool
    {
        if ($this->failOn === 'hasLocalAssignment') {
            throw new \RuntimeException('Fehler mit sub-geheim-0001 im Text');
        }

        return isset($this->local[$accountId.'|'.$organizationId]);
    }

    public function suspend(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['suspend', $accountId, (string) $organizationId];
    }

    public function release(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['release', $accountId, (string) $organizationId];
    }
}
