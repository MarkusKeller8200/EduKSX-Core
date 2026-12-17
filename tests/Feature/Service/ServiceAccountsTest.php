<?php

namespace EduKSX\Core\Tests\Feature\Service;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Tests\Fixtures\Account as User;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Servicekonten als gemeinsamer Baustein (#51), Verhalten wie im Glossary (#47). */
final class ServiceAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000a001';

    private const EDITOR = '0193a1b2-0000-7000-8000-00000000a002';

    private const TEST_PERSON = '0193a1b2-0000-7000-8000-00000000a003';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/service-accounts');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen'],
                'terms.write' => ['scope_action' => 'write', 'label' => 'Begriffe bearbeiten'],
                'service_accounts.admin' => ['scope_action' => 'admin', 'label' => 'Servicekonten verwalten'],
                'users.admin' => ['scope_action' => 'admin', 'label' => 'Benutzer verwalten'],
            ],
            'roles' => [
                'reader' => ['terms.read'],
                'editor' => ['reader', 'terms.write', 'service_accounts.admin'],
                'admin' => ['editor', 'users.admin'],
            ],
        ]);
        $app['config']->set('eduksx.service_accounts.scopes', [
            'demo:terms.read' => 'Begriffe lesen',
            'demo:terms.write' => 'Begriffe bearbeiten',
            'demo:users.admin' => 'Benutzer verwalten',
        ]);
        $app['config']->set('eduksx.service_accounts.ability', 'service_accounts.admin');
        $app['config']->set('eduksx.service_accounts.manage_all_ability', 'users.admin');
        $app['config']->set('eduksx.service_accounts.legacy_prefixes', ['gls_']);
        $app['config']->set('eduksx.service_accounts.legacy_scopes', ['read-org' => ['demo:terms.read']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Abilities::registerGates(fn (User $u): array => match ($u->id) {
            self::ADMIN => ['admin'],
            self::EDITOR, self::TEST_PERSON => ['editor'],
            default => [],
        });
        ServiceAccounts::denyTokensUsing(fn (User $u): ?string => $u->id === self::TEST_PERSON ? 'Testpersonen erhalten keine Tokens.' : null);
        Route::middleware('eduksx.service-token:demo:terms.write')->post('/api/v1/demo', fn () => ['ok' => true]);
    }

    protected function tearDown(): void
    {
        ServiceAccounts::denyTokensUsing(null);
        ServiceAccounts::manageUsing(null);
        parent::tearDown();
    }

    private function user(string $id): User
    {
        $user = new User;
        $user->id = $id;

        return $user;
    }

    private function accounts(): ServiceAccounts
    {
        return app(ServiceAccounts::class);
    }

    public function test_token_nur_einmal_im_klartext_als_hash_gespeichert_hoechstens_365_tage(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'Intranet', 'Begriffe anzeigen', ['demo:terms.read']);
        ['token' => $token, 'plain' => $plain] = $this->accounts()->createToken($editor, $account, 'prod', 365);

        $this->assertStringStartsWith('demo_sa_', $plain);
        $this->assertSame(strlen('demo_sa_') + 40, strlen($plain));
        $this->assertSame(hash('sha256', $plain), DB::table('service_account_tokens')->value('token_hash'));
        $this->assertSame(substr($plain, 8, 8), $token->prefix);
        $this->assertArrayNotHasKey('token_hash', $token->toArray());
        $this->assertSame($token->id, $this->accounts()->authenticate($plain, 'demo:terms.read')?->id);

        $this->expectException(ServiceAccountDenied::class);
        $this->accounts()->createToken($editor, $account, 'zu lang', 366);
    }

    public function test_scopes_nur_innerhalb_der_eigenen_rechte(): void
    {
        $editor = $this->user(self::EDITOR);
        try {
            $this->accounts()->create($editor, 'X', 'Y', ['demo:users.admin']);
            $this->fail('Scope über den eigenen Rechten');
        } catch (ServiceAccountDenied $e) {
            $this->assertStringContainsString('über die eigenen Rechte', $e->getMessage());
        }
        try {
            $this->accounts()->create($editor, 'X', 'Y', ['demo:gibt.es_nicht']);
            $this->fail('unbekannter Scope');
        } catch (ServiceAccountDenied $e) {
            $this->assertStringContainsString('Unbekannter Scope', $e->getMessage());
        }
        $this->accounts()->create($this->user(self::ADMIN), 'X', 'Y', ['demo:users.admin']);
        $this->assertSame(2, ServiceAccountAudit::query()->where('result', 'denied')->count());
    }

    public function test_ohne_recht_und_testpersonen_ohne_tokens(): void
    {
        try {
            $this->accounts()->create($this->user('0193a1b2-0000-7000-8000-00000000a009'), 'X', 'Y', []);
            $this->fail('ohne Recht');
        } catch (ServiceAccountDenied) {
        }
        $this->expectExceptionMessage('Testpersonen erhalten keine Tokens.');
        $this->accounts()->create($this->user(self::TEST_PERSON), 'X', 'Y', ['demo:terms.read']);
    }

    public function test_verwalten_nur_verantwortliche_person_oder_admin(): void
    {
        $editor = $this->user(self::EDITOR);
        $other = $this->user(self::TEST_PERSON);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);

        $this->assertTrue($this->accounts()->canManage($editor, $account));
        $this->assertFalse($this->accounts()->canManage($other, $account));
        $this->assertTrue($this->accounts()->canManage($this->user(self::ADMIN), $account));
        $this->assertSame(0, $this->accounts()->visibleFor($other)->count());
        $this->assertSame(1, $this->accounts()->visibleFor($this->user(self::ADMIN))->count());

        ServiceAccounts::manageUsing(fn (User $u, ServiceAccount $a): bool => $u->id === self::TEST_PERSON && $a->organization_id !== null);
        $account->forceFill(['organization_id' => '0193a1b2-0000-7000-8000-0000000000aa'])->save();
        $this->assertTrue($this->accounts()->canManage($other, $account));
        $this->assertSame(1, $this->accounts()->visibleFor($other)->count());
    }

    public function test_widerruf_sperre_und_ablauf_werden_abgewiesen_und_protokolliert(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $token, 'plain' => $plain] = $this->accounts()->createToken($editor, $account, 'a', 30);

        $this->assertNull($this->accounts()->authenticate($plain, 'demo:terms.write'));
        $this->assertTrue($this->accounts()->lacksScope($plain, 'demo:terms.write'));

        $this->accounts()->setStatus($editor, $account, false);
        $this->assertNull($this->accounts()->authenticate($plain));
        $this->accounts()->setStatus($editor, $account, true);

        $this->travel(31)->days();
        $this->assertNull($this->accounts()->authenticate($plain));
        $this->travelBack();

        $this->accounts()->revokeToken($editor, $token);
        $this->assertNull($this->accounts()->authenticate($plain));
        $this->assertNull($this->accounts()->authenticate('fremd_token'));

        $reasons = ServiceAccountAudit::query()->where('action', 'token.used')->pluck('details')->map(fn (array $d) => $d['reason'])->all();
        $this->assertSame(['Scope «demo:terms.write» fehlt', 'Konto gesperrt', 'abgelaufen', 'widerrufen'], $reasons);
        $this->expectException(LogicException::class);
        ServiceAccountAudit::query()->where('result', 'ok')->firstOrFail()->update(['result' => 'denied']);
    }

    public function test_token_wechseln_ohne_unterbruch(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $old, 'plain' => $oldPlain] = $this->accounts()->createToken($editor, $account, 'prod', 200);

        ['token' => $new, 'plain' => $newPlain, 'previous' => $previous] = $this->accounts()->rotateToken($editor, $old, 90, 24);

        $this->assertSame('prod', $new->name);
        $this->assertNotSame($oldPlain, $newPlain);
        $this->assertTrue($previous->is($old));
        // Übergangszeit: beide gelten
        $this->assertNotNull($this->accounts()->authenticate($oldPlain));
        $this->assertNotNull($this->accounts()->authenticate($newPlain));
        // das abgelöste Token erscheint nicht mehr als «läuft bald ab», der Nachfolger schon
        $this->assertSame([$new->id], $this->accounts()->expiringTokens(90)->pluck('id')->all());
        $this->assertSame(0, $this->accounts()->expiringTokens(1)->count());
        $entry = ServiceAccountAudit::query()->where('action', 'token.rotated')->sole();
        $this->assertSame([$old->id, $new->id], [$entry->token_id, $entry->details['successor_id'] ?? null]);
        $this->assertStringNotContainsString($newPlain, (string) json_encode($entry->details));
        // ein zweiter Wechsel desselben Tokens in der Übergangszeit wird abgewiesen
        try {
            $this->accounts()->rotateToken($editor, $old, 90, 24);
            $this->fail('Zweiter Wechsel hätte abgewiesen werden müssen');
        } catch (ServiceAccountDenied $e) {
            $this->assertStringContainsString('bereits gewechselt', $e->getMessage());
        }

        $this->travel(25)->hours();
        $this->assertNull($this->accounts()->authenticate($oldPlain));
        $this->assertNotNull($this->accounts()->authenticate($newPlain));
        $this->assertSame(1, ServiceAccountAudit::query()->where('action', 'token.rotated')->where('result', 'ok')->count());

        // abgelaufen, fremde Person, falsche Angaben: abgewiesen und protokolliert
        foreach ([[$editor, $old->refresh(), 30, 24], [$this->user(self::TEST_PERSON), $new, 30, 24], [$editor, $new, 400, 24], [$editor, $new, 30, 200]] as [$actor, $token, $days, $overlap]) {
            try {
                $this->accounts()->rotateToken($actor, $token, $days, $overlap);
                $this->fail('Wechsel hätte abgewiesen werden müssen');
            } catch (ServiceAccountDenied) {
                // erwartet
            }
        }
        $this->assertSame(5, ServiceAccountAudit::query()->where('action', 'token.rotated')->where('result', 'denied')->count());

        // ein kurz gültiges Token wird durch den Wechsel nie verlängert
        ['token' => $short] = $this->accounts()->createToken($editor, $account, 'kurz', 1);
        $before = $short->expires_at;
        $this->accounts()->rotateToken($editor, $short, 30, 72);
        $this->assertTrue($short->refresh()->expires_at->equalTo($before));

        // gesperrtes Konto: kein Wechsel, nichts in der Liste
        $this->accounts()->setStatus($editor, $account, false);
        $this->assertSame(0, $this->accounts()->expiringTokens(365)->count());
        $this->expectException(ServiceAccountDenied::class);
        $this->accounts()->rotateToken($editor, $new, 30);
    }

    public function test_scopes_aendern_und_alte_namen(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['read-org']);
        $this->assertSame(['demo:terms.read'], $account->scopes);

        $this->accounts()->updateScopes($editor, $account, ['demo:terms.read', 'demo:terms.write']);
        $this->assertTrue($account->fresh()?->hasScope('demo:terms.write'));

        $this->expectException(ServiceAccountDenied::class);
        $this->accounts()->updateScopes($editor, $account, ['demo:users.admin']);
    }

    public function test_middleware_401_und_403_als_problem(): void
    {
        $editor = $this->user(self::EDITOR);
        $read = $this->accounts()->create($editor, 'R', 'Y', ['demo:terms.read']);
        $write = $this->accounts()->create($editor, 'W', 'Y', ['demo:terms.write']);
        $readPlain = $this->accounts()->createToken($editor, $read, 'a', 10)['plain'];
        $writePlain = $this->accounts()->createToken($editor, $write, 'a', 10)['plain'];

        $this->postJson('/api/v1/demo')->assertStatus(401)->assertHeader('WWW-Authenticate', 'Bearer realm="demo"');
        $this->postJson('/api/v1/demo', [], ['Authorization' => 'Bearer '.$readPlain])->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->postJson('/api/v1/demo', [], ['Authorization' => 'Bearer '.$writePlain])->assertOk();
    }

    public function test_datenklassen_fuer_alle_spalten(): void
    {
        foreach (['service_accounts', 'service_account_tokens', 'service_account_audit'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertTrue(DataClasses::has($table, $column), "{$table}.{$column}");
            }
        }
    }
}
