<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessOrigin;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\ClaimEntry;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Module;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;

/**
 * Lokaler Claim aus Zuweisungen und seine Wirkung in der Zugriffsprüfung (docs/KONZEPT-ROLLEN.md «Mit und ohne
 * Ident», R44; Etappe 2b, #156). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class LocalClaimTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        Assignments::request(self::assignment(['subject' => 'konto-2', 'functionRole' => 'org_admin', 'scopes' => ['organization' => self::ORG]]), 'konto-1');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(string $label, array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => $label,
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false, 'actors' => ['person', 'guest']]),
                'pupils.merge' => self::ability('Lernende zusammenführen', ['inheritable' => false, 'protection' => 'privileged', 'step_up' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => ['pupils.contact'], 'editor' => ['pupils.merge']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher'], 'pedagogy.principal' => ['editor']],
        ];
    }

    /** @param  array<string, mixed>  $override */
    private static function assignment(array $override = []): Assignment
    {
        $values = [...[
            'actor' => 'person', 'subject' => 'konto-17', 'organizationId' => self::ORG, 'functionRole' => 'pedagogy.class_teacher',
            'moduleRoles' => [], 'scopes' => ['class' => 'class-3a'], 'validFrom' => new DateTimeImmutable('2026-08-17T00:00:00Z'),
            'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z'), 'basis' => null, 'substituteFor' => null, 'delegatedFrom' => null,
        ], ...$override];

        return new Assignment(...$values);
    }

    /** MX22, #485: Lokal zählt der Beginn, bei rückdatierten Zuweisungen erst die Vergabe; der Claim nennt höchstens 30 Tage zurück. */
    public function test_waiting_period_of_local_assignments(): void
    {
        $start = CarbonImmutable::now('UTC');
        $id = Assignments::request(self::assignment(['validFrom' => $start->subDays(60)->toDateTimeImmutable()]), 'konto-1');
        $held = fn (): bool => LocalClaim::forAccount(self::ORG, 'konto-17')->entries[0]->heldFor(7, CarbonImmutable::now());

        $this->assertFalse($held());
        CarbonImmutable::setTestNow($start->addDays(9));
        $this->assertTrue($held());
        CarbonImmutable::setTestNow($start->addDays(90));
        $this->assertSame($start->addDays(60)->format('Y-m-d'), LocalClaim::forAccount(self::ORG, 'konto-17')->entries[0]->validFrom?->format('Y-m-d'));

        // nach dem Entsperren beginnt die Frist neu (MX22)
        Assignments::suspend($id, 'konto-1');
        Assignments::resume($id, 'konto-1');
        $this->assertFalse($held());
        CarbonImmutable::setTestNow($start->addDays(99));
        $this->assertTrue($held());
    }

    /** @param  array<string, string>  $scopes  Bereiche des Objekts, je Typ eine ID */
    private static function allowed(RoleClaim $claim, string $ability, array $scopes): bool
    {
        return AccessCheck::decide($claim, new AccessRequest($ability, self::ORG, array_map(fn (string $id): array => [$id], $scopes)))->allowed;
    }

    /** R44: Der lokale Claim hat dieselbe Form wie der von Ident: eine Organisation, das eigene Modul, höchstens 5 Minuten. */
    public function test_claim_has_the_shape_of_idents(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $claim = LocalClaim::forAccount(self::ORG, 'konto-17');

        $this->assertSame('konto-17', $claim->subject);
        $this->assertSame(self::ORG, $claim->organizationId);
        $this->assertSame(RoleClaim::PERSON, $claim->actor);
        $this->assertSame(LocalClaim::VERSION, $claim->version);
        $this->assertSame(CarbonImmutable::now()->getTimestamp() + RoleClaim::MAX_LIFETIME, $claim->expiresAt->getTimestamp());
        $this->assertSame(['class_teacher', 'reader'], array_map(fn (ClaimEntry $entry): string => $entry->role, $claim->entries));
        $this->assertSame([false, true], array_map(fn (ClaimEntry $entry): bool => $entry->inherited, $claim->entries));
        $this->assertSame([$id, $id], array_map(fn (ClaimEntry $entry): string => $entry->assignment, $claim->entries));
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-18')->entries);
        $this->assertSame([], LocalClaim::forAccount(self::OTHER, 'konto-17')->entries);   // R22
    }

    /** Etappe 2b: Ein Modul ohne Ident weist eine Funktionsrolle zu und prüft Rechte daraus, im Geltungsbereich (R17, R27). */
    public function test_rights_follow_from_local_assignment(): void
    {
        Assignments::request(self::assignment(), 'konto-1');
        $claim = LocalClaim::forAccount(self::ORG, 'konto-17');

        $this->assertTrue(self::allowed($claim, 'pupils.read', ['class' => 'class-3a']));      // geerbt, vererbbar
        $this->assertTrue(self::allowed($claim, 'pupils.contact', ['class' => 'class-3a']));   // direkt
        $this->assertFalse(self::allowed($claim, 'pupils.read', ['class' => 'class-3b']));
        $this->assertFalse(self::allowed($claim, 'pupils.merge', ['class' => 'class-3a']));
        $this->assertFalse(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-18'), 'pupils.read', ['class' => 'class-3a']));
        // R6: Wer Rollen vergibt, erhält dadurch keine Fachrechte
        $this->assertFalse(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-1'), 'pupils.read', ['class' => 'class-3a']));
    }

    /** E67: Ohne Freigabe steht eine Zuweisung nie im Claim; mit der Genehmigung sofort. */
    public function test_unapproved_assignment_is_never_in_the_claim(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1', sensitive: true);
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);

        Assignments::approve($id, 'konto-2');
        $this->assertTrue(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-17'), 'pupils.read', ['class' => 'class-3a']));
    }

    /** R37, R18: Sperre und Entzug wirken sofort, auch gegen einen schon ausgestellten Claim. */
    public function test_suspension_takes_effect_immediately(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');
        Assignments::suspend($id, 'konto-1');

        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);
        $this->assertFalse(self::allowed($issued, 'pupils.read', ['class' => 'class-3a']));

        Assignments::resume($id, 'konto-2');
        $this->assertTrue(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-17'), 'pupils.read', ['class' => 'class-3a']));
    }

    /** R9: Eine befristete Zuweisung endet exakt zum Ablaufzeitpunkt, auch in einem schon ausgestellten Claim. */
    public function test_expiry_is_exact(): void
    {
        Assignments::request(self::assignment(['validUntil' => new DateTimeImmutable('2026-12-18T08:02:00Z')]), 'konto-1');
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');
        $this->assertTrue(self::allowed($issued, 'pupils.read', ['class' => 'class-3a']));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:02:00Z'));
        $this->assertFalse(self::allowed($issued, 'pupils.read', ['class' => 'class-3a']));
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);
    }

    /** R7: Step-up gilt nur mit einem frischen zweiten Faktor, den die lokale Anmeldung meldet. */
    public function test_step_up_needs_fresh_second_factor(): void
    {
        Assignments::request(self::assignment(['functionRole' => 'pedagogy.principal', 'scopes' => ['organization' => self::ORG], 'validUntil' => null]), 'konto-1');
        $now = CarbonImmutable::now()->getTimestamp();

        $this->assertFalse(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-17'), 'pupils.merge', ['class' => 'class-3a']));
        $this->assertFalse(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-17', $now - RoleClaim::STEP_UP_MAX_AGE - 1), 'pupils.merge', ['class' => 'class-3a']));
        $this->assertTrue(self::allowed(LocalClaim::forAccount(self::ORG, 'konto-17', $now - 60), 'pupils.merge', ['class' => 'class-3a']));
    }

    /** E44, E56: Der Claim einer Gastsitzung trägt die Art «Gast» und die Sitzung; nur für Gäste zugelassene Rechte gelten. */
    public function test_guest_claim(): void
    {
        $claim = LocalClaim::forGuest(self::ORG, 'gs-4711', '0193a1b2-0000-7000-8000-0000000000c1', 'pedagogy.class_teacher', ['class' => 'class-3a'], new DateTimeImmutable('2026-12-18T09:00:00Z'));

        $this->assertSame(RoleClaim::GUEST, $claim->actor);
        $this->assertSame('gs-4711', $claim->sessionId);
        $this->assertTrue(self::allowed($claim, 'pupils.contact', ['class' => 'class-3a']));
        $this->assertFalse(self::allowed($claim, 'pupils.read', ['class' => 'class-3a']));      // nicht für Gäste
        $this->assertFalse(self::allowed($claim, 'pupils.contact', ['class' => 'class-3b']));

        $empty = LocalClaim::forGuest(self::ORG, 'gs-4712', '0193a1b2-0000-7000-8000-0000000000c2', null, ['class' => 'class-3a'], new DateTimeImmutable('2026-12-18T09:00:00Z'));
        $this->assertSame([], $empty->entries);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T09:00:00Z'));
        $this->assertFalse(self::allowed($claim, 'pupils.contact', ['class' => 'class-3a']));   // Sitzung abgelaufen
    }

    /** E53, R27, R44: Die lokale Herkunft hat die Struktur von Ident: Rolle, Geltungsbereiche, Gültigkeit und Modulrollen mit Quellrolle. */
    public function test_local_origin_has_the_structure_of_idents(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $claim = LocalClaim::forAccount(self::ORG, 'konto-17');

        $origin = AccessOrigin::of($claim, $id);

        $this->assertNotNull($origin);
        $this->assertSame('pedagogy.class_teacher', $origin['function_role']);
        $this->assertSame(['type' => 'person', 'subject' => 'konto-17'], $origin['actor']);
        $this->assertSame(['class' => 'class-3a'], $origin['scopes']);
        $this->assertSame('2027-08-01T00:00:00Z', $origin['valid_until']);
        $this->assertSame('active', $origin['state']);
        $this->assertSame(LocalClaim::VERSION, $origin['configuration_version']);
        $this->assertSame([
            ['role' => 'class_teacher', 'inherited' => false, 'source_role' => 'pedagogy.class_teacher'],
            ['role' => 'reader', 'inherited' => true, 'source_role' => 'pedagogy.teacher'],
        ], $origin['entries']);
        $this->assertArrayNotHasKey('approval', $origin);
        $this->assertSame(['class' => 'class-3a'], AccessOrigin::scopes($claim, $id));
    }

    /** R19, R22, R34: Herkunft gibt es nur für Zuweisungen des eigenen Claims und der eigenen Organisation. */
    public function test_local_origin_only_for_own_assignments(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $other = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1');
        $claim = LocalClaim::forAccount(self::ORG, 'konto-17');

        $this->assertNull(AccessOrigin::of($claim, $other));
        $this->assertNull(AccessOrigin::scopes($claim, $other));
        $this->assertNull(AccessOrigin::of($claim, '0193a1b2-0000-7000-8000-0000000000ff'));
        $this->assertNull(LocalClaim::origin(self::OTHER, $id));
        $this->assertNull(LocalClaim::origin(self::ORG, 'keine-uuid'));
    }

    /** R37, E66: Eine Sperre geht vor; die Herkunft nennt den Zustand, gibt aber nichts mehr frei. */
    public function test_local_origin_stops_with_a_lock(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');
        Assignments::suspend($id, 'konto-1');

        $this->assertNull(AccessOrigin::of($issued, $id));
        $this->assertNull(AccessOrigin::scopes($issued, $id));
        $this->assertSame('locked', LocalClaim::origin(self::ORG, $id)['state'] ?? null);

        Assignments::revoke($id, 'konto-1');
        $this->assertSame(['organization_id' => self::ORG, 'module' => Module::key(), 'assignment' => $id, 'state' => 'revoked', 'ended_at' => '2026-12-18T08:00:00Z'], LocalClaim::origin(self::ORG, $id));
        $this->assertNull(AccessOrigin::of($issued, $id));
    }

    /** KONZEPT-IDENT IA16: Von einer beendeten Zuweisung bleiben 30 Tage lang nur Zustand und Ende, danach nichts. */
    public function test_ended_assignment_names_only_its_end(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-08-01T00:00:00Z'));

        $origin = LocalClaim::origin(self::ORG, $id);
        $this->assertSame(['organization_id' => self::ORG, 'module' => Module::key(), 'assignment' => $id, 'state' => 'expired', 'ended_at' => '2027-08-01T00:00:00Z'], $origin);
        $this->assertSame([], Schemas::errors('access-assignment', $origin, 'v2'));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-08-31T00:00:01Z'));
        $this->assertNull(LocalClaim::origin(self::ORG, $id));
    }

    /** E43, R27: Die Herkunft einer genehmigten Zuweisung nennt die Freigabe; ein offener Antrag hat keine Herkunft. */
    public function test_local_origin_names_the_approval(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1', true);
        $this->assertNull(LocalClaim::origin(self::ORG, $id));

        Assignments::approve($id, 'konto-2');

        $origin = LocalClaim::origin(self::ORG, $id);
        $this->assertNotNull($origin);
        $this->assertSame(['reference' => $id, 'approved_at' => '2026-12-18T08:00:00Z'], $origin['approval']);
    }

    /** Mit Ident kommt der Claim aus dem Token: Der lokale Baustein stellt dann nichts aus. */
    public function test_only_in_local_mode(): void
    {
        config(['eduksx.access_state.local' => false]);

        $this->expectException(LogicException::class);
        LocalClaim::forAccount(self::ORG, 'konto-17');
    }
}
