<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use PHPUnit\Framework\TestCase;

/**
 * Claim `eduksx_platform` (docs/KONZEPT-ROLLEN.md «Plattformkontext», E61; #148). Jeder Test nennt die Regel, die er
 * belegt (R35).
 */
final class PlatformClaimTest extends TestCase
{
    /** Ausstellung der Beispiele: iat 1797500000, exp 1797500300. */
    private const ISSUED = 1797500000;

    /** @return array<string, mixed> */
    private static function example(string $name = 'plattformrolle'): array
    {
        return json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/valid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function at(int $offset = 10): DateTimeImmutable
    {
        return new DateTimeImmutable('@'.(self::ISSUED + $offset));
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return list<string>
     */
    private function reasons(array $claims, string $module = 'registry', string $audience = 'registry', int $offset = 10): array
    {
        try {
            PlatformClaim::read($claims, $module, $audience, self::at($offset));
        } catch (InvalidRoleClaim $e) {
            return $e->reasons;
        }
        $this->fail('Der Claim hätte abgewiesen werden müssen.');
    }

    /** R45, E61: Die Rollen der Plattform stehen im eigenen Claim, ohne Organisation und Geltungsbereiche. */
    public function test_reads_platform_entries(): void
    {
        $claim = PlatformClaim::read(self::example(), 'registry', 'registry', self::at());

        $this->assertSame('312845729384756201', $claim->subject);
        $this->assertSame('7', $claim->version);
        $this->assertSame(RoleClaim::PERSON, $claim->actor);
        $this->assertCount(1, $claim->entries);
        $this->assertSame('editor', $claim->entries[0]->role);
        $this->assertSame('p-4', $claim->entries[0]->assignment);
        $this->assertSame('2027-06-30T22:00:00+00:00', $claim->entries[0]->validUntil->format('c'));
    }

    /** MX22, #485: Die Wartefrist zählt nur über die Zuweisung, auf der der Entscheid beruht. */
    public function test_waiting_period_follows_the_deciding_assignment(): void
    {
        $claims = self::example();
        $entry = $claims['eduksx_platform']['modules']['registry'][0];
        $claims['eduksx_platform']['modules']['registry'] = [['valid_from' => self::at()->modify('-20 days')->format('Y-m-d')] + $entry,
            ['assignment' => 'p-5', 'valid_from' => self::at()->format('Y-m-d')] + $entry];
        $claim = PlatformClaim::read($claims, 'registry', 'registry', self::at());
        $decision = fn (bool $allowed, string ...$ids): AccessDecision => new AccessDecision($allowed, AccessDecision::ALLOWED, 'x.approve', array_values(array_map(
            fn (string $id): array => ['assignment' => $id, 'role' => 'editor', 'source_role' => '', 'inherited' => false, 'delegated' => false, 'scopes' => []], $ids)));

        $this->assertTrue($claim->heldFor($decision(true, 'p-4'), 7, self::at()));
        $this->assertTrue($claim->heldFor($decision(true, 'p-5', 'p-4'), 7, self::at()));
        $this->assertFalse($claim->heldFor($decision(true, 'p-5'), 7, self::at()));
        $this->assertFalse($claim->heldFor($decision(false, 'p-4'), 7, self::at()));
        $this->assertStringNotContainsString('valid_from', (string) json_encode($decision(true, 'p-4')->explain()));
    }

    /** DT6: Das Servicekonto eines Moduls behält seine lokale Plattformrolle; ein Dienst von Ident trägt nie Rollen (DT1). */
    public function test_only_a_local_service_keeps_platform_roles(): void
    {
        $claims = self::example();
        unset($claims['eduksx_roles'], $claims['eduksx_orgs'], $claims['amr'], $claims['auth_time']);
        $claims['eduksx_platform']['actor'] = 'service';
        $this->assertNotSame([], $this->reasons($claims));

        $local = PlatformClaim::read(['iss' => LocalClaim::ISSUER] + $claims, 'registry', 'registry', self::at());
        $this->assertSame(RoleClaim::SERVICE, $local->actor);
        $this->assertCount(1, $local->entries);
    }

    /** R45, E61: Der Claim der Organisation im selben Token bleibt getrennt und trägt keine Plattformrollen. */
    public function test_organization_claim_stays_separate(): void
    {
        $claims = self::example();
        $roles = RoleClaim::read($claims, 'registry', $claims['eduksx_roles']['organization_id'], 'registry', self::at());

        $this->assertSame([], $roles->entries);
        $this->assertSame('42', $roles->version);
    }

    /** R34, E61: Ein Token ohne `eduksx_platform` gibt im Plattformkontext nichts frei. */
    public function test_token_without_platform_claim_is_rejected(): void
    {
        $reasons = $this->reasons(self::example('zwei-zuweisungen'));

        $this->assertCount(1, $reasons);
        $this->assertStringContainsString('eduksx_platform', $reasons[0]);
    }

    /** E63, R45: Ein Token nur mit Plattformrollen ist gültig, braucht keine Organisation und gibt in keiner etwas frei. */
    public function test_token_with_platform_roles_only(): void
    {
        $claims = self::example('nur-plattformrolle');
        $this->assertFalse(isset($claims['eduksx_roles']) || isset($claims['eduksx_orgs']));

        $claim = PlatformClaim::read($claims, 'registry', 'registry', self::at());
        $this->assertSame('p-4', $claim->entries[0]->assignment);

        try {
            RoleClaim::read($claims, 'registry', '0193a1b2-0000-7000-8000-00000000a001', 'registry', self::at());
            $this->fail('Ohne eduksx_roles gibt es keinen Claim der Organisation.');
        } catch (InvalidRoleClaim $e) {
            $this->assertStringContainsString('E63', $e->reasons[0]);
        }
    }

    /** E63, E64, F10: Das Schema weist Tokens ohne beide Claims, mit Gast oder mit verschiedenem Akteur ab. */
    public function test_schema_rejects_invalid_combinations(): void
    {
        foreach (['weder-rollen-noch-plattform', 'rollen-ohne-organisationen', 'plattformrolle-gast', 'akteur-verschieden'] as $name) {
            $claims = json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/invalid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Form nach spec/v2/oidc-claims', $this->reasons($claims)[0], $name);
        }
    }

    /** E22: Nur Einträge des eigenen Moduls. */
    public function test_entries_of_another_module_are_rejected(): void
    {
        $this->assertStringContainsString('anderen Moduls', implode(' ', $this->reasons(self::example(), module: 'glossary', audience: 'registry')));
    }

    /** R18: Empfänger, Ablauf und Laufzeit des Tokens gelten wie beim Claim der Organisation. */
    public function test_token_checks_apply(): void
    {
        $this->assertStringContainsString('aud', implode(' ', $this->reasons(self::example(), audience: 'glossary')));
        $this->assertStringContainsString('abgelaufen', implode(' ', $this->reasons(self::example(), offset: 300)));
        $claims = self::example();
        $claims['exp'] = self::ISSUED + 301;
        $this->assertStringContainsString('5 Minuten', implode(' ', $this->reasons($claims)));
    }

    /** E41, E61: Plattformrollen sind immer befristet und kennen keine Geltungsbereiche (Form nach Schema). */
    public function test_schema_rejects_scopes_and_missing_expiry(): void
    {
        foreach (['plattformrolle-mit-geltungsbereich', 'plattformrolle-unbefristet'] as $name) {
            $claims = json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/oidc-claims/invalid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('Form nach spec/v2/oidc-claims', $this->reasons($claims)[0], $name);
        }
    }

    /** R18: Abgelaufene Zuweisungen und Einträge nach Ablauf des Tokens zählen nicht. */
    public function test_expired_entries_do_not_count(): void
    {
        $claims = self::example();
        $claims['eduksx_platform']['modules']['registry'][0]['valid_until'] = gmdate('Y-m-d\TH:i:s\Z', self::ISSUED + 60);
        $claim = PlatformClaim::read($claims, 'registry', 'registry', self::at());

        $this->assertCount(1, $claim->entriesAt(self::at(59)));
        $this->assertSame([], $claim->entriesAt(self::at(60)));
        $this->assertSame([], PlatformClaim::read(self::example(), 'registry', 'registry', self::at())->entriesAt(self::at(300)));
    }

    /** E64: Ein Gast erhält im Plattformkontext keine Rechte; der Claim wird abgewiesen (schon nach Schema). */
    public function test_guest_is_rejected(): void
    {
        $claims = self::example();
        $claims['eduksx_platform']['actor'] = 'guest';
        $claims['eduksx_roles']['actor'] = 'guest';
        $claims['sid'] = 'gast-sitzung-1';

        $this->assertNotSame([], $this->reasons($claims));
    }

    /** R7: Step-up kommt aus dem Token (zweiter Faktor, höchstens 15 Minuten alt). */
    public function test_step_up_comes_from_token(): void
    {
        $claims = self::example() + ['amr' => ['mfa'], 'auth_time' => self::ISSUED - 100];

        $this->assertTrue(PlatformClaim::read($claims, 'registry', 'registry', self::at())->hasFreshSecondFactor(self::at()));
        $this->assertFalse(PlatformClaim::read(self::example(), 'registry', 'registry', self::at())->hasFreshSecondFactor(self::at()));
        $claims['auth_time'] = self::ISSUED - 1000;
        $this->assertFalse(PlatformClaim::read($claims, 'registry', 'registry', self::at())->hasFreshSecondFactor(self::at()));
    }

    /** E41: Eine Plattformrolle, die länger als 12 Monate gälte, wird abgewiesen. */
    public function test_validity_of_more_than_twelve_months_is_rejected(): void
    {
        $claims = self::example();
        $claims['eduksx_platform']['modules']['registry'][0]['valid_until'] = '2028-01-31T22:00:00Z';

        $this->assertStringContainsString('12 Monate', implode(' ', $this->reasons($claims)));
    }

    /** E60, F10: Ein Token nennt in beiden Claims dieselbe Art des Akteurs; sonst gilt keiner der beiden. */
    public function test_actor_must_be_the_same_in_both_claims(): void
    {
        $claims = self::example();
        $claims['eduksx_platform']['actor'] = 'service';

        $this->assertNotSame([], $this->reasons($claims));   // schon das Schema weist es ab; der Core prüft es zusätzlich
        try {
            RoleClaim::read($claims, 'registry', $claims['eduksx_roles']['organization_id'], 'registry', self::at());
            $this->fail('Der Claim der Organisation hätte abgewiesen werden müssen.');
        } catch (InvalidRoleClaim $e) {
            $this->assertNotSame([], $e->reasons);
            $this->assertSame('Claim abgewiesen.', $e->getMessage());
        }
    }

    /** F9, R22: Die Null-UUID, unter der der Stand der Plattform liegt, gilt nie als Organisation eines Claims. */
    public function test_nil_uuid_is_no_organization(): void
    {
        $claims = self::example();
        $claims['eduksx_roles']['organization_id'] = '00000000-0000-0000-0000-000000000000';
        try {
            RoleClaim::read($claims, 'registry', '00000000-0000-0000-0000-000000000000', 'registry', self::at());
            $this->fail('Die Null-UUID hätte abgewiesen werden müssen.');
        } catch (InvalidRoleClaim $e) {
            $this->assertNotSame([], $e->reasons);
        }
    }
}
