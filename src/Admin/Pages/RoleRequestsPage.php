<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Access\RoleRequestAccounts;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Admin\AdminPages;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Seite «Rollenanträge» (A4, E2-2 bis E2-4; #679) zu {@see RoleRequests}: nur die eigene Organisation, feste Feldliste. Der Grund kommt aus
 * einer festen Auswahl und ist nur bei offenen Anträgen da. Eine andere Person bestätigt, nie die begünstigte.
 *
 * Anträge der gemeinsamen Rechteverwaltung (`eduksx.access_admin`) behalten ihre eigene Seite; eine so vergebene Rolle gilt hier für die
 * ganze Organisation und ohne Befristung.
 *
 * @internal
 */
final class RoleRequestsPage extends PageContent
{
    public static function steps(): array
    {
        return ['request', 'approve', 'reject'];
    }

    public static function problems(string $ability): array
    {
        $rights = [config('eduksx.role_requests.request_ability'), config('eduksx.role_requests.confirm_ability')];

        return in_array($ability, $rights, true) ? [] : ['Seite «role_requests» verlangt das Recht aus eduksx.role_requests.request_ability oder confirm_ability.'];
    }

    public function data(Request $request): array
    {
        $me = self::account($request);
        $accounts = self::accounts();
        $organization = $this->organizationOf($request);
        $rank = array_flip(['pending', 'approved', 'rejected', 'expired']);
        $items = $this->query($organization)->orderByDesc('created_at')->limit(200)->get()
            ->sortBy(fn (RoleRequest $item): int => $rank[$item->status] ?? 9)->values();
        $names = [];
        $person = function (?string $id) use (&$names, $organization): ?array {
            return $id === null ? null : $names[$id] ??= ['id' => $id, 'name' => self::member($id, $organization)?->name];
        };
        $requests = Gate::allows((string) config('eduksx.role_requests.request_ability'));
        $confirms = Gate::allows((string) config('eduksx.role_requests.confirm_ability'));

        return ['role_requests' => [
            'items' => $items->map(function (RoleRequest $item) use ($person, $me, $requests, $confirms): array {
                $open = $item->isOpen();
                $own = self::same($item->requested_by_id, $me);
                $target = self::same($item->target_user_id, $me);

                return [
                    'id' => $item->id,
                    'person' => $person($item->target_user_id),
                    'role' => $item->requested_role,
                    'scope' => 'organization',
                    'valid_until' => null,
                    'requested_by' => $person($item->requested_by_id),
                    'requested_at' => $item->getAttribute('created_at')?->toIso8601ZuluString(),
                    'expires_at' => $item->expires_at->toIso8601ZuluString(),
                    'decided_at' => $item->decided_at?->toIso8601ZuluString(),
                    'status' => $item->status === 'pending' && ! $open ? 'expired' : $item->status,
                    'reason' => $open ? $item->getAttribute('reason') : null,
                    'can_approve' => $open && $confirms && ! $own && ! $target,
                    'can_reject' => $open && ! $target && ($confirms || ($own && $requests)),
                ];
            })->all(),
            'roles' => RoleRequests::roles(),
            'reasons' => self::reasons(),
            'can' => ['request' => $requests && RoleRequest::keepsReason(), 'confirm' => $confirms],
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        $service = app(RoleRequests::class);
        $actor = $request->user();
        abort_if($actor === null, 403);
        $organization = $this->organizationOf($request);
        if ($step === 'request') {
            $target = self::accounts()->find(self::text($request, 'account', 64));
            if ($target === null || ! $this->belongs($target, $organization)) {
                self::deny('account', (string) __('eduksx::admin.not_possible'));
            }
            $reason = $request->input('reason');
            if (! is_string($reason) || ! in_array($reason, RoleRequest::REASONS, true)) {
                self::deny('reason', (string) __('eduksx::admin.reason_missing'));
            }
            $service->request($actor, $target, self::text($request, 'role', 40), self::text($request, 'mandate_reference', 50), $reason);

            return null;
        }
        $id = self::text($request, 'id', 64);
        $item = Str::isUuid($id) ? $this->query($organization)->find($id) : null;
        if (! $item instanceof RoleRequest) {
            self::deny('request', (string) __('eduksx::admin.not_possible'));
        }
        $step === 'approve' ? $service->approve($actor, $item) : $service->reject($actor, $item);

        return null;
    }

    /** @return array<string, string> */
    private static function reasons(): array
    {
        $out = [];
        foreach (RoleRequest::REASONS as $reason) {
            $out[$reason] = (string) __('eduksx::admin.role_request_reasons.'.$reason);
        }

        return $out;
    }

    private static function accounts(): RoleRequestAccounts
    {
        abort_unless(app()->bound(RoleRequestAccounts::class), 503);

        return app(RoleRequestAccounts::class);
    }

    private function organizationOf(Request $request): ?string
    {
        $actor = $request->user();
        abort_if($actor === null, 403);
        $organization = self::accounts()->organizationId($actor);
        abort_if($organization === null && ! AdminPages::singleOrganization(), 403);

        return $organization;
    }

    private function belongs(Authenticatable $target, ?string $organization): bool
    {
        $other = self::accounts()->organizationId($target);

        return $organization === null ? $other === null : self::same($other, $organization);
    }

    /** @return Builder<RoleRequest> */
    private function query(?string $organization): Builder
    {
        return RoleRequest::query()->when($organization === null, fn (Builder $q) => $q->whereNull('organization_id'), fn (Builder $q) => $q->where('organization_id', $organization));
    }
}
