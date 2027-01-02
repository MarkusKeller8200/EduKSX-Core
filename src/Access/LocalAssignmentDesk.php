<?php

namespace EduKSX\Core\Access;

use Illuminate\Support\Str;

/**
 * Umsetzung von {@see AssignmentDesk} für die Tabellen des Core. Die Regeln setzt {@see Assignments} durch und schreibt
 * das Sicherheitsprotokoll; hier steht nur, welche Schritte eine Person angeboten bekommt.
 *
 * @internal
 */
final class LocalAssignmentDesk implements AssignmentDesk
{
    public function mayRead(AccessActor $who): bool
    {
        return self::can($who, AccessAdministration::ASSIGNMENTS_READ);
    }

    public function mayReview(AccessActor $who): bool
    {
        return self::can($who, AccessAdministration::APPROVALS_APPROVE) || self::can($who, AccessAdministration::APPROVALS_REVIEW);
    }

    public function mayRequest(AccessActor $who): bool
    {
        return self::can($who, AccessAdministration::ASSIGNMENTS_CREATE) && ! self::led($who);
    }

    public function roles(AccessActor $who): array
    {
        // eine Zusatzrolle braucht den Geltungsbereich ihrer Grundzuweisung; das Modul beantragt sie (Assignments::requestSupplement())
        $roles = [...array_diff(RoleCatalog::assignable(), SupplementaryRoles::keys()), ...array_keys(CustomRoles::parents($who->organizationId))];
        sort($roles);

        return array_combine($roles, $roles);
    }

    public function scopeTypes(AccessActor $who): array
    {
        return array_values(array_diff(ScopeTypes::keys(), ScopeTypes::HIDDEN));
    }

    public function pending(AccessActor $who): array
    {
        $versions = Assignments::versions($who->organizationId);
        $list = self::refusable(fn (): array => Assignments::pending($who->organizationId, $who->account));
        $approve = self::can($who, AccessAdministration::APPROVALS_APPROVE);
        $manage = self::can($who, AccessAdministration::DELEGATIONS_MANAGE);
        $led = self::led($who);

        return array_map(function (array $item) use ($versions, $approve, $manage, $led): AssignmentEntry {
            // eine Delegation bestätigt nur, wer zusätzlich Delegationen verwaltet (E30, E73)
            $steps = $item['own'] || ! $approve || ($item['delegation'] && ! $manage) ? [] : [...($led ? [] : [AssignmentStep::Approve]), AssignmentStep::Reject];

            return new AssignmentEntry($item['id'], (string) ($versions[$item['id']] ?? ''), $item['subject'], $item['function_role'], $item['scopes'],
                $item['valid_until'], 'requested', $steps, $item['sensitive']);
        }, $list);
    }

    public function assignments(AccessActor $who, string $account): array
    {
        $versions = Assignments::versions($who->organizationId, $account);
        $list = self::refusable(fn (): array => Assignments::listFor($who->organizationId, $account, $who->account));
        $rights = [
            'suspend' => self::can($who, AccessAdministration::ASSIGNMENTS_SUSPEND), 'revoke' => self::can($who, AccessAdministration::ASSIGNMENTS_REVOKE),
            'grant' => $this->mayRequest($who), 'led' => self::led($who), 'own' => Assignments::isSame($who->account, $account),
        ];

        return array_map(fn (array $item): AssignmentEntry => new AssignmentEntry($item['id'], (string) ($versions[$item['id']] ?? ''), $account,
            $item['function_role'], $item['scopes'], $item['valid_until'], $item['status'], self::steps($item['status'], $item['dormant']['reason'] ?? null, $rights),
            dormant: $item['dormant'] ?? null), $list);
    }

