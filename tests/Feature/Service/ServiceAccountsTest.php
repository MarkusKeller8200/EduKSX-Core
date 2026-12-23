<?php

namespace EduKSX\Core\Tests\Feature\Service;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceAccountToken;
use EduKSX\Core\Tests\Fixtures\Account as User;
use EduKSX\Core\Tests\Fixtures\Note;
use EduKSX\Core\Tests\Fixtures\ServiceAccounts\ModuleServiceAccount;
use EduKSX\Core\Tests\Fixtures\ServiceAccounts\ModuleServiceAccountAudit;
use EduKSX\Core\Tests\Fixtures\ServiceAccounts\ModuleServiceAccountToken;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
        ModuleServiceAccount::$created = [];
        ModuleServiceAccountAudit::$created = 0;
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

        $reasons = ServiceAccountAudit::query()->where('action', 'token.used')->orderBy('id')->pluck('details')->map(fn (array $d) => $d['reason'])->all();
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

    /** #146: Felder und Protokoll beim Anlegen, auch beim Abweisen. */
    public function test_anlegen_speichert_felder_und_protokolliert(): void
    {
        $org = '0193a1b2-0000-7000-8000-0000000000aa';
        $account = $this->accounts()->create($this->user(self::EDITOR), 'Intranet', 'Begriffe anzeigen', ['demo:terms.read'], $org);

        $fresh = ServiceAccount::query()->findOrFail($account->id);
        $this->assertSame(['Intranet', 'Begriffe anzeigen', self::EDITOR, 'active', ['demo:terms.read'], $org],
            [$fresh->name, $fresh->purpose, $fresh->responsible_user_id, $fresh->status, $fresh->scopes, $fresh->organization_id]);
        $entry = ServiceAccountAudit::query()->where('action', 'service.created')->sole();
        $this->assertSame([$account->id, null, self::EDITOR, null, 'ok'],
            [$entry->service_account_id, $entry->token_id, $entry->actor_id, $entry->actor_label, $entry->result]);
        $this->assertSame(['name' => 'Intranet', 'scopes' => ['demo:terms.read']], $entry->details);

        try {
            $this->accounts()->create($this->user('0193a1b2-0000-7000-8000-00000000a009'), 'X', 'Y', ['demo:terms.read']);
            $this->fail('ohne Recht');
        } catch (ServiceAccountDenied $e) {
            $this->assertSame('Dafür fehlt das Recht, Servicekonten zu verwalten.', $e->getMessage());
        }
        $denied = ServiceAccountAudit::query()->where('result', 'denied')->sole();
        $this->assertSame(['service.created', null], [$denied->action, $denied->service_account_id]);
        $this->assertSame(['reason' => 'Dafür fehlt das Recht, Servicekonten zu verwalten.', 'name' => 'X', 'scopes' => ['demo:terms.read']], $denied->details);
        $this->assertSame(1, ServiceAccount::query()->count());
    }

    /** #146: Gültigkeit, gesperrtes Konto und ausgeschlossene Personen beim Ausstellen. */
    public function test_regeln_beim_ausstellen_eines_tokens(): void
    {
        $this->freezeSecond();
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);

        ['token' => $token] = $this->accounts()->createToken($editor, $account, 'kurz', 1);
        $this->assertTrue($token->refresh()->expires_at->equalTo(now()->addDay()));
        $entry = ServiceAccountAudit::query()->where('action', 'token.created')->sole();
        $this->assertSame(['ok', null, ['name' => 'kurz', 'days' => 1]], [$entry->result, $entry->token_id, $entry->details]);

        foreach ([0, -1] as $days) {
            try {
                $this->accounts()->createToken($editor, $account, 'x', $days);
                $this->fail('Gültigkeit '.$days);
            } catch (ServiceAccountDenied $e) {
                $this->assertSame('Gültigkeit 1 bis 365 Tage.', $e->getMessage());
            }
        }

        ServiceAccounts::manageUsing(fn (): bool => true);
        try {
            $this->accounts()->createToken($this->user(self::TEST_PERSON), $account, 'x', 10);
            $this->fail('Testperson');
        } catch (ServiceAccountDenied $e) {
            $this->assertSame('Testpersonen erhalten keine Tokens.', $e->getMessage());
        }

        $this->accounts()->setStatus($editor, $account, false);
        try {
            $this->accounts()->createToken($editor, $account, 'x', 10);
            $this->fail('gesperrtes Konto');
        } catch (ServiceAccountDenied $e) {
            $this->assertSame('Das Servicekonto ist gesperrt.', $e->getMessage());
        }
        $this->assertSame(1, $account->tokens()->count());
        $this->assertSame(4, ServiceAccountAudit::query()->where('action', 'token.created')->where('result', 'denied')->count());
    }

    /** #146: Widerruf nur durch Berechtigte, ein zweiter Widerruf ändert nichts. */
    public function test_widerruf_nur_berechtigt_und_nur_einmal(): void
    {
        $this->freezeSecond();
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $token] = $this->accounts()->createToken($editor, $account, 'a', 30);

        try {
            $this->accounts()->revokeToken($this->user(self::TEST_PERSON), $token);
            $this->fail('fremde Person');
        } catch (ServiceAccountDenied) {
            // erwartet
        }
        $this->assertNull($token->refresh()->revoked_at);
        $denied = ServiceAccountAudit::query()->where('action', 'token.revoked')->sole();
        $this->assertSame(['denied', $token->id, $account->id, self::TEST_PERSON], [$denied->result, $denied->token_id, $denied->service_account_id, $denied->actor_id]);

        $this->accounts()->revokeToken($editor, $token);
        $first = $token->refresh()->revoked_at;
        $this->assertNotNull($first);
        $this->assertTrue($first->equalTo(now()));
        $this->travel(5)->minutes();
        $this->accounts()->revokeToken($editor, $token);
        $this->assertTrue($token->refresh()->revoked_at?->equalTo($first));
        $this->assertSame(2, ServiceAccountAudit::query()->where('action', 'token.revoked')->where('result', 'ok')->count());
    }

    /** #146: Scopes entfernen geht immer; Sperren und Entsperren stehen im Protokoll. */
    public function test_scopes_entfernen_und_status_im_protokoll(): void
    {
        $account = $this->accounts()->create($this->user(self::ADMIN), 'X', 'Y', ['demo:terms.read', 'demo:users.admin']);
        $editor = $this->user(self::EDITOR);
        ServiceAccounts::manageUsing(fn (User $u): bool => $u->id === self::EDITOR);

        $this->accounts()->updateScopes($editor, $account, ['demo:terms.read']);
        $this->assertSame(['demo:terms.read'], $account->fresh()?->scopes);
        $entry = ServiceAccountAudit::query()->where('action', 'service.scopes')->sole();
        $this->assertSame(['old' => ['demo:terms.read', 'demo:users.admin'], 'new' => ['demo:terms.read']], $entry->details);

        $this->accounts()->setStatus($editor, $account, false);
        $this->assertSame('disabled', $account->fresh()?->status);
        $this->accounts()->setStatus($editor, $account, true);
        $this->assertSame('active', $account->fresh()?->status);
        $this->assertSame(['service.disabled', 'service.enabled'],
            ServiceAccountAudit::query()->whereIn('action', ['service.disabled', 'service.enabled'])->orderBy('id')->pluck('action')->all());

        try {
            $this->accounts()->setStatus($this->user(self::TEST_PERSON), $account, false);
            $this->fail('fremde Person');
        } catch (ServiceAccountDenied) {
            // erwartet
        }
        $this->assertSame('active', $account->fresh()?->status);
    }

    /** #146: «zuletzt genutzt» höchstens einmal pro Minute, alte Präfixe, fremde Präfixe nie. */
    public function test_anmelden_mit_token_zuletzt_genutzt_und_praefixe(): void
    {
        $this->freezeSecond();
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $token, 'plain' => $plain] = $this->accounts()->createToken($editor, $account, 'a', 30);

        $this->assertNull($this->accounts()->authenticate(null));
        $this->assertSame($token->id, $this->accounts()->authenticate($plain)?->id);
        $first = $token->refresh()->last_used_at;
        $this->assertTrue($first?->equalTo(now()));
        $this->travel(30)->seconds();
        $this->accounts()->authenticate($plain);
        $this->assertTrue($token->refresh()->last_used_at?->equalTo($first));
        $this->travel(31)->seconds();
        $this->accounts()->authenticate($plain);
        $this->assertTrue($token->refresh()->last_used_at?->equalTo(now()));

        $account->tokens()->create(['name' => 'alt', 'token_hash' => hash('sha256', 'gls_altestoken1234'), 'prefix' => 'altestok', 'expires_at' => now()->addDay()]);
        $account->tokens()->create(['name' => 'fremd', 'token_hash' => hash('sha256', 'xyz_fremdtoken1234'), 'prefix' => 'fremdtok', 'expires_at' => now()->addDay()]);
        $this->assertNotNull($this->accounts()->authenticate('gls_altestoken1234', 'demo:terms.read'));
        $this->assertNull($this->accounts()->authenticate('xyz_fremdtoken1234'));
        $this->assertFalse($this->accounts()->lacksScope('xyz_fremdtoken1234', 'demo:terms.write'));
        $this->assertSame(0, ServiceAccountAudit::query()->where('action', 'token.used')->count());
    }

    /** #146: «fehlender Scope» (403) nur für gültige Tokens aktiver Konten, ohne Spuren. */
    public function test_fehlender_scope_nur_bei_gueltigem_token(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $token, 'plain' => $plain] = $this->accounts()->createToken($editor, $account, 'a', 30);

        $this->assertFalse($this->accounts()->lacksScope(null, 'demo:terms.write'));
        $this->assertFalse($this->accounts()->lacksScope('demo_sa_unbekannt', 'demo:terms.write'));
        $this->assertFalse($this->accounts()->lacksScope($plain, 'demo:terms.read'));
        $this->assertTrue($this->accounts()->lacksScope($plain, 'demo:terms.write'));
        $this->accounts()->setStatus($editor, $account, false);
        $this->assertFalse($this->accounts()->lacksScope($plain, 'demo:terms.write'));
        $this->accounts()->setStatus($editor, $account, true);
        $this->accounts()->revokeToken($editor, $token);
        $this->assertFalse($this->accounts()->lacksScope($plain, 'demo:terms.write'));

        $this->assertNull($token->refresh()->last_used_at);
        $this->assertSame(0, ServiceAccountAudit::query()->where('action', 'token.used')->count());
    }

    /** #146: Nutzung eines Tokens protokollieren (ohne Person). */
    public function test_nutzung_protokollieren(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $token] = $this->accounts()->createToken($editor, $account, 'a', 30);

        $this->accounts()->logUse($token, 'sync.run', ['neu' => 3]);
        $this->accounts()->logUse($token, 'sync.run', ['neu' => 0], 'denied');

        $entries = ServiceAccountAudit::query()->where('action', 'sync.run')->orderBy('id')->get();
        $this->assertSame([[$account->id, $token->id, null, 'Token', ['neu' => 3], 'ok'], [$account->id, $token->id, null, 'Token', ['neu' => 0], 'denied']],
            $entries->map(fn (ServiceAccountAudit $e): array => [$e->service_account_id, $e->token_id, $e->actor_id, $e->actor_label, $e->details, $e->result])->all());
    }

    /** #146: Scopes aus dem Manifest, Anzeige mit heutigen Namen, ausdrückliche Rechte je Scope. */
    public function test_scopes_aus_manifest_anzeige_und_ausdrueckliche_rechte(): void
    {
        $this->assertSame(['read-org', 'demo:terms.read'], ServiceAccounts::expand(['read-org']));
        $this->assertSame(['demo:terms.read', 'demo:terms.write'], ServiceAccounts::current(['demo:terms.write', 'read-org', 'unbekannt']));

        config()->set('eduksx.service_accounts.scope_abilities', ['demo:users.admin' => ['service_accounts.admin'], 'demo:terms.read' => []]);
        $account = $this->accounts()->create($this->user(self::EDITOR), 'X', 'Y', ['demo:users.admin']);
        $this->assertSame(['demo:users.admin'], $account->scopes);
        try {
            $this->accounts()->create($this->user(self::ADMIN), 'X', 'Y', ['demo:terms.read']);
            $this->fail('Scope ohne Recht');
        } catch (ServiceAccountDenied $e) {
            $this->assertStringContainsString('über die eigenen Rechte', $e->getMessage());
        }

        config()->set('eduksx.service_accounts.scopes', []);
        config()->set('eduksx.manifest.scopes_offered', ['demo:a', 'demo:b']);
        $this->assertSame(['demo:a' => 'demo:a', 'demo:b' => 'demo:b'], ServiceAccounts::scopes());
    }

    /** #146: Sichtbarkeit und Verwaltung: eigene Konten, Organisationskonten nur über manageUsing, Recht nötig. */
    public function test_sichtbarkeit_und_verwalten_im_einzelnen(): void
    {
        $editor = $this->user(self::EDITOR);
        $own = $this->accounts()->create($editor, 'Eigenes', 'Y', ['demo:terms.read']);
        $this->accounts()->create($this->user(self::ADMIN), 'Fremdes', 'Y', ['demo:terms.read']);

        $this->assertSame([$own->id], $this->accounts()->visibleFor($editor)->pluck('id')->all());
        $this->assertSame(2, $this->accounts()->visibleFor($this->user(self::ADMIN))->count());

        // manageUsing gilt in der Liste nur für Konten einer Organisation
        ServiceAccounts::manageUsing(fn (): bool => true);
        $this->assertSame(0, $this->accounts()->visibleFor($this->user(self::TEST_PERSON))->count());
        $this->assertTrue($this->accounts()->canManage($this->user(self::TEST_PERSON), $own));
        ServiceAccounts::manageUsing(null);

        // verantwortlich, aber ohne das Recht: nicht verwalten
        $without = '0193a1b2-0000-7000-8000-00000000a009';
        $own->forceFill(['responsible_user_id' => $without])->save();
        $this->assertFalse($this->accounts()->canManage($this->user($without), $own));
        $this->assertFalse($this->accounts()->canManage($editor, $own));
    }

    /** #146: Grenzen der Übergangszeit und der Gültigkeit beim Wechsel. */
    public function test_wechsel_grenzen_und_sofort_ablaufen(): void
    {
        $this->freezeSecond();
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $old, 'plain' => $oldPlain] = $this->accounts()->createToken($editor, $account, 'prod', 100);

        // Übergangszeit 0: das alte Token läuft sofort ab
        ['token' => $new, 'plain' => $newPlain] = $this->accounts()->rotateToken($editor, $old, 30, 0);
        $this->assertTrue($old->refresh()->expires_at->equalTo(now()));
        $this->assertNull($this->accounts()->authenticate($oldPlain));
        $this->assertNotNull($this->accounts()->authenticate($newPlain));
        $this->assertTrue($new->refresh()->expires_at->equalTo(now()->addDays(30)));

        // Höchstwerte sind erlaubt; das abgelöste Token gilt noch die Übergangszeit
        ['token' => $max] = $this->accounts()->rotateToken($editor, $new, 365, 168);
        $this->assertTrue($new->refresh()->expires_at->equalTo(now()->addHours(168)));
        $this->assertTrue($max->refresh()->expires_at->equalTo(now()->addDays(365)));

        foreach ([[0, 24, 'Gültigkeit 1 bis 365 Tage.'], [30, -1, 'Übergangszeit 0 bis 168 Stunden.'], [30, 169, 'Übergangszeit 0 bis 168 Stunden.']] as [$days, $overlap, $message]) {
            try {
                $this->accounts()->rotateToken($editor, $max, $days, $overlap);
                $this->fail("Wechsel {$days}/{$overlap}");
            } catch (ServiceAccountDenied $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->accounts()->revokeToken($editor, $max);
        try {
            $this->accounts()->rotateToken($editor, $max, 30);
            $this->fail('widerrufen');
        } catch (ServiceAccountDenied $e) {
            $this->assertSame('Das Token ist widerrufen oder abgelaufen; bitte ein neues ausstellen.', $e->getMessage());
        }
    }

    /** #146: Liste «läuft bald ab» ohne widerrufene und abgelaufene Tokens, nach Ablauf sortiert. */
    public function test_bald_ablaufende_tokens(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        ['token' => $ten] = $this->accounts()->createToken($editor, $account, 'zehn', 10);
        ['token' => $five] = $this->accounts()->createToken($editor, $account, 'fuenf', 5);
        ['token' => $revoked] = $this->accounts()->createToken($editor, $account, 'widerrufen', 3);
        ['token' => $expired] = $this->accounts()->createToken($editor, $account, 'abgelaufen', 3);
        $this->accounts()->createToken($editor, $account, 'lang', 60);
        $this->accounts()->revokeToken($editor, $revoked);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->assertSame([$five->id, $ten->id], $this->accounts()->expiringTokens(30)->pluck('id')->all());
        $this->assertSame([$five->id], $this->accounts()->expiringTokens(5)->pluck('id')->all());
    }

    public function test_eigene_modellklassen_des_moduls(): void
    {
        config()->set('eduksx.service_accounts.models', [
            'account' => ModuleServiceAccount::class,
            'token' => ModuleServiceAccountToken::class,
            'audit' => ModuleServiceAccountAudit::class,
        ]);
        $editor = $this->user(self::EDITOR);

        $account = $this->accounts()->create($editor, 'Intranet', 'Begriffe', ['demo:terms.write']);
        $this->assertInstanceOf(ModuleServiceAccount::class, $account);
        $this->assertSame([$account->id], ModuleServiceAccount::$created);

        ['token' => $token, 'plain' => $plain] = $this->accounts()->createToken($editor, $account, 'prod', 30);
        $this->assertInstanceOf(ModuleServiceAccountToken::class, $token);
        $this->assertInstanceOf(ModuleServiceAccountToken::class, $account->tokens()->first());

        $used = $this->accounts()->authenticate($plain, 'demo:terms.write');
        $this->assertInstanceOf(ModuleServiceAccountToken::class, $used);
        $this->assertInstanceOf(ModuleServiceAccount::class, $used->account);
        $this->postJson('/api/v1/demo', [], ['Authorization' => 'Bearer '.$plain])->assertOk();

        ['token' => $next] = $this->accounts()->rotateToken($editor, $token, 30);
        $this->assertInstanceOf(ModuleServiceAccountToken::class, $next);
        $this->assertInstanceOf(ModuleServiceAccount::class, $this->accounts()->visibleFor($editor)->firstOrFail());
        $this->assertSame([$next->id], $this->accounts()->expiringTokens(30)->pluck('id')->all());

        $this->assertSame(4, ModuleServiceAccountAudit::$created);
        $this->assertSame(['service.created', 'token.created', 'service.access', 'token.rotated'], ServiceAccountAudit::query()->orderBy('id')->pluck('action')->all());

        // Regeln des Protokolls gelten auch für die Klasse des Moduls
        $entry = ModuleServiceAccountAudit::query()->latest('id')->firstOrFail();
        $this->assertTrue(Str::isUuid($entry->event_id));
        $this->expectException(LogicException::class);
        $entry->forceFill(['result' => 'denied'])->save();
    }

    public function test_modellklasse_muss_vom_core_modell_erben(): void
    {
        config()->set('eduksx.service_accounts.models.token', null);
        $this->assertSame(ServiceAccountToken::class, ServiceAccounts::tokenModel());

        config()->set('eduksx.service_accounts.models.account', Note::class);
        $this->expectException(LogicException::class);
        $this->accounts()->create($this->user(self::EDITOR), 'X', 'Y', ['demo:terms.read']);
    }

    public function test_alte_scope_namen_transitiv_und_ohne_endlosschleife(): void
    {
        config()->set('eduksx.service_accounts.legacy_scopes', [
            'propose' => ['demo:terms.create', 'demo:terms.read'],
            'demo:terms.create' => ['demo:terms.write'],
            'kreis-a' => ['kreis-b'],
            'kreis-b' => ['kreis-a'],
        ]);
        $this->assertSame(['propose', 'demo:terms.create', 'demo:terms.read', 'demo:terms.write'], ServiceAccounts::expand(['propose']));
        $this->assertSame(['kreis-a', 'kreis-b'], ServiceAccounts::expand(['kreis-a']));
        $this->assertSame(['demo:terms.read', 'demo:terms.write'], ServiceAccounts::current(['propose']));

        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['propose']);
        $this->assertSame(['demo:terms.read', 'demo:terms.write'], $account->scopes);

        // gespeichert vor der Umbenennung: gilt über die ganze Kette
        $old = $this->accounts()->create($editor, 'Alt', 'Y', ['demo:terms.read']);
        $old->forceFill(['scopes' => ['propose']])->save();
        $this->assertTrue($old->fresh()?->hasScope('demo:terms.write'));
        $this->assertSame(['demo:terms.read', 'demo:terms.write'], ServiceAccounts::current($old->fresh()?->scopes ?? []));
    }

    public function test_alte_namen_mitspeichern_und_in_der_anzeige_ausblenden(): void
    {
        config()->set('eduksx.service_accounts.legacy_scopes', ['demo:terms.edit' => ['demo:terms.write']]);
        config()->set('eduksx.service_accounts.stored_aliases', ['demo:terms.write' => 'demo:terms.edit']);
        $editor = $this->user(self::EDITOR);

        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.write']);
        $this->assertSame(['demo:terms.write', 'demo:terms.edit'], $account->fresh()?->scopes);
        $this->assertSame(['demo:terms.write'], ServiceAccounts::current($account->scopes));
        $created = ServiceAccountAudit::query()->where('action', 'service.created')->firstOrFail();
        $this->assertSame(['demo:terms.write'], $created->details['scopes'] ?? null);

        // Eingabe mit dem alten Namen: heutiger Name, alter mitgespeichert, nichts doppelt
        $legacy = $this->accounts()->create($editor, 'Alt', 'Y', ['demo:terms.edit', 'demo:terms.write']);
        $this->assertSame(['demo:terms.write', 'demo:terms.edit'], $legacy->scopes);

        $this->accounts()->updateScopes($editor, $account, ['demo:terms.read']);
        $this->assertSame(['demo:terms.read'], $account->fresh()?->scopes);
        $this->accounts()->updateScopes($editor, $account, ['demo:terms.read', 'demo:terms.write']);
        $this->assertSame(['demo:terms.read', 'demo:terms.write', 'demo:terms.edit'], $account->fresh()?->scopes);
    }

    public function test_konfigurationsfehler_beim_aendern_ohne_eintrag_ok(): void
    {
        $editor = $this->user(self::EDITOR);
        $account = $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
        config()->set('eduksx.service_accounts.stored_aliases', ['demo:terms.write' => 'demo:users.admin']);
        try {
            $this->accounts()->updateScopes($editor, $account, ['demo:terms.read', 'demo:terms.write']);
            $this->fail('LogicException erwartet');
        } catch (LogicException) {
            $this->assertSame(['demo:terms.read'], $account->fresh()?->scopes);
            $this->assertSame(0, ServiceAccountAudit::query()->where('action', 'service.scopes')->count());
        }
    }

    public function test_angebotener_scope_ist_kein_alter_name(): void
    {
        config()->set('eduksx.service_accounts.legacy_scopes', ['demo:terms.read' => ['demo:terms.write']]);
        $this->expectException(LogicException::class);
        ServiceAccounts::expand(['demo:terms.read']);
    }

    public function test_mitgespeicherter_name_gibt_nie_mehr_rechte(): void
    {
        // ein angebotener Scope ist kein alter Name
        config()->set('eduksx.service_accounts.stored_aliases', ['demo:terms.read' => 'demo:terms.write']);
        $editor = $this->user(self::EDITOR);
        try {
            $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
            $this->fail('LogicException erwartet');
        } catch (LogicException) {
            $this->assertSame(0, ServiceAccount::query()->count());
        }

        // ein alter Name, der über legacy_scopes weitere Rechte bringt
        config()->set('eduksx.service_accounts.legacy_scopes', ['demo:alt' => ['demo:terms.read', 'demo:users.admin']]);
        config()->set('eduksx.service_accounts.stored_aliases', ['demo:terms.read' => 'demo:alt']);
        $this->expectException(LogicException::class);
        $this->accounts()->create($editor, 'X', 'Y', ['demo:terms.read']);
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
