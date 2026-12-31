<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

/** Höchstens eine Verknüpfung je Konto und Aussteller; ruhen, lösen, freigeben (KONZEPT-ANMELDUNG §4a, #453). Alle Werte erfunden. */
final class LinkManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const PERSON = '0f1e2d3c-0000-4000-8000-000000000017';

    private const ADMIN = '0f1e2d3c-0000-4000-8000-000000000018';

    private const SECOND_ADMIN = '0f1e2d3c-0000-4000-8000-000000000019';

    private LinkAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['federation', 'security', 'ident-reconciliation'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.backchannel_logout', true);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T08:00:00Z'));
        $this->accounts = new LinkAccounts([
            ['id' => self::PERSON, 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'],
            ['id' => self::ADMIN, 'login' => 'admin@example.test', 'password' => 'Passwort-0002', 'privileged' => true, 'code' => '123456'],
            ['id' => self::SECOND_ADMIN, 'login' => 'admin2@example.test', 'password' => 'Passwort-0003', 'privileged' => true, 'code' => '123456'],
        ]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function identity(string $subject = 'sub-0001'): Identity
    {
        return new Identity('ident', self::ISSUER, $subject, freshFactor: true);
    }

    /** Bestand von vor #453: ohne den eindeutigen Index. */
    private function second(string $subject = 'sub-0002'): string
    {
        if (Schema::hasIndex('identity_links', 'identity_links_account_issuer_unique')) {
            Schema::table('identity_links', fn (Blueprint $t) => $t->dropUnique('identity_links_account_issuer_unique'));
        }
        DB::table('identity_links')->insert(['id' => $id = (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => $subject, 'account_id' => self::PERSON, 'linked_at' => CarbonImmutable::now()]);

        return $id;
    }

    private function request(?string $as = null, bool $fresh = false): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        StepUp::forget($request);
        if ($as !== null) {
            Auth::setUser($this->accounts->find($as) ?? $this->fail('Konto fehlt'));
        }
        if ($fresh) {
            StepUp::confirmed($request);
        }

        return $request;
    }

    private function assertFails(string $reason, callable $step): void
    {
        try {
            $step();
        } catch (FederationFailed $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail('Nicht abgewiesen: '.$reason);
    }

    /** @return list<array<string, mixed>> */
    private function events(string $action): array
    {
        return DB::table('security_events')->where('action', $action)->orderBy('id')->get()
            ->map(fn ($row): array => ['actor' => $row->actor_id, 'target' => $row->target_id, 'result' => $row->result] + (array) json_decode((string) $row->details, true))->all();
    }

    private function linkId(): string
    {
        return (string) DB::table('identity_links')->orderBy('linked_at')->value('id');
    }

    public function test_zweite_verknuepfung_wird_erst_nach_der_bestaetigung_mit_grund_abgewiesen(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        FederatedLogin::complete($this->request(), self::identity('sub-0002'), $this->accounts);

        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'falsch'])
            ->assertSessionHasErrors(['login' => __('eduksx::auth.federation_link_failed')]);
        $response = $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001']);

        $response->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_account_linked'));
        $this->assertSame(['sub-0001'], DB::table('identity_links')->pluck('subject')->all());
        $refused = $this->events('identity.link_refused');
        $this->assertSame([[null, 'link_refused'], [self::PERSON, 'account_linked']], array_map(fn (array $e): array => [$e['actor'], $e['reason']], $refused));
    }

    public function test_datenbank_erzwingt_eine_verknuepfung_je_aussteller(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(new Identity('anderer', 'https://login.example.test', 'sub-0001'), self::PERSON);
        $this->assertFails('account_linked', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));
        $this->assertFails('already_linked', fn () => IdentityLinks::link(self::identity(), self::ADMIN));

        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(fn () => DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-0002', 'account_id' => self::PERSON, 'linked_at' => now()]));
    }

    public function test_mehrere_verknuepfungen_ruhen_und_die_person_erfaehrt_den_grund(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->second();
        foreach (['sub-0001', 'sub-0002'] as $subject) {
            $this->assertFails('link_ambiguous', fn () => FederatedLogin::complete($this->request(), self::identity($subject), $this->accounts));
        }
        $this->assertNull(IdentityLinks::subjectForAccount(self::ISSUER, self::PERSON));
        $this->assertSame(__('eduksx::auth.federation_link_ambiguous'), FederationFailed::because('link_ambiguous')->message());
        $this->assertSame(['account' => self::PERSON, 'subjects' => [], 'linked' => true, 'ambiguous' => true], IdentAccounts::of(self::PERSON));
        $this->assertSame(['sub-0002'], IdentAccounts::of('sub-0002')['subjects'], 'nie die Kennung der anderen Person');
    }

    public function test_migration_bricht_mit_anzahl_ab_und_laeuft_nach_der_klaerung(): void
    {
        /** @var Migration&object{up: callable, down: callable} $migration */
        $migration = require __DIR__.'/../../../database/migrations/federation/2026_12_23_000200_limit_identity_links_per_account.php';
        $migration->down();
        IdentityLinks::link(self::identity(), self::PERSON);
        CarbonImmutable::setTestNow('2026-12-23T09:00:00Z');
        $second = $this->second();
        try {
            $migration->up();
            $this->fail('Migration muss abbrechen');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('1 Konto/Konten', $e->getMessage());
            $this->assertStringContainsString('eduksx:verknuepfungen-pruefen', $e->getMessage());
        }

        $this->artisan('eduksx:verknuepfungen-pruefen')->expectsOutputToContain('Konto '.self::PERSON)->doesntExpectOutputToContain('sub-000')->assertFailed();
        $this->artisan('eduksx:verknuepfungen-pruefen', ['--loesen' => $second])->assertFailed();
        $this->assertSame(2, DB::table('identity_links')->count(), 'ohne Auftrag geschieht nichts');
        CarbonImmutable::setTestNow('2026-12-23T10:00:00Z');
        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--loesen' => $second, '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--loesen' => $this->linkId(), '--auftrag' => 'A-1'])->assertFailed()->run();
        $this->assertSame(['sub-0001'], DB::table('identity_links')->pluck('subject')->all(), 'die letzte Verknüpfung bleibt');

        $period = $this->events('identity.ambiguous');
        $this->assertCount(1, $period);
        $this->assertSame([self::PERSON, '2026-12-23T09:00:00Z', '2026-12-23T10:00:00Z'], [$period[0]['target'], $period[0]['from'], $period[0]['until']]);
        $this->assertTrue(IdentAccounts::of(self::PERSON)['ambiguous'], 'die Auskunft nennt die Zeit davor');
        $this->assertStringNotContainsString('sub-000', (string) json_encode(DB::table('security_events')->get()));

        $migration->up();
        $this->assertTrue(Schema::hasIndex('identity_links', 'identity_links_account_issuer_unique'));
    }

    /** #462: Gespeichert wird in der Zeitzone des Moduls, gelesen auch. */
    #[DataProvider('zones')]
    public function test_zeitpunkte_in_der_zeitzone_des_moduls(string $zone): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set($zone);
        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T08:00:00Z')->setTimezone($zone));
            IdentityLinks::block(self::ISSUER, self::PERSON);
            IdentityLinks::release(self::ISSUER, self::PERSON, CarbonImmutable::now()->addDays(7), self::ADMIN);
            $this->assertSame('2026-12-30T08:00:00Z', IdentityLinks::releaseFor(self::ISSUER, self::PERSON)['released_until']->toIso8601ZuluString());
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30T07:59:00Z')->setTimezone($zone));
            $this->assertNotNull(IdentityLinks::releaseFor(self::ISSUER, self::PERSON));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30T08:01:00Z')->setTimezone($zone));
            $this->assertNull(IdentityLinks::releaseFor(self::ISSUER, self::PERSON), 'endet zur angezeigten Zeit');

            // Zeitumstellung im Herbst: In der doppelten Stunde gilt die frühere, die Freigabe endet nie später als angezeigt
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-18T01:30:00Z')->setTimezone($zone));
            IdentityLinks::release(self::ISSUER, self::PERSON, CarbonImmutable::parse('2026-10-25T01:30:00Z')->setTimezone($zone), self::ADMIN);
            $until = IdentityLinks::releaseFor(self::ISSUER, self::PERSON)['released_until'];
            $this->assertTrue($until->lessThanOrEqualTo(CarbonImmutable::parse('2026-10-25T01:30:00Z')));
            $this->assertTrue($until->greaterThanOrEqualTo(CarbonImmutable::parse('2026-10-25T00:30:00Z')));
        } finally {
            date_default_timezone_set($before);
        }
    }

    /** @return array<string, array{string}> */
    public static function zones(): array
    {
        return ['UTC' => ['UTC'], 'Zürich' => ['Europe/Zurich']];
    }

    public function test_loeschung_aus_ident_loest_bei_mehreren_nur_diese_verknuepfung(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->second();
        $event = fn (string $subject): PlatformEventReceived => new PlatformEventReceived((string) Str::uuid7(), 'ident.user.deleted', 'https://ident.example.test', '2026-12-23T08:00:00Z', null, ['subject' => $subject]);

        IdentAccountEvents::userDeleted($event('sub-0002'));
        $this->assertSame([], $this->accounts->deleted);
        $this->assertSame(['sub-0001'], DB::table('identity_links')->pluck('subject')->all());
        $this->assertFails('link_ambiguous', fn () => IdentityLinks::accountFor(self::identity()));
        $this->assertFails('link_ambiguous', fn () => IdentityLinks::unlink(self::identity()));
        $this->assertNull(IdentityLinks::subjectForAccount(self::ISSUER, self::PERSON));
        $this->assertTrue(IdentityLinks::ambiguous(self::ISSUER, self::PERSON));

        IdentAccountEvents::userDeleted($event('sub-0001'));
        $this->assertSame([], $this->accounts->deleted, 'ungeklärt: das Konto bleibt');
        $this->assertFails('link_ambiguous', fn () => IdentityLinks::link(self::identity('sub-0003'), self::PERSON));

        LinkManagement::clarify($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0003'), self::PERSON));
    }

    public function test_verbliebene_verknuepfung_gilt_erst_nach_ausdruecklicher_klaerung(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->second();
        $this->assertFalse(LinkManagement::clarifyOnServer(self::PERSON), 'zwei Verknüpfungen: nichts zu bestätigen');
        LinkManagement::dropDeleted(self::ISSUER, 'sub-0002', 'ident', $this->accounts);

        $this->assertSame([[], ['sub-0001'], true], [IdentAccounts::of(self::PERSON)['subjects'], IdentAccounts::of('sub-0001')['subjects'], IdentAccounts::of(self::PERSON)['ambiguous']]);
        $this->assertCount(1, LinkManagement::ambiguous($this->request(self::ADMIN, fresh: true)));
        $this->accounts->managed = [];
        $this->assertSame([], LinkManagement::ambiguous($this->request(self::ADMIN, fresh: true)));
        $this->assertFails('unlink_refused', fn () => LinkManagement::clarify($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        $this->assertFails('step_up_failed', fn () => LinkManagement::ambiguous($this->request(self::ADMIN)));

        $this->artisan('eduksx:verknuepfungen-pruefen')->expectsOutputToContain('Konto '.self::PERSON)->assertFailed();
        $this->artisan('eduksx:verknuepfungen-pruefen', ['--geklaert' => self::PERSON])->assertFailed();
        $this->assertTrue(IdentityLinks::ambiguous(self::ISSUER, self::PERSON), 'ohne Auftrag geschieht nichts');
        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--geklaert' => self::PERSON, '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity()));
        $this->assertSame([[self::PERSON, 'operator']], array_map(fn (array $e): array => [$e['target'], $e['by']], $this->events('identity.clarified')));
        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--geklaert' => self::PERSON, '--auftrag' => 'A-1'])->assertFailed()->run();
    }

    public function test_loesen_durch_die_kontoverwaltung_klaert_das_konto(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $second = $this->second();
        $third = $this->second('sub-0003');
        LinkManagement::dropDeleted(self::ISSUER, 'sub-0003', 'ident', $this->accounts);
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $second);
        $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity()));
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $third));
    }

    public function test_ohne_weg_die_sitzungen_zu_beenden_wird_nicht_geloest(): void
    {
        config()->set('eduksx.federation.backchannel_logout', false);
        IdentityLinks::link(self::identity(), self::PERSON);
        $second = $this->second();
        $plain = new PlainLinkAccounts([['id' => self::PERSON, 'login' => 'x', 'password' => 'y']]);
        Federation::accountsUsing($plain);

        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--loesen' => $second, '--auftrag' => 'A-1'])->expectsOutputToContain('--sitzungen-beendet')->assertFailed()->run();
        $this->assertSame(2, DB::table('identity_links')->count());
        LinkManagement::dropDeleted(self::ISSUER, 'sub-0002', 'ident', $plain);
        $this->assertSame([self::PERSON], $plain->locked, 'die Sperre beendet die Sitzungen');
        $this->assertCount(1, $this->events('account.locked_by_ident'));
        $this->twoPeople('eduksx:verknuepfungen-pruefen', ['--loesen' => $this->linkId(), '--sitzungen-beendet' => true, '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertSame(0, DB::table('identity_links')->count());
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity(), self::PERSON));
    }

    public function test_ohne_tabelle_endet_das_ruhen_nicht_still(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->second();
        Schema::drop('identity_link_blocks');
        try {
            LinkManagement::dropDeleted(self::ISSUER, 'sub-0002', 'ident', $this->accounts);
            $this->fail('Ohne Vermerk darf nichts gelöst werden');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('identity_link_blocks', $e->getMessage());
        }
        $this->assertSame(2, DB::table('identity_links')->count());
    }

    public function test_auskunft_nennt_mehrere_verknuepfungen_bei_jedem_anbieter(): void
    {
        foreach (['sub-0001', 'sub-0002'] as $i => $subject) {
            if ($i === 1) {
                Schema::table('identity_links', fn (Blueprint $t) => $t->dropUnique('identity_links_account_issuer_unique'));
            }
            DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => 'https://login.example.test', 'subject' => $subject, 'account_id' => self::PERSON, 'linked_at' => now()]);
        }
        $this->assertTrue(IdentAccounts::of(self::PERSON)['ambiguous']);
        config()->set('eduksx.federation.ident_provider', null);
        $this->assertSame(['account' => self::PERSON, 'subjects' => [], 'linked' => null, 'ambiguous' => true], IdentAccounts::of(self::PERSON));
        $this->assertFalse(IdentAccounts::of(self::ADMIN)['ambiguous']);
    }

    public function test_person_loest_selbst_und_verknuepft_neu(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $session = FederatedSessions::describe(self::identity());
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'falsch'));
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident'));

        LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'Passwort-0001');
        $this->assertSame([[self::PERSON, 'ident']], $this->accounts->ended);
        $this->assertTrue(FederatedSessions::loggedOut($session));
        $this->assertSame([], $this->accounts->changes, 'eigenes Lösen braucht keine Nachricht');
        $this->assertSame([self::PERSON, self::PERSON, 'self'], [($e = $this->events('identity.unlinked')[0])['actor'], $e['target'], $e['by']]);

        IdentityLinks::link(self::identity('sub-0002'), self::PERSON);
        $this->assertSame(1, DB::table('identity_links')->count());
    }

    public function test_selbst_loesen_nur_mit_anderem_anmeldeweg_und_nie_bei_verwaltung_ohne_faktor(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-0003'), self::ADMIN);
        $this->accounts->otherLogin = false;
        $this->assertFails('unlink_by_management', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'Passwort-0001'));
        $this->accounts->otherLogin = true;
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::ADMIN), 'ident', 'Passwort-0002'));
        DB::table('auth_mode_changes')->insert(['id' => (string) Str::uuid7(), 'mode' => 'federated', 'provider' => 'ident', 'reason' => 'probe', 'changed_at' => now()]);
        $this->assertFails('unlink_by_management', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON, fresh: true), 'ident'));
        $this->assertSame(2, DB::table('identity_links')->count());
        $this->assertCount(3, $this->events('identity.unlink_refused'));
    }

    public function test_versuche_beim_loesen_sind_begrenzt(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        for ($i = 0; $i < 5; $i++) {
            $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'falsch'));
        }
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'Passwort-0001'));
        $this->assertSame(1, DB::table('identity_links')->count());
    }

    public function test_kontoverwaltung_loest_und_gibt_befristet_frei(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertFails('step_up_failed', fn () => LinkManagement::unlinkFor($this->request(self::ADMIN), $this->linkId()));
        $links = LinkManagement::links($this->request(self::ADMIN, fresh: true), self::PERSON);
        $this->assertSame(['id', 'provider', 'linked_at'], array_keys($links[0]));

        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $links[0]['id']);
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));

        LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        $this->assertSame(['unlinked', 'released'], $this->accounts->changes);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(LinkManagement::RELEASE_DAYS)->addSecond());
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));

        LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        IdentityLinks::link(self::identity('sub-0002'), self::PERSON);
        $this->assertSame(0, DB::table('identity_link_blocks')->count());
        $this->assertSame([self::ADMIN, self::PERSON, 'management'], [($e = $this->events('identity.unlinked')[0])['actor'], $e['target'], $e['by']]);
        $this->assertCount(2, $this->events('identity.relink_released'));
    }

    /** VK4 h, #519: Hat der Bestandsabgleich gelöst, bleibt der Eintrag bis zum Ende der Sperre, höchstens fünf Jahre (#557). */
    public function test_eintrag_des_abgleichs_bleibt_solange_das_konto_gesperrt_ist(): void
    {
        $start = CarbonImmutable::parse('2026-12-23T08:00:00Z');
        $prune = function (int $days) use ($start): array {
            CarbonImmutable::setTestNow($start->addDays($days));
            $this->travelTo($start->addDays($days));
            SecurityLog::prune();

            return array_column([...$this->events('identity.unlinked'), ...$this->events('identity.unlink_confirmed')], 'cause');
        };
        $write = function () use ($start): void {
            CarbonImmutable::setTestNow($start);
            $this->travelTo($start);
            DB::table('security_events')->delete();
            FederationAudit::link('identity.unlinked', 'ident', self::PERSON, Actor::system(), 'provider', ['cause' => 'reconciliation', 'confirmation' => 'person']);
            FederationAudit::link('identity.unlink_confirmed', 'ident', self::PERSON, new Actor('console', self::ADMIN), 'operator', ['cause' => 'reconciliation']);
        };
        IdentityLinks::link(self::identity('sub-0001'), self::PERSON);
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
        $this->assertCount(1, $this->events('identity.unlinked'));
        $this->assertSame([], $prune(400), 'von Hand gelöst: gewöhnliche Frist, der Ausschluss steht an der Sperre');

        $write();
        $this->assertSame(['reconciliation', 'reconciliation'], $prune(1824));
        $this->assertSame([], $prune(1826), 'Obergrenze, auch für bestehende Einträge');

        $write();
        $org = '0193a1b2-0000-7000-8000-00000000c001';
        DB::table('security_events')->update(['organization_id' => $org]);
        $held = (int) DB::table('security_events')->where('action', 'identity.unlinked')->value('id');
        SecurityHolds::place($org, 'ISV-2026-020', SecurityHolds::INCIDENT, ['event_ids' => [DB::table('security_events')->where('id', $held)->value('event_id')]], $start->addDays(60));
        $this->assertCount(1, $prune(1826), 'ein Halt geht vor');
        $hull = DB::table('security_events')->where('id', $held + 1)->first();
        $this->assertNotNull($hull?->erased_at);
        $this->assertNull($hull->target_id);
        $this->assertNull($hull->details);
        DB::table(SecurityHolds::ENTRIES)->delete();

        $write();
        config(['eduksx.security_log.retention.security' => 3650]);
        $this->assertCount(2, $prune(1824));
        $this->assertSame([], $prune(1826), 'Obergrenze gilt auch bei längerer Grundfrist');
        config(['eduksx.security_log.retention.security' => null]);

        $write();
        $issuer = DB::table('identity_link_blocks')->value('issuer');
        DB::table('identity_link_blocks')->update(['issuer' => 'https://anderer-anbieter.example.test']);
        $this->assertSame([], $prune(400), 'Sperre bei einem anderen Anbieter hält den Eintrag nicht');
        DB::table('identity_link_blocks')->update(['issuer' => $issuer]);

        $write();
        config(['eduksx.federation.providers.ident.issuer' => 'kein-aussteller']);
        $this->assertCount(2, $prune(400), 'falsche Einrichtung: im Zweifel behalten, ohne Abbruch');
        DB::table('identity_link_blocks')->delete();
        $this->assertSame([], $prune(401));
    }

    public function test_kontoverwaltung_nie_am_eigenen_oder_fremden_konto(): void
    {
        IdentityLinks::link(self::identity(), self::ADMIN);
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId()));
        $this->accounts->managed = [];
        $this->assertFails('unlink_refused', fn () => LinkManagement::links($this->request(self::ADMIN, fresh: true), self::PERSON));
        $this->assertFails('unlink_refused', fn () => LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), 'unbekannt'));
        $this->assertSame(1, DB::table('identity_links')->count());
    }

    public function test_scheitert_das_beenden_der_sitzungen_bleibt_die_verknuepfung(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->accounts->failEnding = true;
        try {
            LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
            $this->fail('Fehler des Moduls muss durchkommen');
        } catch (RuntimeException $e) {
            $this->assertSame('Modul nicht bereit', $e->getMessage());
        }
        $this->assertSame(1, DB::table('identity_links')->count());
        $this->assertSame(0, DB::table('identity_link_blocks')->count());
        $this->assertSame([], $this->events('identity.unlinked'));
    }

    public function test_ohne_ergaenzung_im_modul_laesst_sich_nichts_loesen(): void
    {
        Federation::accountsUsing(new TestAccounts([['id' => self::PERSON, 'login' => 'x', 'password' => 'y']]));
        $this->assertFails('not_configured', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'y'));
    }

    /** VK14, #477: alle Verknüpfungen auf einmal, danach immer gesperrt; wer es ausgelöst hat, gibt nicht selbst frei. */
    public function test_aenderung_am_konto_loest_alle_verknuepfungen(): void
    {
        config(['eduksx.federation.providers.andere' => ['kind' => 'generic', 'issuer' => 'https://andere.example.test', 'client_id' => 'client-2']]);
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(new Identity('andere', 'https://andere.example.test', 'sub-0009'), self::PERSON);

        $this->assertSame(2, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::ADMIN));

        $this->assertSame(0, DB::table('identity_links')->count());
        $this->assertSame([[self::PERSON, 'ident'], [self::PERSON, 'andere']], $this->accounts->ended);
        $this->assertSame(['unlinked', 'unlinked'], $this->accounts->changes);
        $events = $this->events('identity.unlinked');
        $this->assertCount(2, $events);
        $this->assertSame([self::ADMIN, self::PERSON, 'management', 'email_changed'], [$events[0]['actor'], $events[0]['target'], $events[0]['by'], $events[0]['cause']]);
        $this->assertStringNotContainsString('sub-000', (string) json_encode(DB::table('security_events')->get()));
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));

        $this->assertFails('release_by_other', fn () => LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        $this->assertSame('release_by_other', $this->events('identity.unlink_refused')[0]['reason']);
        LinkManagement::release($this->request(self::SECOND_ADMIN, fresh: true), self::PERSON, 'ident');

        // eine bestehende Freigabe endet mit der nächsten Änderung
        $this->assertSame(0, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::SECOND_FACTOR_RESET, self::SECOND_ADMIN));
        $this->assertSame('second_factor_reset', $this->events('identity.release_withdrawn')[0]['cause']);
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity('sub-0002'), self::PERSON));
        $this->assertFails('release_by_other', fn () => LinkManagement::release($this->request(self::SECOND_ADMIN, fresh: true), self::PERSON, 'ident'));

        // mit dem Konto der auslösenden Person entfällt ihre Angabe
        $people = fn (): array => DB::table('identity_link_blocks')->where('issuer', self::ISSUER)->pluck('triggered_by_ids')->map(fn (?string $ids): ?array => $ids === null ? null : json_decode($ids, true))->all();
        $this->assertSame([[self::ADMIN, self::SECOND_ADMIN]], $people());   // frühere bleiben vermerkt
        IdentityLinks::forgetAccount(self::SECOND_ADMIN);
        $this->assertSame([[self::ADMIN]], $people());
        IdentityLinks::forgetAccount(self::ADMIN);
        $this->assertSame([null], $people());
    }

    /** VK14: Auch wer zuerst löst und das Konto danach ändert, gibt nicht selbst frei. */
    public function test_aenderung_nach_dem_loesen_sperrt_die_eigene_freigabe(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
        $this->assertSame(0, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::ADMIN));
        $this->assertSame([], $this->events('identity.release_withdrawn'));
        $this->assertFails('release_by_other', fn () => LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        LinkManagement::release($this->request(self::SECOND_ADMIN, fresh: true), self::PERSON, 'ident');
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertSame(0, DB::table('identity_link_blocks')->count());
    }

    /** VK7: Die Abweisung steht auch im Protokoll, wenn das Modul seine Transaktion zurücknimmt, und nie doppelt. */
    public function test_abweisung_bleibt_nach_dem_zuruecknehmen_im_protokoll(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertFails('unlink_refused', fn () => DB::transaction(fn () => LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::PERSON)));
        $this->assertCount(1, $this->events('identity.unlink_refused'));
        $this->assertFails('unlink_refused', fn () => DB::transaction(fn () => DB::transaction(fn () => LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::PERSON))));
        $this->assertCount(2, $this->events('identity.unlink_refused'));
        $this->assertSame(1, DB::table('identity_links')->count());
    }

    public function test_aenderung_am_konto_auf_dem_server(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->accounts->managed = [];   // auf dem Server zählt der Auftrag, nicht das Recht im Modul
        $this->assertSame(1, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::SECOND_FACTOR_RESET, self::ADMIN, 'BE-2026-31'));
        $event = $this->events('identity.unlinked')[0];
        $this->assertSame([self::ADMIN, 'operator', 'second_factor_reset', 'BE-2026-31'], [$event['actor'], $event['by'], $event['cause'], $event['reference']]);
        $this->assertSame('console', DB::table('security_events')->where('action', 'identity.unlinked')->value('actor_type'));
    }

    public function test_aenderung_am_konto_alles_oder_nichts_und_nur_mit_festem_anlass(): void
    {
        $this->assertSame(0, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::ADMIN));
        $this->assertSame(0, DB::table('identity_link_blocks')->count() + DB::table('security_events')->count(), 'ohne Verknüpfung geschieht nichts');

        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-0003'), self::ADMIN);
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkAfterChange(self::ADMIN, LinkManagement::EMAIL_CHANGED, self::ADMIN));
        $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkAfterChange(self::ADMIN, LinkManagement::EMAIL_CHANGED, self::PERSON));
        foreach ([['passwort_geaendert', null], [LinkManagement::EMAIL_CHANGED, 'auftrag@example.test']] as [$cause, $reference]) {
            try {
                LinkManagement::unlinkAfterChange(self::PERSON, $cause, self::ADMIN, $reference);
                $this->fail('Anlass oder Geschäftsnummer hätte abgewiesen werden müssen');
            } catch (InvalidArgumentException) {
            }
        }
        $this->accounts->failEnding = true;
        try {
            LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::ADMIN);
            $this->fail('Fehler des Moduls muss durchkommen');
        } catch (RuntimeException) {
        }
        $this->assertSame(2, DB::table('identity_links')->count());
        $this->assertSame([], $this->accounts->changes);
        $this->assertSame(0, DB::table('identity_link_blocks')->count());
    }

    /** AI10, #472: Die Organisation steht nur im Eintrag, wenn sie in der Installation fest hinterlegt ist. */
    public function test_eintraege_tragen_nur_die_fest_hinterlegte_organisation(): void
    {
        $school = '0193a1b2-0000-7000-8000-00000000a001';
        $run = function (): array {
            DB::table('security_events')->delete();
            DB::table('identity_link_blocks')->delete();
            IdentityLinks::link(self::identity(), self::PERSON);
            $this->assertFails('unlink_refused', fn () => LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'falsch'));
            AuthMode::localLoginSucceeded($this->accounts->find(self::PERSON) ?? $this->fail('Konto fehlt'));
            LinkManagement::unlinkOwn($this->request(self::PERSON), 'ident', 'Passwort-0001');
            IdentityLinks::link(self::identity(), self::PERSON);
            LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
            LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
            IdentityLinks::link(self::identity(), self::PERSON);
            LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::EMAIL_CHANGED, self::ADMIN, 'BE-31');

            return DB::table('security_events')->orderBy('id')->get()->map(fn (stdClass $row): array => [$row->action, $row->organization_id])->all();
        };
        $actions = ['identity.unlink_refused', 'auth.local_login_linked', 'identity.unlinked', 'identity.unlinked', 'identity.relink_released', 'identity.unlinked'];

        try {
            $this->assertSame(array_map(fn (string $action): array => [$action, null], $actions), $run());
            Federation::organizationUsing(fn (): string => 'keine Kennung');
            $this->assertSame(array_map(fn (string $action): array => [$action, null], $actions), $run());
            Federation::organizationUsing(fn (): string => strtoupper($school));
            $this->assertSame(array_map(fn (string $action): array => [$action, $school], $actions), $run());
        } finally {
            Federation::organizationUsing(null);
        }
    }

    public function test_loeschen_des_kontos_entfernt_die_sperre(): void
    {
        IdentityLinks::block(self::ISSUER, self::PERSON, subject: 'sub-0001');
        IdentityLinks::forgetAccount(self::PERSON);
        $this->assertSame(0, DB::table('identity_link_blocks')->count() + DB::table('identity_link_block_identities')->count());
        $this->assertNull(IdentityLinks::identityBlock(self::identity()));
    }

    /** VK4, #497: Der Verweis lässt sich nicht zurückführen, steht in keinem Protokoll und entfällt mit der genutzten Freigabe. */
    public function test_sperre_gilt_auch_fuer_die_identitaet(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertNull(IdentityLinks::identityBlock(self::identity()));
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());

        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()));
        $this->assertNull(IdentityLinks::identityBlock(self::identity('sub-0002')));
        $this->assertNull(IdentityLinks::identityBlock(new Identity('ident', 'https://andere.example.test', 'sub-0001')));
        $row = DB::table('identity_link_block_identities')->sole();
        $this->assertStringNotContainsString('sub-0001', (string) json_encode($row));
        $this->assertStringNotContainsString((string) $row->identity_key, (string) json_encode(DB::table('security_events')->get()));
        $this->assertSame([['issuer' => self::ISSUER, 'blocked_at' => '2026-12-23 08:00:00', 'released_until' => null, 'unclear' => false, 'identity_until' => '2027-12-23 08:00:00', 'decision' => null]], IdentityLinks::blocksOf(self::PERSON));

        LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        $this->assertSame('released', IdentityLinks::identityBlock(self::identity()));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(8));
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()), 'die Freigabe ist verfallen');
        LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        IdentityLinks::link(self::identity('sub-0002'), self::PERSON);
        $this->assertSame(0, DB::table('identity_link_block_identities')->count(), 'auch wenn eine andere Identität die Freigabe nutzt');
    }

    /** VK4 a: Die Identität gehört bis zum Ende der Sperre zum bisherigen Konto, vor und nach der Freigabe. */
    public function test_gesperrte_identitaet_verknuepft_nur_das_bisherige_konto(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::SECOND_ADMIN));
        LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident');
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::SECOND_ADMIN));
        $this->assertFails('identity_blocked', fn () => IdentityLinks::assertMayOpenAccount(self::identity()));
        $this->assertSame([0, 1], [DB::table('identity_links')->count(), DB::table('identity_link_block_identities')->count()], 'die Freigabe ist nicht verbraucht');

        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertSame([0, 0], [DB::table('identity_link_blocks')->count(), DB::table('identity_link_block_identities')->count()]);
    }

    /** Ist das bisherige Konto gelöscht, ist ein neues möglich. */
    public function test_nach_dem_loeschen_des_bisherigen_kontos_ist_ein_neues_moeglich(): void
    {
        IdentityLinks::block(self::ISSUER, self::PERSON, subject: 'sub-0001');
        $this->assertFails('identity_blocked', fn () => IdentityLinks::link(self::identity(), self::SECOND_ADMIN));
        IdentityLinks::forgetAccount(self::PERSON);
        IdentityLinks::assertMayOpenAccount(self::identity());
        IdentityLinks::link(self::identity(), self::SECOND_ADMIN);
        $this->assertSame(self::SECOND_ADMIN, IdentityLinks::accountFor(self::identity()));
    }

    public function test_verweis_auf_die_identitaet_endet_nach_12_monaten(): void
    {
        IdentityLinks::block(self::ISSUER, self::PERSON, subject: 'sub-0001');
        CarbonImmutable::setTestNow('2027-12-23T07:59:00Z');
        $this->assertSame(0, IdentityLinks::pruneIdentities());
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()));
        CarbonImmutable::setTestNow('2027-12-23T08:00:00Z');
        $this->assertNull(IdentityLinks::identityBlock(self::identity()));
        $this->assertSame(1, IdentityLinks::pruneIdentities());
        $this->assertFails('relink_not_released', fn () => IdentityLinks::link(self::identity(), self::PERSON));   // das Konto bleibt gesperrt
    }

    /** Ein neuer App-Schlüssel hebt die Sperre nicht auf, solange der bisherige als früherer eingetragen ist. */
    public function test_sperre_der_identitaet_ueberdauert_den_schluesselwechsel(): void
    {
        IdentityLinks::block(self::ISSUER, self::PERSON, subject: 'sub-0001');
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(str_repeat('n', 32))]);
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()));
    }

    /** VK5: Ohne anderen Anmeldeweg löst auch die Kontoverwaltung nicht direkt; mit dem Umstellen auf Passwort folgt es daraus (VK14 a). */
    public function test_ohne_anderen_anmeldeweg_erst_nach_dem_umstellen(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->accounts->otherLogin = false;
        $this->assertFails('unlink_no_other_login', fn () => LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId()));
        $this->assertSame('unlink_no_other_login', $this->events('identity.unlink_refused')[0]['reason']);
        $this->assertSame(1, DB::table('identity_links')->count());

        try {
            LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::PASSWORD_LOGIN, self::ADMIN);
            $this->fail('Geschäftsnummer fehlt');
        } catch (InvalidArgumentException) {
        }
        $this->assertFails('unlink_no_other_login', fn () => LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::PASSWORD_LOGIN, self::ADMIN, reference: 'KV-2026-7'));
        $this->assertSame(1, DB::table('identity_links')->count(), 'der Modus lässt das Umstellen nicht zu');
        $this->accounts->otherLogin = true;   // das Modul hat umgestellt
        $this->assertSame(1, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::PASSWORD_LOGIN, self::ADMIN, reference: 'KV-2026-7'));
        $event = $this->events('identity.unlinked')[0];
        $this->assertSame([self::ADMIN, 'management', 'password_login', 'KV-2026-7'], [$event['actor'], $event['by'], $event['cause'], $event['reference']]);
        $this->assertFails('release_by_other', fn () => LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()));
    }

    /** VK8: Bei mehreren Verknüpfungen klärt das Lösen, wem das Konto gehört; der andere Anmeldeweg zählt dort nicht. */
    public function test_ruhendes_konto_laesst_sich_ohne_anderen_anmeldeweg_klaeren(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $second = $this->second();
        $this->accounts->otherLogin = false;
        LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $second);
        $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity()));
    }

    /** VK14 c: Wer behält, steht auch ohne Verknüpfung im Protokoll. */
    public function test_behalten_steht_immer_im_protokoll(): void
    {
        $this->assertSame(0, LinkManagement::unlinkAfterChange(self::PERSON, LinkManagement::KEPT, self::ADMIN, reference: 'KV-2026-8'));
        $event = $this->events('identity.account_kept')[0];
        $this->assertSame([self::ADMIN, self::PERSON, 'KV-2026-8'], [$event['actor'], $event['target'], $event['reference']]);
    }

    /** Ein eigener Abschluss, der Konten anlegt, prüft selbst; die Frist zählt ab dem Lösen. */
    public function test_eigener_abschluss_und_frist_ab_dem_loesen(): void
    {
        IdentityLinks::block(self::ISSUER, self::PERSON, subject: 'sub-0001', unlinkedAt: CarbonImmutable::now()->subMonths(11));
        $this->assertFails('identity_blocked', fn () => DB::transaction(fn () => IdentityLinks::assertMayOpenAccount(self::identity())));
        $this->assertSame('2027-01-23 08:00:00', IdentityLinks::blocksOf(self::PERSON)[0]['identity_until']);
        IdentityLinks::assertMayOpenAccount(self::identity('sub-0002'));
        IdentityLinks::block(self::ISSUER, self::ADMIN, subject: 'sub-0003', unlinkedAt: CarbonImmutable::now()->subMonths(12));
        $this->assertNull(IdentityLinks::identityBlock(self::identity('sub-0003')));
    }

    public function test_ohne_neue_tabelle_loest_die_kontoverwaltung_nicht(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        Schema::drop('identity_link_block_identities');
        try {
            LinkManagement::unlinkFor($this->request(self::ADMIN, fresh: true), $this->linkId());
            $this->fail('Migration fehlt');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('identity_link_block_identities', $e->getMessage());
        }
        $this->assertSame(1, DB::table('identity_links')->count());
        $this->assertNull(IdentityLinks::identityBlock(self::identity()));
    }

    /** VK14 b und c: «Behalten» gilt in jedem Modul, die Anlässe der Registry nur dort. */
    public function test_anlaesse_eines_moduls_und_behalten(): void
    {
        foreach (['kept' => 'glossary', 'municipality_changed' => 'registry', 'primary_administration_changed' => 'registry'] as $cause => $module) {
            config(['eduksx.module' => $module]);
            DB::table('identity_link_blocks')->delete();
            IdentityLinks::link(self::identity(), self::PERSON);
            $this->assertSame(1, LinkManagement::unlinkAfterChange(self::PERSON, $cause, self::ADMIN));
            $this->assertFails('release_by_other', fn () => LinkManagement::release($this->request(self::ADMIN, fresh: true), self::PERSON, 'ident'));
        }
        config(['eduksx.module' => 'glossary']);
        $this->expectException(InvalidArgumentException::class);
        LinkManagement::unlinkAfterChange(self::PERSON, 'municipality_changed', self::ADMIN);
    }
}

