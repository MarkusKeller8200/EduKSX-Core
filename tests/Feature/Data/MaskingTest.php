<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Data\Masking;
use EduKSX\Core\Tests\TestCase;

/** Maskierung von Personendaten als Grundbaustein für Logging, Sicherheitsprotokoll und Protokollpaket (#126). */
final class MaskingTest extends TestCase
{
    public function test_muster_in_texten_werden_maskiert(): void
    {
        $text = Masking::text(
            'Mail an anna.muster@example.org, Tel. +41 79 123 45 67 bzw. 044 123 45 67, AHV 756.1234.5678.97, '
            .'IBAN CH93 0076 2011 6238 5295 7, Authorization: Bearer abcdefghijk.lmnop, Anfrage 4711'
        );

        foreach (['anna.muster@example.org', '+41 79 123 45 67', '044 123 45 67', '756.1234.5678.97', 'CH93 0076', 'abcdefghijk'] as $value) {
            $this->assertStringNotContainsString($value, $text);
        }
        $this->assertStringContainsString('Anfrage 4711', $text);
    }

    public function test_felder_werden_nach_namen_maskiert_ids_bleiben(): void
    {
        $masked = (new Masking(['schulklasse']))->array([
            'user_id' => '0193a1b2-0000-7000-8000-00000000a001',
            'email' => 'x@example.org',
            'Display-Name' => 'Anna',
            'nested' => ['password' => 'geheim', 'count' => 3],
            'schulklasse' => '2b',
            'ip' => '192.0.2.10',
        ]);

        $this->assertSame('0193a1b2-0000-7000-8000-00000000a001', $masked['user_id']);
        $this->assertSame(Masking::MASK, $masked['email']);
        $this->assertSame(Masking::MASK, $masked['Display-Name']);
        $this->assertSame(Masking::MASK, $masked['nested']['password']);
        $this->assertSame(3, $masked['nested']['count']);
        $this->assertSame(Masking::MASK, $masked['schulklasse']);
        $this->assertSame('192.0.2.10', $masked['ip'], 'Quell-Adresse bleibt im Zugriffsprotokoll (API C7).');
    }

    public function test_zusaetzliche_feldnamen_aus_der_konfiguration(): void
    {
        config(['eduksx.logging.mask_keys' => ['schulklasse']]);

        $this->assertSame(Masking::MASK, Masking::fromConfig()->array(['schulklasse' => '2b'])['schulklasse']);
        $this->assertSame('', Masking::fromConfig()->array(['email' => ''])['email'], 'Leere Werte bleiben leer.');
    }
}
