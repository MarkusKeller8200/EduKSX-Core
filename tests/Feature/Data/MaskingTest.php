<?php

namespace EduKSX\Core\Tests\Feature\Data;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Masking;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use JsonSerializable;
use LogicException;
use RuntimeException;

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

    /** #458, #649 */
    public function test_von_ausnahmen_im_kontext_bleiben_art_und_stelle(): void
    {
        $e = new RuntimeException('Konto x@example.org', 7, new LogicException('Tel. 044 123 45 67'));
        $masked = (new Masking)->array(['exception' => $e])['exception'];

        $this->assertSame(['class', 'code', 'file', 'previous'], array_keys($masked), 'ohne Text');
        $this->assertSame([RuntimeException::class, 7], [$masked['class'], $masked['code']]);
        $this->assertStringEndsWith('MaskingTest.php:'.$e->getLine(), $masked['file']);
        $this->assertSame([LogicException::class, 0], [$masked['previous']['class'], $masked['previous']['code']]);
        $this->assertArrayNotHasKey('message', $masked['previous']);
    }

    public function test_text_von_ausnahmen_auf_wunsch_maskiert_und_gekuerzt(): void
    {
        $e = new RuntimeException("Konto  x@example.org\n".str_repeat('ä', 400), 7, new LogicException('Tel. 044 123 45 67'));
        $masking = new Masking;
        $masked = $masking->array(['exception' => $e], true)['exception'];

        $this->assertStringStartsWith('Konto '.Masking::MASK.' ää', $masked['message']);
        $this->assertSame(301, mb_strlen($masked['message']));
        $this->assertSame('Tel. '.Masking::MASK, $masked['previous']['message']);
        $this->assertArrayNotHasKey('message', $masking->array(['exception' => $e])['exception'], 'gilt nur für den einen Aufruf');
    }

    public function test_andere_objekte_gelangen_nicht_unveraendert_ins_protokoll(): void
    {
        $now = CarbonImmutable::parse('2026-12-23T08:00:00Z');
        $loop = new class implements JsonSerializable
        {
            public function jsonSerialize(): array
            {
                return ['ich' => $this];
            }
        };
        $masked = (new Masking)->array([
            'zeit' => $now,
            'person' => new GenericUser(['name' => 'Anna']),
            'liste' => collect(['email' => 'x@example.org', 'id' => 4]),
            'text' => str('Mail an x@example.org'),
            'kreis' => $loop,
            'anfrage' => Request::create('/', 'POST', ['x' => 'geheim'], ['laravel_session' => 'geheim']),
        ]);

        $this->assertSame($now, $masked['zeit']);
        $this->assertSame('['.GenericUser::class.']', $masked['person']);
        $this->assertSame(['email' => Masking::MASK, 'id' => 4], $masked['liste']);
        $this->assertSame('Mail an '.Masking::MASK, $masked['text']);
        $this->assertSame(['ich' => '['.$loop::class.']'], $masked['kreis']);
        $this->assertSame('['.Request::class.']', $masked['anfrage']);
    }

    public function test_zusaetzliche_feldnamen_aus_der_konfiguration(): void
    {
        config(['eduksx.logging.mask_keys' => ['schulklasse']]);

        $this->assertSame(Masking::MASK, Masking::fromConfig()->array(['schulklasse' => '2b'])['schulklasse']);
        $this->assertSame('', Masking::fromConfig()->array(['email' => ''])['email'], 'Leere Werte bleiben leer.');
    }
}
