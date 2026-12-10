<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Context;

/** Organisation der Anfrage als gemeinsamer Grundbaustein für Debug und Notfallzugriff (#125). */
final class OrganizationContextTest extends TestCase
{
    public function test_setzen_lesen_und_entfernen(): void
    {
        $this->assertNull(OrganizationContext::current());

        OrganizationContext::set('0193a1b2-0000-7000-8000-0000000000aa');
        $this->assertSame('0193a1b2-0000-7000-8000-0000000000aa', OrganizationContext::current());
        $this->assertSame('0193a1b2-0000-7000-8000-0000000000aa', Context::get(OrganizationContext::KEY));

        OrganizationContext::set(null);
        $this->assertNull(OrganizationContext::current());
        $this->assertFalse(Context::has(OrganizationContext::KEY));

        OrganizationContext::set('');
        $this->assertNull(OrganizationContext::current());
    }

    public function test_leerer_oder_fremder_wert_gilt_als_keine_organisation(): void
    {
        Context::add(OrganizationContext::KEY, 42);
        $this->assertNull(OrganizationContext::current());
    }
}
