<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Umsetzung von {@see ReviewDesk} für die Tabellen des Core. Die Regeln setzt {@see Assignments::review()} durch.
 *
 * @internal
 */
final class LocalReviewDesk implements ReviewDesk
{
    public function mayConfirm(AccessActor $who): bool
    {
        return AccessAdmin::allowsAssignments($who->organizationId, $who->account, AccessAdministration::REVIEWS_MANAGE);
    }

    public function deadline(AccessActor $who): DateTimeImmutable
    {
        return AssignmentReview::cycle()->deadline;
    }

    public function due(AccessActor $who): array
    {
        $versions = Assignments::versions($who->organizationId);
        try {
            $list = Assignments::reviewsDue($who->organizationId, $who->account);
        } catch (AssignmentRefused $e) {
            throw new StepRefused($e->reason);
        }

        return array_map(fn (array $item): ReviewEntry => new ReviewEntry($item['id'], (string) ($versions[$item['id']] ?? ''), $item['subject'],
            $item['function_role'], $item['scopes'], $item['state'] === Assignments::SUSPENDED, ! $item['own']), $list);
    }

    public function confirm(AccessActor $who, string $id, string $version): void
    {
        if (! $this->mayConfirm($who)) {
            throw new StepRefused(StepReason::MissingRight);
        }
        $assignment = Str::isUuid($id) ? Assignments::find($id) : null;
        if ($assignment === null || strtolower($assignment->organizationId) !== $who->organizationId) {
            throw new StepRefused(StepReason::NotFound);
        }
        if (preg_match('/^\d{1,18}$/D', $version) !== 1) {
            throw new StepRefused(StepReason::Changed);   // ohne gültigen Stand gilt der Eintrag als geändert (GV7)
        }
        try {
            Assignments::review($id, $who->account, (int) $version);
        } catch (AssignmentRefused $e) {
            throw new StepRefused($e->reason);
        }
    }
}
