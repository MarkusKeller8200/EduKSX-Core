<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceAccountToken;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Seite «Servicekonten» (A5, E2-5; #679) zu {@see ServiceAccounts}: die eigenen oder, mit dem Recht dafür, alle der eigenen Organisation.
 * Ein Token steht nur in der Antwort auf seinen Schritt; gespeichert ist der Hash. Jeder Schritt steht in `service_account_audit`.
 *
 * @internal
 */
final class ServiceAccountsPage extends PageContent
{
    public static function steps(): array
    {
        return ['create', 'token', 'rotate', 'revoke', 'scopes', 'enable', 'disable', 'responsible', 'deputy', 'deputy-remove', 'accept'];
    }

    public static function problems(string $ability): array
    {
        return $ability === config('eduksx.service_accounts.ability') ? [] : ['Seite «service_accounts» verlangt das Recht aus eduksx.service_accounts.ability.'];
    }

    public function data(Request $request): array
    {
        $me = self::account($request);
        $organization = AdminPages::organization();
        $accounts = $this->visible($request, $organization)->with('tokens')->orderBy('name')->get();
        $names = [];
        $person = function (?string $id) use (&$names, $organization, $me): ?array {
            return $id === null ? null : $names[$id] ??= ['id' => $id, 'own' => self::same($id, $me), 'name' => self::member($id, $organization)?->name];
        };

        return ['service_accounts' => [
            'items' => $accounts->map(fn (ServiceAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'purpose' => $account->purpose,
                'active' => $account->isActive(),
                'resting' => $account->isResting(),
                'scopes' => ServiceAccounts::current($account->scopes),
                'responsible' => $person($account->responsible_user_id),
                'deputy' => $person($account->getAttribute('deputy_user_id')),
                'proposed' => $person($account->getAttribute('responsible_proposed_id')),
                'tokens' => $account->tokens->sortByDesc('expires_at')->values()->map(fn (ServiceAccountToken $token): array => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'prefix' => $token->prefix,
                    'expires_at' => $token->expires_at->toIso8601ZuluString(),
                    'last_used_at' => $token->last_used_at?->toIso8601ZuluString(),
                    'revoked_at' => $token->revoked_at?->toIso8601ZuluString(),
                    'usable' => $token->isUsable(),
                ])->all(),
            ])->values()->all(),
            'proposals' => $this->proposals($me, $organization)->get()->map(fn (ServiceAccount $account): array => [
                'id' => $account->id, 'name' => $account->name, 'purpose' => $account->purpose, 'scopes' => ServiceAccounts::current($account->scopes),
            ])->values()->all(),
            'scopes' => ServiceAccounts::scopes(),
            'max_days' => ServiceAccounts::MAX_DAYS,
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        $actor = $request->user();
        abort_if($actor === null, 403);
        $service = app(ServiceAccounts::class);
        try {
            return $this->perform($request, $step, $actor, $service);
        } catch (ServiceAccountDenied $e) {
            self::deny('service_account', $e->getMessage());
        }
    }

    /** @return array<string, mixed>|null */
    private function perform(Request $request, string $step, Authenticatable $actor, ServiceAccounts $service): ?array
    {
        $organization = AdminPages::organization();
        if ($step === 'create') {
            return ['service_account' => ['id' => $service->create($actor, self::text($request, 'name', 120), self::text($request, 'purpose', 500), self::scopeList($request), $organization)->id]];
        }
        $id = self::text($request, 'id', 64);
        if (in_array($step, ['rotate', 'revoke'], true)) {
            $token = Str::isUuid($id) ? ServiceAccounts::tokenModel()::query()->find($id) : null;
            if (! $token instanceof ServiceAccountToken || ! $this->visible($request, $organization)->whereKey($token->service_account_id)->exists()) {
                self::deny('id', (string) __('eduksx::admin.not_possible'));
            }
            if ($step === 'revoke') {
                $service->revokeToken($actor, $token);

                return null;
            }

            return self::plain($service->rotateToken($actor, $token, self::number($request, 'days')));
        }
        $query = $step === 'accept' ? $this->proposals(self::account($request), $organization) : $this->visible($request, $organization);
        $account = Str::isUuid($id) ? $query->find($id) : null;
        if (! $account instanceof ServiceAccount) {
            self::deny('id', (string) __('eduksx::admin.not_possible'));
        }
        switch ($step) {
            case 'token':
                return self::plain($service->createToken($actor, $account, self::text($request, 'name', 120), self::number($request, 'days')));
            case 'scopes':
                $service->updateScopes($actor, $account, self::scopeList($request));
                break;
            case 'enable':
            case 'disable':
                $service->setStatus($actor, $account, $step === 'enable');
                break;
            case 'responsible':
                $service->proposeResponsible($actor, $account, $this->person($request, $organization));
                break;
            case 'deputy':
                $service->proposeDeputy($actor, $account, $this->person($request, $organization));
                break;
            case 'deputy-remove':
                $service->removeDeputy($actor, $account);
                break;
            default:
                $service->acceptResponsibility($actor, $account);
        }

        return null;
    }

    /**
     * Klartext nur in dieser Antwort (C1).
     *
     * @param  array{token: ServiceAccountToken, plain: string}  $issued
     * @return array<string, mixed>
     */
    private static function plain(array $issued): array
    {
        return ['token' => ['id' => $issued['token']->id, 'plain' => $issued['plain'], 'expires_at' => $issued['token']->expires_at->toIso8601ZuluString()]];
    }

    /** @return list<string> */
    private static function scopeList(Request $request): array
    {
        $scopes = $request->input('scopes');
        if (! is_array($scopes) || $scopes === [] || array_filter($scopes, is_string(...)) !== $scopes) {
            self::deny('scopes', (string) __('eduksx::admin.not_possible'));
        }

        return array_values($scopes);
    }

    /**
     * Nur die eigene Organisation, auch mit dem Recht für alle Servicekonten.
     *
     * @return Builder<ServiceAccount>
     */
    private function visible(Request $request, ?string $organization): Builder
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return $this->within(app(ServiceAccounts::class)->visibleFor($user), $organization);
    }

    /** @return Builder<ServiceAccount> */
    private function proposals(string $me, ?string $organization): Builder
    {
        return $this->within(ServiceAccounts::accountModel()::query()->where('responsible_proposed_id', $me), $organization);
    }

    /**
     * @param  Builder<ServiceAccount>  $query
     * @return Builder<ServiceAccount>
     */
    private function within(Builder $query, ?string $organization): Builder
    {
        if ($organization === null) {
            return $query;   // genau eine Organisation
        }

        return $query->where(fn (Builder $q) => $q->where('organization_id', $organization)->when(AdminPages::singleOrganization(), fn (Builder $q) => $q->orWhereNull('organization_id')));
    }

    /** Person aus der Anmeldung des Moduls; ob sie in Frage kommt, prüft der Baustein. */
    private function person(Request $request, ?string $organization): Authenticatable
    {
        $id = self::text($request, 'account', 64);
        $provider = Auth::createUserProvider((string) config('auth.guards.'.Auth::getDefaultDriver().'.provider'));
        $known = ! app()->bound(ManagedAccounts::class) || self::member($id, $organization) !== null;
        $person = $known ? $provider?->retrieveById($id) : null;
        if ($person === null) {
            self::deny('account', (string) __('eduksx::admin.not_possible'));
        }

        return $person;
    }
}
