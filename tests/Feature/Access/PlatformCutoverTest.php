<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformCutover;
use EduKSX\Core\Access\PlatformCutoverMail;
use EduKSX\Core\Access\PlatformRoleRested;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServicePlatformRoleEnding;
use EduKSX\Core\Service\ServicePlatformRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Wirkung des Anschlusses an Ident auf lokale Plattformrollen (EduKSX-Architektur KONZEPT-ROLLEN §8p PE4 bis PE8; F139; #563). */
final class PlatformCutoverTest extends BesideIdentTestCase
{
    private const SERVICE = '0193a1b2-0000-7000-8000-00000000b001';

    private const CONTACT = 'betrieb@schule.example';

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/service-accounts');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['eduksx.commands.contact' => self::CONTACT, 'mail.default' => 'smtp']);
        IdentTransitions::connect();   // Beginn 23.12.2026, Stichtag spätestens 22.01.2027
    }

    /** PE4, PE8: Mit dem Wechsel ruhen Betriebsrollen; Person und Betrieb erfahren es, fachliche Rollen Externer bleiben. */
    public function test_roles_rest_with_the_switch(): void
    {
        $operator = self::platformRole(self::ADMIN, 'platform_admin');
        $moderation = self::platformRole(self::PERSON, 'moderation');
        DormantAssignments::run();
        $this->assertSame(0, self::resting());

        Event::fake([PlatformRoleRested::class]);
        self::mode('mixed');
        DormantAssignments::run();
        DormantAssignments::run();
        $this->assertSame('platform', self::row($operator)->dormant_reason);
        $this->assertNull(self::row($moderation)->dormant_at);
        Event::assertDispatchedTimes(PlatformRoleRested::class, 1);
        Event::assertDispatched(fn (PlatformRoleRested $event): bool => [$event->assignmentId, $event->actor, $event->subject, $event->role, $event->at] === [$operator, 'person', self::ADMIN, 'platform_admin', '2026-12-23T08:00:00Z']);
        Mail::assertQueued(PlatformCutoverMail::class, 1);
        Mail::assertQueued(PlatformCutoverMail::class, function (PlatformCutoverMail $mail): bool {
            $text = $mail->render();

            return $mail->hasTo(self::CONTACT) && $mail->kind === 'rested' && $mail->count === 1 && str_contains($text, 'Neu ruhende Rollen: 1')
                && ! str_contains($text, self::ADMIN) && ! str_contains($text, 'platform_admin');
        });
    }

    /** PE4: Ohne Wechsel ruhen sie am 30. Tag; das Ausschalten von Ident weckt nichts (PE7). */
    public function test_last_day_and_way_back(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        self::at('2027-01-22T07:59:59Z');
        DormantAssignments::run();
        $this->assertFalse(PlatformCutover::reached());
        $this->assertSame(0, self::resting());
        self::at('2027-01-22T08:00:00Z');
        $this->assertTrue(PlatformCutover::reached());
        DormantAssignments::run();
        $this->assertSame(1, self::resting());

        config(['eduksx.access_state.ident_url' => null]);
        $this->assertFalse(PlatformCutover::reached());
        DormantAssignments::run();
        $this->assertSame([], PlatformAssignments::effective(self::ADMIN));
        $this->assertFalse(PlatformCutover::remind());
    }

    /** PE4: Ab dem 20. Tag täglich eine Meldung, höchstens eine am Tag, bis zum Stichtag. */
    public function test_daily_warning_from_day_twenty(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        self::platformRole(self::PERSON, 'moderation');
        self::at('2027-01-12T07:59:59Z');
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        Mail::assertNothingQueued();
        self::at('2027-01-12T08:00:00Z');
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        Mail::assertQueued(PlatformCutoverMail::class, 1);
        self::at('2027-01-13T08:00:00Z');
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        Mail::assertQueued(PlatformCutoverMail::class, 2);
        Mail::assertQueued(PlatformCutoverMail::class, fn (PlatformCutoverMail $mail): bool => $mail->kind === 'due' && $mail->count === 1
            && str_contains($mail->render(), 'bis 22.01.2027, 09:00 Uhr'));
        self::mode('mixed');
        self::at('2027-01-14T08:00:00Z');
        $this->assertFalse(PlatformCutover::remind());
    }

    /** #672: Gibt der Versandweg nichts hinaus, gilt die Meldung als nicht gesendet; der nächste Lauf am selben Tag versucht es nochmals. */
    public function test_warning_without_mail_delivery_is_tried_again(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        self::at('2027-01-12T08:00:00Z');
        config(['mail.default' => 'log']);
        Log::spy();
        $this->assertFalse(PlatformCutover::remind());
        Log::shouldHaveReceived('warning')->with('eduksx.platform_cutover.notice_missing', ['kind' => 'due', 'count' => 1])->once();   // @phpstan-ignore staticMethod.notFound
        config(['mail.default' => 'smtp']);
        $this->assertTrue(PlatformCutover::remind());
        $this->assertFalse(PlatformCutover::remind());
    }

    /** PE5: Offene Anträge und Vorschläge verfallen mit dem Grund, auch schon ruhende; jene für Rollen nach PE6 bleiben offen. */
    public function test_open_requests_expire(): void
    {
        $open = self::platformRole(self::ADMIN, 'user_admin');
        $linked = self::platformRole(self::ADMIN2, 'user_admin');
        $stays = self::platformRole(self::PERSON, 'moderation');
        DB::table(PlatformAssignments::TABLE)->update(['state' => 'requested', 'decided_by_id' => null, 'decided_at' => null, 'reviewed_at' => null]);
        IdentityLinks::link(self::identity(), self::ADMIN2);
        $this->assertNotNull(self::row($linked)->dormant_at);
        $gone = self::proposal(self::ADMIN, 'platform_admin');
        $kept = self::proposal(self::PERSON, 'moderation');
        $school = self::proposal(self::PERSON, 'pedagogy.teacher', self::ORG);
        DormantAssignments::run();
        $this->assertSame('requested', self::row($open)->state);

        self::mode('mixed');
        DormantAssignments::run();
        $this->assertSame(['rejected', 'system'], [self::row($open)->state, self::row($open)->decided_by_id]);
        $this->assertSame('rejected', self::row($linked)->state);
        $this->assertSame('requested', self::row($stays)->state);
        $this->assertSame(['expired', 'open', 'open'], array_map(fn (string $id): string => (string) DB::table(RoleProposals::TABLE)->where('id', $id)->value('state'), [$gone, $kept, $school]));
        $this->assertNull(DB::table(RoleProposals::TABLE)->where('id', $gone)->value('previous_role'));
        $this->assertSame(2, DB::table(SecurityLog::table())->where('action', 'access.platform.rejected')->where('details', 'like', '%"reason":"ident"%')->count());
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'access.proposal.expired')->where('details', 'like', '%"reason":"ident"%')->count());
        Mail::assertNothingQueued();   // Anträge wirken nicht: keine Rolle ruht
    }

    /** PE6: Das Servicekonto bleibt, seine Plattformrolle ruht am Stichtag, und die bisherigen Tokens enden nach der Ankündigung. */
    public function test_service_accounts(): void
    {
        $role = self::serviceRole();
        $token = self::token('alt');
        Event::fake([ServicePlatformRoleEnding::class, PlatformRoleRested::class]);
        $this->assertSame(1, ServicePlatformRoles::unannounced());
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        Event::assertDispatchedTimes(ServicePlatformRoleEnding::class, 1);
        Event::assertDispatched(fn (ServicePlatformRoleEnding $event): bool => [$event->serviceAccountId, $event->organizationId, $event->until] === [self::SERVICE, null, '2027-01-22T08:00:00Z']);
        $this->assertSame(1, ServicePlatformRoles::unannounced());
        self::at('2027-01-06T08:00:00Z');
        $this->assertSame(0, ServicePlatformRoles::unannounced());
        $this->assertCount(1, PlatformAssignments::effective(self::SERVICE));

        self::mode('mixed');
        $this->assertSame([], PlatformAssignments::effective(self::SERVICE));   // sofort, auch vor dem Lauf
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame('platform', self::row($role)->dormant_reason);
        $this->assertNotNull(self::revokedAt($token));
        Event::assertDispatched(fn (PlatformRoleRested $event): bool => $event->actor === 'service' && $event->subject === self::SERVICE);
        $this->assertSame(1, DB::table('service_account_audit')->where('action', ServicePlatformRoles::TOKENS_REVOKED)->count());
        $this->assertSame('active', DB::table('service_accounts')->value('status'));

        self::at('2027-01-07T08:00:00Z');
        $new = self::token('neu');
        ServicePlatformRoles::run();
        $this->assertNull(self::revokedAt($new));   // danach ausgestellt: gehört nicht mehr zur Plattformrolle
    }

    /** PE6: Wusste die verantwortliche Person nichts, ruht die Rolle trotzdem; die Tokens enden erst 14 Tage nach der Ankündigung. */
    public function test_late_announcement_keeps_tokens_for_fourteen_days(): void
    {
        self::serviceRole();
        $token = self::token('alt');
        self::mode('federated');
        Event::fake([ServicePlatformRoleEnding::class]);
        DormantAssignments::run();
        $this->assertSame(['announced' => 1, 'revoked' => 0], ServicePlatformRoles::run());
        Event::assertDispatched(fn (ServicePlatformRoleEnding $event): bool => $event->until === '2027-01-06T08:00:00Z');
        self::at('2027-01-06T07:59:59Z');
        $this->assertSame(['announced' => 0, 'revoked' => 0], ServicePlatformRoles::run());
        self::at('2027-01-06T08:00:00Z');
        $this->assertSame(['announced' => 0, 'revoked' => 1], ServicePlatformRoles::run());
        $this->assertNotNull(self::revokedAt($token));
    }

    /** PE1: Zwischen Beginn und Stichtag entsteht keine neue Plattformrolle für ein Servicekonto. */
    public function test_no_new_role_for_a_service_account(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        $this->signedIn(self::ADMIN);
        self::refused(fn () => PlatformAssignments::request('service', self::SERVICE, 'user_admin', CarbonImmutable::now('UTC')->addMonths(3), self::ADMIN, true));
        $this->assertSame(1, DB::table(PlatformAssignments::TABLE)->count());
    }

    /** PE8: Die Karenz beginnt mit dem Ruhen, nicht mit dem Ende, und gilt auch unter der Kennung aus Ident. */
    public function test_separation_counts_from_resting(): void
    {
        self::platformRole(self::ADMIN, 'platform_admin');
        self::mode('mixed');
        DormantAssignments::run();
        IdentityLinks::link(self::identity('sub-9'), self::ADMIN);
        self::at('2027-12-23T07:59:59Z');
        $this->assertTrue(PlatformAudit::operatedRecently(self::ADMIN));
        $this->assertTrue(PlatformAudit::operatedRecently('sub-9'));
        $this->assertNotNull(PlatformAudit::separationProblem(self::ADMIN, PlatformAudit::ROLE));
        self::at('2027-12-23T08:00:01Z');
        DormantAssignments::run();   // endet jetzt, die Karenz beginnt damit nicht neu
        $this->assertSame('revoked', DB::table(PlatformAssignments::TABLE)->value('state'));
        $this->assertFalse(PlatformAudit::operatedRecently(self::ADMIN));
        $this->assertFalse(PlatformAudit::operatedRecently('sub-9'));
    }

    /** PE8, PP5: Wer lokal «Informationssicherheit der Plattform» hatte, handelt mit der Betriebsrolle aus Ident 12 Monate nicht. */
    public function test_separation_applies_to_the_operator_role_from_ident(): void
    {
        self::platformRole(self::ADMIN, PlatformAudit::ROLE);
        IdentityLinks::link(self::identity(), self::ADMIN);
        self::mode('mixed');
        DormantAssignments::run();
        $this->assertSame([], AccessState::allowedPlatform(self::identPlatformClaim('platform_admin')));
        $this->assertCount(1, AccessState::allowedPlatform(self::identPlatformClaim('user_admin')));
        CarbonImmutable::setTestNow('2027-12-24T08:00:00Z');
        self::synced(AccessState::PLATFORM);
        $this->assertFalse(PlatformAudit::auditedRecently('sub-1'));
    }

    /** PE7: Auch mit ausgeschaltetem lokalem Teil ruhen Betriebsrollen; nach dem Austragen von Ident wirkt keine wieder. */
    public function test_roles_rest_without_the_local_part(): void
    {
        config(['eduksx.access_state.local_with_ident' => false]);
        $operator = self::platformRole(self::ADMIN, 'platform_admin');
        $moderation = self::platformRole(self::PERSON, 'moderation');
        self::at('2027-01-22T08:00:00Z');
        DormantAssignments::run();
        $this->assertNotNull(self::row($operator)->dormant_at);
        $this->assertNull(self::row($moderation)->dormant_at);   // wer extern ist, weiss nur der lokale Teil
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertSame([], PlatformAssignments::effective(self::ADMIN));
    }

    /** Ein ungültiges Manifest oder ein fehlender Kontodienst schreibt nichts fest: Die Rolle wirkt nicht, bleibt aber erhalten. */
    public function test_faulty_settings_change_nothing(): void
    {
        $moderation = self::platformRole(self::PERSON, 'moderation');
        $proposal = self::proposal(self::PERSON, 'moderation');
        self::mode('mixed');
        $manifest = config('eduksx.access');
        config(['eduksx.access.functional_platform_roles' => ['gibt-es-nicht']]);
        DormantAssignments::run();
        config(['eduksx.access' => $manifest]);
        $accounts = Federation::accounts();
        Federation::accountsUsing(null);
        DormantAssignments::run();
        Federation::accountsUsing($accounts);
        $this->assertNull(self::row($moderation)->dormant_at);
        $this->assertSame('open', DB::table(RoleProposals::TABLE)->where('id', $proposal)->value('state'));
        $this->assertCount(1, PlatformAssignments::effective(self::PERSON));
    }

    /** Eine schon abgelaufene Rolle ruht nicht: keine Meldung, keine Tokens weg. Läuft sie während des Ruhens ab, ist der Ablauf ihr Ende. */
    public function test_expired_roles(): void
    {
        $old = self::platformRole(self::ADMIN, 'platform_admin');
        DB::table(PlatformAssignments::TABLE)->where('id', $old)->update(['valid_until' => '2026-12-20 00:00:00']);
        $resting = self::platformRole(self::ADMIN2, 'platform_admin');   // läuft am 01.11.2027 ab
        self::mode('mixed');
        DormantAssignments::run();
        $this->assertNull(self::row($old)->dormant_at);
        self::at('2027-12-23T08:00:00Z');
        DormantAssignments::run();
        $this->assertSame('revoked', self::row($resting)->state);
        $this->assertStringStartsWith('2027-11-01 00:00:00', (string) self::row($resting)->ended_at);
    }

    /** PE6: Scheitert die Meldung an die verantwortliche Person, gilt sie nicht als erfolgt, und der tägliche Lauf geht weiter. */
    public function test_failed_announcement_is_repeated(): void
    {
        self::serviceRole();
        $fail = true;
        Event::listen(ServicePlatformRoleEnding::class, function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('Versand gestört');
            }
        });
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame(0, DB::table('service_account_audit')->count());
        $fail = false;
        $this->assertSame(1, ServicePlatformRoles::run()['announced']);
    }

    /** PE6, MX6: Nach dem Zurückspielen einer Sicherung enden die alten Tokens wieder. */
    public function test_tokens_after_a_restore(): void
    {
        $role = self::serviceRole();
        $token = self::token('alt');
        ServicePlatformRoles::run();
        self::at('2027-01-22T08:00:00Z');
        $this->assertSame(1, DormantAssignments::fromRegister(true, ['id' => $role], CarbonImmutable::parse('2027-01-22T08:00:00Z')));
        $this->assertSame(1, ServicePlatformRoles::run()['revoked']);
        $this->assertNotNull(self::revokedAt($token));
    }

    /** Ohne Adresse oder mit einer Störung bleibt die Warnung offen; der nächste Lauf versucht es nochmals. */
    public function test_warning_is_tried_again(): void
    {
        self::at('2027-01-15T08:00:00Z');
        config(['eduksx.commands.contact' => null, 'eduksx.account_management.contact' => null]);
        $this->assertFalse(PlatformCutover::remind());
        config(['eduksx.commands.contact' => self::CONTACT]);
        $this->assertTrue(PlatformCutover::remind());
        $this->assertFalse(PlatformCutover::remind());
    }

    private static function at(string $time): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time));
        self::synced(AccessState::PLATFORM);
    }

    private static function row(string $id): object
    {
        return DB::table(PlatformAssignments::TABLE)->where('id', $id)->first() ?? throw new \LogicException('Zeile fehlt.');
    }

    private static function resting(): int
    {
        return DB::table(PlatformAssignments::TABLE)->whereNotNull('dormant_at')->count();
    }

    private static function serviceRole(): string
    {
        DB::table('service_accounts')->insert(['id' => self::SERVICE, 'name' => 'Abgleich', 'purpose' => 'Test', 'responsible_user_id' => self::ADMIN, 'status' => 'active', 'scopes' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $id = self::platformRole(self::SERVICE, 'user_admin');
        DB::table(PlatformAssignments::TABLE)->where('id', $id)->update(['actor' => 'service']);

        return $id;
    }

    private static function token(string $name): string
    {
        $id = (string) Str::uuid7();
        DB::table('service_account_tokens')->insert(['id' => $id, 'service_account_id' => self::SERVICE, 'name' => $name, 'token_hash' => hash('sha256', $name), 'prefix' => 'eks_test',
            'expires_at' => now()->addYear(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private static function revokedAt(string $token): mixed
    {
        return DB::table('service_account_tokens')->where('id', $token)->value('revoked_at');
    }

    private static function proposal(string $subject, string $role, ?string $organization = null): string
    {
        $id = (string) Str::uuid7();
        DB::table(RoleProposals::TABLE)->insert(['id' => $id, 'subject' => $subject, 'organization_id' => $organization, 'previous_role' => 'alt', 'role' => $role, 'state' => 'open', 'reference' => 'GS-2026-17',
            'expires_at' => now()->addDays(30), 'created_at' => now(), 'created_by_id' => 'system', 'updated_at' => now(), 'updated_by_id' => 'system']);

        return $id;
    }
}
