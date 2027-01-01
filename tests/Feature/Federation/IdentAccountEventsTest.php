<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Testing\SendsPlatformEvents;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/ident-reconciliation');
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
        $this->assertSame([['action' => 'access.audit.organization_closed', 'target_id' => self::ORG, 'result' => 'ok'],   // Protokoll geschlossen (#437)
            ['action' => 'organization.removed_by_ident', 'target_id' => self::ORG, 'result' => 'ok']], $this->audit());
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

    /** Organisation auf die lokale Anmeldung zurückgekehrt (KONZEPT-ANMELDUNG AU4, #632): Meldungen von Ident werden nur vermerkt. */
    public function test_returned_organization_ignores_ident(): void
    {
        foreach (glob(__DIR__.'/../../../database/migrations/access-{state,assignments}/*.php', GLOB_BRACE) ?: [] as $file) {
            (require $file)->up();
        }
        IdentTransitions::giveBack(self::ORG);
        AuthMode::returnedUsing(fn (string $id): ?string => $id === self::ACCOUNT ? AuthMode::RETURN_DONE : null);
        $this->assertTrue(IdentAccountEvents::keeps('sub-0001'), 'auch kein Eintrag im Löschregister');
        $this->assertFalse(IdentAccountEvents::keeps('sub-9999'));
        $person = ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'];
        $this->postPlatformEvent('ident.user.deleted', $person)->assertNoContent();
        $this->postPlatformEvent('ident.membership.removed', ['organization_id' => self::ORG, 'role' => 'member'] + $person)->assertNoContent();
        $this->postPlatformEvent('ident.organization.deleted', ['organization_id' => self::ORG])->assertNoContent();

        $this->assertSame([], $this->accounts->calls);
        $this->assertTrue(IdentityLinks::isLinked(self::ACCOUNT));
        $this->assertSame(['account.deletion_ignored', 'membership.removal_ignored', 'organization.removal_ignored'], array_values(array_filter(array_column($this->audit(), 'action'), fn (string $a): bool => str_ends_with($a, '_ignored'))));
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

    // ── Mutationstests (Core #377): direkte Aufrufe, Fehlertexte, Vermerke des Bestandsabgleichs ─────────────────────

    /** @param  array<string, mixed>  $data */
    private static function received(string $type, array $data): PlatformEventReceived
    {
        return new PlatformEventReceived((string) Str::uuid7(), $type, 'https://ident.example.test', '2026-12-18T02:00:00Z', null, $data);
    }

    private function insertMark(string $accountId, string $organizationId): void
    {
        DB::table('ident_reconciliation_marks')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $accountId, 'organization_id' => $organizationId, 'status' => 'unknown',
            'state_id' => '0193a1b2-0000-7000-8000-00000000d001', 'run_id' => '0193a1b2-0000-7000-8000-00000000d002',
            'first_seen_at' => '2026-12-18 02:00:00', 'recount' => false, 'created_at' => '2026-12-18 02:00:00', 'updated_at' => '2026-12-18 02:00:00',
        ]);
    }

    public function test_die_vier_listener_lassen_sich_direkt_aufrufen(): void
    {
        IdentAccountEvents::userDisabled(self::received(IdentAccountEvents::USER_DISABLED, ['subject' => 'sub-0001']));
        IdentAccountEvents::membershipRemoved(self::received(IdentAccountEvents::MEMBERSHIP_REMOVED, ['subject' => 'sub-0001', 'organization_id' => self::ORG]));
        IdentAccountEvents::organizationDeleted(self::received(IdentAccountEvents::ORGANIZATION_DELETED, ['organization_id' => self::ORG]));
        IdentAccountEvents::userDeleted(self::received(IdentAccountEvents::USER_DELETED, ['subject' => 'sub-0001']));

        $this->assertSame([['lock', self::ACCOUNT], ['removeMembership', self::ACCOUNT, self::ORG], ['removeOrganization', self::ORG], ['delete', self::ACCOUNT]], $this->accounts->calls);
        $this->assertSame(
            ['account.locked_by_ident', 'membership.removed_by_ident', 'organization.removed_by_ident', 'account.deleted_by_ident'],
            array_values(array_filter(array_column($this->audit(), 'action'), fn ($a) => $a !== 'security_log.forgotten')),
        );
    }

    public function test_loeschung_ohne_subjekt_bleibt_ohne_wirkung(): void
    {
        IdentAccountEvents::userDeleted(self::received(IdentAccountEvents::USER_DELETED, ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001']));
        IdentAccountEvents::userDeleted(self::received(IdentAccountEvents::USER_DELETED, ['subject' => '']));

        $this->assertSame([], $this->accounts->calls);
        $this->assertSame([], $this->audit());
        $this->assertTrue(IdentityLinks::isLinked(self::ACCOUNT));
    }

    public function test_fehlender_anbieter_meldet_text_und_protokoll(): void
    {
        config(['eduksx.federation.ident_provider' => 'fehlt']);
        Log::spy();

        try {
            IdentAccountEvents::organizationDeleted(self::received(IdentAccountEvents::ORGANIZATION_DELETED, ['organization_id' => self::ORG]));
            $this->fail('nicht abgewiesen');
        } catch (ProblemException $e) {
            $this->assertSame(500, $e->status);
            $this->assertSame('event_failed', $e->problemCode);
            $this->assertTrue($e->common);
            $this->assertSame('Anbieter für Ident ist nicht eingerichtet.', $e->getMessage());
        }
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.ident_provider_missing'
            && $context === ['type' => 'ident.organization.deleted']);
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_kontomodell_ohne_lifecycle_meldet_text_und_protokoll(): void
    {
        Federation::accountsUsing(null);
        Log::spy();

        try {
            IdentAccountEvents::userDisabled(self::received(IdentAccountEvents::USER_DISABLED, ['subject' => 'sub-0001']));
            $this->fail('nicht abgewiesen');
        } catch (ProblemException $e) {
            $this->assertSame(500, $e->status);
            $this->assertSame('event_failed', $e->problemCode);
            $this->assertSame('Das Modul nimmt Konto-Ereignisse nicht entgegen.', $e->getMessage());
        }
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.lifecycle_missing'
            && $context === ['type' => 'ident.user.disabled']);
        $this->assertSame([], $this->audit());
    }

    public function test_fehler_im_modul_meldet_text_und_nur_die_klasse(): void
    {
        $this->accounts->fail = true;
        Log::spy();

        try {
            IdentAccountEvents::userDisabled(self::received(IdentAccountEvents::USER_DISABLED, ['subject' => 'sub-0001']));
            $this->fail('nicht abgewiesen');
        } catch (ProblemException $e) {
            $this->assertSame('Das Modul hat das Ereignis nicht verarbeitet.', $e->getMessage());
        }
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'eduksx.federation.lifecycle_failed'
            && $context === ['type' => 'ident.user.disabled', 'error' => 'RuntimeException']);
    }

    public function test_fehlende_tabelle_der_verknuepfungen_wird_gemeldet(): void
    {
        $this->assertNull(IdentAccountEvents::misconfiguration());

        Schema::drop(Federation::TABLE);

        $this->assertSame('Tabelle '.Federation::TABLE.' fehlt: vendor:publish --tag='.Federation::MIGRATIONS_TAG.' und migrieren.', IdentAccountEvents::misconfiguration());
    }

    public function test_loeschung_entfernt_die_vermerke_des_bestandsabgleichs_nur_dieses_kontos(): void
    {
        $other = '0193a1b2-0000-7000-8000-0000000a0002';
        $this->insertMark(self::ACCOUNT, self::ORG);
        $this->insertMark(self::ACCOUNT, '00000000-0000-0000-0000-000000000000');
        $this->insertMark($other, self::ORG);

        $this->postPlatformEvent('ident.user.deleted', ['user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001'])->assertNoContent();

        $this->assertSame([$other], DB::table('ident_reconciliation_marks')->pluck('account_id')->all());
    }

    public function test_entzug_entfernt_nur_den_vermerk_dieser_zugehoerigkeit(): void
    {
        $org2 = '0193a1b2-0000-7000-8000-0000000b0002';
        $this->insertMark(self::ACCOUNT, self::ORG);
        $this->insertMark(self::ACCOUNT, $org2);

        $this->postPlatformEvent('ident.membership.removed', [
            'organization_id' => self::ORG, 'user_id' => '0193a1b2-0000-7000-8000-0000000c0001', 'subject' => 'sub-0001', 'role' => 'member',
        ])->assertNoContent();

        $this->assertSame([$org2], DB::table('ident_reconciliation_marks')->pluck('organization_id')->all());
    }

    public function test_zusatzangaben_der_ausfuehrung_landen_im_protokoll(): void
    {
        IdentAccountEvents::membershipGone('ident', self::ACCOUNT, self::ORG, ['origin' => 'reconciliation', 'status' => 'removed', 'subject' => 'sub-0001']);

        $row = DB::table('security_events')->first();
        $this->assertSame('membership.removed_by_ident', $row->action);
        $this->assertSame(self::ORG, $row->organization_id);
        $details = json_decode((string) $row->details, true);
        $this->assertSame('reconciliation', $details['origin']);
        $this->assertSame('removed', $details['status']);
        $this->assertArrayNotHasKey('subject', $details);
        $this->assertStringNotContainsString('sub-0001', (string) $row->details);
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