    public function request(AccessActor $who, AssignmentWish $wish): bool
    {
        if (! self::can($who, AccessAdministration::ASSIGNMENTS_CREATE)) {
            throw new StepRefused(StepReason::MissingRight);
        }
        if (! in_array($wish->scopeType, $this->scopeTypes($who), true)) {
            throw new StepRefused(StepReason::InvalidInput);   // nie auf einzelne Lernende oder Beziehungen
        }
        $value = $wish->scopeType === 'organization' ? $who->organizationId : (string) $wish->scopeValue;
        $id = self::refusable(fn (): string => Assignments::request(new Assignment(Assignment::PERSON, $wish->account, $who->organizationId, $wish->role, [],
            [$wish->scopeType => $value], $wish->from, $wish->until, $wish->basis), $who->account));

        return Assignments::state($id) === Assignments::ACTIVE;
    }

    public function step(AccessActor $who, string $id, AssignmentStep $step, string $version): void
    {
        $right = match ($step) {
            AssignmentStep::Approve, AssignmentStep::Reject => AccessAdministration::APPROVALS_APPROVE,
            AssignmentStep::Suspend, AssignmentStep::Resume => AccessAdministration::ASSIGNMENTS_SUSPEND,
            AssignmentStep::Reinstate => AccessAdministration::ASSIGNMENTS_CREATE,
            AssignmentStep::Revoke => AccessAdministration::ASSIGNMENTS_REVOKE,
        };
        if (! self::can($who, $right)) {
            throw new StepRefused(StepReason::MissingRight);
        }
        $assignment = Str::isUuid($id) ? Assignments::find($id) : null;
        if ($assignment === null || strtolower($assignment->organizationId) !== $who->organizationId) {
            throw new StepRefused(StepReason::NotFound);
        }
        if (preg_match('/^\d{1,18}$/D', $version) !== 1) {
            throw new StepRefused(StepReason::Changed);   // ohne gültigen Stand gilt der Eintrag als geändert (GV7)
        }
        $seen = (int) $version;
        self::refusable(fn () => match ($step) {
            AssignmentStep::Approve => Assignments::approve($id, $who->account, $seen),
            AssignmentStep::Reject => Assignments::reject($id, $who->account, $seen),
            AssignmentStep::Suspend => Assignments::suspend($id, $who->account, $seen),
            AssignmentStep::Resume => Assignments::resume($id, $who->account, $seen),
            AssignmentStep::Reinstate => Assignments::reinstate($id, $who->account, $seen),
            AssignmentStep::Revoke => Assignments::revoke($id, $who->account, $seen),
        });
    }

    /**
     * @param  array{suspend: bool, revoke: bool, grant: bool, led: bool, own: bool}  $rights
     * @return list<AssignmentStep>
     */
    private static function steps(string $status, ?string $dormant, array $rights): array
    {
        $steps = match (true) {
            // die eigene Sperre hebt niemand selbst auf (R32, R37), die eigene ruhende vergibt niemand selbst neu (MX6)
            $status === 'assignment_locked' => $rights['suspend'] && ! $rights['led'] && ! $rights['own'] ? [AssignmentStep::Resume] : [],
            in_array($status, ['effective', 'account_locked', 'role_locked', 'source_not_effective', 'not_yet_valid'], true) => $rights['suspend'] ? [AssignmentStep::Suspend] : [],
            $dormant !== null => $rights['grant'] && ! $rights['own'] && $dormant !== 'organization' ? [AssignmentStep::Reinstate] : [],
            default => null,
        };

        return $steps === null ? [] : [...$steps, ...($rights['revoke'] ? [AssignmentStep::Revoke] : [])];
    }

    private static function can(AccessActor $who, string $right): bool
    {
        return AccessAdmin::allowsAssignments($who->organizationId, $who->account, $right);
    }

    /** Führt EduKSX-Ident die Rollen der Organisation (MX9)? Dann vergibt hier niemand mehr. */
    private static function led(AccessActor $who): bool
    {
        return AccessState::connected() && IdentTransitions::concerns($who->organizationId);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $step
     * @return T
     *
     * @throws StepRefused
     */
    private static function refusable(callable $step): mixed
    {
        try {
            return $step();
        } catch (AssignmentRefused $e) {
            throw new StepRefused($e->reason);
        }
    }
}
