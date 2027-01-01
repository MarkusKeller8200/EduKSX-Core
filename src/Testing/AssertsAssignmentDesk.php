<?php

namespace EduKSX\Core\Testing;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AssignmentDesk;
use EduKSX\Core\Access\AssignmentEntry;
use EduKSX\Core\Access\AssignmentStep;
use EduKSX\Core\Access\AssignmentWish;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\StepRefused;
use EduKSX\Core\Data\Days;

/**
 * Gemeinsame Tests für jede Umsetzung von {@see AssignmentDesk} (F138, #516). Jede Prüfung braucht eine frische
 * Ausgangslage, also je einen eigenen Test:
 *
 *     final class PortalAssignmentDeskTest extends TestCase
 *     {
 *         use RefreshDatabase, \EduKSX\Core\Testing\AssertsAssignmentDesk;
 *
 *         public function test_rights(): void { $this->assertDeskChecksRights($this->scene()); }
 *         public function test_organization(): void { $this->assertDeskKeepsOrganizationsApart($this->scene()); }
 *         public function test_second_person(): void { $this->assertDeskNeedsSecondPerson($this->scene()); }
 *         public function test_own_account(): void { $this->assertDeskProtectsOwnAccount($this->scene()); }
 *         public function test_last_admin(): void { $this->assertDeskKeepsLastAdmin($this->scene()); }
 *         public function test_pupils(): void { $this->assertDeskHidesSinglePupils($this->scene()); }
 *         public function test_version(): void { $this->assertDeskDetectsChanges($this->scene()); }
 *     }
 *
 * @experimental
 */
trait AssertsAssignmentDesk
{
    /** GV2: Ohne Recht gibt es keine Einsicht und keinen Schritt. */
    public function assertDeskChecksRights(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $entry = $this->deskGrant($scene);
        foreach ([$desk->mayRead($scene->bystander), $desk->mayReview($scene->bystander), $desk->mayRequest($scene->bystander)] as $may) {
            $this->assertFalse($may, 'Ein Konto ohne Recht bekommt die Rechteverwaltung angeboten.');
        }
        $before = ($scene->views)();
        $this->assertDeskRefuses([StepReason::MissingRight], fn () => $desk->assignments($scene->bystander, $scene->account));
        $this->assertDeskRefuses([StepReason::MissingRight], fn () => $desk->pending($scene->bystander));
        $denied = ($scene->views)();
        $this->assertSame($before['denied'] + 2, $denied['denied'], 'Eine abgewiesene Einsicht steht nicht im Protokoll.');
        $desk->assignments($scene->admin, $scene->account);
        $desk->pending($scene->admin);
        $this->assertSame($denied['ok'] + 2, ($scene->views)()['ok'], 'Eine Einsicht steht nicht im Protokoll.');
        $this->assertDeskRefuses([StepReason::MissingRight], fn () => $desk->request($scene->bystander, $this->deskWish($scene, $scene->bystander->account, $scene->role)));
        foreach (AssignmentStep::cases() as $step) {
            $this->assertDeskRefuses([StepReason::MissingRight], fn () => $desk->step($scene->bystander, $entry->id, $step, $entry->version));
        }
        $this->assertSame([], $desk->assignments($scene->admin, $scene->bystander->account), 'Ein Konto ohne Recht hat sich eine Rolle gegeben.');
        $this->assertEquals($entry, $this->deskEntry($scene, $scene->admin, $scene->account, $scene->role), 'Ein Schritt ohne Recht hat etwas geändert.');
    }

    /** GV1: Eine andere Organisation sieht den Eintrag nicht und kann nichts an ihm tun. */
    public function assertDeskKeepsOrganizationsApart(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $entry = $this->deskGrant($scene);
        $desk->request($scene->admin, $this->deskWish($scene, $scene->bystander->account, $scene->sensitiveRole));
        $this->assertNotSame([], $desk->pending($scene->admin));
        $this->assertSame([], $desk->pending($scene->foreign), 'Eine andere Organisation sieht den Antrag.');
        $this->assertSame([], $desk->assignments($scene->foreign, $scene->account), 'Eine andere Organisation sieht die Zuweisung.');
        foreach (AssignmentStep::cases() as $step) {
            $this->assertDeskRefuses([StepReason::NotFound], fn () => $desk->step($scene->foreign, $entry->id, $step, $entry->version));
        }
        $this->assertEquals($entry, $this->deskEntry($scene, $scene->admin, $scene->account, $scene->role), 'Eine andere Organisation hat etwas geändert.');
    }

