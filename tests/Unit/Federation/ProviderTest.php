<?php

namespace EduKSX\Core\Tests\Unit\Federation;

use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderKind;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Einstellungen eines OIDC-Anbieters (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §3, #216). Nur erfundene Werte (P9). */
final class ProviderTest extends TestCase
{
    private const TENANT = '0193a1b2-0000-7000-8000-00000000e001';

    public function test_entra_bildet_den_aussteller_aus_der_mandanten_id(): void
    {
        $provider = Provider::fromArray('entra', ['kind' => 'entra', 'tenant_id' => strtoupper(self::TENANT), 'client_id' => 'client-1', 'label' => ' Microsoft ']);

        $this->assertSame(ProviderKind::Entra, $provider->kind);
        $this->assertSame('https://login.microsoftonline.com/'.self::TENANT.'/v2.0', $provider->issuer);
        $this->assertSame(self::TENANT, $provider->tenantId);
        $this->assertSame(['openid'], $provider->scopes);
        $this->assertFalse($provider->secondFactor);
        $this->assertSame('Microsoft', $provider->label);
        $this->assertSame('federation.entra.client_secret', $provider->secretSetting());
        $this->assertSame('https://login.microsoftonline.com/'.self::TENANT.'/v2.0/.well-known/openid-configuration', $provider->discoveryUrl());
    }

    public function test_allgemeiner_anbieter_mit_scopes(): void
    {
        $provider = Provider::fromArray('google', ['kind' => 'generic', 'issuer' => 'https://accounts.example.test/', 'client_id' => 'c', 'scopes' => ['email', 'email'], 'second_factor' => true, 'label' => '']);

        $this->assertSame('https://accounts.example.test', $provider->issuer);
        $this->assertSame(['openid', 'email'], $provider->scopes);
        $this->assertNull($provider->tenantId);
        $this->assertTrue($provider->secondFactor);
        $this->assertNull($provider->label);
    }

    public function test_google_mit_festem_aussteller_und_domaenen(): void
    {
        $provider = Provider::fromArray('google', ['kind' => 'google', 'client_id' => 'c', 'domains' => ' Schule.Example, ksx.example ,schule.example']);

        $this->assertSame(ProviderKind::Google, $provider->kind);
        $this->assertSame(Provider::GOOGLE_ISSUER, $provider->issuer);
        $this->assertSame(['schule.example', 'ksx.example'], $provider->domains);
        $this->assertFalse($provider->secondFactor);
        $this->assertSame(['openid'], $provider->scopes);
        $this->assertSame(['schule.example'], Provider::fromArray('google', ['kind' => 'google', 'issuer' => 'https://accounts.google.com/', 'client_id' => 'c', 'domains' => ['schule.example']])->domains);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function ungueltig(): array
    {
        $entra = ['kind' => 'entra', 'tenant_id' => self::TENANT, 'client_id' => 'c'];

        return [
            'Schlüssel mit Bindestrich' => ['ms-entra', $entra],
            'Schlüssel zu kurz' => ['e', $entra],
            'Schlüssel wie der Pfad der Bestätigung' => ['verknuepfen', $entra],
            'Art unbekannt' => ['x1', ['kind' => 'saml', 'issuer' => 'https://id.example.test', 'client_id' => 'c']],
            'ohne Client-ID' => ['entra', ['kind' => 'entra', 'tenant_id' => self::TENANT, 'client_id' => ' ']],
            'Entra common' => ['entra', ['kind' => 'entra', 'tenant_id' => 'common', 'client_id' => 'c']],
            'Entra organizations' => ['entra', ['kind' => 'entra', 'tenant_id' => 'organizations', 'client_id' => 'c']],
            'Entra ohne Mandant' => ['entra', ['kind' => 'entra', 'client_id' => 'c']],
            'Entra fremder Aussteller' => ['entra', $entra + ['issuer' => 'https://login.microsoftonline.com/common/v2.0']],
            'http statt https' => ['gen', ['kind' => 'generic', 'issuer' => 'http://id.example.test', 'client_id' => 'c']],
            'mit Anfrage' => ['gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test?x=1', 'client_id' => 'c']],
            'mit Fragment' => ['gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test#a', 'client_id' => 'c']],
            'mit Zugangsdaten' => ['gen', ['kind' => 'generic', 'issuer' => 'https://u:p@id.example.test', 'client_id' => 'c']],
            'ohne Aussteller' => ['gen', ['kind' => 'generic', 'client_id' => 'c']],
            'Geheimnis in der Konfiguration' => ['entra', $entra + ['client_secret' => 'geheim']],
            'Google ohne Domäne' => ['google', ['kind' => 'google', 'client_id' => 'c']],
            'Google mit leerer Domänenliste' => ['google', ['kind' => 'google', 'client_id' => 'c', 'domains' => ' , ']],
            'Google mit ungültiger Domäne' => ['google', ['kind' => 'google', 'client_id' => 'c', 'domains' => ['schule']]],
            'Google mit fremdem Aussteller' => ['google', ['kind' => 'google', 'issuer' => 'https://accounts.example.test', 'client_id' => 'c', 'domains' => ['schule.example']]],
            'Google mit Faktor des Anbieters' => ['google', ['kind' => 'google', 'client_id' => 'c', 'domains' => ['schule.example'], 'second_factor' => true]],
            'Domänen bei Entra' => ['entra', $entra + ['domains' => ['schule.example']]],
            'Domänen bei allgemeinem OIDC' => ['gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'domains' => ['schule.example']]],
            'Scope zum Nachladen' => ['gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'scopes' => ['openid', 'offline_access']]],
        ];
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('ungueltig')]
    public function test_weist_ungueltige_einstellungen_ab(string $key, array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        Provider::fromArray($key, $config);
    }

    public function test_openid_wird_immer_verlangt(): void
    {
        $provider = Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'scopes' => ['profile']]);

        $this->assertSame(['openid', 'profile'], $provider->scopes);
    }

    public function test_zielgruppe_der_ident_api_nur_beim_ident_anbieter(): void
    {
        $container = Container::getInstance();
        $container->instance('config', new Repository(['eduksx' => ['federation' => ['ident_provider' => 'ident']]]));
        $config = ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'scopes' => ['openid', 'urn:zitadel:iam:org:project:id:123456:aud']];

        $this->assertSame(['openid', 'urn:zitadel:iam:org:project:id:123456:aud'], Provider::fromArray('ident', $config)->scopes);
        try {
            $this->expectException(InvalidArgumentException::class);
            Provider::fromArray('gen', $config);
        } finally {
            $container->forgetInstance('config');
        }
    }

    public function test_art_ident_verlangt_immer_offline_access(): void
    {
        $provider = Provider::fromArray('ident', ['kind' => 'ident', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'scopes' => ['openid', 'urn:zitadel:iam:org:project:id:123456:aud']]);

        $this->assertSame(ProviderKind::Ident, $provider->kind);
        $this->assertTrue($provider->isIdent());
        $this->assertSame(['openid', 'urn:zitadel:iam:org:project:id:123456:aud', 'offline_access'], $provider->scopes);
    }

    public function test_offline_access_nur_bei_der_art_ident(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c', 'scopes' => ['openid', 'offline_access']]);
    }
}
