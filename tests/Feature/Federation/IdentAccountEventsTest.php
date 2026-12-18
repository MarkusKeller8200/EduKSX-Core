<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Testing\SendsPlatformEvents;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Konten aus Ident (S3, #184): Sperre, Löschung und gelöschte Organisation kommen über S4 beim Modul an. Alle
 * Subjekte und IDs erfunden (Auflage Q8).
 */
final class IdentAccountEventsTest extends TestCase
{
    use RefreshDatabase, SendsPlatformEvents;

    private const KEY = 'test-schluessel-0123456789abcdef0123456789abcdef';

    private const ISSUER = 'https://ident.example.test';

    private const ACCOUNT = '0193a1b2-0000-7000-8000-0000000a0001';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private LifecycleAccounts $accounts;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.events.keys', [self::KEY]);
        $app['config']->set('eduksx.events.sources', [self::PLATFORM_EVENT_SOURCE]);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/events');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new LifecycleAccounts;
        Federation::accountsUsing($this->accounts);
        IdentityLinks::link(new Identity('ident', self::ISSUER, 'sub-0001'), self::ACCOUNT);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        parent::tearDown();
    }

    /** @return list<array{action: string, target_id: ?string, result: ?string}> */
    private function audit(): array
    {
        return DB::table('security_events')->orderBy('id')->get()
            ->map(fn ($row): array => ['action' => $row->action, 'target_id' => $row->target_id, 'result' => $row->result])->all();
    }

    public function test_sperre_sperrt_das_konto_im_modul(): void
    {
        $this->postPlatformEvent('ident.user.disabled', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'])->assertNoContent();

        $this->assertSame([['lock', self::ACCOUNT]], $this->accounts->calls);
        $this->assertSame([['action' => 'account.locked_by_ident', 'target_id' => self::ACCOUNT, 'result' => 'ok']], $this->audit());
        $this->assertTrue(IdentityLinks::isLinked(self::ACCOUNT));
    }

    public function test_loeschung_loescht_konto_und_verknuepfung(): void
    {
        $this->postPlatformEvent('ident.user.deleted', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'])->assertNoContent();

        $this->assertSame([['delete', self::ACCOUNT]], $this->accounts->calls);
        $this->assertFalse(IdentityLinks::isLinked(self::ACCOUNT));
        // Nachweis bleibt, aber nur mit Pseudonym (D3, F79)
        $deleted = DB::table('security_events')->where('action', 'account.deleted_by_ident')->first();
        $this->assertNotNull($deleted);
        $this->assertSame('ok', $deleted->result);
        $this->assertNull($deleted->target_id);
        $this->assertNotEmpty($deleted->target_ref);
        $all = (string) json_encode(DB::table('security_events')->get());
        $this->assertStringNotContainsString('sub-0001', $all);
        $this->assertStringNotContainsString(self::ACCOUNT, $all);
    }

    public function test_geloeschte_organisation_geht_ans_modul(): void
    {
        $this->postPlatformEvent('ident.organization.deleted', ['organization_id' => self::ORG])->assertNoContent();

        $this->assertSame([['removeOrganization', self::ORG]], $this->accounts->calls);
        $this->assertSame([['action' => 'organization.removed_by_ident', 'target_id' => self::ORG, 'result' => 'ok']], $this->audit());
    }

    public function test_entzug_der_zugehoerigkeit_geht_ans_modul(): void
    {
        $this->postPlatformEvent('ident.membership.removed', [
            'organization_id' => self::ORG, 'user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001', 'role' => 'member',
        ])->assertNoContent();

        $this->assertSame([['removeMembership', self::ACCOUNT, self::ORG]], $this->accounts->calls);
        $this->assertSame([['action' => 'membership.removed_by_ident', 'target_id' => self::ACCOUNT, 'result' => 'ok']], $this->audit());
        $this->assertSame(self::ORG, DB::table('security_events')->value('organization_id'));
        $this->assertStringNotContainsString('sub-0001', (string) json_encode(DB::table('security_events')->get()));
        $this->assertTrue(IdentityLinks::isLinked(self::ACCOUNT));
    }

    public function test_entzug_ohne_subjekt_bleibt_ohne_wirkung(): void
    {
        Log::spy();

        $this->postPlatformEvent('ident.membership.removed', [
            'organization_id' => self::ORG, 'user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'role' => 'admin',
        ])->assertNoContent();

        $this->assertSame([], $this->accounts->calls);
        $this->assertSame([], $this->audit());
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.event_unmatched'
            && $context === ['type' => 'ident.membership.removed']);
    }

    public function test_fehler_beim_entzug_fuehrt_zur_wiederholung(): void
    {
        $this->accounts->fail = true;

        $this->postPlatformEvent('ident.membership.removed', [
            'organization_id' => self::ORG, 'user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001', 'role' => 'member',
        ])->assertStatus(500);

        $this->assertSame([], $this->audit());
    }

    public function test_unbekanntes_subjekt_bleibt_ohne_wirkung_und_ohne_subjekt_im_protokoll(): void
    {
        Log::spy();

        $this->postPlatformEvent('ident.user.deleted', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0002', 'subject' => 'sub-unbekannt'])->assertNoContent();

        $this->assertSame([], $this->accounts->calls);
        $this->assertSame([], $this->audit());
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.event_unmatched'
            && $context === ['type' => 'ident.user.deleted']);
    }

    public function test_wiederholtes_ereignis_wirkt_nur_einmal(): void
    {
        $id = '0193a1b2-0000-7000-8000-0000000d0001';
        $this->postPlatformEvent('ident.user.disabled', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'], id: $id)->assertNoContent();
        $this->postPlatformEvent('ident.user.disabled', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'], id: $id)->assertNoContent();

        $this->assertCount(1, $this->accounts->calls);
    }

    public function test_fehler_im_modul_ergibt_500_ohne_personendaten_im_protokoll_und_wird_wiederholt(): void
    {
        $this->accounts->fail = true;
        Log::spy();

        $this->postPlatformEvent('ident.user.deleted', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'], id: '0193a1b2-0000-7000-8000-0000000d0002')
            ->assertStatus(500);

        $this->assertTrue(IdentityLinks::isLinked(self::ACCOUNT));
        $this->assertSame([], $this->audit());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.lifecycle_failed'
            && $context === ['type' => 'ident.user.deleted', 'error' => 'RuntimeException']);

        // Ident stellt erneut zu: jetzt klappt es
        $this->accounts->fail = false;
        $this->postPlatformEvent('ident.user.deleted', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'], id: '0193a1b2-0000-7000-8000-0000000d0002')
            ->assertNoContent();
        $this->assertFalse(IdentityLinks::isLinked(self::ACCOUNT));
    }

    public function test_zweite_loeschung_mit_neuer_ereignis_id_bleibt_ohne_wirkung(): void
    {
        $data = ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'];
        $this->postPlatformEvent('ident.user.deleted', $data, id: '0193a1b2-0000-7000-8000-0000000d0011')->assertNoContent();
        $this->postPlatformEvent('ident.user.deleted', $data, id: '0193a1b2-0000-7000-8000-0000000d0012')->assertNoContent();

        $this->assertSame([['delete', self::ACCOUNT]], $this->accounts->calls);
        $this->assertSame(1, DB::table('security_events')->where('action', 'account.deleted_by_ident')->count());
    }

    public function test_modul_ohne_lifecycle_ergibt_500_und_pruefung_meldet_es(): void
    {
        Federation::accountsUsing(null);

        $this->postPlatformEvent('ident.user.disabled', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'])->assertStatus(500);
        $this->assertStringContainsString('AccountLifecycle', (string) IdentAccountEvents::misconfiguration());
    }

    public function test_fehlender_anbieter_ergibt_500_und_pruefung_meldet_es(): void
    {
        config(['eduksx.federation.ident_provider' => 'fehlt']);

        $this->postPlatformEvent('ident.organization.deleted', ['organization_id' => self::ORG])->assertStatus(500);
        $this->assertSame([], $this->accounts->calls);
        $this->assertStringContainsString('nicht eingerichtet', (string) IdentAccountEvents::misconfiguration());
    }

    public function test_richtige_einrichtung_meldet_keinen_fehler(): void
    {
        $this->assertNull(IdentAccountEvents::misconfiguration());
    }

    public function test_anderer_aussteller_wird_nicht_zugeordnet(): void
    {
        DB::table(Federation::TABLE)->delete();
        IdentityLinks::link(new Identity('anderer', 'https://andere.example.test', 'sub-0001'), self::ACCOUNT);

        $this->postPlatformEvent('ident.user.disabled', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'])->assertNoContent();

        $this->assertSame([], $this->accounts->calls);
    }
}

/** Kontomodell im Speicher: hält nur fest, was Core aufruft. */
final class LifecycleAccounts implements AccountLifecycle, AccountResolver
{
    /** @var list<list<string>> */
    public array $calls = [];

    public bool $fail = false;

    public function find(string $accountId): ?Authenticatable
    {
        return null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return false;
    }

    public function verifyPassword(Authenticatable $account, #[\SensitiveParameter] string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, #[\SensitiveParameter] string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return new Response('');
    }

    public function lock(string $accountId): void
    {
        $this->call('lock', $accountId);
    }

    public function delete(string $accountId): void
    {
        $this->call('delete', $accountId);
    }

    public function removeMembership(string $accountId, string $organizationId): void
    {
        $this->call('removeMembership', $accountId, $organizationId);
    }

    public function removeOrganization(string $organizationId): void
    {
        $this->call('removeOrganization', $organizationId);
    }

    private function call(string $method, string ...$ids): void
    {
        if ($this->fail) {
            throw new RuntimeException('Modul nicht bereit');
        }
        $this->calls[] = [$method, ...$ids];
    }
}
