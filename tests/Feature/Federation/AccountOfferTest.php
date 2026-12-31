<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\AccountNotice;
use EduKSX\Core\Federation\AccountOffer;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ModuleAssignment;
use EduKSX\Core\Federation\OffersAccount;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\ProfileSync;
use EduKSX\Core\Federation\ProvisionsWithProfile;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Konto erst nach dem Hinweis, Name und Adresse in einer zweiten Anfrage (KONZEPT-ANMELDUNG FA8, KONZEPT-ROLLEN GR5/GR6, #489).
 * Anbieter ist {@see FakeIdent}; alle Werte erfunden.
 */
final class AccountOfferTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '/anmelden/extern/konto';

    private const OTHER_SCHOOL = '00000000-0000-4000-8000-000000000002';

    private FakeIdent $ident;

    private OfferingAccounts $accounts;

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
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T10:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->extraClaims = ['email' => 'neu@example.test', 'email_verified' => true, 'given_name' => 'Beispielvorname', 'family_name' => 'Beispielname'];
        $this->ident->roles = ['registry' => [['role' => 'reader', 'scopes' => ['site' => 'site-nord'], 'inherited' => false, 'assignment' => 'a-1', 'source_role' => 'pedagogy.teacher']]];
        $this->accounts = new OfferingAccounts([['id' => '17', 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001']]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    private function first(): void
    {
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->assertRedirect()->headers->get('Location')))->assertRedirect(self::PAGE);
    }

    private function second(): string
    {
        return $this->ident->authorize((string) $this->post(self::PAGE)->assertRedirect()->headers->get('Location'));
    }

    /** @return list<string> */
    private function scopes(int $index): array
    {
        return explode(' ', $this->ident->authorizations[$index]['scope']);
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
        $this->assertSame([], $this->accounts->calls);
        $this->assertGuest();
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertNull(session(IdentClaims::SESSION_HELD));
        $this->assertNull(session(AccountOffer::SESSION));
    }

    public function test_gewoehnliche_anmeldung_verlangt_weder_name_noch_adresse(): void
    {
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/start/17');

        $this->assertSame([], array_intersect(['profile', 'email'], $this->scopes(0)));
        $this->assertCount(1, $this->ident->authorizations);
        $this->assertSame([], $this->accounts->synced, 'bestehende Angaben bleiben, statt mit null überschrieben zu werden');
    }

    /** VK4, GR5, #497: Nach dem Lösen durch die Kontoverwaltung entsteht bis zur Freigabe kein neues Konto; Meldung wie in OA8. */
    public function test_geloeste_identitaet_erhaelt_bis_zur_freigabe_kein_neues_konto(): void
    {
        IdentityLinks::block(FakeIdent::ISSUER, '17', subject: $this->ident->subject);
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))
            ->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_organization_refused'));
        $this->assertNothingCreated();
        $this->assertSame('identity_blocked', json_decode((string) DB::table('security_events')->where('action', 'login.failed')->value('details'), true)['reason']);

        IdentityLinks::release(FakeIdent::ISSUER, '17', CarbonImmutable::now()->addDays(7), '18');
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))
            ->assertRedirect('/anmelden/extern/verknuepfen');   // ohne Hinweisseite: nur das bisherige Konto (VK4 a)
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(1, DB::table(IdentityLinks::BLOCKED_IDENTITIES)->count(), 'erst die Verknüpfung verbraucht die Freigabe');

        IdentityLinks::forgetAccount('17');   // bisheriges Konto gelöscht
        $this->first();
        $this->get($this->second());
        $this->assertCount(1, $this->accounts->calls);
    }

    /** Lösen und Freigabe während der offenen Hinweisseite: Danach bestätigt die Person das bisherige Konto. */
    public function test_freigabe_waehrend_der_hinweisseite(): void
    {
        $this->first();
        $url = $this->second();
        IdentityLinks::block(FakeIdent::ISSUER, '17', subject: $this->ident->subject);
        IdentityLinks::release(FakeIdent::ISSUER, '17', CarbonImmutable::now()->addDays(7), '18');
        $this->get($url)->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    /** Löst die Kontoverwaltung, während die Hinweisseite offen ist, zählt das vor dem Anlegen. */
    public function test_sperre_waehrend_der_hinweisseite(): void
    {
        $this->first();
        $url = $this->second();
        IdentityLinks::block(FakeIdent::ISSUER, '17', subject: $this->ident->subject);
        $this->get($url);
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    /** Ohne Hinweisseite entsteht auch nach der Freigabe kein zweites Konto: Die Bestätigung führt zum bisherigen. */
    public function test_ohne_hinweisseite_fuehrt_die_freigabe_zur_bestaetigung(): void
    {
        config(['eduksx.federation.profile_claims' => []]);
        IdentityLinks::block(FakeIdent::ISSUER, '17', subject: $this->ident->subject);
        $login = fn () => $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')));
        $login()->assertRedirect('/anmelden');
        IdentityLinks::release(FakeIdent::ISSUER, '17', CarbonImmutable::now()->addDays(7), '18');
        $login()->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_hinweis_nennt_die_arten_der_angaben_und_noch_kein_konto(): void
    {
        $this->first();
        $this->get(self::PAGE)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(__('eduksx::auth.federation_account_claim_email'))->assertSee(__('eduksx::auth.federation_account_claim_given_name'))->assertSee('Zweck im Test')->assertSee('Sichtbar im Test')->assertSee('Frist im Test')
            ->assertSee('Auskunft im Test')->assertSee('https://schule.example.test/datenschutz')
            ->assertDontSee('Beispielvorname')->assertDontSee('neu@example.test');

        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
        $this->assertGuest();
        $this->assertSame([], $this->ident->revoked, 'das minimale Token wartet auf das Konto');
    }

    public function test_konto_entsteht_nach_der_zustimmung_mit_den_angaben_der_zweiten_anfrage(): void
    {
        $this->first();
        $callback = $this->second();
        $this->assertSame(['openid', 'email', 'profile', 'urn:eduksx:org:'.$this->ident->organization], $this->scopes(1));
        $this->assertArrayNotHasKey('prompt', $this->ident->authorizations[1]);
        $this->get($callback)->assertRedirect(self::PAGE.'/angelegt');

        $this->assertSame(['email' => 'neu@example.test', 'given_name' => 'Beispielvorname', 'family_name' => 'Beispielname'], $this->accounts->calls[0][0]);
        $this->assertSame('neu-1', IdentityLinks::accountForSubject(FakeIdent::ISSUER, $this->ident->subject));
        $this->assertAuthenticated();
        $this->assertSame([], $this->ident->revoked);
        $this->assertNull(session(AccountOffer::SESSION));

        $this->get(self::PAGE.'/angelegt')->assertOk()->assertSee('Beispielvorname')->assertSee('Berichtigung im Test')->assertSee('/start/neu-1');
        $this->get($callback)->assertRedirect('/anmelden');   // nur einmal gültig
        $this->assertCount(1, $this->accounts->calls);
    }

    public function test_aufbewahrt_wird_nur_das_minimale_token_der_ersten_anfrage(): void
    {
        $tokens = [];
        Http::globalResponseMiddleware(function ($response) use (&$tokens) {
            $data = json_decode((string) $response->getBody(), true);
            $response->getBody()->rewind();
            if (is_string($data['id_token'] ?? null)) {
                $tokens[] = $data['id_token'];
            }

            return $response;
        });
        $written = [];
        $this->app['events']->listen('Illuminate\Cache\Events\KeyWritten', function ($event) use (&$written): void {
            $written[] = $event->value;
        });
        $this->first();
        $handles = [(string) session(IdentClaims::SESSION_HELD)];
        $this->get($this->second());
        $handles[] = (string) session(IdentClaims::SESSION);
        $sessionValues = (string) json_encode(session()->all());

        $plain = array_map(function (mixed $value) use ($handles): string {
            foreach ($handles as $handle) {
                try {
                    return (new Encrypter(hash_hkdf('sha256', str_repeat('k', 32), 32, 'eduksx.ident_claims.v1', $handle), 'aes-256-gcm'))->decryptString((string) $value);
                } catch (\Throwable) {
                }
            }
            try {
                return Crypt::decryptString((string) $value);
            } catch (\Throwable) {
                return is_scalar($value) ? (string) $value : (string) json_encode($value);
            }
        }, $written);
        $all = implode("\n", $plain).$sessionValues.DB::table(SecurityLog::table())->get()->toJson();

        foreach (['Beispielvorname', 'Beispielname', 'neu@example.test'] as $value) {
            $this->assertStringNotContainsString($value, $all);
        }
        $states = array_values(array_filter(array_map(fn (string $p): mixed => json_decode($p, true), $plain), fn (mixed $s): bool => is_array($s) && isset($s['id_token'])));
        $this->assertCount(2, $states, 'aufbewahrt, dann übernommen');
        $this->assertSame($states[0]['id_token'], $states[1]['id_token']);
        [, $payload] = explode('.', (string) $states[1]['id_token']);
        $this->assertStringNotContainsString('email', (string) base64_decode(strtr($payload, '-_', '+/')));
    }

    public function test_abmelden_nutzt_das_minimale_token(): void
    {
        $this->first();
        $this->get($this->second());
        $this->post('/anmelden/extern/abmelden');

        $this->assertCount(1, $this->ident->endedSessions);
        [, $payload] = explode('.', $this->ident->endedSessions[0]['id_token_hint']);
        $this->assertStringNotContainsString('given_name', (string) base64_decode(strtr($payload, '-_', '+/')));
    }

    public function test_abbruch_legt_kein_konto_an_und_widerruft_das_token(): void
    {
        $this->first();
        $this->post(self::PAGE.'/abbrechen')->assertRedirect('/anmelden');

        $this->assertNothingCreated();
        $this->assertCount(1, $this->ident->authorizations);
        $this->assertCount(1, $this->ident->revoked);
        $this->get(self::PAGE)->assertRedirect('/anmelden');
        $this->post(self::PAGE)->assertRedirect('/anmelden');
        $this->assertCount(1, $this->ident->authorizations);
    }

    /** #426: Auch von der Hinweisseite aus gilt eine schon offene Sitzung nicht; danach folgt direkt die Bestätigung. */
    public function test_verknuepfen_statt_anlegen_verlangt_bei_offener_sitzung_eine_neue_anmeldung(): void
    {
        $this->ident->authTime = CarbonImmutable::now()->subHour()->getTimestamp();
        $this->first();
        $location = (string) $this->post(self::PAGE.'/verknuepfen')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('prompt=login', $location);
        $this->assertNull(session(AccountOffer::SESSION));

        $this->get($this->ident->authorize($location))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/17');
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_bestehendes_konto_verknuepfen_statt_anlegen(): void
    {
        $this->first();
        $this->post(self::PAGE.'/verknuepfen')->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertCount(1, $this->ident->revoked);
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/17');

        $this->assertCount(1, $this->ident->authorizations, 'ohne zweite Anfrage');
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_gibt_es_die_adresse_schon_folgt_die_bestaetigung(): void
    {
        $this->accounts->create = false;
        $this->first();
        $this->get($this->second())->assertRedirect('/anmelden/extern/verknuepfen');

        $this->assertGuest();
        $this->assertNull(session(IdentClaims::SESSION_HELD));
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_frist_gilt_ab_der_ersten_anfrage(): void
    {
        $this->first();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(590));
        $callback = $this->second();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(11));
        $this->get($callback)->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_account_failed'));

        $this->assertNothingCreated();
    }

    /** @return array<string, array{\Closure(self): void, string}> */
    public static function abweichungen(): array
    {
        return [
            'andere Person' => [fn (self $t) => $t->ident->subject = 'fake-sub-0002', 'subject_mismatch'],
            'andere Organisation' => [fn (self $t) => $t->ident->organization = self::OTHER_SCHOOL, 'organization_mismatch'],
            'keine Rolle mehr' => [fn (self $t) => $t->ident->roles = ['registry' => []], 'no_assignment'],
            'Organisation inzwischen gesperrt' => [fn (self $t) => $t->accounts->allowed = false, 'account_not_allowed'],
            'Token abgewiesen' => [fn (self $t) => $t->ident->mode = 'no_id_token', 'token_failed'],
            'in Ident gesperrt' => [fn (self $t) => IdentClaims::forgetSubject(FakeIdent::ISSUER, $t->ident->subject), 'account_offer_expired'],
        ];
    }

    /** @param  \Closure(self): void  $change */
    #[DataProvider('abweichungen')]
    public function test_zweite_anfrage_ist_an_die_erste_gebunden(\Closure $change, string $reason): void
    {
        $this->first();
        $callback = $this->second();
        $change($this);
        $this->get($callback)->assertRedirect('/anmelden');

        $this->assertNothingCreated();
        $entry = DB::table(SecurityLog::table())->where('action', 'login.failed')->sole();
        $this->assertStringContainsString('"'.$reason.'"', (string) $entry->details);
    }

    public function test_ident_lehnt_die_zweite_anfrage_ab(): void
    {
        $this->first();
        parse_str((string) parse_url($this->second(), PHP_URL_QUERY), $query);
        $this->get('/anmelden/extern/ident/rueck?'.http_build_query(['error' => 'access_denied', 'state' => $query['state']]))->assertRedirect('/anmelden');

        $this->assertNothingCreated();
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_seite_einer_neuen_anmeldung_gilt_nicht_fuer_die_alte_anfrage(): void
    {
        $this->first();
        $callback = $this->second();
        $this->first();
        $this->get($callback)->assertRedirect('/anmelden');

        $this->assertNothingCreated();
        $this->assertCount(2, $this->ident->revoked);
    }

    public function test_ohne_erlaubnis_ohne_organisation_oder_ohne_umsetzung_bleibt_das_verknuepfen(): void
    {
        $login = fn () => $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->accounts->allowed = false;
        $login();
        $this->accounts->allowed = true;
        $roles = $this->ident->roles;
        $this->ident->roles = null;   // nur eine Plattformrolle
        $this->ident->platform = ['version' => 'v1', 'actor' => 'person', 'modules' => ['registry' => [['role' => 'editor', 'assignment' => 'p-1', 'valid_until' => '2027-06-30T22:00:00Z']]]];
        $login();
        $this->ident->platform = null;
        $this->ident->roles = $roles;
        Federation::accountsUsing(new class([]) extends TestAccounts implements ProvisionsWithProfile
        {
            public function provisionWithProfile(Identity $identity, #[\SensitiveParameter] array $profile, ModuleAssignment $assignment): Authenticatable
            {
                return new GenericUser(['id' => 'ohne-hinweis']);
            }
        });
        $login();

        $this->assertStringContainsString('OffersAccount', (string) ProfileClaims::misconfiguration(Federation::provider('ident')));
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
        $this->assertCount(3, $this->ident->revoked);
    }

    /** GR1 (#493): Eine Rolle ohne Rechte, z. B. für den Halt, begründet kein Konto; ein bestehendes meldet sich an. */
    public function test_rolle_ohne_rechte_allein_begruendet_kein_konto(): void
    {
        config(['eduksx.access' => ['schema' => 2, 'mode' => 'organization', 'abilities' => [], 'roles' => ['audit_hold' => []], 'function_roles' => ['governance.security_officer' => ['audit_hold']]]]);
        $this->ident->roles['registry'][0]['role'] = 'audit_hold';
        $this->ident->roles['registry'][0]['source_role'] = 'governance.security_officer';
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());

        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/start/17');
    }

    public function test_unbestaetigte_adresse_fehlt_beim_anlegen(): void
    {
        $this->ident->extraClaims['email_verified'] = false;
        $this->first();
        $this->get($this->second())->assertRedirect(self::PAGE.'/angelegt');

        $this->assertSame(['given_name' => 'Beispielvorname', 'family_name' => 'Beispielname'], $this->accounts->calls[0][0]);
    }

    public function test_seite_nach_dem_anlegen_nur_fuer_das_eigene_konto(): void
    {
        $this->get(self::PAGE.'/angelegt')->assertRedirect('/');
        $this->first();
        $this->get($this->second());
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->get(self::PAGE.'/angelegt')->assertRedirect('/');
    }

    public function test_angaben_bei_jeder_anmeldung_nur_ausserhalb_der_produktion(): void
    {
        $this->assertNull(ProfileClaims::misconfiguration(Federation::provider('ident')));
        config(['eduksx.federation.providers.ident.scopes' => ['openid', 'email', 'profile']]);
        $provider = Federation::provider('ident');
        $this->assertNull(ProfileClaims::misconfiguration($provider));

        foreach (['production', 'prod'] as $environment) {
            $this->app['env'] = $environment;
            $this->assertStringContainsString('nur auf test', (string) ProfileClaims::misconfiguration($provider));
        }
    }

    public function test_abgelaufene_eintraege_im_datenbank_cache_werden_entfernt(): void
    {
        $this->app['db']->connection()->getSchemaBuilder()->create('cache', function ($table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
        config(['cache.default' => 'database', 'cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'connection' => null]]);
        Cache::put(AccountOffer::PREFIX.'x', 'y', 10);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

        $this->assertSame(1, IdentClaims::prune());
    }

    /** Eine Meldung der Datenbank kann die Adresse nennen: Sie erreicht weder Protokoll noch Ausnahme. */
    public function test_fehler_beim_speichern_nennt_keine_angaben(): void
    {
        $this->accounts->fail = new QueryException('sqlite', 'insert into users (email) values (?)', ['neu@example.test'], new PDOException('Duplicate entry neu@example.test'));
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->first();
        $this->get($this->second())->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_account_failed'));

        $this->assertNotSame([], $logged);
        $this->assertStringNotContainsString('example.test', implode("\n", $logged));
        $this->assertStringNotContainsString('Duplicate', implode("\n", $logged));
        $this->accounts->calls = [];
        $this->assertNothingCreated();
        $this->assertStringContainsString('account_not_saved', (string) DB::table(SecurityLog::table())->where('action', 'login.failed')->sole()->details);
    }

    /** Geteiltes Gerät: Die Hinweisseite der einen Person gilt nie für die nächste. */
    public function test_offene_hinweisseite_endet_mit_einer_anderen_anmeldung(): void
    {
        $this->first();
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject = '99999999-0000-4000-8000-000000000099'), '17');
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/start/17');

        $this->assertNull(session(AccountOffer::SESSION));
        $this->assertNull(session(IdentClaims::SESSION_HELD));
        $this->assertCount(1, $this->ident->revoked);
        $this->get(self::PAGE)->assertRedirect('/');
    }

    public function test_offene_hinweisseite_endet_auch_mit_einer_gescheiterten_anmeldung(): void
    {
        $this->first();
        $this->ident->subject = '99999999-0000-4000-8000-000000000099';
        $this->ident->roles = ['registry' => []];
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden');

        $this->assertNothingCreated();
    }

    public function test_ablauf_der_sitzung_verwirft_die_offene_hinweisseite(): void
    {
        $this->first();
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        IdentClaims::forget($request);

        $this->assertNothingCreated();
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_offene_hinweisseite_endet_mit_einer_lokalen_anmeldung(): void
    {
        $this->first();
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->post(self::PAGE.'/verknuepfen')->assertRedirect('/anmelden');

        $this->assertNull(session(IdentClaims::SESSION_HELD));
        $this->assertCount(1, $this->ident->revoked);
        $this->assertNull(FederatedLogin::pending(request()));
    }

    public function test_abmelden_verwirft_die_offene_hinweisseite(): void
    {
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->first();
        $this->post('/anmelden/extern/abmelden');

        $this->assertNull(session(AccountOffer::SESSION));
        $this->assertCount(1, $this->ident->revoked);
    }

    /** Meldet das Modul erst nach seinem eigenen Faktor an, erhält die noch angemeldete Person keine fremden Rollen. */
    public function test_claims_gehen_nie_an_ein_anderes_angemeldetes_konto(): void
    {
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->accounts->defer = true;
        $this->first();
        $this->get($this->second())->assertRedirect('/start/neu-1');

        $this->assertSame('17', Federation::currentAccount());
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertNull(session(IdentClaims::SESSION_HELD));
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_unerwarteter_fehler_im_ruecksprung_raeumt_auf(): void
    {
        $this->first();
        $callback = $this->second();
        Http::swap(new HttpFactory);
        Http::fake(fn () => throw new RuntimeException('erfunden'));
        $this->get($callback);

        $this->assertNothingCreated();
    }

    public function test_sprache_gehoert_nicht_zu_einem_neuen_konto(): void
    {
        config(['eduksx.federation.profile_claims' => ['email', 'locale']]);
        $this->ident->extraClaims['locale'] = 'de';
        $this->first();
        $this->get(self::PAGE)->assertOk()->assertDontSee(__('eduksx::auth.federation_account_claim_locale'));
        $this->get($this->second());

        $this->assertSame(['openid', 'email', 'urn:eduksx:org:'.$this->ident->organization], $this->scopes(1));
        $this->assertSame(['email' => 'neu@example.test'], $this->accounts->calls[0][0]);
    }

    public function test_hinweis_braucht_alle_texte_und_eine_sichere_adresse(): void
    {
        foreach ([['', 'https://schule.example.test'], ['Zweck', 'javascript:alert(1)'], ['Zweck', '//fremd.example.test'], ['Zweck', 'http://schule.example.test']] as [$purpose, $url]) {
            try {
                new AccountNotice($purpose, 'a', 'b', 'c', 'd', $url);
                $this->fail('InvalidArgumentException erwartet');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('/datenschutz', (new AccountNotice('Zweck', 'a', 'b', 'c', 'd', '/datenschutz'))->privacyUrl);
    }
}

final class OfferingAccounts extends TestAccounts implements OffersAccount, ProfileSync
{
    /** @var list<array{array<string, ?string>, ModuleAssignment}> */
    public array $calls = [];

    /** @var list<array<string, ?string>> */
    public array $synced = [];

    public bool $create = true;

    public bool $allowed = true;

    /** Meldet noch nicht an, z. B. weil zuerst der eigene zweite Faktor folgt. */
    public bool $defer = false;

    public ?QueryException $fail = null;

    public function accountNotice(Identity $identity, ModuleAssignment $assignment): ?AccountNotice
    {
        return $this->allowed ? new AccountNotice('Zweck im Test', 'Sichtbar im Test', 'Frist im Test', 'Auskunft im Test', 'Berichtigung im Test', 'https://schule.example.test/datenschutz') : null;
    }

    public function provisionWithProfile(Identity $identity, #[\SensitiveParameter] array $profile, ModuleAssignment $assignment): ?Authenticatable
    {
        $this->calls[] = [$profile, $assignment];
        if ($this->fail !== null) {
            throw $this->fail;
        }
        $this->provisionAs = $this->create ? 'neu-1' : null;

        return $this->create ? new GenericUser(['id' => 'neu-1', 'remember_token' => null]) : null;
    }

    public function accountProfile(Authenticatable $account): array
    {
        return $this->calls[0][0];
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        if (! $this->defer) {
            Auth::setUser($account);
        }

        return parent::login($request, $account, $identity);
    }

    public function syncProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void
    {
        $this->synced[] = $profile;
    }
}
