<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountToken;
use EduKSX\Core\Settings\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Seiten «Benutzer und Konten», «Rollenanträge», «Servicekonten» und «Einstellungen» (#679, E2-1 bis E2-7). */
final class AdministrationContentPagesTest extends ContentPagesTestCase
{
    protected function areas(): array
    {
        return ['history', 'security', 'account-management', 'passkeys', 'role-requests', 'service-accounts', 'settings'];
    }

    protected function pages(): array
    {
        return ['accounts' => 'accounts.view', 'role_requests' => 'users.manage', 'service_accounts' => 'service_accounts.admin', 'settings' => 'settings.manage'];
    }

    protected function roles(): array
    {
        return [
            'reader' => ['terms.read'],
            'viewer' => ['accounts.view'],
            'editor' => ['terms.read', 'service_accounts.admin'],
            'admin' => ['terms.read', 'accounts.view', 'accounts.lock', 'accounts.reset_factor', 'users.manage', 'roles.confirm', 'service_accounts.admin', 'service_accounts.all', 'settings.manage'],
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set([
            'eduksx.role_requests' => ['roles' => ['admin'], 'request_ability' => 'users.manage', 'confirm_ability' => 'roles.confirm', 'table' => 'role_requests'],
            'eduksx.service_accounts.scopes' => ['demo:terms.read' => 'Begriffe lesen'],
            'eduksx.service_accounts.scope_abilities' => ['demo:terms.read' => 'terms.read'],
            'eduksx.service_accounts.ability' => 'service_accounts.admin',
            'eduksx.service_accounts.manage_all_ability' => 'service_accounts.all',
            'eduksx.settings.definitions' => [
                'demo.active' => ['type' => 'bool', 'label' => 'Aktiv'],
                'demo.contact' => ['type' => 'email', 'label' => 'Kontakt'],
                'demo.token' => ['type' => 'secret', 'label' => 'Token'],
                'demo.host' => ['type' => 'text', 'label' => 'Server', 'env' => 'DEMO_ADMIN_HOST'],
            ],
        ]);
    }

    public function test_pages_need_their_own_right_and_steps_a_fresh_confirmation(): void
    {
        $this->assertSame([], AdminPages::problems());
        $this->as($this->person(1, 'reader'));
        foreach (array_keys($this->pages()) as $page) {
            $this->page($page)->assertForbidden();
            $this->step($page, AdminPages::steps($page)[0])->assertForbidden();
        }
        $this->assertSame([], Navigation::admin(request()));
        $admin = $this->person(2, 'admin');
        $this->as($admin, fresh: false);
        foreach (array_keys($this->pages()) as $page) {
            $this->assertStringContainsString('no-store', (string) $this->page($page)->assertOk()->headers->get('Cache-Control'));
            $this->step($page, AdminPages::steps($page)[0])->assertStatus(423);
        }
        $this->as($admin)->postJson('/admin/konten/unbekannt')->assertNotFound();

        config(['eduksx.admin_pages.pages.settings.ability' => 'accounts.view', 'eduksx.admin_pages.pages.role_requests.ability' => 'terms.read', 'eduksx.admin_pages.single_organization' => false]);
        $problems = implode(' ', AdminPages::problems());
        $this->assertStringContainsString('«accounts» braucht ein eigenes Recht; «accounts.view» öffnet auch «settings»', $problems);
        $this->assertStringContainsString('«settings» zeigt Angaben zur ganzen Instanz', $problems);
        $this->assertStringContainsString('«role_requests» verlangt das Recht', $problems);
    }

    /** Die Rechte gelten für die laufende Organisation, nicht für die des Kontos (E2-2). */
    public function test_an_account_of_another_organization_sees_nothing(): void
    {
        $this->as($this->person(1, 'admin'));
        OrganizationContext::set(self::B);
        foreach (['role_requests', 'accounts'] as $page) {
            $this->page($page)->assertForbidden();
            $this->step($page, AdminPages::steps($page)[0], ['id' => 'x'])->assertForbidden();
        }
    }

    /** ADS3: Laravel legte nach einem Fehler sonst alle Eingaben in die Sitzung. */
    public function test_errors_leave_no_input_in_the_session(): void
    {
        $this->as($this->person(1, 'admin'));
        $this->post('/admin/einstellungen/secret', ['key' => 'nope', 'value' => 'GEHEIM-123'])->assertRedirect('/admin/einstellungen')->assertSessionHasErrors();
        $this->assertNull(session()->getOldInput('value'));
        $this->assertStringNotContainsString('GEHEIM-123', serialize(session()->all()));
    }

    public function test_pages_are_off_by_default(): void
    {
        $config = require __DIR__.'/../../../config/eduksx.php';
        $this->assertSame([], $config['admin_pages']['pages']);
        $this->assertFalse(Route::has('eduksx.admin.system'));
    }

    public function test_accounts_show_the_own_organization_with_a_fixed_field_list(): void
    {
        $admin = $this->person(1, 'admin');
        $reader = $this->person(2, 'reader');
        $foreign = $this->person(3, 'reader', self::B);
        $data = $this->as($admin)->page('accounts')->assertOk()->json('accounts');
        $this->assertSame([$admin->id, $reader->id], array_column($data['items'], 'id'));
        $this->assertSame(['id', 'name', 'email', 'roles', 'locked', 'lock_reason', 'second_factor', 'own'], array_keys($data['items'][1]));
        $this->assertTrue($data['items'][0]['own']);

        $this->step('accounts', 'lock', ['id' => $foreign->id, 'reason' => 'left'])->assertUnprocessable();
        $this->step('accounts', 'lock', ['id' => $reader->id, 'reason' => 'krank'])->assertUnprocessable();
        $this->step('accounts', 'lock', ['id' => $reader->id, 'reason' => 'left'])->assertOk()->assertJson(['done' => true, 'result' => null]);
        $this->assertSame('left', $reader->refresh()->lock_reason);
        $this->post('/admin/konten/unlock', ['id' => $reader->id])->assertSessionHasNoErrors()->assertRedirect('/admin/konten');
        $this->assertNull($reader->refresh()->lock_reason);
        $code = $this->step('accounts', 'reset', ['id' => $reader->id, 'with_code' => true])->assertOk()->json('result.reset');
        $this->assertSame('issued', $code['status']);
        $this->assertNotEmpty($code['code']);
        $this->assertStringNotContainsString($code['code'], serialize(session()->all()));

        $viewer = $this->as($this->person(4, 'viewer'));
        $this->assertSame(['lock' => false, 'reset' => false], $viewer->page('accounts')->json('accounts.can'));
        $viewer->step('accounts', 'lock', ['id' => $reader->id, 'reason' => 'left'])->assertUnprocessable();
    }

    public function test_role_request_needs_a_listed_reason_that_ends_with_the_decision(): void
    {
        $first = $this->person(1, 'admin');
        $second = $this->person(2, 'admin');
        $target = $this->person(3, 'reader');
        $foreign = $this->person(4, 'reader', self::B);
        $input = ['account' => $target->id, 'role' => 'admin', 'mandate_reference' => 'PB-2027-1', 'reason' => 'deputy'];
        $this->as($first);
        $this->step('role_requests', 'request', ['reason' => 'krank'] + $input)->assertJsonValidationErrors('reason');
        $this->step('role_requests', 'request', ['account' => $foreign->id] + $input)->assertJsonValidationErrors('account');
        $this->step('role_requests', 'request', $input)->assertOk();
        $item = $this->page('role_requests')->json('role_requests.items.0');
        $this->assertSame(['id', 'person', 'role', 'scope', 'valid_until', 'requested_by', 'requested_at', 'expires_at', 'decided_at', 'status', 'reason', 'can_approve', 'can_reject'], array_keys($item));
        $this->assertSame(['Person 3', 'deputy', false, true], [$item['person']['name'], $item['reason'], $item['can_approve'], $item['can_reject']]);
        $this->step('role_requests', 'approve', ['id' => $item['id']])->assertUnprocessable();

        $this->as($this->person(5, 'admin', self::B));
        $this->assertSame([], $this->page('role_requests')->json('role_requests.items'));
        $this->step('role_requests', 'approve', ['id' => $item['id']])->assertJsonValidationErrors('request');

        $this->as($second)->step('role_requests', 'approve', ['id' => $item['id']])->assertOk();
        $this->assertSame('admin', $target->refresh()->role);
        $this->assertNull(DB::table('role_requests')->value('reason'));
        foreach (['security_events' => 'details', 'data_changes' => 'changes'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, 'like', '%deputy%')->count(), $table);
        }
        $this->travel(29)->days();
        $this->assertSame(0, RoleRequests::prune());
        $this->travel(2)->days();
        $this->assertSame(1, RoleRequests::prune());
    }

    public function test_reason_ends_with_rejection_expiry_and_deleted_account(): void
    {
        $service = app(RoleRequests::class);
        $first = $this->person(1, 'admin');
        $ids = [];
        foreach ([2, 3, 4] as $n) {
            $ids[$n] = $service->request($first, $this->person($n, 'reader'), 'admin', 'PB-1', 'temporary')->id;
        }
        $this->assertSame(3, DB::table('role_requests')->where('reason', 'temporary')->count());
        $service->reject($first, RoleRequest::query()->findOrFail($ids[2]));
        AccountReferences::forget(sprintf('0193a1b2-0000-7000-8000-%012d', 3));
        $this->travel(31)->days();
        $this->assertSame(1, $service->expireOverdue());
        $this->assertSame(0, DB::table('role_requests')->whereNotNull('reason')->count());
        $this->assertSame(0, DB::table('role_requests')->where('status', 'pending')->count());
    }

    public function test_service_accounts_stay_in_the_organization_and_show_a_token_once(): void
    {
        $editor = $this->person(1, 'editor');
        $admin = $this->person(2, 'admin');
        $foreign = ServiceAccount::query()->create(['name' => 'Fremd', 'purpose' => 'x', 'responsible_user_id' => $editor->id, 'status' => 'active', 'scopes' => ['demo:terms.read'], 'organization_id' => self::B]);
        $this->as($editor);
        $id = $this->step('service_accounts', 'create', ['name' => 'Abgleich', 'purpose' => 'Begriffe lesen', 'scopes' => ['demo:terms.read']])->assertOk()->json('result.service_account.id');
        $this->assertSame(self::A, ServiceAccount::query()->findOrFail($id)->organization_id);
        $this->step('service_accounts', 'token', ['id' => $id, 'name' => 'Server', 'days' => 400])->assertJsonValidationErrors('service_account');
        $plain = $this->step('service_accounts', 'token', ['id' => $id, 'name' => 'Server', 'days' => 30])->assertOk()->json('result.token');
        $this->assertNotEmpty($plain['plain']);
        $page = $this->page('service_accounts')->assertOk();
        $this->assertStringNotContainsString($plain['plain'], (string) $page->getContent());
        $this->assertSame([$id], array_column($page->json('service_accounts.items'), 'id'));
        $this->assertArrayNotHasKey('token_hash', $page->json('service_accounts.items.0.tokens.0'));

        $this->as($admin);
        $this->assertSame([$id], array_column($this->page('service_accounts')->json('service_accounts.items'), 'id'));
        $this->step('service_accounts', 'disable', ['id' => $foreign->id])->assertJsonValidationErrors('id');
        $this->step('service_accounts', 'revoke', ['id' => $plain['id']])->assertOk();
        $this->assertNotNull(ServiceAccountToken::query()->findOrFail($plain['id'])->revoked_at);
        $this->step('service_accounts', 'disable', ['id' => $id])->assertOk();
        $this->assertSame('disabled', ServiceAccount::query()->findOrFail($id)->status);
        $this->step('service_accounts', 'responsible', ['id' => $id, 'account' => $this->person(6, 'editor', self::B)->id])->assertJsonValidationErrors('account');
    }

    public function test_organization_pages_need_an_organization_on_shared_instances(): void
    {
        $admin = $this->person(1, 'admin');
        config(['eduksx.admin_pages.single_organization' => false]);
        $this->as($admin)->page('service_accounts')->assertOk();
        OrganizationContext::set(null);
        $this->page('service_accounts')->assertForbidden();
    }

    public function test_settings_hide_secrets_and_lock_environment_values(): void
    {
        $_ENV['DEMO_ADMIN_HOST'] = 'intern.example';
        try {
            $this->as($this->person(1, 'admin'));
            $this->step('settings', 'save', ['values' => ['demo.active' => true, 'demo.contact' => 'team@schule.example']])->assertOk()->assertJsonPath('result.changed', ['demo.active', 'demo.contact']);
            $this->step('settings', 'save', ['values' => ['demo.contact' => 'kein Mail']])->assertJsonValidationErrors('values');
            $this->step('settings', 'save', ['values' => ['demo.token' => 'x']])->assertUnprocessable();
            $this->step('settings', 'save', ['values' => ['demo.host' => 'x']])->assertUnprocessable();
            $this->step('settings', 'save', ['values' => ['demo.unknown' => 'x']])->assertUnprocessable();
            $this->step('settings', 'secret', ['key' => 'demo.token', 'value' => 'sehr-geheim'])->assertOk();
            $this->assertSame('sehr-geheim', app(Settings::class)->get('demo.token'));
            $response = $this->page('settings')->assertOk();
            $items = collect($response->json('settings.items'))->keyBy('key');
            $this->assertSame([null, true], [$items['demo.token']['value'], $items['demo.token']['set']]);
            $this->assertSame([null, 'DEMO_ADMIN_HOST'], [$items['demo.host']['value'], $items['demo.host']['locked_by']]);
            $this->assertStringNotContainsString('geheim', (string) $response->getContent());
            $this->assertStringNotContainsString('intern.example', (string) $response->getContent());
            $changes = $response->json('settings.changes');
            $this->assertSame(['key', 'label', 'account_id', 'at', 'old', 'new'], array_keys($changes[0]));
            $this->assertSame([['demo.token', 'gesetzt'], ['demo.contact', null], ['demo.active', true]], array_map(fn (array $c): array => [$c['key'], $c['new']], $changes));
        } finally {
            unset($_ENV['DEMO_ADMIN_HOST']);
        }
    }
}
