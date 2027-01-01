<?php

namespace EduKSX\Core\Tests\Feature\Fetch;

use EduKSX\Core\Fetch\Addresses;
use EduKSX\Core\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Eine Regel für Adressen beim sicheren Abruf und beim Mailserver (#652, #609, #117). */
final class AddressesTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'öffentlich v4' => ['203.0.114.10', true],
            'öffentlich v6' => ['2a00:1450:4001:80b::2005', true],
            'loopback' => ['127.0.0.1', false],
            'privat 10/8' => ['10.1.2.3', false],
            'privat 172.16/12' => ['172.20.0.5', false],
            'privat 192.168/16' => ['192.168.1.1', false],
            'link-local' => ['169.254.169.254', false],
            'geteilt 100.64/10' => ['100.100.1.1', false],
            'unspezifiziert' => ['0.0.0.0', false],
            'v6 loopback' => ['::1', false],
            'v6 ULA' => ['fd00::1', false],
            'v6 link-local' => ['fe80::1', false],
            'v4 in v6' => ['::ffff:127.0.0.1', false],
            'v4 in v6, alte Form' => ['::7f00:1', false],
            'NAT64 auf intern' => ['64:ff9b::7f00:1', false],
            'NAT64 auf öffentlich' => ['64:ff9b::808:808', true],
            '6to4' => ['2002:7f00:1::1', false],
            'Multicast v4' => ['224.0.0.1', false],
            'Multicast v6' => ['ff0e::1', false],
            'v6 site-local' => ['fec0::1', false],
            'Dokumentation v4' => ['203.0.113.5', false],
            'Dokumentation v6' => ['3fff::1', false],
            'Messnetz 198.18/15' => ['198.18.0.1', false],
            'Teredo' => ['2001:0:a00:5::1', false],
            'NAT64, eigenes Netz' => ['64:ff9b:1::808:808', false],
            'Metadaten Azure' => ['168.63.129.16', false],
            'öffentlich v6' => ['2606:2800:220:1::1', true],
            'keine Adresse' => ['smtp.schule.example', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_interne_adressen_erkannt(string $ip, bool $public): void
    {
        $this->assertSame($public, Addresses::isPublic($ip));
    }

    public function test_nie_erlaubt_auch_mit_freigabe(): void
    {
        foreach (['169.254.169.254', '168.63.129.16', '100.100.100.200', '192.0.0.192', 'fd20:ce::254', '::ffff:0:a00:5', 'fd00:ec2::254', 'fe80::1', '::ffff:10.0.0.5', '64:ff9b::a9fe:a9fe', 'kein-name'] as $ip) {
            $this->assertTrue(Addresses::isForbidden($ip), $ip);
        }
        foreach (['127.0.0.1', '::1', '10.0.0.5', 'fd00::1', '93.184.216.34', '64:ff9b::808:808'] as $ip) {
            $this->assertFalse(Addresses::isForbidden($ip), $ip);
        }
    }

    public function test_adressen_eines_namens(): void
    {
        $this->assertSame(['10.0.0.5'], Addresses::of('10.0.0.5', fn (): array => ['93.184.216.34']));
        $this->assertSame(['93.184.216.34'], Addresses::of('quelle.example', fn (): array => ['93.184.216.34']));
        $this->assertContains('127.0.0.1', Addresses::of('localhost'));
        $this->assertSame([], Addresses::of('gibt-es-nicht.invalid'));
        $this->assertSame([], Addresses::of(str_repeat('a.', 200).'example'));
        $this->assertSame([], Addresses::of("quelle.example\0"));
    }
}