    /** GV2, GV3: Eine sensible Rolle wird erst mit einer zweiten Person wirksam. */
    public function assertDeskNeedsSecondPerson(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $this->assertFalse($desk->request($scene->admin, $this->deskWish($scene, $scene->account, $scene->sensitiveRole)), 'Eine sensible Rolle gilt ohne zweite Person.');
        $own = $this->deskPending($scene, $scene->admin, $scene->account);
        $this->assertSame('requested', $own->status);
        $this->assertFalse($own->offers(AssignmentStep::Approve), 'Wer beantragt hat, bekommt das Genehmigen angeboten.');
        $this->assertDeskRefuses([StepReason::SecondPerson, StepReason::OwnAccount], fn () => $desk->step($scene->admin, $own->id, AssignmentStep::Approve, $own->version));

        $other = $this->deskPending($scene, $scene->second, $scene->account);
        $this->assertTrue($other->offers(AssignmentStep::Approve), 'Die zweite Person bekommt das Genehmigen nicht angeboten.');
        $desk->step($scene->second, $other->id, AssignmentStep::Approve, $other->version);
        $this->assertSame('effective', $this->deskEntry($scene, $scene->admin, $scene->account, $scene->sensitiveRole)->status);

        // auch die begünstigte Person genehmigt nicht, was eine andere für sie beantragt hat
        $this->assertFalse($desk->request($scene->second, $this->deskWish($scene, $scene->admin->account, $scene->sensitiveRole)));
        $for = $this->deskPending($scene, $scene->admin, $scene->admin->account);
        $this->assertFalse($for->offers(AssignmentStep::Approve), 'Die begünstigte Person bekommt das Genehmigen angeboten.');
        $this->assertDeskRefuses([StepReason::OwnAccount, StepReason::SecondPerson], fn () => $desk->step($scene->admin, $for->id, AssignmentStep::Approve, $for->version));
    }

    /** GV2: Niemand gibt sich selbst eine Rolle oder hebt die eigene Sperre auf. */
    public function assertDeskProtectsOwnAccount(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        try {
            $this->assertFalse($desk->request($scene->admin, $this->deskWish($scene, $scene->admin->account, $scene->role)), 'Eine Rolle für das eigene Konto gilt sofort.');
            $entry = $this->deskPending($scene, $scene->admin, $scene->admin->account);
            $this->assertFalse($entry->offers(AssignmentStep::Approve));
            $this->assertDeskRefuses([StepReason::OwnAccount, StepReason::SecondPerson], fn () => $desk->step($scene->admin, $entry->id, AssignmentStep::Approve, $entry->version));
        } catch (StepRefused $e) {
            $this->assertSame(StepReason::OwnAccount, $e->reason);
        }

        // die gesperrte Rolle der zweiten Admin-Person hebt nur jemand anderes auf
        $desk->request($scene->admin, $this->deskWish($scene, $scene->second->account, $scene->role));
        $entry = $this->deskEntry($scene, $scene->admin, $scene->second->account, $scene->role);
        $desk->step($scene->admin, $entry->id, AssignmentStep::Suspend, $entry->version);
        $locked = $this->deskEntry($scene, $scene->second, $scene->second->account, $scene->role);
        $this->assertSame('assignment_locked', $locked->status);
        $this->assertFalse($locked->offers(AssignmentStep::Resume), 'Die eigene Sperre lässt sich nach der Anzeige aufheben.');
        $this->assertDeskRefuses([StepReason::OwnAccount], fn () => $desk->step($scene->second, $locked->id, AssignmentStep::Resume, $locked->version));
        $desk->step($scene->admin, $locked->id, AssignmentStep::Resume, $locked->version);
        $this->assertSame('effective', $this->deskEntry($scene, $scene->admin, $scene->second->account, $scene->role)->status);
    }

    /** Die letzte Admin-Person der Organisation bleibt. */
    public function assertDeskKeepsLastAdmin(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $second = $this->deskEntry($scene, $scene->admin, $scene->second->account, $scene->adminRole);
        $desk->step($scene->admin, $second->id, AssignmentStep::Revoke, $second->version);
        $last = $this->deskEntry($scene, $scene->admin, $scene->admin->account, $scene->adminRole);
        $this->assertDeskRefuses([StepReason::LastAdmin, StepReason::OwnAccount], fn () => $desk->step($scene->admin, $last->id, AssignmentStep::Revoke, $last->version));
        $this->assertSame('effective', $this->deskEntry($scene, $scene->admin, $scene->admin->account, $scene->adminRole)->status);
    }

