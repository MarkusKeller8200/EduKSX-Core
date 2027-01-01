<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LinkPolicy;
use EduKSX\Core\Tests\Fixtures\SoftAuthenticator;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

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
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/passkeys');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://schule.example');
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
            ? new Identity('entra', self::ENTRA, $subject, tenantId: $tenant, objectId: self::OID, freshFactor: true)
            : new Identity('gen', self::ISSUER, $subject, providerFactor: true, freshFactor: true, sid: 'sid-1');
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

    private function passkey(string $accountId): SoftAuthenticator
    {
        $device = new SoftAuthenticator;
        $request = $this->request();
        Passkeys::register($request, $accountId, $device->register(Passkeys::registrationOptions($request, $accountId, 'a')), 'Laptop');

        return $device;
    }

    /** PP8, #424: Unter der Passkey-Pflicht bestätigt der Passkey das Konto; das richtige Passwort klingt wie ein falsches. */
    public function test_unter_der_passkey_pflicht_bestaetigt_nur_der_passkey(): void
    {
        LinkPolicy::passwordLinksUsing(fn (string $id): ?bool => $id === '18' ? false : null);
        $device = $this->passkey('18');
        $this->pendingLink();
        $this->get('/anmelden/extern/verknuepfen')->assertOk()->assertSee('Mit Passkey bestätigen');
        $right = $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'Passwort-0002', 'code' => '123456'])->assertSessionHasErrors('login');
        $message = session('errors')->first('login');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'admin@example.test', 'password' => 'falsch'])->assertSessionHasErrors(['login' => $message]);
        $this->assertSame(302, $right->getStatusCode());
        $this->assertNull(IdentityLinks::accountFor($this->identity()));

        $options = $this->postJson('/anmelden/extern/verknuepfen/passkey/optionen')->assertOk()->json();
        $this->assertSame([], $options['allowCredentials'] ?? []);
        $answer = $device->assert($options);
        $this->post('/anmelden/extern/verknuepfen/passkey', ['credential' => $answer])->assertRedirect('/start/18');
        $this->assertSame('18', IdentityLinks::accountFor($this->identity()));
        $this->assertNull(session(FederatedLogin::SESSION));
        $this->post('/anmelden/extern/verknuepfen/passkey', ['credential' => $answer])->assertRedirect('/anmelden');   // die Bestätigung ist verbraucht
    }

    public function test_passkey_eines_gesperrten_oder_unbekannten_kontos_verknuepft_nicht(): void
    {
        $this->postJson('/anmelden/extern/verknuepfen/passkey/optionen')->assertNotFound();
        $locked = $this->passkey('19');
        $unknown = new SoftAuthenticator;
        $this->pendingLink();
        foreach ([$locked, $unknown] as $device) {
            $options = $this->postJson('/anmelden/extern/verknuepfen/passkey/optionen')->assertOk()->json();
            $this->post('/anmelden/extern/verknuepfen/passkey', ['credential' => $device->assert($options, withUserHandle: false)])
                ->assertRedirect('/anmelden/extern/verknuepfen')->assertSessionHasErrors(['login' => 'Die Angaben passen nicht. Bitte prüfen und nochmals versuchen.']);
        }
        $this->assertSame(0, DB::table('identity_links')->count());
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
        IdentityLinks::link($this->identity('sub-0002', entra: true), '17');   // anderer Aussteller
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
