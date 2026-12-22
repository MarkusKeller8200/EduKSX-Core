<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\ProfileSync;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Profilabgleich bei der Anmeldung (#184, F2, K4, Auflage Q2). Alle Werte erfunden.
 */
final class ProfileClaimsTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.providers', [
            'ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'c', 'scopes' => ['openid', 'email', 'profile']],
            'gen' => ['kind' => 'generic', 'issuer' => 'https://andere.example.test', 'client_id' => 'c'],
        ]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.federation.profile_claims', ['email', 'family_name']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        parent::tearDown();
    }

    public function test_nur_freigegebene_claims_fehlende_als_null(): void
    {
        $profile = ProfileClaims::from(Federation::provider('ident'), ['email' => 'person@example.test', 'email_verified' => true, 'given_name' => 'Vorname', 'sub' => 'sub-0001']);

        $this->assertSame(['email' => 'person@example.test', 'family_name' => null], $profile);
        $this->assertSame([], ProfileClaims::from(Federation::provider('gen'), ['email' => 'person@example.test']));
    }

    public function test_unbestaetigte_adresse_wird_weder_uebernommen_noch_entfernt(): void
    {
        $provider = Federation::provider('ident');
        $this->assertSame(['family_name' => null], ProfileClaims::from($provider, ['email' => 'person@example.test', 'email_verified' => false]));
        $this->assertSame(['family_name' => null], ProfileClaims::from($provider, ['email' => 'person@example.test']));
        $this->assertSame(['email' => null, 'family_name' => null], ProfileClaims::from($provider, []), 'entfernte Adresse kommt als null an');
    }

    public function test_einrichtung_wird_geprueft(): void
    {
        $this->assertNull(ProfileClaims::misconfiguration(Federation::provider('ident')));

        config(['eduksx.federation.profile_claims' => ['email', 'phone_number']]);
        $this->assertStringContainsString('phone_number', (string) ProfileClaims::misconfiguration(Federation::provider('ident')));

        config(['eduksx.federation.profile_claims' => ['email']]);
        $this->assertStringContainsString('profile', (string) ProfileClaims::misconfiguration(Federation::provider('ident')));

        // ohne Freigabe: nichts geprüft, nichts weitergegeben (bestehende Einrichtungen laufen weiter)
        config(['eduksx.federation.profile_claims' => []]);
        $this->assertSame([], ProfileClaims::from(Federation::provider('ident'), ['email' => 'person@example.test']));

        // mit Freigabe, aber fehlendem Scope: Anmeldung scheitert mit not_configured
        config(['eduksx.federation.profile_claims' => ['email']]);
        try {
            ProfileClaims::from(Federation::provider('ident'), ['email' => 'person@example.test']);
            $this->fail('not_configured erwartet');
        } catch (FederationFailed $e) {
            $this->assertSame('not_configured', $e->reason);
        }
    }

    public function test_zu_lange_oder_falsche_werte_kommen_als_null(): void
    {
        $profile = ProfileClaims::from(Federation::provider('ident'), ['email' => str_repeat('a', 256), 'email_verified' => true, 'family_name' => ['x']]);

        $this->assertSame(['email' => null, 'family_name' => null], $profile);
    }

    public function test_ohne_profilsync_oder_ohne_angaben_kein_abgleich(): void
    {
        $accounts = new ProfileAccounts;
        Federation::accountsUsing($accounts);
        $request = Request::create('/anmelden/extern/ident/rueck');
        $request->setLaravelSession($this->app['session']->driver());

        FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0002'), $accounts, []);

        $this->assertSame([], $accounts->profiles);
    }

    public function test_anmeldung_gibt_das_profil_an_das_modul_und_legt_es_nicht_in_die_sitzung(): void
    {
        $accounts = new ProfileAccounts;
        Federation::accountsUsing($accounts);
        $request = Request::create('/anmelden/extern/ident/rueck');
        $request->setLaravelSession($this->app['session']->driver());

        FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0001'), $accounts, ['email' => 'person@example.test', 'family_name' => null]);

        $this->assertSame([['email' => 'person@example.test', 'family_name' => null]], $accounts->profiles);
        $this->assertStringNotContainsString('person@example.test', (string) json_encode($request->session()->all()));
    }
}

/** Kontomodell im Speicher: legt bei der ersten Anmeldung ein Konto an und hält den Profilabgleich fest. */
final class ProfileAccounts implements AccountLifecycle, AccountResolver, ProfileSync
{
    /** @var list<array<string, ?string>> */
    public array $profiles = [];

    public function find(string $accountId): ?Authenticatable
    {
        return new GenericUser(['id' => $accountId]);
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
        return new GenericUser(['id' => '0193a1b2-0000-7000-8000-0000000a0009']);
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return new Response('');
    }

    public function lock(string $accountId): void {}

    public function delete(string $accountId): void {}

    public function removeMembership(string $accountId, string $organizationId): void {}

    public function removeOrganization(string $organizationId): void {}

    public function syncProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void
    {
        $this->profiles[] = $profile;
    }
}
