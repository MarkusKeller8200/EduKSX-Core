<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountRights;
use EduKSX\Core\Accounts\FactorReset;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\RequestCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Seite «Benutzer und Konten» (A3, E2-1; #679): Konten der eigenen Organisation mit fester Feldliste, Sperren und Zurücksetzen nach Rang
 * ({@see AccountManagement}). Der Rang eines Kontos steht nie in den Daten (ZF8).
 *
 * @internal
 */
final class AccountsPage extends PageContent
{
    public static function steps(): array
    {
        return ['lock', 'unlock', 'reset', 'confirm', 'reject'];
    }

    public static function problems(string $ability): array
    {
        return $ability === AccountRights::VIEW ? [] : ['Seite «accounts» verlangt das Recht «'.AccountRights::VIEW.'».'];
    }

    public function data(Request $request): array
    {
        $me = self::account($request);
        $management = self::management();
        $reset = Gate::allows(AccountRights::RESET_FACTOR);

        return ['accounts' => [
            'items' => array_map(fn (ManagedAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'email' => $account->email,
                'roles' => $account->roles,
                'locked' => $account->locked,
                'lock_reason' => $account->lockReason,
                'second_factor' => $account->secondFactor,
                'own' => self::same($account->id, $me),
            ], $management->accounts($request)),
            'pending_resets' => ! $reset ? [] : $management->pendingResets($request)->map(fn (FactorReset $case): array => [
                'id' => $case->id,
                'account_id' => $case->account_id,
                'own_request' => self::same($case->requested_by_id, $me),
                'requested_at' => $case->created_at?->toIso8601ZuluString(),
                'expires_at' => $case->expires_at->toIso8601ZuluString(),
            ])->values()->all(),
            'lock_reasons' => AccountManagement::LOCK_REASONS,
            'request_checks' => array_combine(array_column(RequestCheck::cases(), 'value'), array_map(fn (RequestCheck $check): string => $check->label(), RequestCheck::cases())),
            'can' => ['lock' => Gate::allows(AccountRights::LOCK), 'reset' => $reset],
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        $management = self::management();
        $id = self::text($request, 'id', 64);
        $check = $request->input('check');
        $check = is_string($check) ? RequestCheck::tryFrom($check) : null;
        switch ($step) {
            case 'lock':
                $management->lock($request, $id, self::text($request, 'reason', 40));

                return null;
            case 'unlock':
                $management->unlock($request, $id, $check);

                return null;
            case 'reset':
                return ['reset' => $management->resetFactor($request, $id, $request->boolean('with_code'), $check)];
            case 'confirm':
                return ['reset' => ['status' => 'issued', ...$management->confirmReset($request, $id)]];
            default:
                $management->rejectReset($request, $id);

                return null;
        }
    }

    private static function management(): AccountManagement
    {
        abort_unless(app()->bound(ManagedAccounts::class), 503);
        $actor = request()->user();
        abort_if($actor === null, 403);
        self::assertCurrent(app(ManagedAccounts::class)->organizationId($actor));

        return app(AccountManagement::class);
    }
}
