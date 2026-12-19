<?php

namespace EduKSX\Core\Tests\Unit\Events;

use EduKSX\Core\Events\IdentReconciliationFailed;
use EduKSX\Core\Events\InvalidSignature;
use EduKSX\Core\Events\Signer;
use PHPUnit\Framework\TestCase;

/** Grenzwerte, Texte und Kopfzeilen-Zerlegung der Signatur (Core #377, Mutationstests). */
final class SignerMutationTest extends TestCase
{
    private const KEY = 'test-schluessel-0123456789abcdef0123';

    private static function reason(?string $header, string $body = 'body', array $keys = [self::KEY], int $now = 1000): string
    {
        try {
            Signer::verify($header, $body, $keys, now: $now);
        } catch (InvalidSignature $e) {
            return $e->reason;
        }

        return 'accepted';
    }

    private static function sign(string $time, string $body = 'body', string $key = self::KEY): string
    {
        return hash_hmac('sha256', $time.'.'.$body, $key);
    }

    public function test_header_with_only_whitespace_is_missing(): void
    {
        $this->assertSame('missing', self::reason('   '));
        $this->assertSame('missing', self::reason("\t"));
    }

    public function test_tolerance_boundary_is_exactly_300_seconds(): void
    {
        $header = Signer::header('body', self::KEY, 1000);

        $this->assertSame('accepted', self::reason($header, now: 1300));
        $this->assertSame('accepted', self::reason($header, now: 700));
        $this->assertSame('expired', self::reason($header, now: 1301));
        $this->assertSame('expired', self::reason($header, now: 699));
    }

    public function test_custom_tolerance_is_honoured_and_boundary_is_inclusive(): void
    {
        $header = Signer::header('body', self::KEY, 1000);

        Signer::verify($header, 'body', [self::KEY], 10, 1010);
        $this->addToAssertionCount(1);
        $this->expectException(InvalidSignature::class);
        Signer::verify($header, 'body', [self::KEY], 10, 1011);
    }

    public function test_weak_key_in_list_refuses_even_with_a_good_signature(): void
    {
        $short = str_repeat('k', Signer::MIN_KEY_LENGTH - 1);
        $header = Signer::header('body', self::KEY, 1000);

        $this->assertSame('weak_key', self::reason($header, keys: [$short]));
        $this->assertSame('weak_key', self::reason($header, keys: [self::KEY, $short]));
        $this->assertSame('accepted', self::reason($header, keys: [str_repeat('k', Signer::MIN_KEY_LENGTH), self::KEY]));
    }

    public function test_parts_are_trimmed_and_split_at_the_first_equals_sign(): void
    {
        $sig = self::sign('1000');

        $this->assertSame('accepted', self::reason('t=1000, v1='.$sig));
        $this->assertSame('accepted', self::reason(' t=1000 ,  v1='.$sig.' '));
        $this->assertSame('accepted', self::reason('t=1000,v1='.$sig.',v2=a=b=c'));
        $this->assertSame('malformed', self::reason('t=1000,v1'), 'Teil ohne Gleichheitszeichen hat keinen Wert');
        $this->assertSame('malformed', self::reason('t,v1='.$sig), 'Teil ohne Gleichheitszeichen hat keinen Wert');
        $this->assertSame('malformed', self::reason('t=1000=1,v1='.$sig), 'nur beim ersten Gleichheitszeichen trennen');
    }

    public function test_time_must_be_all_digits_with_at_most_twelve(): void
    {
        $sig = self::sign('1000');

        $this->assertSame('malformed', self::reason('t=1000x,v1='.$sig));
        $this->assertSame('malformed', self::reason('t=x1000,v1='.$sig));
        $this->assertSame('malformed', self::reason('t=-1000,v1='.$sig));
        $this->assertSame('malformed', self::reason('t=,v1='.$sig));

        $twelve = '123456789012';
        $this->assertSame('accepted', self::reason('t='.$twelve.',v1='.self::sign($twelve), now: (int) $twelve));
        $thirteen = '1234567890123';
        $this->assertSame('malformed', self::reason('t='.$thirteen.',v1='.self::sign($thirteen), now: (int) $thirteen));
    }

    public function test_signature_must_be_exactly_64_lowercase_hex_characters(): void
    {
        $sig = self::sign('1000');

        $this->assertSame('malformed', self::reason('t=1000,v1='.strtoupper($sig)));
        $this->assertSame('malformed', self::reason('t=1000,v1='.substr($sig, 1)));
        $this->assertSame('malformed', self::reason('t=1000,v1=x'.$sig));
        $this->assertSame('malformed', self::reason('t=1000,v1='.$sig.'0'));
        $this->assertSame('malformed', self::reason('x=1000,v1='.$sig), 'Name t fehlt');
        $this->assertSame('malformed', self::reason('t=1000,x1='.$sig), 'Name v1 fehlt');
    }

    public function test_time_is_used_as_integer_in_the_signed_text(): void
    {
        // führende Nullen: «0001000» ist 1000; signiert wird mit der Ganzzahl
        $this->assertSame('accepted', self::reason('t=0001000,v1='.self::sign('1000')));
        $this->assertSame('mismatch', self::reason('t=0001000,v1='.self::sign('0001000')));
    }

    public function test_any_matching_signature_of_any_key_is_enough(): void
    {
        $other = 'anderer-schluessel-0123456789abcdef01';
        $wrong = str_repeat('a', 64);
        $header = 't=1000,v1='.$wrong.',v1='.self::sign('1000', 'body', $other);

        $this->assertSame('accepted', self::reason($header, keys: [self::KEY, $other]));
        $this->assertSame('mismatch', self::reason($header, keys: [self::KEY]));
    }

    public function test_too_short_key_message_names_the_minimum_length(): void
    {
        try {
            Signer::header('x', 'kurz');
            $this->fail('nicht abgewiesen');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Signaturschlüssel zu kurz (mindestens 32 Zeichen).', $e->getMessage());
        }
    }

    public function test_key_of_exactly_minimum_length_signs(): void
    {
        $key = str_repeat('k', 32);

        $this->assertSame('t=5,v1='.hash_hmac('sha256', '5.x', $key), Signer::header('x', $key, 5));
        $this->assertSame('t=5,v1='.hash_hmac('sha256', '5.x', $key).',v1='.hash_hmac('sha256', '5.x', self::KEY), Signer::header('x', [$key, self::KEY], 5));
    }

    public function test_exception_messages_carry_the_reason(): void
    {
        $e = new InvalidSignature('expired');
        $this->assertSame('Signatur ungültig (expired).', $e->getMessage());
        $this->assertSame('expired', $e->reason);

        $failed = new IdentReconciliationFailed('busy', 'Es läuft schon ein Lauf.');
        $this->assertSame('Es läuft schon ein Lauf.', $failed->getMessage());
        $this->assertSame('busy', $failed->reason);
    }
}
