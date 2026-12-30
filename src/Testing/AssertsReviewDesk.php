<?php

namespace EduKSX\Core\Testing;

use Closure;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AssignmentEntry;
use EduKSX\Core\Access\ReviewDesk;
use EduKSX\Core\Access\ReviewEntry;
use EduKSX\Core\Access\ScopeTypes;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\StepRefused;

/**
 * Gemeinsame Tests für jede Umsetzung von {@see ReviewDesk} (F138, #516). Jede Prüfung braucht eine frische Ausgangslage,
 * also je einen eigenen Test, wie bei {@see AssertsAssignmentDesk}.
 *
 * @experimental
 */
trait AssertsReviewDesk
{
    /** GV2: Ohne Recht keine Einsicht und keine Bestätigung; jede Einsicht steht im Protokoll. */
    public function assertReviewChecksRights(ReviewDeskScene $scene): void
    {
        $desk = $scene->desk;
        $before = ($scene->views)();
        $entry = $this->reviewEntry($scene, $scene->admin, $scene->account);
        $this->assertFalse($desk->mayConfirm($scene->bystander), 'Ein Konto ohne Recht bekommt die Überprüfung angeboten.');
        $this->assertReviewRefuses([StepReason::MissingRight], fn () => $desk->due($scene->bystander));
        $this->assertSame([...$before, 'ok' => $before['ok'] + 1, 'denied' => $before['denied'] + 1], ($scene->views)(), 'Eine Einsicht steht nicht im Protokoll.');
        $this->assertReviewRefuses([StepReason::MissingRight], fn () => $desk->confirm($scene->bystander, $entry->id, $entry->version));
        $this->assertEquals($entry, $this->reviewEntry($scene, $scene->admin, $scene->account));
    }

    /** GV1: Eine andere Organisation sieht den Eintrag nicht und bestätigt ihn nicht. */
    public function assertReviewKeepsOrganizationsApart(ReviewDeskScene $scene): void
    {
        $entry = $this->reviewEntry($scene, $scene->admin, $scene->account);
        $this->assertTrue($scene->desk->mayConfirm($scene->foreign));
        $this->assertNotContains($entry->id, array_map(fn (ReviewEntry $other): string => $other->id, $scene->desk->due($scene->foreign)));
        $this->assertReviewRefuses([StepReason::NotFound], fn () => $scene->desk->confirm($scene->foreign, $entry->id, $entry->version));
        $this->assertEquals($entry, $this->reviewEntry($scene, $scene->admin, $scene->account));
    }

    /** GV2: Die eigene Rolle bestätigt eine andere Person. */
    public function assertReviewProtectsOwnAccount(ReviewDeskScene $scene): void
    {
        $own = $this->reviewEntry($scene, $scene->admin, $scene->admin->account);
        $this->assertFalse($own->confirmable, 'Die eigene Rolle lässt sich nach der Anzeige bestätigen.');
        $this->assertReviewRefuses([StepReason::OwnAccount], fn () => $scene->desk->confirm($scene->admin, $own->id, $own->version));
        $other = $this->reviewEntry($scene, $scene->second, $scene->admin->account);
        $this->assertTrue($other->confirmable);
        $before = ($scene->views)()['steps'];
        $scene->desk->confirm($scene->second, $other->id, $other->version);
        $this->assertSame($before + 1, ($scene->views)()['steps'], 'Die Bestätigung steht nicht im Protokoll.');
        $this->assertReviewRefuses([StepReason::Changed], fn () => $scene->desk->confirm($scene->second, $other->id, $other->version));
        $this->assertNull($this->reviewEntry($scene, $scene->second, $scene->admin->account, true), 'Bestätigt, aber noch in der Liste.');
    }

    /** GV7: Mit einem veralteten Stand geschieht nichts. */
    public function assertReviewDetectsChanges(ReviewDeskScene $scene): void
    {
        $entry = $this->reviewEntry($scene, $scene->admin, $scene->account);
        $this->assertReviewRefuses([StepReason::Changed], fn () => $scene->desk->confirm($scene->admin, $entry->id, ''));
        $this->assertEquals($entry, $this->reviewEntry($scene, $scene->admin, $scene->account));
        ($scene->change)();
        $this->assertReviewRefuses([StepReason::Changed], fn () => $scene->desk->confirm($scene->admin, $entry->id, $entry->version));
    }

    /** Listen nennen nur, dass es um ein einzelnes Kind geht. */
    public function assertReviewHidesSinglePupils(ReviewDeskScene $scene): void
    {
        $entries = $scene->desk->due($scene->admin);
        $this->assertNotSame([], $entries);
        foreach ($entries as $entry) {
            foreach (array_intersect_key($entry->scopes, array_flip(ScopeTypes::HIDDEN)) as $type => $value) {
                $this->assertSame(AssignmentEntry::NOT_SHOWN, $value, "Der Geltungsbereich «{$type}» steht mit seinem Wert in der Liste.");
            }
        }
        if ($scene->pupil !== null) {
            $this->reviewEntry($scene, $scene->admin, $scene->pupil['account']);
            $this->assertStringNotContainsString($scene->pupil['value'], (string) json_encode($entries), 'Die Liste nennt das einzelne Kind.');
        }
    }

    /** @param  list<StepReason>  $reasons */
    protected function assertReviewRefuses(array $reasons, Closure $step): void
    {
        try {
            $step();
        } catch (StepRefused $e) {
            $this->assertContains($e->reason, $reasons, 'Abgewiesen mit einem anderen Grund: '.$e->reason->value);

            return;
        }
        $this->fail('Der Schritt müsste abgewiesen werden: '.implode(', ', array_map(fn (StepReason $reason): string => $reason->value, $reasons)));
    }

    /** @phpstan-return ($optional is true ? ReviewEntry|null : ReviewEntry) */
    private function reviewEntry(ReviewDeskScene $scene, AccessActor $who, string $account, bool $optional = false): ?ReviewEntry
    {
        foreach ($scene->desk->due($who) as $entry) {
            if ($entry->account === $account) {
                return $entry;
            }
        }

        return $optional ? null : $this->fail("Für «{$account}» ist nichts zu bestätigen.");
    }
}
