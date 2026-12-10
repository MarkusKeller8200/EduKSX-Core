<?php

namespace EduKSX\Core\Tests\Unit\Problem;

use EduKSX\Core\Problem\ProblemException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Fehler mit stabilem Code (API-Standard A6), eigener Bereich ohne Abhängigkeiten (#124). */
final class ProblemExceptionTest extends TestCase
{
    public function test_modul_eigener_fehler(): void
    {
        $e = new ProblemException(409, 'term_merged', 'Begriff wurde zusammengeführt.', ['Retry-After' => '5'], errors: ['name' => ['vergeben']]);

        $this->assertSame(409, $e->status);
        $this->assertSame('term_merged', $e->problemCode);
        $this->assertSame('Begriff wurde zusammengeführt.', $e->getMessage());
        $this->assertSame(['Retry-After' => '5'], $e->headers);
        $this->assertSame(['name' => ['vergeben']], $e->errors);
        $this->assertFalse($e->common);
    }

    public function test_gemeinsamer_fehler_der_plattform(): void
    {
        $e = ProblemException::common(422, 'invalid_cursor', 'Der Cursor ist ungültig.');

        $this->assertTrue($e->common);
        $this->assertSame(422, $e->status);
        $this->assertSame('invalid_cursor', $e->problemCode);
    }

    public function test_code_muss_snake_case_und_englisch_sein(): void
    {
        foreach (['Ungültig', 'x', 'Term_merged', '9lives', 'term-merged'] as $code) {
            try {
                new ProblemException(400, $code);
                $this->fail("Code «{$code}» hätte abgelehnt werden müssen.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