final class LinkAccounts extends TestAccounts implements AccountLifecycle, ManagesIdentityLinks
{
    public bool $otherLogin = true;

    public bool $failEnding = false;

    /** @var list<string>|null */
    public ?array $managed = null;

    /** @var list<array{string, string}> */
    public array $ended = [];

    /** @var list<string> */
    public array $changes = [];

    /** @var list<string> */
    public array $deleted = [];

    public function hasOtherLogin(Authenticatable $account, string $provider): bool
    {
        return $this->otherLogin;
    }

    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool
    {
        return ($manager->privileged ?? false) && ($this->managed === null || in_array($account->getAuthIdentifier(), $this->managed, true));
    }

    public function endingLink(string $accountId, string $provider): void
    {
        if ($this->failEnding) {
            throw new RuntimeException('Modul nicht bereit');
        }
        $this->ended[] = [$accountId, $provider];
    }

    public function linkChanged(Authenticatable $account, string $provider, string $change): void
    {
        $this->changes[] = $change;
    }

    public function lock(string $accountId): void {}

    public function delete(string $accountId): void
    {
        $this->deleted[] = $accountId;
    }

    public function removeMembership(string $accountId, string $organizationId): void {}

    public function removeOrganization(string $organizationId): void {}
}

/** Modul ohne `ManagesIdentityLinks`. */
final class PlainLinkAccounts extends TestAccounts implements AccountLifecycle
{
    /** @var list<string> */
    public array $locked = [];

    public function lock(string $accountId): void
    {
        $this->locked[] = $accountId;
    }

    public function delete(string $accountId): void {}

    public function removeMembership(string $accountId, string $organizationId): void {}

    public function removeOrganization(string $organizationId): void {}
}
