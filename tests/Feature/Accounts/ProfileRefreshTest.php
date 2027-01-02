<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Accounts\ProfileRefresh;
use EduKSX\Core\Auth\SignInNoticeMail;
use EduKSX\Core\Auth\SignInNotices;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Federation\AccountNotice;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ModuleAssignment;
use EduKSX\Core\Federation\ProfileMail;
use EduKSX\Core\Federation\RefreshesProfile;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\Feature\Federation\TestAccounts;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/** Geänderte Namen und Adressen aus Ident nachführen (KONZEPT-ANMELDUNG FA9, #686). Anbieter ist {@see FakeIdent}; alle Werte erfunden. */
final class ProfileRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/anmelden/extern/konto/angaben';

    private const ID = '0193a1b2-0000-7000-8000-000000000017';

    private FakeIdent $ident;

    private RefreshingAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.federation.profile_claims', ['email', 'given_name', 'family_name']);
        $app['config']->set('eduksx.step_up.routes', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        Mail::fake();
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2027-01-02T10:00:00Z'));
        $this->travelTo($now);
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->extraClaims = ['email' => 'neu@example.test', 'email_verified' => true, 'given_name' => 'Beispielvorname', 'family_name' => 'Neuname'];
        $this->ident->roles = ['registry' => [['role' => 'reader', 'scopes' => ['site' => 'site-nord'], 'inherited' => false, 'assignment' => 'a-1', 'source_role' => 'pedagogy.teacher']]];
        $this->accounts = new RefreshingAccounts([['id' => self::ID, 'login' => 'alt@example.test', 'password' => 'Passwort-0001']]);
        Federation::accountsUsing($this->accounts);
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), self::ID);
        ProfileRefresh::fromIdent(self::ID, ['name', 'email']);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function changed(?string $subject = null): void
    {
        IdentAccountEvents::userUpdated(new PlatformEventReceived('e-1', IdentAccountEvents::USER_UPDATED, 'https://ident.eduksx.example', '2027-01-02T10:00:00Z', null, ['user_id' => 'u-1', 'subject' => $subject ?? $this->ident->subject]));
    }

    /** Anmelden; gibt die Adresse der zweiten Anfrage zurück oder null, wenn es keine gab. */
    private function login(): ?string
    {
        Auth::forgetGuards();
        $this->flushSession();
        $to = (string) $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect()->headers->get('Location');
        $this->assertSame(self::ID, Federation::currentAccount());

        return str_contains($to, '/start/') ? null : $to;
    }

    private function row(): object
    {
        return DB::table(ProfileRefresh::TABLE)->where('account_id', self::ID)->first() ?? (object) [];
    }

    private function wait(int $days): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now()->addDays($days)->addMinute());
        $this->travelTo($now);
    }

    public function test_ohne_merkmal_bleibt_die_anmeldung_minimal(): void
    {
        $this->assertNull($this->login());
        $this->assertCount(1, $this->ident->authorizations);
    }

    public function test_merkmal_nur_bei_angaben_aus_ident_und_ohne_werte(): void
    {
        $this->changed('unbekannt');
        $this->assertNull($this->row()->marked_at);
        ProfileRefresh::maintained(self::ID, ['name', 'email']);
        $this->changed();
        $this->assertNull($this->row()->marked_at);

        ProfileRefresh::fromIdent(self::ID, ['name']);
        $this->changed();
        $this->assertNotNull($this->row()->marked_at);
        $url = (string) $this->login();
        $this->assertStringContainsString('profile', $url);
        $this->assertStringNotContainsString('email', (string) parse_url($url, PHP_URL_QUERY), 'selbst gepflegte Adresse: nicht angefordert');
        $this->assertStringNotContainsString('offline_access', $url);
    }

    public function test_zeigt_bisher_und_neu_und_uebernimmt_mit_frischem_faktor(): void
    {
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()))->assertRedirect(self::PAGE);
        foreach ([json_encode(session()->all()), json_encode(DB::table(ProfileRefresh::TABLE)->get()), json_encode(DB::table('security_events')->get())] as $stored) {
            $this->assertStringNotContainsString('Neuname', (string) $stored);
            $this->assertStringNotContainsString('neu@example.test', (string) $stored);
        }
        $this->get(self::PAGE)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('Altname')->assertSee('Neuname')->assertSee('alt@example.test')->assertSee('neu@example.test')
            ->assertDontSee('Beispielvorname')->assertSee('Berichtigung im Test')->assertSee(__('eduksx::auth.federation_profile_factor'));

        $this->post(self::PAGE)->assertRedirect(route('eduksx.step-up'));
        $this->assertSame([], $this->accounts->applied);
        $request = Request::create('/');
        $request->setLaravelSession(session()->driver());
        StepUp::confirmed($request, accountId: self::ID);
        $this->post(self::PAGE)->assertRedirect('/start/'.self::ID);

        $this->assertSame([['email' => 'neu@example.test', 'family_name' => 'Neuname']], $this->accounts->applied);
        $this->assertNull($this->row()->marked_at);
        $this->assertSame(0, (int) $this->row()->attempts);
        Mail::assertQueued(ProfileMail::class, fn (ProfileMail $m): bool => $m->hasTo('alt@example.test') && ! str_contains($m->render(), 'neu@example.test') && str_contains($m->render(), 'Berichtigung im Test'));
        Mail::assertQueuedCount(1);
        $event = DB::table('security_events')->where('action', 'profile.updated_from_ident')->first();
        $this->assertSame('email, family_name', json_decode((string) $event?->details, true)['fields']);
        $this->assertTrue(IdentityLinks::isLinked(self::ID), 'kein Anlass zum Lösen (VK14)');
        $this->get(self::PAGE)->assertRedirect();

        // 7 Tage keine Wiederherstellung über die neue Adresse
        $this->assertFalse(ProfileRefresh::mayRecover(self::ID));
        $this->assertTrue(ProfileRefresh::addressUsable(self::ID));
        $this->assertNotNull(ProfileRefresh::addressChangedAt(self::ID));
        $this->wait(7);
        $this->assertTrue(ProfileRefresh::mayRecover(self::ID));
        $this->assertSame(1, ProfileRefresh::prune());
        $this->assertNull($this->row()->address_changed_at);
    }

    /** ZF11: Ab Rang 2 gelten nur die Namen, bis die Kontoverwaltung geprüft hat. */
    public function test_geschuetztes_konto_wartet_mit_der_adresse(): void
    {
        $this->accounts->privileged = true;
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()))->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertSee(__('eduksx::auth.federation_profile_management'));
        $this->post(self::PAGE)->assertRedirect('/start/'.self::ID)->assertSessionHas('status', __('eduksx::auth.federation_profile_address_waits'));
        $this->assertSame([['family_name' => 'Neuname']], $this->accounts->applied);
        $this->assertNotNull($this->row()->marked_at, 'die Adresse ist noch offen');
        $this->assertTrue(ProfileRefresh::mayRecover(self::ID));
        Mail::assertNothingQueued();
    }

    public function test_spaeter_fragt_fruehestens_nach_7_tagen_und_hoechstens_dreimal(): void
    {
        $this->changed();
        for ($i = 1; $i <= 3; $i++) {
            $this->get($this->ident->authorize((string) $this->login()));
            $this->post(self::PAGE.'/spaeter')->assertRedirect('/start/'.self::ID);
            $this->get(self::PAGE)->assertRedirect();
            $this->assertNull($this->login(), 'nicht vor 7 Tagen');
            $this->changed();
            $this->assertSame($i < 3 ? $i : 0, (int) $this->row()->attempts, 'ein offenes Merkmal zählt weiter');
            if ($i === 3) {
                DB::table(ProfileRefresh::TABLE)->update(['attempts' => 3]);
            }
            $this->wait(7);
        }
        $this->assertNull($this->login(), 'nach drei Versuchen nur noch die Kontoseite');
        $this->assertSame([], $this->accounts->applied);

        $this->assertTrue(ProfileRefresh::available(self::ID));
        $this->get($this->ident->authorize((string) $this->post(self::PAGE.'/neu')->assertRedirect()->headers->get('Location')))->assertRedirect(self::PAGE);
        $this->assertSame(3, (int) $this->row()->attempts);
    }

    public function test_ohne_abweichung_endet_das_merkmal(): void
    {
        $this->ident->extraClaims = ['email' => 'ALT@example.test', 'email_verified' => true, 'given_name' => 'Beispielvorname', 'family_name' => 'Altname'];
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()))->assertRedirect('/start/'.self::ID);
        $this->assertNull($this->row()->marked_at);
        $this->assertNull($this->row()->last_attempt_at);
    }

    /** Ident bestätigt die Adresse nicht mehr: Hinweis, keine Wiederherstellung, Konto und Adresse bleiben; dieselbe Adresse klärt es. */
    public function test_entfallene_adresse(): void
    {
        $this->ident->extraClaims = ['email' => 'alt@example.test', 'email_verified' => false, 'given_name' => 'Beispielvorname', 'family_name' => 'Altname'];
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()))->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertSee(__('eduksx::auth.federation_profile_withdrawn'))->assertDontSee(__('eduksx::auth.federation_profile_accept'));
        $this->assertNull($this->row()->marked_at);
        $this->assertFalse(ProfileRefresh::mayRecover(self::ID));
        $this->assertFalse(ProfileRefresh::addressUsable(self::ID));
        $this->assertSame('alt@example.test', $this->accounts->profile['email']);

        $this->ident->extraClaims['email_verified'] = true;
        $this->get($this->ident->authorize((string) $this->post(self::PAGE.'/neu')->headers->get('Location')));
        $this->assertTrue(ProfileRefresh::mayRecover(self::ID));
        $this->assertSame([], $this->accounts->applied);
    }

    /** Was der Core nicht anfordert, gilt nicht als entzogen. */
    public function test_nicht_angeforderte_adresse_bleibt_gueltig(): void
    {
        config(['eduksx.federation.profile_claims' => ['given_name', 'family_name']]);
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()));
        $this->assertTrue(ProfileRefresh::addressUsable(self::ID));
        $this->assertTrue(ProfileRefresh::mayRecover(self::ID));
    }

    /** An eine Adresse, die Ident nicht mehr bestätigt, gehen keine Nachrichten mit Inhalt (FA9). */
    public function test_keine_meldung_zur_anmeldung_an_eine_entzogene_adresse(): void
    {
        config(['eduksx.alerts.enabled' => true]);
        SignInNotices::addressUsing(fn (): string => 'alt@example.test');
        DB::table(ProfileRefresh::TABLE)->where('account_id', self::ID)->update(['email_origin' => 'withdrawn']);
        SignInNotices::unfamiliar(self::ID);
        Mail::assertNothingQueued();
        DB::table(ProfileRefresh::TABLE)->where('account_id', self::ID)->update(['email_origin' => 'ident']);
        SignInNotices::unfamiliar(self::ID);
        Mail::assertQueued(SignInNoticeMail::class);
        SignInNotices::addressUsing(null);
    }

    /** Gemeinsam benutztes Gerät: fremdes Subjekt verwerfen, nichts zeigen. */
    public function test_anderes_konto_bei_ident(): void
    {
        $this->changed();
        $url = (string) $this->login();
        $this->ident->subject = 'andere-person';
        $this->get($this->ident->authorize($url))->assertRedirect('/start/'.self::ID)->assertSessionHas('status', __('eduksx::auth.federation_profile_other_account'));
        $this->assertNull(session(ProfileRefresh::SESSION_OFFER));
        $this->assertSame(self::ID, Federation::currentAccount());
        $this->assertSame(1, (int) $this->row()->attempts);
        $this->assertSame(0, DB::table('security_events')->where('action', 'login.failed')->count());
    }

    public function test_abgewiesene_anfrage_laesst_die_anmeldung_bestehen(): void
    {
        $this->changed();
        parse_str((string) parse_url((string) $this->login(), PHP_URL_QUERY), $query);
        $this->get('/anmelden/extern/ident/rueck?'.http_build_query(['error' => 'access_denied', 'state' => $query['state']]))
            ->assertRedirect('/start/'.self::ID)->assertSessionHas('status', __('eduksx::auth.federation_profile_failed'));
        $this->assertSame(self::ID, Federation::currentAccount());
    }

    public function test_angaben_enden_nach_10_minuten_und_mit_dem_schluessel(): void
    {
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()));
        Cache::flush();
        $this->assertNotNull(session(ProfileRefresh::SESSION_OFFER));
        $this->post(self::PAGE)->assertRedirect()->assertSessionHas('status', __('eduksx::auth.federation_profile_failed'));
        $this->assertNull(session(ProfileRefresh::SESSION_OFFER));
        $this->assertSame([], $this->accounts->applied);
    }

    public function test_fehler_beim_speichern_nennt_keine_werte(): void
    {
        $this->ident->extraClaims['email'] = 'alt@example.test';
        $this->changed();
        $this->get($this->ident->authorize((string) $this->login()));
        $this->accounts->fail = new PDOException('UNIQUE: Neuname');
        $this->post(self::PAGE)->assertRedirect('/start/'.self::ID)->assertSessionHas('status', __('eduksx::auth.federation_profile_failed'));
        $this->assertNotNull($this->row()->marked_at);
    }

    public function test_loesen_beendet_merkmal_und_zaehler_und_loeschen_entfernt_die_zeile(): void
    {
        $this->changed();
        $this->login();
        IdentityLinks::forgetAccount(self::ID);
        $this->assertNull($this->row()->marked_at);
        $this->assertSame(0, (int) $this->row()->attempts);
        $this->assertSame('ident', $this->row()->name_origin);
        SecurityLog::forget(self::ID);
        $this->assertSame(0, DB::table(ProfileRefresh::TABLE)->count());
    }
}

