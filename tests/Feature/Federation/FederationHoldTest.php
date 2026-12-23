<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** Anmeldungen über Ident im Protokoll der Schule und unter ihrem Halt (#428). Alle Werte erfunden. */
final class FederationHoldTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-00000000a002';

    private const ACCOUNT = '0f1e2d3c-0000-4000-8000-000000000017';

    private FakeIdent $ident;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
        $app['config']->set('eduksx.federation.routes', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22T15:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->organization = self::ORG;
        AccessState::applyState([
            'organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 1, 'configuration_version' => 'v1',
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'entries' => [],
        ]);
        Federation::accountsUsing(new class([['id' => self::ACCOUNT, 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001', 'remember_token' => null]]) extends TestAccounts
        {
            public function login(Request $request, Authenticatable $account, Identity $identity): Response
            {
                Auth::login($account);

                return parent::login($request, $account, $identity);
            }
        });
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function login(): void
    {
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')));
    }

    /** @return array<string, string|null> Ereignis → Organisation */
    private static function organizations(): array
    {
        return DB::table('security_events')->orderBy('id')->pluck('organization_id', 'action')->all();
    }

    public function test_anmelden_verknuepfen_und_abmelden_tragen_die_organisation(): void
    {
        $this->login();
        $this->assertStringNotContainsString(self::ORG, (string) json_encode(session()->all()), 'offene Bestätigung nur verschlüsselt');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/'.self::ACCOUNT);
        $this->assertSame(['identity.linked' => self::ORG, 'login.succeeded' => self::ORG], self::organizations());

        $this->post('/anmelden/extern/abmelden');
        $this->login();
        $this->post('/anmelden/extern/abmelden');

        $this->assertSame(self::ORG, self::organizations()['logout.succeeded']);
    }

    public function test_gescheiterte_anmeldung_bleibt_ohne_organisation(): void
    {
        $this->get('/anmelden/extern/ident/rueck?code=c&state=falsch');

        $this->assertSame(['login.failed' => null], self::organizations());
    }

    public function test_halt_erfasst_nur_anmeldungen_der_eigenen_schule(): void
    {
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), self::ACCOUNT);
        $this->login();
        $select = ['actor_id' => $this->ident->subject, 'account_id' => self::ACCOUNT];
        try {
            SecurityHolds::place(self::OTHER_ORG, 'ISV-1', SecurityHolds::INCIDENT, $select, CarbonImmutable::now()->addMonth());
            $this->fail('fremde Schule');
        } catch (InvalidArgumentException) {
        }

        $hold = SecurityHolds::place(self::ORG, 'ISV-2', SecurityHolds::INCIDENT, $select, CarbonImmutable::now()->addMonth());

        $held = DB::table(SecurityHolds::ENTRIES)->where('security_hold_id', $hold)->pluck('security_event_id')->all();
        $this->assertSame(['login.succeeded'], DB::table('security_events')->whereIn('id', $held)->pluck('action')->all());
    }
}