    /** GV7: Mit einem veralteten Stand geschieht nichts. */
    public function assertDeskDetectsChanges(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $seen = $this->deskGrant($scene);
        $this->assertDeskRefuses([StepReason::Changed], fn () => $desk->step($scene->admin, $seen->id, AssignmentStep::Suspend, ''));
        $before = ($scene->views)()['steps'];
        $desk->step($scene->second, $seen->id, AssignmentStep::Suspend, $seen->version);
        $this->assertSame($before + 1, ($scene->views)()['steps'], 'Der Schritt steht nicht im Protokoll.');
        $now = $this->deskEntry($scene, $scene->admin, $scene->account, $scene->role);
        $this->assertNotSame($seen->version, $now->version, 'Der Stand ändert sich mit einem Schritt nicht.');
        $this->assertDeskRefuses([StepReason::Changed], fn () => $desk->step($scene->admin, $seen->id, AssignmentStep::Revoke, $seen->version));
        $this->assertEquals($now, $this->deskEntry($scene, $scene->admin, $scene->account, $scene->role));
        $desk->step($scene->admin, $now->id, AssignmentStep::Revoke, $now->version);
        $this->assertFalse($this->deskEntry($scene, $scene->admin, $scene->account, $scene->role, true)?->offers(AssignmentStep::Resume) ?? false);

        $desk->request($scene->admin, $this->deskWish($scene, $scene->bystander->account, $scene->sensitiveRole));
        $request = $this->deskPending($scene, $scene->second, $scene->bystander->account);
        foreach ([AssignmentStep::Approve, AssignmentStep::Reject] as $step) {
            $this->assertDeskRefuses([StepReason::Changed], fn () => $desk->step($scene->second, $request->id, $step, ''));
        }
        $this->assertEquals($request, $this->deskPending($scene, $scene->second, $scene->bystander->account));
    }

    /** Einzelne Lernende und Beziehungen lassen sich hier weder wählen noch erkennen. */
    public function assertDeskHidesSinglePupils(AssignmentDeskScene $scene): void
    {
        $desk = $scene->desk;
        $this->assertSame([], array_intersect($desk->scopeTypes($scene->admin), ScopeTypes::HIDDEN));
        $now = CarbonImmutable::now('UTC');
        foreach (ScopeTypes::HIDDEN as $type) {
            $this->assertDeskRefuses([StepReason::InvalidInput], fn () => $desk->request($scene->admin,
                new AssignmentWish($scene->account, $scene->role, $type, 'kind-1', $now->startOfDay(), $now->addMonth())));
        }
        if ($scene->pupil !== null) {
            $entries = $desk->assignments($scene->admin, $scene->pupil['account']);
            $this->assertNotSame([], $entries);
            $this->assertDeskEntriesConform($entries);
            $this->assertStringNotContainsString($scene->pupil['value'], (string) json_encode($entries), 'Die Liste nennt das einzelne Kind.');
        }
    }

    /**
     * Einzelne Lernende und Beziehungen stehen nie mit ihrem Wert in einer Liste.
     *
     * @param  list<AssignmentEntry>  $entries
     */
    public function assertDeskEntriesConform(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->assertContains($entry->status, AssignmentEntry::STATUSES);
            $this->assertNotSame('', $entry->version);
            foreach (array_intersect_key($entry->scopes, array_flip(ScopeTypes::HIDDEN)) as $type => $value) {
                $this->assertSame(AssignmentEntry::NOT_SHOWN, $value, "Der Geltungsbereich «{$type}» steht mit seinem Wert in der Liste.");
            }
        }
    }

    /** @param  list<StepReason>  $reasons */
    protected function assertDeskRefuses(array $reasons, Closure $step): void
    {
        try {
            $step();
        } catch (StepRefused $e) {
            $this->assertContains($e->reason, $reasons, 'Abgewiesen mit einem anderen Grund: '.$e->reason->value);

            return;
        }
        $this->fail('Der Schritt müsste abgewiesen werden: '.implode(', ', array_map(fn (StepReason $reason): string => $reason->value, $reasons)));
    }

    private function deskWish(AssignmentDeskScene $scene, string $account, string $role): AssignmentWish
    {
        $now = CarbonImmutable::now('UTC');

        return new AssignmentWish($account, $role, 'organization', null, Days::from(null), Days::until(Days::of($now->addMonths(3))));
    }

    private function deskGrant(AssignmentDeskScene $scene): AssignmentEntry
    {
        $this->assertTrue($scene->desk->request($scene->admin, $this->deskWish($scene, $scene->account, $scene->role)), 'Die gewöhnliche Rolle müsste sofort gelten.');

        return $this->deskEntry($scene, $scene->admin, $scene->account, $scene->role);
    }

    /** @phpstan-return ($optional is true ? AssignmentEntry|null : AssignmentEntry) */
    private function deskEntry(AssignmentDeskScene $scene, AccessActor $who, string $account, string $role, bool $optional = false): ?AssignmentEntry
    {
        $entries = $scene->desk->assignments($who, $account);
        $this->assertDeskEntriesConform($entries);
        foreach ($entries as $entry) {
            if ($entry->role === $role) {
                return $entry;
            }
        }

        return $optional ? null : $this->fail("Die Rolle «{$role}» steht nicht in der Liste.");
    }

    private function deskPending(AssignmentDeskScene $scene, AccessActor $who, string $account): AssignmentEntry
    {
        $entries = $scene->desk->pending($who);
        $this->assertDeskEntriesConform($entries);
        foreach ($entries as $entry) {
            if ($entry->account === $account) {
                return $entry;
            }
        }
        $this->fail('Der Antrag steht nicht in der Liste.');
    }
}