/** Kontomodell mit Name und Adresse; alle Werte erfunden. */
final class RefreshingAccounts extends TestAccounts implements RefreshesProfile
{
    /** @var array<string, ?string> */
    public array $profile = ['email' => 'alt@example.test', 'given_name' => 'Beispielvorname', 'family_name' => 'Altname'];

    /** @var list<array<string, string>> */
    public array $applied = [];

    public bool $privileged = false;

    public ?PDOException $fail = null;

    public function isPrivileged(Authenticatable $account): bool
    {
        return $this->privileged;
    }

    public function accountNotice(Identity $identity, ModuleAssignment $assignment): ?AccountNotice
    {
        return null;
    }

    public function provisionWithProfile(Identity $identity, #[\SensitiveParameter] array $profile, ModuleAssignment $assignment): ?Authenticatable
    {
        return new GenericUser(['id' => 'neu-1', 'remember_token' => null]);
    }

    public function accountProfile(Authenticatable $account): array
    {
        return $this->profile;
    }

    public function applyProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void
    {
        if ($this->fail !== null) {
            throw $this->fail;
        }
        $this->applied[] = $profile;
        $this->profile = array_replace($this->profile, $profile);
    }

    public function profileCorrection(Authenticatable $account): string
    {
        return 'Berichtigung im Test';
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        Auth::setUser($account);

        return parent::login($request, $account, $identity);
    }
}
