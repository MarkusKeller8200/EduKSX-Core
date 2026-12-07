<?php

namespace EduKSX\Core\Tests\Unit\Mail;

use EduKSX\Core\Mail\Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** HTML-Signatur (#90, #99): bereinigt jede Zeile aus tests/Fixtures/Mail/xss-signaturen.txt. */
final class SignatureTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function attacks(): iterable
    {
        $lines = file(dirname(__DIR__, 2).'/Fixtures/Mail/xss-signaturen.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $number => $line) {
            if (! str_starts_with($line, '#')) {
                yield 'Zeile '.($number + 1) => [$line];
            }
        }
    }

    #[DataProvider('attacks')]
    public function test_sanitized_html_has_no_active_content(string $html): void
    {
        $clean = Signature::sanitize($html);

        $this->assertDoesNotMatchRegularExpression('/<\s*(script|style|iframe|object|embed|img|svg|math|form|input|button|link|meta|base|template|noscript|video|source|details|body)\b/i', $clean);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $clean, 'Ereignis-Attribut');
        $this->assertDoesNotMatchRegularExpression('/\s(style|target|src|action|title)\s*=/i', $clean, 'unerlaubtes Attribut');
        $this->assertDoesNotMatchRegularExpression('/href="(?!https?:\/\/|mailto:)/i', $clean, 'unerlaubtes Link-Schema');
    }

    #[DataProvider('attacks')]
    public function test_text_version_has_no_markup(string $html): void
    {
        $text = Signature::toText(Signature::sanitize($html));

        $this->assertDoesNotMatchRegularExpression('/<\s*[a-z]/i', $text);
    }

    public function test_keeps_allowed_markup_and_unicode(): void
    {
        $clean = Signature::sanitize('<p><b>Grüsse</b> 😀 <a href="mailto:info@schule.example">Mail</a></p>');

        $this->assertSame('<p><b>Grüsse</b> 😀 <a href="mailto:info@schule.example">Mail</a></p>', $clean);
        $this->assertSame('Grüsse 😀 Mail (info@schule.example)', Signature::toText($clean));
    }

    public function test_escaped_markup_stays_text(): void
    {
        $clean = Signature::sanitize('<p>A &amp; B &lt;script&gt;</p>');

        $this->assertSame('<p>A &amp; B &lt;script&gt;</p>', $clean);
        $this->assertSame('A & B <script>', Signature::toText($clean), 'Textfassung ist reiner Text');
    }

    public function test_empty_signature_stays_empty(): void
    {
        $this->assertSame('', Signature::sanitize("  \n "));
        $this->assertSame('', Signature::toText(''));
    }
}
