<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use EduKSX\Core\Auth\PasskeyFailed;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Tests\Fixtures\SoftAuthenticator;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Passkeys im Core (#351, KONZEPT-ANMELDUNG §3a PK1–PK8, Auflagen R2–R4, R12, R14). Nur erfundene Daten. */
final class PasskeysTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '0193a1b2-0000-7000-8000-00000000f001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000f002';

    private const SCHOOL = '0193a1b2-0000-7000-8000-00000000f0a1';

    private const OTHER_SCHOOL = '0193a1b2-0000-7000-8000-00000000f0a2';

    private Request $request;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/passkeys');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.url', 'https://schule.example');
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        $this->request = Request::create('https://schule.example/anmelden', 'POST');
        $this->request->setLaravelSession(new Store('test', new ArraySessionHandler(10)));
    }

    private function enrol(SoftAuthenticator $device, string $account = self::ACCOUNT, string $label = 'Laptop', bool $deviceBoundOnly = false): array
    {
        $options = Passkeys::registrationOptions($this->request, $account, 'person@schule.example', 'Testperson', $deviceBoundOnly);

        return Passkeys::register($this->request, $account, $device->register($options), $label);
    }

    private function login(string $answer): string
    {
        return Passkeys::login($this->request, $answer, fn (string $account) => true);
    }

    /**
     * Konto mit UUID als Schlüssel (ohne Umwandlung in eine Zahl)
     *
     * @param  array<string, mixed>  $attributes
     */
    private function user(array $attributes = []): User
    {
        return (new class extends User
        {
            public $incrementing = false;

            protected $keyType = 'string';
        })->forceFill(['id' => self::ACCOUNT] + $attributes);
    }

    /** @return list<array{string, string|null}> Aktion und Organisation je Eintrag */
    private function organizations(): array
    {
        return DB::table('security_events')->orderBy('id')->get()->map(fn (object $row) => [$row->action, $row->organization_id])->all();
    }

    /** @return list<string> */
    private function actions(): array
    {
        return DB::table('security_events')->orderBy('id')->pluck('action')->all();
    }

    private function assertFails(string $reason, callable $step): void
    {
        try {
            $step();
            $this->fail("erwartet: {$reason}");
        } catch (PasskeyFailed $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_tabelle_hat_genau_die_felder_aus_pk2(): void
    {
        $this->assertSame(
            ['account_id', 'backup_eligible', 'created_on', 'credential_id', 'id', 'label', 'last_used_on', 'public_key', 'sign_count', 'transports', 'user_handle'],
            collect(Schema::getColumnListing(Passkeys::TABLE))->sort()->values()->all(),
        );
        $this->assertSame(array_keys(DataClasses::CORE[Passkeys::TABLE]), Schema::getColumnListing(Passkeys::TABLE));
        $this->assertSame([], TableKinds::problems(Passkeys::TABLE));
        $this->assertNotNull(Descriptions::comment(Passkeys::TABLE));
        $this->assertSame('security', SecurityRetention::category('passkey.added'));
        $this->assertTrue(Passkeys::available());
    }

    public function test_einrichten_speichert_nur_pk2_ohne_aaguid_und_attestation(): void
    {
        $device = new SoftAuthenticator;
        $options = Passkeys::registrationOptions($this->request, self::ACCOUNT, 'person@schule.example');
        $passkey = Passkeys::register($this->request, self::ACCOUNT, $device->register($options, withAaguid: true), '  Laptop  ');

        $row = (array) DB::table(Passkeys::TABLE)->first();
        $this->assertSame('Laptop', $row['label']);
        $this->assertSame('Laptop', $passkey['label']);
        $this->assertFalse($passkey['synced']);
        $this->assertNull($row['last_used_on']);
        $this->assertSame('hybrid,internal', $row['transports']);
        $this->assertSame(SoftAuthenticator::b64($device->credentialId), $row['credential_id']);
        // Benutzerkennung ist zufällig, nie die Konto-ID, und geht nicht an Name oder Adresse
        $this->assertNotSame(self::ACCOUNT, $row['user_handle']);
        $this->assertStringNotContainsString(self::ACCOUNT, (string) base64_decode(strtr($row['user_handle'], '-_', '+/')));
        $dump = json_encode($row, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(SoftAuthenticator::b64(SoftAuthenticator::AAGUID), $dump);
        $this->assertStringNotContainsString('person@schule.example', $dump);
        $this->assertSame(['passkey.added'], $this->actions());
    }

    public function test_zweiter_passkey_desselben_kontos_hat_dieselbe_benutzerkennung_und_wird_ausgeschlossen(): void
    {
        $first = new SoftAuthenticator;
        $this->enrol($first);
        $options = Passkeys::registrationOptions($this->request, self::ACCOUNT, 'person@schule.example');

        $this->assertSame(DB::table(Passkeys::TABLE)->value('user_handle'), $options['user']['id']);
        $this->assertSame([SoftAuthenticator::b64($first->credentialId)], array_column($options['excludeCredentials'], 'id'));
        Passkeys::register($this->request, self::ACCOUNT, (new SoftAuthenticator)->register($options), 'Telefon');
        $this->assertSame(1, DB::table(Passkeys::TABLE)->distinct()->count('user_handle'));

        // anderes Konto: eigene Benutzerkennung, keine fremden Passkeys in der Liste
        $other = Passkeys::registrationOptions($this->request, self::OTHER, 'andere@schule.example');
        $this->assertNotSame($options['user']['id'], $other['user']['id']);
        $this->assertSame([], $other['excludeCredentials']);
    }

    public function test_gleicher_passkey_zweimal_wird_abgewiesen(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);

        $this->assertFails('already_registered', fn () => $this->enrol($device, self::OTHER));
        $this->assertSame(1, DB::table(Passkeys::TABLE)->count());
    }

    public function test_notfallkonten_nur_mit_geraetegebundenem_passkey(): void
    {
        $this->assertFails('synced_not_allowed', fn () => $this->enrol(new SoftAuthenticator(backupEligible: true), deviceBoundOnly: true));
        $this->enrol(new SoftAuthenticator, deviceBoundOnly: true);
        $this->enrol(new SoftAuthenticator(backupEligible: true));   // sonst zugelassen (PK5)

        $this->assertSame(2, Passkeys::count(self::ACCOUNT));
        $this->assertSame(1, Passkeys::count(self::ACCOUNT, deviceBoundOnly: true));
    }

    public function test_bezeichnung_kurz_und_ohne_steuerzeichen(): void
    {
        foreach (['', '   ', str_repeat('x', 41), "Laptop\nzwei"] as $label) {
            $this->assertFails('label', fn () => Passkeys::label($label));
        }
        $this->assertSame(str_repeat('ä', 40), Passkeys::label(str_repeat('ä', 40)));
        $this->assertStringContainsString('keine Namen', __('eduksx::auth.passkey_label_hint'));
        $this->assertStringContainsString('keine biometrischen Daten', __('eduksx::auth.passkey_biometrics_hint'));
    }

    public function test_anmelden_ohne_passwort_gilt_als_beide_faktoren(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        $options = Passkeys::loginOptions($this->request);

        $this->assertSame([], $options['allowCredentials'] ?? []);
        $this->assertSame('required', $options['userVerification']);
        $this->assertSame(self::ACCOUNT, $this->login($device->assert($options)));
        $this->assertTrue(StepUp::isFresh($this->request));

        $row = DB::table(Passkeys::TABLE)->first();
        $this->assertSame(1, (int) $row->sign_count);
        $this->assertSame(now()->toDateString(), substr((string) $row->last_used_on, 0, 10));
        $event = DB::table('security_events')->where('action', 'login.succeeded')->first();
        $this->assertSame(['factors' => 2, 'method' => 'passkey'], collect(json_decode((string) $event->details, true))->sortKeys()->all());
        $this->assertSame(self::ACCOUNT, $event->actor_id);
    }

    public function test_aufgabe_gilt_einmal_nur_fuer_ihren_schritt_und_fuenf_minuten(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);

        $options = Passkeys::loginOptions($this->request);
        $answer = $device->assert($options);
        $this->login($answer);
        $this->assertFails('no_challenge', fn () => $this->login($answer));

        Passkeys::secondFactorOptions($this->request, self::ACCOUNT);
        $this->assertFails('no_challenge', fn () => $this->login($device->assert($options)));

        $options = Passkeys::loginOptions($this->request);
        $this->travel(301)->seconds();
        $this->assertFails('no_challenge', fn () => $this->login($device->assert($options)));

        $this->assertSame(3, DB::table('security_events')->where('action', 'login.failed')->count());
    }

    public function test_fehlversuche_verraten_kein_konto_und_keinen_passkey(): void
    {
        $this->enrol(new SoftAuthenticator);
        $unknown = new SoftAuthenticator;
        $unknown->userHandle = random_bytes(32);
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('unknown_passkey', fn () => $this->login($unknown->assert($options)));

        $device = new SoftAuthenticator;
        $this->enrol($device, self::OTHER);
        $device->userVerified = false;   // Person nicht geprüft (PK1)
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('invalid_response', fn () => $this->login($device->assert($options)));

        $failed = DB::table('security_events')->where('action', 'login.failed')->get();
        $this->assertCount(2, $failed);
        $this->assertNull($failed[0]->actor_id);
        foreach ($failed as $event) {
            $this->assertSame(['method', 'reason'], collect(json_decode((string) $event->details, true))->keys()->sort()->values()->all());
        }
        $this->assertStringContainsString('nicht geklappt', __('eduksx::auth.passkey_failed'));
    }

    public function test_zweiter_faktor_nur_mit_passkeys_des_kontos_und_benutzerverifikation(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        $foreign = new SoftAuthenticator;
        $this->enrol($foreign, self::OTHER);

        $options = Passkeys::secondFactorOptions($this->request, self::ACCOUNT);
        $this->assertSame([SoftAuthenticator::b64($device->credentialId)], array_column($options['allowCredentials'], 'id'));
        $this->assertSame('required', $options['userVerification']);
        Passkeys::verifySecondFactor($this->request, self::ACCOUNT, $device->assert($options, withUserHandle: false));
        $this->assertTrue(StepUp::isFresh($this->request));

        $options = Passkeys::secondFactorOptions($this->request, self::ACCOUNT);
        $this->assertFails('unknown_passkey', fn () => Passkeys::verifySecondFactor($this->request, self::ACCOUNT, $foreign->assert($options)));

        // ohne Benutzerverifikation zählt ein Passkey nicht als zweiter Faktor (PK1)
        $device->userVerified = false;
        $options = Passkeys::secondFactorOptions($this->request, self::ACCOUNT);
        $this->assertFails('invalid_response', fn () => Passkeys::verifySecondFactor($this->request, self::ACCOUNT, $device->assert($options)));
        $this->assertSame(['passkey.added', 'passkey.added', 'login.succeeded', 'login.failed', 'login.failed'], $this->actions());
    }

    public function test_gesperrtes_konto_meldet_sich_nicht_an(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        $options = Passkeys::loginOptions($this->request);

        $this->assertFails('inactive', fn () => Passkeys::login($this->request, $device->assert($options), fn (string $account) => $account !== self::ACCOUNT));
        Passkeys::heldUsing(fn (string $account): bool => $account === self::ACCOUNT);   // Notausgang (#645)
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('inactive', fn () => Passkeys::login($this->request, $device->assert($options), fn (string $account) => true));
        $this->assertFalse(StepUp::isFresh($this->request));
        $this->assertSame(['passkey.added', 'login.failed', 'login.failed'], $this->actions());
        $this->assertSame('inactive', json_decode((string) DB::table('security_events')->where('action', 'login.failed')->value('details'), true)['reason']);
    }

    public function test_step_up_mit_passkey(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        $user = $this->user();

        $this->assertFalse(StepUp::isFresh($this->request));
        $options = Passkeys::stepUpOptions($this->request, $user);
        Passkeys::confirmStepUp($this->request, $user, $device->assert($options));

        $this->assertTrue(StepUp::isFresh($this->request));
        $event = DB::table('security_events')->where('action', 'mfa.step_up')->first();
        $this->assertSame(['method' => 'passkey', 'step' => 'step_up'], json_decode((string) $event->details, true));
    }

    public function test_eintraege_tragen_die_organisation_des_angemeldeten_kontos(): void
    {
        $device = new SoftAuthenticator;
        $user = $this->user(['organization_id' => self::SCHOOL]);
        $this->actingAs($user);
        OrganizationContext::set(self::OTHER_SCHOOL);   // das Konto geht vor
        $passkey = $this->enrol($device);
        Passkeys::confirmStepUp($this->request, $user, $device->assert(Passkeys::stepUpOptions($this->request, $user)));
        $this->assertFails('no_challenge', fn () => Passkeys::confirmStepUp($this->request, $user, '{}'));
        Passkeys::remove(self::ACCOUNT, $passkey['id']);

        $this->assertSame([['passkey.added', self::SCHOOL], ['mfa.step_up', self::SCHOOL], ['login.failed', self::SCHOOL], ['passkey.removed', self::SCHOOL]], $this->organizations());
    }

    public function test_konto_der_plattform_nie_im_protokoll_der_angesehenen_schule(): void
    {
        $this->actingAs($this->user(['organization_id' => null]));
        OrganizationContext::set(self::SCHOOL);
        $this->enrol(new SoftAuthenticator);

        $this->assertSame([['passkey.added', null]], $this->organizations());
    }

    public function test_organisation_vor_der_anmeldung_setzt_das_modul(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        $active = fn (bool $allowed) => function (string $account) use ($allowed): bool {
            OrganizationContext::set(self::SCHOOL);

            return $allowed;
        };
        Passkeys::login($this->request, $device->assert(Passkeys::loginOptions($this->request)), $active(true));
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('inactive', fn () => Passkeys::login($this->request, $device->assert($options), $active(false)));
        Passkeys::verifySecondFactor($this->request, self::ACCOUNT, $device->assert(Passkeys::secondFactorOptions($this->request, self::ACCOUNT)));
        // unbekannter Passkey: kein Konto, darum auch keine Organisation
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('unknown_passkey', fn () => $this->login((new SoftAuthenticator)->assert($options)));

        $this->assertSame([['passkey.added', null], ['login.succeeded', self::SCHOOL], ['login.failed', self::SCHOOL], ['login.succeeded', self::SCHOOL], ['login.failed', null]], $this->organizations());
    }

    public function test_anmeldung_uebernimmt_keine_fremde_organisation(): void
    {
        $device = new SoftAuthenticator;
        $this->enrol($device);
        OrganizationContext::set(self::OTHER_SCHOOL);   // z. B. von der vorher angemeldeten Person
        $options = Passkeys::loginOptions($this->request);
        $this->assertFails('inactive', fn () => Passkeys::login($this->request, $device->assert($options), fn (string $account) => false));
        $this->assertSame(self::OTHER_SCHOOL, OrganizationContext::current());
        $this->login($device->assert(Passkeys::loginOptions($this->request)));

        $this->assertNull(OrganizationContext::current());
        $this->assertSame([['passkey.added', null], ['login.failed', null], ['login.succeeded', null]], $this->organizations());
    }

    public function test_protokoll_ohne_kennung_benutzerkennung_und_bezeichnung(): void
    {
        $device = new SoftAuthenticator;
        $passkey = $this->enrol($device, label: 'Büro-Laptop');
        $this->login($device->assert(Passkeys::loginOptions($this->request)));
        Passkeys::remove(self::ACCOUNT, $passkey['id']);

        $row = DB::table('security_events')->pluck('details')->implode(' ');
        $this->assertStringNotContainsString(SoftAuthenticator::b64($device->credentialId), $row);
        $this->assertStringNotContainsString(SoftAuthenticator::b64((string) $device->userHandle), $row);
        $this->assertStringNotContainsString('Büro', $row);
        $this->assertSame(['passkey.added', 'login.succeeded', 'passkey.removed'], $this->actions());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_inhaberin_sieht_letzte_nutzung_verwaltung_nur_die_anzahl(): void
    {
        $device = new SoftAuthenticator(backupEligible: true);
        $passkey = $this->enrol($device);
        $this->login($device->assert(Passkeys::loginOptions($this->request)));

        $own = Passkeys::forOwner(self::ACCOUNT);
        $this->assertSame(['id', 'label', 'synced', 'created_on', 'last_used_on'], array_keys($own[0]));
        $this->assertSame($passkey['id'], $own[0]['id']);
        $this->assertTrue($own[0]['synced']);
        $this->assertSame(now()->toDateString(), $own[0]['last_used_on']);
        $this->assertSame([], Passkeys::forOwner(self::OTHER));
        $this->assertSame(1, Passkeys::count(self::ACCOUNT));
    }

    public function test_umbenennen_und_entfernen_nur_eigener_passkeys(): void
    {
        $passkey = $this->enrol(new SoftAuthenticator);

        Passkeys::rename(self::ACCOUNT, $passkey['id'], 'Telefon');
        $this->assertSame('Telefon', DB::table(Passkeys::TABLE)->value('label'));
        $this->assertFails('unknown_passkey', fn () => Passkeys::rename(self::OTHER, $passkey['id'], 'Fremd'));
        $this->assertFails('unknown_passkey', fn () => Passkeys::remove(self::OTHER, $passkey['id']));
        $this->assertSame(1, DB::table(Passkeys::TABLE)->count());
    }

    public function test_letzter_faktor_bei_pflicht_bleibt(): void
    {
        $first = $this->enrol(new SoftAuthenticator);

        $this->assertFails('last_factor', fn () => Passkeys::remove(self::ACCOUNT, $first['id'], secondFactorRequired: true));
        $this->assertStringContainsString('letzte Faktor', __('eduksx::auth.passkey_last_factor'));
        $second = $this->enrol(new SoftAuthenticator);
        Passkeys::remove(self::ACCOUNT, $first['id'], secondFactorRequired: true);
        // mit TOTP als weiterem Faktor geht auch der letzte Passkey
        Passkeys::remove(self::ACCOUNT, $second['id'], secondFactorRequired: true, otherFactor: true);

        $this->assertSame(0, Passkeys::count(self::ACCOUNT));
        $this->assertSame(2, DB::table('security_events')->where('action', 'passkey.removed')->count());
    }

    public function test_passkeys_gehen_mit_dem_konto(): void
    {
        $this->enrol(new SoftAuthenticator);
        $this->enrol(new SoftAuthenticator);
        $this->enrol(new SoftAuthenticator, self::OTHER);

        $this->assertSame(2, Passkeys::forgetAccount(strtoupper(self::ACCOUNT)));
        $this->assertSame(0, Passkeys::count(self::ACCOUNT));

        // auch über das Vergessen im Sicherheitsprotokoll (Pflicht-Haken, R3)
        SecurityLog::forget(self::OTHER);
        $this->assertSame(0, DB::table(Passkeys::TABLE)->count());
    }

    public function test_ohne_tabelle_nicht_verfuegbar(): void
    {
        Schema::drop(Passkeys::TABLE);

        $this->assertFalse(Passkeys::available());
        $this->assertSame(0, Passkeys::forgetAccount(self::ACCOUNT));
        $this->assertFails('unavailable', fn () => Passkeys::loginOptions($this->request));
    }

    public function test_herkunft_und_domain_aus_der_konfiguration(): void
    {
        config(['eduksx.auth.passkeys.rp_id' => 'konto.schule.example', 'eduksx.auth.passkeys.rp_name' => 'Testschule',
            'eduksx.auth.passkeys.origins' => ['https://konto.schule.example']]);
        $device = new SoftAuthenticator('https://konto.schule.example', 'konto.schule.example');
        $options = Passkeys::registrationOptions($this->request, self::ACCOUNT, 'person@schule.example');

        $this->assertSame(['id' => 'konto.schule.example', 'name' => 'Testschule'], $options['rp']);
        Passkeys::register($this->request, self::ACCOUNT, $device->register($options), 'Laptop');

        // Herkunft aus app.url passt nicht mehr
        $other = new SoftAuthenticator;
        $options = Passkeys::registrationOptions($this->request, self::OTHER, 'andere@schule.example');
        $this->assertFails('invalid_response', fn () => Passkeys::register($this->request, self::OTHER, $other->register($options), 'Laptop'));
    }
}
