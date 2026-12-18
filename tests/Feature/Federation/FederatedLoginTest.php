<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verknüpfung der Identität mit dem Konto (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 2, 3, 8, 9, Auflagen P5 und P7;
 * #219). Konten des Moduls sind hier ein Ersatz im Speicher; alle Werte erfunden (Auflage P9).
 */
final class FederatedLoginTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    private const ENTRA = 'https://login.microsoftonline.com/0193a1b2-0000-7000-8000-00000000e001/v2.0';

    private const TENANT = '0193a1b2-0000-7000-8000-00000000e001';

    private const OID = '0193a1b2-0000-7000-8000-00000000f001';

    private TestAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/ident-reconciliation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.providers', ['gen' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T03:00:00Z'));
        $this->accounts = new TestAccounts([
            ['id' => '17', 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'],
            ['id' => '18', 'login' => 'admin@example.test', 'password' => 'Passwort-0002', 'privileged' => true, 'code' => '123456'],
            ['id' => '19', 'login' => 'gesperrt@example.test', 'password' => 'Passwort-0003', 'locked' => true],
        ]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function identity(string $subject = 'sub-0001', bool $entra = false, string $tenant = self::TENANT): Identity
    {
        return $entra
            ? new Identity('entra', self::ENTRA, $subject, tenantId: $tenant, objectId: self::OID)
            : new Identity('gen', self::ISSUER, $subject, acr: 'mfa', amr: ['otp'], sid: 'sid-1');
    }

    private function request(): Request
    {
        $request = Request::create('/anmelden/extern/gen/rueck');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    private function pendingLink(?Identity $identity = null): void
    {
        $response = FederatedLogin::complete($this->request(), $identity ?? $this->identity(), $this->accounts);
        $this->assertStringEndsWith('/anmelden/extern/verknuepfen', (string) $response->headers->get('Location'));
    }

    public function test_verknuepfte_identitaet_meldet_an(): void
    {
        IdentityLinks::link($this->identity(), '17');

        $response = FederatedLogin::complete($this->request(), $this->identity(), $this->accounts);

        $this->assertStringEndsWith('/start/17', (string) $response->headers->get('Location'));
    }

    public function test_ohne_verknuepfung_erst_bestaetigung_und_nur_schluessel_in_der_sitzung(): void
    {
        $this->pendingLink();

        $this->assertSame(0, DB::table('identity_links')->count(), 'nie über die E-Mail-Adresse allein verknüpfen');
        $this->assertStringNotContainsString('sub-0001', (string) session(FederatedLogin::SESSION), 'verschlüsselt');
        $this->assertStringNotContainsString('sid-1', (string) json_encode(session()->all()));
        $stored = (array) json_decode(Crypt::decryptString((string) session(FederatedLogin::SESSION)), true);
        $this->assertSame(['provider', 'issuer', 'subject', 'tenant_id', 'object_id', 'at'], array_keys($stored));
        $this->get('/anmelden/extern/verknuepfen')->assertOk()->assertSee('Konto verknüpfen');

        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/17');

        $this->assertSame('17', IdentityLinks::accountFor($this->identity()));
        $this->assertNull(session(FederatedLogin::SESSION));
    }

    public function test_antwort_verraet_nicht_ob_ein_konto_besteht(): void
    {
        $this->pendingLink();

        $unknown = $this->post('/anmelden/extern/verknuepfen', ['login' => 'niemand@example.test', 'password' => 'x']);
        $wrong = $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'x']);
        $locked = $this->post('/anmelden/extern/verknuepfen', ['login' => 'gesperrt@example.test', 'password' => 'Passwort-0003']);

        foreach ([$unknown, $wrong, $locked] as $response) {
            $response->assertSessionHasErrors(['login' => 'Die Angaben passen nicht. Bitte prüfen und nochmals versuchen.']);
        }
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'x', 'code' => '654321']);
        $this->assertStringNotContainsString('654321', (string) json_encode(session()->all()), 'Code nie als alte Eingabe');
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_bestaetigung_mit_ratenbegrenzung(): void
    {
        $this->pendingLink();
        foreach (range(1, 5) as $i) {
            $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'falsch']);
        }

        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertSessionHasErrors('login');
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_ratenbegrenzung_je_kennung_auch_mit_neuer_sitzung(): void
    {
        $this->pendingLink();
        foreach (range(1, 5) as $i) {
            $this->post('/anmelden/extern/verknuepfen', ['login' => 'Lehrperson@example.test', 'password' => 'falsch']);
        }
        $this->app['session.store']->flush();
        $this->app['session.store']->migrate(true);
        $this->pendingLink($this->identity('sub-0042'));

        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertSessionHasErrors('login');
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_verwaltungsrechte_verlangen_den_zweiten_faktor(): void
    {
        $this->pendingLink();

        $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'Passwort-0002'])->assertSessionHasErrors('login');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'Passwort-0002', 'code' => '000000'])->assertSessionHasErrors('login');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'Passwort-0002', 'code' => '123456'])->assertRedirect('/start/18');
    }

    public function test_zweite_verknuepfung_derselben_identitaet_wird_abgelehnt(): void
    {
        IdentityLinks::link($this->identity(), '17');

        $this->expectExceptionObject(FederationFailed::because('already_linked'));
        IdentityLinks::link($this->identity(), '18');
    }

    public function test_gesperrtes_konto_meldet_sich_nicht_an(): void
    {
        IdentityLinks::link($this->identity(), '19');

        try {
            FederatedLogin::complete($this->request(), $this->identity(), $this->accounts);
            $this->fail('gesperrt');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }
    }

    public function test_bestandsabgleich_sperrt_anmeldung_ueber_ident(): void
    {
        // #310: Vermerk «unknown» und offener Pflichtlauf nach dem Zurückspielen sperren nur den Anbieter für Ident
        config()->set('eduksx.federation.ident_provider', 'gen');
        IdentityLinks::link($this->identity(), '17');
        DB::table('ident_reconciliation_marks')->insert(['id' => '0193a1b2-0000-7000-8000-00000000aa01', 'account_id' => '17', 'organization_id' => '00000000-0000-0000-0000-000000000000', 'status' => 'unknown', 'state_id' => '0193a1b2-0000-7000-8000-00000000d001', 'run_id' => '0193a1b2-0000-7000-8000-00000000aa02', 'first_seen_at' => now(), 'recount' => false]);
        try {
            FederatedLogin::complete($this->request(), $this->identity(), $this->accounts);
            $this->fail('Vermerk unknown');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }

        DB::table('ident_reconciliation_marks')->delete();
        DB::table('ident_reconciliation_settings')->insert(['id' => 1, 'unknown_count' => 2, 'unknown_percent' => 1, 'removed_count' => 5, 'removed_percent' => 5, 'restore_pending_at' => now()]);
        try {
            FederatedLogin::complete($this->request(), $this->identity('sub-0009'), $this->accounts);
            $this->fail('Pflichtlauf offen');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }

        config()->set('eduksx.federation.ident_provider', 'anderer');
        $this->assertSame(302, FederatedLogin::complete($this->request(), $this->identity(), $this->accounts)->getStatusCode());
    }

    public function test_entra_fremder_mandant_wird_abgelehnt(): void
    {
        IdentityLinks::link($this->identity('sub-0002', true), '17');
        $this->assertSame('17', IdentityLinks::accountFor($this->identity('sub-0002', true)));

        $this->expectExceptionObject(FederationFailed::because('tenant'));
        IdentityLinks::accountFor($this->identity('sub-0002', true, '0193a1b2-0000-7000-8000-00000000e002'));
    }

    public function test_loeschen_des_kontos_loescht_die_verknuepfung(): void
    {
        IdentityLinks::link($this->identity(), '17');
        IdentityLinks::link($this->identity('sub-0002'), '17');
        IdentityLinks::link($this->identity('sub-0003'), '18');

        $this->assertSame(2, IdentityLinks::forgetAccount('17'));
        $this->assertFalse(IdentityLinks::isLinked('17'));
        $this->assertTrue(IdentityLinks::isLinked('18'));
    }

    public function test_verweis_ohne_konto_wird_entfernt(): void
    {
        IdentityLinks::link($this->identity(), '99');

        try {
            FederatedLogin::complete($this->request(), $this->identity(), $this->accounts);
            $this->fail('Konto fehlt');
        } catch (FederationFailed $e) {
            $this->assertSame('account_missing', $e->reason);
        }
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_modul_legt_konto_nur_mit_zuweisung_an(): void
    {
        $this->accounts->provisionAs = '20';

        $response = FederatedLogin::complete($this->request(), $this->identity('sub-0009'), $this->accounts);

        $this->assertStringEndsWith('/start/20', (string) $response->headers->get('Location'));
        $this->assertSame('20', IdentityLinks::accountFor($this->identity('sub-0009')));
    }

    public function test_bestaetigung_verfaellt(): void
    {
        $this->pendingLink();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(FederatedLogin::TTL + 1));

        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/anmelden');
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_ohne_kontomodell_keine_bestaetigungsseite(): void
    {
        Federation::accountsUsing(null);

        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
    }
}

/** Ersatz für das Kontomodell eines Moduls (nur Tests). */
final class TestAccounts implements AccountResolver
{
    public ?string $provisionAs = null;

    /** @param  list<array<string, mixed>>  $accounts */
    public function __construct(private array $accounts) {}

    public function find(string $accountId): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['id'] === $accountId) {
                return new GenericUser($account);
            }
        }

        return $accountId === $this->provisionAs ? new GenericUser(['id' => $accountId]) : null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['login'] === $login) {
                return new GenericUser($account);
            }
        }

        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return (bool) ($account->locked ?? false);
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return isset($account->password) && hash_equals((string) $account->password, $password);
    }

    public function verifySecondFactor(Authenticatable $account, string $code): bool
    {
        return isset($account->code) && hash_equals((string) $account->code, $code);
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return $this->provisionAs !== null ? new GenericUser(['id' => $this->provisionAs]) : null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return redirect('/start/'.$account->getAuthIdentifier());
    }
}
