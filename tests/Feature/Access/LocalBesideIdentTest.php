<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Http\Middleware\SessionTimeout;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\ReleasedState;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lokale Zuweisungen neben Zuweisungen aus Ident (EduKSX-Architektur KONZEPT-ROLLEN §8h MX1–MX20; docs/KONZEPT-ROLLEN.md
 * E108; #442). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class LocalBesideIdentTest extends BesideIdentTestCase
{
    /** #442 (a), MX1, MX7: Ein lokales Konto behält seine Rollen, wenn Ident angeschlossen ist. */
    public function test_local_account_keeps_its_roles(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $request = $this->signedIn(self::PERSON);

        $claim = AccessSession::roleClaim($request, self::ORG, self::PERSON);
        $this->assertNotNull($claim);
        $this->assertSame('local', $claim->source);
        $this->assertTrue(self::reads(self::ORG, $claim)->allowed);
        $this->assertNull(AccessSession::hint($request));
    }

    /** Ohne den eigenen Schalter ändert ein Update nichts: Mit Adresse von Ident führt Ident allein. */
    public function test_switch_is_off_by_default(): void
    {
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->assertFalse(AccessState::local());
        $this->assertFalse(AccessState::beside());
        $this->assertNull(AccessSession::roleClaim($this->signedIn(self::PERSON), self::ORG, self::PERSON));
        $this->assertFalse((require __DIR__.'/../../../config/eduksx.php')['access_state']['local_with_ident']);
    }

    /** MX6: In Produktion bleibt der lokale Teil neben Ident aus, bis alle Voraussetzungen eingerichtet sind (M7). */
    public function test_production_refuses_local_part(): void
    {
        config(['eduksx.access_state.local_production' => true]);
        foreach (['prod', 'demo', 'production'] as $environment) {   // jede unbekannte Umgebung zählt als Produktion
            $this->app->detectEnvironment(fn (): string => $environment);
            $this->assertFalse(AccessState::local(), $environment);
        }
        $this->assertTrue(AccessState::ident());
        $this->assertTrue(AccessState::besideRefused());
        $this->artisan('eduksx:zugriffsstand', ['--status' => true])->expectsOutputToContain('bleiben aus')->assertSuccessful();

        // mit allen Voraussetzungen, einzeln geprüft
        $path = sys_get_temp_dir().'/eduksx-ruhe-'.bin2hex(random_bytes(4));
        $all = ['eduksx.rest_register.key' => ErasureRegister::generateKey(), 'eduksx.rest_register.path' => $path, 'eduksx.rest_register.backup_days' => 60, 'eduksx.ident_reconciliation.enabled' => true,
            'eduksx.service_accounts.check_responsible' => true, 'eduksx.access_state.local_production' => true];
        config($all);
        $this->assertFalse(AccessState::beside());   // Register noch nicht begonnen
        RestRegister::initialize();
        $this->assertTrue(AccessState::beside());
        File::deleteDirectory($path);   // ein späterer Ausfall sperrt, schaltet aber nicht um
        $this->assertTrue(AccessState::beside());
        $this->assertTrue(RestRegister::paused());
        foreach (array_keys($all) as $key) {
            config([...$all, $key => $key === 'eduksx.rest_register.path' ? storage_path('app/ruheregister') : null]);
            RestRegister::forget();
            $this->assertFalse(AccessState::beside(), $key);
            $this->assertCount(1, AccessState::besideProblems(), $key);
        }
    }

    /** #442 (b), MX2 bis MX4: In einer Sitzung über Ident gelten nur Rollen aus dem Token, auch wenn es fehlt. */
    public function test_ident_session_uses_only_token(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $local = LocalClaim::forAccount(self::ORG, self::PERSON);
        $this->assertTrue(self::reads(self::ORG, $local)->allowed);

        $request = $this->signedIn(self::PERSON, 'ident');
        $this->assertSame('ident', AccessSession::source($request));
        $this->assertNull(AccessSession::roleClaim($request, self::ORG, self::PERSON));   // Token fehlt: kein Rückfall
        $this->assertSame(AccessDecision::SOURCE, self::reads(self::ORG, $local)->reason);
        $this->assertSame(AccessSession::RENEW, AccessSession::hint($request));
        config(['eduksx.federation.ident_provider' => null, 'eduksx.federation.providers.ident.kind' => 'ident']);
        $this->assertSame('ident', AccessSession::source($request));   // an der Art des Anbieters erkannt
        // ein Anbieter, der nicht mehr eingerichtet ist: nie lokale Rollen
        $this->assertNull(AccessSession::roleClaim($this->signedIn(self::PERSON, 'frueher'), self::ORG, self::PERSON));
    }

    /** MX2: In einer lokalen Sitzung gilt kein Claim aus Ident. */
    public function test_local_session_refuses_ident_claim(): void
    {
        $claim = self::identPlatformClaim('moderation');
        $this->signedIn(self::PERSON, 'ident');
        $this->assertTrue(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $this->signedIn(self::PERSON);
        $this->assertSame(AccessDecision::SOURCE, AccessCheck::decidePlatform($claim, 'proposals.moderate')->reason);
    }

    /** MX7: In `mixed` nie lokale Rollen in einer Sitzung über Google, auch nicht in der Rechteverwaltung. */
    public function test_other_provider_has_basic_rights_in_mixed(): void
    {
        self::mode('mixed');
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $this->signedIn(self::ADMIN);
        Assignments::request(self::teacher(self::PERSON), self::ADMIN);

        $request = $this->signedIn(self::ADMIN, 'google');
        $this->assertNull(AccessSession::roleClaim($request, self::ORG, self::ADMIN));
        $this->assertSame(AccessSession::PROVIDER, AccessSession::hint($request));
        self::refused(fn () => Assignments::request(self::teacher(self::ADMIN2), self::ADMIN));
    }

    private static function teacher(string $subject, string $organization = self::ORG): Assignment
    {
        return new Assignment('person', $subject, $organization, 'pedagogy.teacher', [], ['organization' => $organization], new DateTimeImmutable('2026-08-17T00:00:00Z'));
    }

    /** #442 (c), MX13: Ein veralteter Stand von Ident sperrt nur Rechte aus Ident. */
    public function test_stale_ident_state_blocks_only_ident(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        self::platformRole(self::PERSON, 'moderation');
        $claim = self::identPlatformClaim('moderation');
        DB::table('access_states')->where('source', 'ident')->update(['synced_at' => '2026-12-23 07:00:00']);

        $this->signedIn(self::PERSON, 'ident');
        $this->assertFalse(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $request = $this->signedIn(self::PERSON);
        $this->assertTrue(self::reads(self::ORG, LocalClaim::forAccount(self::ORG, self::PERSON))->allowed);
        $local = AccessSession::platformClaim($request, self::PERSON, CarbonImmutable::now()->getTimestamp());
        $this->assertTrue(AccessCheck::decidePlatform($local, 'proposals.moderate')->allowed);
    }

    /** MX5, MX6: Verknüpfen lässt ruhen; Lösen und Ausschalten von Ident wecken nichts. */
    public function test_link_rests_assignments_for_good(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);

        $this->assertSame('dormant', self::shownStatus(self::ORG, self::PERSON));
        $this->assertSame(['reason' => 'linked', 'since' => '2026-12-23T08:00:00Z'], Assignments::overview(self::ORG, self::PERSON)[0]['dormant'] ?? null);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        $this->assertSame(AccessSession::LINKED, AccessSession::hint($this->signedIn(self::PERSON)));
        $this->assertCount(2, DormantAssignments::of(self::PERSON));
        $this->assertSame(1, self::logged('access.assignment.dormant'));
        $this->assertSame(1, self::logged('access.platform.dormant'));
        $this->assertStringNotContainsString('sub-1', (string) json_encode(DB::table(SecurityLog::table())->get()));

        IdentityLinks::unlink(self::identity());
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        $this->assertNotNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
    }

    /** MX6: Das Ruhen hängt nicht am Schalter für den lokalen Teil. */
    public function test_link_rests_with_switch_off(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        config(['eduksx.access_state.local_with_ident' => false]);
        IdentityLinks::link(self::identity(), self::PERSON);
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
    }

    /** MX6: Früher verknüpfte Konten holt der tägliche Lauf nach; schon vorher wirkt nichts. */
    public function test_daily_run_catches_up_and_ends_after_twelve_months(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-1', 'account_id' => self::PERSON, 'linked_at' => now()]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame('dormant', self::shownStatus(self::ORG, self::PERSON));

        CarbonImmutable::setTestNow('2027-12-24T08:00:00Z');
        $this->assertSame(1, DormantAssignments::run()['ended']);
        $this->assertSame('revoked', DB::table('access_assignments')->value('state'));
        $this->assertSame(1, self::logged('access.assignment.dormancy_ended'));
    }

    /** MX6: Zurück nur als neue Vergabe durch eine andere Person, nicht solange das Konto verknüpft ist. */
    public function test_reinstate_is_a_new_grant(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $own = self::insert(self::ORG, self::ADMIN2, 'org_admin');
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN2);
        self::refused(fn () => Assignments::reinstate($id, self::ADMIN));
        self::refused(fn () => Assignments::suspend($id, self::ADMIN));

        IdentityLinks::unlink(self::identity());
        IdentityLinks::unlink(self::identity('sub-2'));
        self::refused(fn () => Assignments::reinstate($own, self::ADMIN2));
        $new = Assignments::reinstate($id, self::ADMIN);
        $this->assertNotSame($id, $new);
        $this->assertSame([$new], array_keys(Assignments::effective(self::ORG, self::PERSON)));
        $this->assertSame('revoked', Assignments::state($id));
        $this->assertSame(1, self::logged('access.assignment.reinstated'));
    }

    /** MX13: Sperren vereinigen sich über die Verknüpfung; das Lösen hebt keine auf, erst Ident selbst. */
    public function test_locks_apply_from_both_sources(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $now = now('UTC')->startOfSecond();
        DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), 'source' => 'ident', 'organization_id' => self::ORG, 'kind' => 'account', 'entry_id' => 'sub-1',
            'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        IdentityLinks::unlink(self::identity());
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));

        // eine eigene Sperre daneben: Wird sie aufgehoben, gilt die Kopie weiter
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::PERSON);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        // hebt Ident die Sperre auf, fällt auch die Kopie weg; eine hier gesetzte bleibt
        $this->assertSame(AccessState::GAP, AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 8,
            'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => 'sub-1']]]));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertSame([1, 1], [self::logged('access.account.lock_kept'), self::logged('access.account.lock_released')]);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        self::fullState(10);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        // letzter Weg auf dem Server, auch mit ausgeschaltetem lokalem Teil
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON])->assertFailed();
        $this->twoPeople('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-17'])->assertSuccessful();
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->twoPeople('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-17'])->assertFailed();
    }

    /** MX13: Verschwindet die Sperre aus dem Stand von Ident, ohne aufgehoben zu sein, bleibt das gelöste Konto gesperrt; das Modul hebt sie auf. */
    public function test_vanished_ident_lock_stays_until_lifted_here(): void
    {
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 1,
            'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-1'], ['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-2']]]);
        IdentTransitions::release(self::ORG);   // die Organisation gehört ab jetzt nicht mehr zu Ident
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        config(['eduksx.access_state.ident_url' => null]);   // Lösen behält Sperren auch nach dem Ausschalten
        foreach (['sub-1', 'sub-2'] as $subject) {   // nacheinander: höchstens eine Verknüpfung je Aussteller (#453)
            IdentityLinks::link(self::identity($subject), self::PERSON);
            IdentityLinks::unlink(self::identity($subject));
        }
        config(['eduksx.access_state.ident_url' => self::ISSUER]);
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 2, 'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => 'sub-1']]]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON), 'die Sperre der zweiten Kennung gilt weiter');
        try {
            AccessLocks::resumeAccount(self::ORG, self::PERSON, self::ADMIN);
            $this->fail('Erwartet: abgewiesen, Ident führt die Sperre.');
        } catch (AccessLockRefused $e) {
            $this->assertStringContainsString('MX13', $e->problems[0]);
        }
        AccessState::forgetAccount('sub-2');
        $this->assertSame(0, DB::table('access_state_entries')->where('kept_from', 'sub-2')->count());
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        AccessLocks::resumeAccount(self::ORG, self::PERSON, self::ADMIN);
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
    }

    /** MX9: Löscht Ident eine Organisation, deren Beginn nicht festgehalten war, wirken lokale Rollen nicht wieder. */
    public function test_deleted_ident_organisation_wakes_nothing(): void
    {
        self::insert(self::LED, self::ADMIN, 'org_admin');
        AccessState::forgetOrganization(self::LED);
        $this->assertSame([], Assignments::effective(self::LED, self::ADMIN));
        $this->assertSame('dormant', self::shownStatus(self::LED, self::ADMIN));
    }

    private static function fullState(int $version): void
    {
        self::assertTrue(AccessState::applyState(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => $version, 'configuration_version' => '1',
            'generated_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'released' => ReleasedState::of(), 'entries' => []]));
    }

    /** MX13: Eine Sperre aus Ident gilt nach dem Ausschalten von Ident weiter, ebenso unter abweichender Organisations-ID. */
    public function test_ident_locks_outlive_connection_and_follow_mapping(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $now = now('UTC')->startOfSecond();
        $entry = ['source' => 'ident', 'organization_id' => self::LED, 'kind' => 'account', 'entry_id' => 'sub-1', 'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now];
        DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), ...$entry]);
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        IdentTransitions::lead(self::ORG, self::LED);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
    }

    /** MX21 (#476): Ohne Adresse von Ident übernimmt das Modul keine Meldung; der Eintrag im Betriebsprotokoll nennt kein Konto. */
    public function test_events_without_ident_address_are_not_applied(): void
    {
        config(['eduksx.access_state.ident_url' => '']);   // leer eingetragen gilt wie nicht eingetragen
        Log::spy();
        foreach ([self::ORG, self::LED] as $organization) {
            $this->assertSame(AccessState::IGNORED, AccessState::applyEvent(['organization_id' => $organization, 'module' => 'glossary', 'security_version' => 2,
                'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-1']]]));
        }
        $this->assertSame(0, DB::table('access_state_entries')->count());
        $this->assertFalse(AccessState::known(self::ORG, AccessState::IDENT));
        Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.access_state.event_not_applied'
            && ! str_contains((string) json_encode($context), 'sub-1') && ! str_contains((string) json_encode($context), self::LED));
        $this->assertSame(1, self::logged('access.ident.disconnected'));   // einmal je Unterbruch
    }

    /** MX21 (#476): Nach dem Wiedereintragen gelten Rollen aus Ident und die lokale Anmeldung verknüpfter Konten erst nach dem Abgleich. */
    public function test_reconnecting_waits_for_the_full_state(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $person = new GenericUser(['id' => self::PERSON, 'external' => true, 'privileged' => false]);
        $other = new GenericUser(['id' => self::ADMIN, 'external' => true, 'privileged' => false]);
        $claim = self::identPlatformClaim('moderation');
        $this->signedIn(self::PERSON, 'ident');
        $this->assertTrue(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $this->assertTrue(AuthMode::allowsLocal($person));

        config(['eduksx.access_state.ident_url' => null]);
        $this->artisan('eduksx:zugriffsstand')->assertSuccessful();
        $this->artisan('eduksx:zugriffsstand')->assertSuccessful();
        $this->assertSame(1, self::logged('access.ident.disconnected'));
        $this->assertSame(AccessDecision::SOURCE, AccessCheck::decidePlatform($claim, 'proposals.moderate')->reason);
        $this->assertTrue(AuthMode::allowsLocal($person));

        config(['eduksx.access_state.ident_url' => self::ISSUER]);
        $this->assertSame(2, AccessState::awaitingCount());
        $this->assertFalse(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $this->assertFalse(AuthMode::allowsLocal($person));
        $this->assertTrue(AuthMode::allowsLocal($other), 'nur verknüpfte Konten warten');
        $emergency = Federation::accounts()?->find(self::EMERGENCY);
        $this->assertNotNull($emergency);
        $this->assertTrue(AuthMode::allowsLocal($emergency), 'ein Notfallkonto bleibt immer bedienbar');

        // eine Organisation, die Ident nicht mehr führt, hält niemanden auf
        self::synced(AccessState::PLATFORM);
        DB::table('access_states')->where('organization_id', AccessState::PLATFORM)->update(['gap_at' => null]);
        $this->assertFalse(AuthMode::allowsLocal($person));
        IdentTransitions::release(self::LED);
        $this->assertTrue(AuthMode::allowsLocal($person));
        self::synced(self::LED);
        IdentTransitions::lead(self::LED);
        DB::table('access_states')->where('organization_id', self::LED)->update(['synced_at' => null, 'gap_at' => now('UTC')]);
        $this->assertFalse(AuthMode::allowsLocal($person));
        IdentTransitions::release(self::LED);   // auch wenn Ident sie schon geführt hat
        $this->assertTrue(AuthMode::allowsLocal($person));

        self::synced(self::LED);
        DB::table('access_states')->update(['gap_at' => null]);
        $this->assertSame(0, AccessState::awaitingCount());
        $this->assertTrue(AuthMode::allowsLocal($person));
        $this->signedIn(self::PERSON, 'ident');
        $this->assertTrue(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
    }

    /** MX21 (#476): Eine stehen gebliebene Sperre aus Ident hebt nur der Betrieb auf, mit zwei Personen; mit Adresse nur Ident. */
    public function test_leftover_ident_lock_needs_two_people(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        AccessState::applyEvent(['organization_id' => self::LED, 'module' => 'glossary', 'security_version' => 2, 'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-1']]]);
        $lift = fn (array $people) => $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::LED, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-21', '--kuerzel' => 'ab', ...$people]);
        $both = ['--durch' => self::ADMIN, '--bestaetigt-durch' => self::ADMIN2];
        $this->twoPeople('eduksx:sperre-aufheben', ['organisation' => self::LED, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-21', ...$both])->assertFailed()->run();   // Ident ist angeschlossen und führt die Sperre
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, self::PERSON));

        config(['eduksx.access_state.ident_url' => null]);
        foreach ([[], ['--durch' => self::ADMIN], ['--durch' => self::ADMIN, '--bestaetigt-durch' => self::ADMIN], ['--durch' => self::ADMIN, '--bestaetigt-durch' => self::PERSON],
            ['--durch' => self::ADMIN, '--bestaetigt-durch' => 'person@example.test']] as $people) {
            $lift($people)->assertFailed();
        }
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, self::PERSON));
        foreach ([[self::PERSON, self::ADMIN2], [self::ADMIN, self::PERSON]] as [$first, $second]) {   // auch unter der Kennung aus Ident ist es die gesperrte Person
            $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::LED, 'konto' => 'sub-1', '--auftrag' => 'GR-2026-21', '--kuerzel' => 'ab', '--durch' => $first, '--bestaetigt-durch' => $second])->assertFailed();
        }
        $this->twoPeople('eduksx:sperre-aufheben', ['organisation' => self::LED, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-21', ...$both])->assertSuccessful()->run();
        $this->assertFalse(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, self::PERSON));
        foreach (['access.account.resumed' => self::ADMIN, 'access.account.resume_confirmed' => self::ADMIN2] as $action => $person) {
            $entry = DB::table(SecurityLog::table())->where('action', $action)->first();
            $this->assertNotNull($entry);
            $this->assertSame(['console', $person, self::PERSON], [$entry->actor_type, $entry->actor_id, $entry->target_id]);
            $this->assertStringNotContainsString($person, (string) $entry->details);   // nur dort, wo die Auskunft sucht
        }
    }

    /** MX6: Auch ohne Ident kommt nichts zurück, solange das Konto verknüpft ist, und die Frist läuft weiter. */
    public function test_dormancy_survives_disconnecting(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $platform = self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);
        config(['eduksx.access_state.ident_url' => null]);
        self::refused(fn () => Assignments::reinstate($id, self::ADMIN));
        CarbonImmutable::setTestNow('2027-12-24T08:00:00Z');
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame('revoked', Assignments::state($id));
        $this->assertSame('revoked', DB::table('access_platform_assignments')->where('id', $platform)->value('state'));
    }

    /** MX3, MX7: Kein Baustein der Rechteverwaltung nutzt lokale Rollen in einer Sitzung über Google. */
    public function test_administration_ignores_local_roles_in_other_sessions(): void
    {
        self::mode('mixed');
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $this->signedIn(self::ADMIN);
        $this->assertTrue(AccessAdmin::allows(self::ORG, self::ADMIN, AccessAdministration::ASSIGNMENTS_CREATE));
        $this->signedIn(self::ADMIN, 'google');
        $this->assertFalse(AccessAdmin::allows(self::ORG, self::ADMIN, AccessAdministration::ASSIGNMENTS_CREATE));
        try {
            AccessLocks::suspendAccount(self::ORG, self::PERSON, self::ADMIN);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AccessLockRefused) {
            $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        }
        // Wer die handelnde Person prüft, geht über Assignments::own(); effective() ohne diese Prüfung nur an bekannten Stellen
        $direct = [];
        foreach (glob(__DIR__.'/../../../src/Access/*.php') ?: [] as $file) {
            if (preg_match('/(?<![a-zA-Z])Assignments::effective\(\$organizationId/', preg_replace('#^\s*(\*|//).*$#m', '', (string) file_get_contents($file)) ?? '') === 1) {
                $direct[] = basename($file, '.php');
            }
        }
        $this->assertSame(['AccessLocks', 'LocalClaim'], $direct);
        $source = (string) file_get_contents(__DIR__.'/../../../src/Access/Assignments.php');
        $this->assertSame(2, substr_count($source, 'self::effective('), 'nur in own() und held()');
        $this->assertDoesNotMatchRegularExpression('/self::held\([^)]*\$(by|grantor)\b/', $source, 'held() gilt dem Konto mit der Zusatzrolle, nie der handelnden Person (E133)');
    }

    /** MX6, MX9: Eine Delegation wirkt nicht mehr als ihre Quelle, auch vor dem täglichen Lauf. */
    public function test_delegation_ends_with_its_source(): void
    {
        $source = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        $delegation = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('access_assignments')->where('id', $delegation)->update(['delegated_from' => $source, 'valid_until' => '2027-01-31 00:00:00']);
        $this->assertCount(1, Assignments::effective(self::ORG, self::PERSON));
        DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-1', 'account_id' => self::ADMIN, 'linked_at' => now()]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
    }

    /** MX9: Kennt der Core die Organisation schon aus Ident, aber ohne Beginn, wirkt lokal nichts, bis es geklärt ist. */
    public function test_known_organisation_without_start_is_denied(): void
    {
        self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));
        IdentTransitions::connect();
        $this->assertSame('2026-12-23', IdentTransitions::ledSince(self::LED)?->format('Y-m-d'));
        $this->assertCount(1, Assignments::effective(self::LED, self::PERSON));   // Übergang läuft ab jetzt

        // Ident kennt die Organisation nicht: klarstellen, sie bleibt lokal
        self::synced(self::ORG);
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('access_states')->where('organization_id', self::ORG)->update(['synced_at' => '2026-12-20 07:00:00']);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        IdentTransitions::release(self::ORG);
        $this->assertCount(1, Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame(1, self::logged('access.organization.released'));
    }

    /** R34, R38: Fehlt die Migration des Sperrstands, scheitert die Prüfung laut, statt Sperren zu übersehen. */
    public function test_missing_migration_fails_loudly(): void
    {
        Schema::table('access_state_entries', fn ($t) => $t->dropUnique('access_state_entries_source_unique'));
        Schema::table('access_state_entries', fn ($t) => $t->renameColumn('source', 'fehlt'));
        $this->expectException(QueryException::class);
        // im Sicherungspunkt, damit PostgreSQL nach dem Fehler weiterarbeiten kann
        DB::transaction(fn () => AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON, AccessState::LOCAL));
    }

    /** MX9: Führt Ident die Organisation, ruhen geschützte Rollen sofort, übrige nach 30 Tagen; neue entstehen nicht. */
    public function test_organisation_led_by_ident(): void
    {
        self::insert(self::LED, self::ADMIN, 'org_admin');
        self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        // MX19: Konten ohne Weg über Ident zeigen, mit ihrer Anzahl bestätigen und ohne Namen protokollieren
        $this->assertSame([self::ADMIN => ['org_admin'], self::PERSON => ['pedagogy.teacher']], IdentTransitions::withoutIdent(self::LED));
        $this->assertStringContainsString('MX19', self::refused(fn () => IdentTransitions::lead(self::LED))[0]);
        $this->assertNull(IdentTransitions::ledSince(self::LED));
        $this->assertSame(0, self::logged('access.organization.led'));
        $this->assertSame(1, IdentTransitions::lead(self::LED, null, 2));
        $entry = DB::table(SecurityLog::table())->where('action', 'access.organization.led')->sole();
        $this->assertSame(2, json_decode((string) $entry->details, true)['accounts_without_ident']);
        $this->assertStringNotContainsString(self::PERSON, (string) $entry->details);

        $this->assertSame([], Assignments::effective(self::LED, self::ADMIN));
        $this->assertCount(1, Assignments::effective(self::LED, self::PERSON));
        $this->assertStringContainsString('MX9', self::refused(fn () => Assignments::installFirstAdmin(self::LED, self::ADMIN2))[0]);

        DB::table('access_states')->where('source', 'ident')->update(['synced_at' => '2026-12-23 07:00:00']);
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));   // Übergang nur bei aktuellem Stand
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');
        self::synced(self::LED);
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));
        // aufheben und neu zuordnen startet die Frist nicht neu
        IdentTransitions::release(self::LED);
        $this->assertSame(1, self::logged('access.organization.released'));
        IdentTransitions::lead(self::LED);
        $this->assertSame('2026-12-23', IdentTransitions::ledSince(self::LED)?->format('Y-m-d'));
        $this->assertSame('dormant', self::shownStatus(self::LED, self::PERSON));
    }

    /** SG8: Eine selbst gegründete Organisation bleibt lokal, bis jemand sie zuordnet. */
    public function test_self_founded_organisation_stays_local(): void
    {
        self::mode('mixed');
        Assignments::installFirstAdmin(self::ORG, self::ADMIN);
        CarbonImmutable::setTestNow('2027-03-01T08:00:00Z');
        DormantAssignments::run();
        $this->assertCount(1, Assignments::effective(self::ORG, self::ADMIN));
        $this->assertNull(IdentTransitions::ledSince(self::ORG));
    }

    /** MX7, MX8: In `mixed` nur Externe und nur fachliche Plattformrollen; ein Wechsel zurück weckt nichts. */
    public function test_mixed_mode_limits_local_roles(): void
    {
        self::platformRole(self::PERSON, 'moderation');
        self::platformRole(self::PERSON, 'user_admin');
        self::insert(self::ORG, self::STAFF, 'pedagogy.teacher');
        DormantAssignments::run();   // Beginn des Anschlusses
        $this->assertCount(2, PlatformAssignments::effective(self::PERSON));

        self::mode('mixed');
        $this->assertSame(['moderation'], array_column(PlatformAssignments::effective(self::PERSON), 'role'));
        $this->assertSame([], Assignments::effective(self::ORG, self::STAFF));
        DormantAssignments::run();
        CarbonImmutable::setTestNow('2026-12-23T08:05:00Z');
        self::mode('local');
        $this->assertSame(['moderation'], array_column(PlatformAssignments::effective(self::PERSON), 'role'));
        $this->assertSame([], Assignments::effective(self::ORG, self::STAFF));
    }

    /** MX7: Im Modus `local` gelten Betriebsrollen höchstens 30 Tage nach dem Anschluss, ohne Beginn nie. */
    public function test_operator_role_ends_after_transition(): void
    {
        self::platformRole(self::PERSON, 'platform_admin');
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        IdentTransitions::connect();
        $this->assertCount(1, PlatformAssignments::effective(self::PERSON));
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
    }

    /** MX8, MX11: Moderation vergibt nur, wer das Recht aus der Sitzung über Ident hat; andere Rollen gar nicht. */
    public function test_grant_only_from_ident_session(): void
    {
        self::mode('mixed');
        self::platformRole(self::ADMIN2, 'user_admin');
        $until = CarbonImmutable::now('UTC')->addMonths(6);
        $this->signedIn(self::ADMIN2);
        self::refused(fn () => PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN2, true));

        IdentityLinks::link(self::identity(), self::ADMIN);
        $request = $this->signedIn(self::ADMIN, 'ident');
        self::refused(fn () => PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN, true));   // ohne Token
        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('user_admin'));
        $id = PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN, true);
        $this->assertSame('active', PlatformAssignments::state($id));
        self::refused(fn () => PlatformAssignments::grant(self::STAFF, 'moderation', $until, self::ADMIN, true));   // meldet sich nur über Ident an
        $this->assertStringContainsString('"source":"ident"', (string) DB::table(SecurityLog::table())->where('action', 'access.platform.granted')->where('details', 'like', '%assignment_id%')->value('details'));

        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin'));
        self::refused(fn () => PlatformAssignments::request('person', self::PERSON, 'user_admin', $until, self::ADMIN, true));
    }

    /** MX10: Ein Notfallkonto wirkt mit seiner Rolle, entscheidet nichts und lässt sich nie verknüpfen. */
    public function test_emergency_account(): void
    {
        self::mode('federated');
        self::refused(fn () => PlatformAssignments::installOperator(self::EMERGENCY, 'GS-2026-17'));   // nur mit dem eigenen Befehl
        self::platformRole(self::EMERGENCY, 'platform_admin');   // aus der Zeit davor: wirkt neben Ident nicht mehr
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $command = 'eduksx:notfallkonto-rolle';
        $this->artisan($command, ['konto' => self::EMERGENCY])->assertFailed();   // ohne Auftrag
        $this->artisan($command, ['konto' => self::PERSON, '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertFailed();   // kein Notfallkonto
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertFailed();   // schon gesetzt
        $this->assertSame(1, self::logged('access.platform.emergency_set'));
        $this->signedIn(self::EMERGENCY);
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        $this->assertFalse(PlatformAssignments::isOperator(self::EMERGENCY));
        self::refused(fn () => Assignments::installFirstAdmin(self::ORG, self::EMERGENCY));
        DormantAssignments::run();
        $this->assertSame(['signin_repair'], array_column(PlatformAssignments::effective(self::EMERGENCY), 'role'));
        $this->assertSame('platform', DB::table('access_platform_assignments')->where('tier', 'standard')->value('dormant_reason'));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addYears(3));   // fest: weder Ablauf noch versäumte Überprüfung
        self::synced(AccessState::PLATFORM);
        PlatformAssignments::lockOverdue();
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        try {
            IdentityLinks::link(self::identity(), self::EMERGENCY);
            $this->fail('Ein Notfallkonto wird nie verknüpft.');
        } catch (FederationFailed) {
        }
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-18', '--kuerzel' => 'ab', '--entfernen' => true])->assertSuccessful();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $this->assertSame(1, self::logged('access.platform.emergency_removed'));
    }

    /** #544: Auch ohne Ident erhält ein Notfallkonto keine Zuweisung; nur seine feste Rolle wirkt. */
    public function test_emergency_account_without_ident(): void
    {
        config(['eduksx.access_state.ident_url' => null]);
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        self::platformRole(self::ADMIN, 'platform_admin');
        self::platformRole(self::ADMIN2, 'user_admin');
        $until = CarbonImmutable::now()->addMonths(3);
        $teacher = fn (string $subject): Assignment => new Assignment('person', $subject, self::ORG, 'pedagogy.teacher', [], ['organization' => self::ORG], CarbonImmutable::now());

        $this->signedIn(self::ADMIN);
        $this->assertStringContainsString('Notfallkonto', self::refused(fn () => Assignments::request($teacher(self::EMERGENCY), self::ADMIN))[0]);
        $this->assertStringContainsString('Notfallkonto', self::refused(fn () => PlatformAssignments::request('person', self::EMERGENCY, 'user_admin', $until, self::ADMIN, true))[0]);
        $this->assertStringContainsString('Notfallkonto', self::refused(fn () => PlatformAssignments::installOperator(self::EMERGENCY, 'GS-2026-17'))[0]);
        $this->assertStringContainsString('Notfallkonto', self::refused(fn () => Assignments::installFirstAdmin(self::LED, self::EMERGENCY))[0]);
        $this->signedIn(self::ADMIN2);
        $this->assertStringContainsString('Notfallkonto', self::refused(fn () => PlatformAssignments::grant(self::EMERGENCY, 'moderation', $until, self::ADMIN2, true))[0]);
        $this->assertNotSame('', Assignments::request($teacher(self::PERSON), self::ADMIN));   // andere Konten wie bisher

        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        self::platformRole(self::EMERGENCY, 'moderation');
        self::insert(self::ORG, self::EMERGENCY, 'pedagogy.teacher');
        $this->assertSame([], Assignments::effective(self::ORG, self::EMERGENCY));
        $this->assertSame(['signin_repair'], array_column(PlatformAssignments::effective(self::EMERGENCY), 'role'));
    }

    /** #544: Eine bestehende Zuweisung an ein Notfallkonto schützt nichts und versperrt keinen Weg. */
    public function test_assignments_of_an_emergency_account_block_nothing(): void
    {
        config(['eduksx.access_state.ident_url' => null]);
        $old = self::insert(self::ORG, self::EMERGENCY, 'org_admin');
        $operator = self::platformRole(self::EMERGENCY, 'platform_admin');
        $this->signedIn(self::EMERGENCY);
        $this->assertFalse(PlatformAssignments::isOperator(self::EMERGENCY));

        $first = Assignments::installFirstAdmin(self::ORG, self::ADMIN);
        $this->signedIn(self::ADMIN);
        self::refused(fn () => Assignments::revoke($first, self::ADMIN));   // die letzte, die wirkt
        Assignments::revoke($old, self::ADMIN);
        $this->assertSame(Assignments::REVOKED, Assignments::state($old));

        PlatformAssignments::installOperator(self::ADMIN, 'GS-2026-18');
        PlatformAssignments::installOperator(self::ADMIN2, 'GS-2026-19');   // das Notfallkonto zählt nicht zu den zwei Personen
        PlatformAssignments::revoke($operator, self::ADMIN, true);
        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($operator));
    }

    /** MX10, F108 p (#481): Die feste Rolle gibt ihr Recht wirklich frei, neben Ident und ohne; andere Rollen enden weiter nach 12 Monaten. */
    public function test_emergency_role_grants_its_right(): void
    {
        self::mode('federated');
        $command = 'eduksx:notfallkonto-rolle';
        foreach ([self::ISSUER, null] as $ident) {
            config(['eduksx.access_state.ident_url' => $ident]);
            $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertSuccessful();
            $request = $this->signedIn(self::EMERGENCY);
            $claim = AccessSession::platformClaim($request, self::EMERGENCY, CarbonImmutable::now()->getTimestamp());
            $this->assertNotNull($claim);
            $this->assertTrue(AccessCheck::decidePlatform($claim, 'signin.repair')->allowed);
            $this->assertSame([true, 'signin.repair'], [$this->entries[array_key_last($this->entries)]['allowed'] ?? null, $this->entries[array_key_last($this->entries)]['ability'] ?? null]);   // steht im Protokoll
            $this->assertFalse(AccessCheck::decidePlatform($claim, 'platform.manage')->allowed);
            $this->assertEquals($claim->expiresAt, $claim->entries[0]->validUntil);   // nie länger als der Claim
            $this->assertFalse(AccessCheck::decidePlatform(LocalClaim::forPlatform(self::EMERGENCY), 'signin.repair')->allowed);   // ohne zweiten Faktor

            $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-18', '--kuerzel' => 'ab', '--entfernen' => true])->assertSuccessful();
            $this->assertFalse(AccessCheck::decidePlatform($claim, 'signin.repair')->allowed);   // auch mit dem schon ausgestellten Claim
            $claim = AccessSession::platformClaim($request, self::EMERGENCY, CarbonImmutable::now()->getTimestamp());
            $this->assertNotNull($claim);
            $this->assertSame([], $claim->entries);
            $this->assertFalse(AccessCheck::decidePlatform($claim, 'signin.repair')->allowed);
        }

        $id = self::platformRole(self::PERSON, 'moderation');
        DB::table('access_platform_assignments')->where('id', $id)->update(['valid_until' => '2999-12-31 00:00:00']);
        $this->expectException(InvalidRoleClaim::class);
        LocalClaim::forPlatform(self::PERSON);
    }

    /** MX10: Die Seite ändert die feste Rolle nicht, und sie wirkt nur, solange das Konto ein Notfallkonto ist. */
    public function test_emergency_role_is_fixed_and_narrow(): void
    {
        $id = EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $request = $this->signedIn(self::ADMIN, 'ident');
        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin'));
        self::refused(fn () => PlatformAssignments::revoke($id, self::ADMIN, true));
        self::refused(fn () => PlatformAssignments::review($id, self::ADMIN, true));

        DB::table('access_platform_assignments')->where('id', $id)->update(['subject' => self::PERSON]);
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);   // auch ohne Ident
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));

        foreach (['platform_admin', 'moderation', 'user_admin', 'gibt_es_nicht'] as $role) {
            config(['eduksx.access_platform.emergency_role' => $role]);
            $this->assertNotSame([], EmergencyRole::problems(), $role);
            $this->assertNull(EmergencyRole::role());
        }
    }

    /** MX8: Externe mit fachlicher Rolle melden sich in `mixed` lokal an, mit zweitem Faktor und kurzer Leerlaufzeit. */
    public function test_privileged_external_may_sign_in_locally(): void
    {
        self::mode('mixed');
        $user = new GenericUser(['id' => self::PERSON, 'external' => true, 'privileged' => true]);
        self::platformRole(self::PERSON, 'moderation');
        $this->assertTrue(AuthMode::allowsLocal($user));
        $this->assertTrue(AuthMode::requiresSecondFactor($user));
        $this->assertFalse(AuthMode::requiresSecondFactor(new GenericUser(['id' => self::ADMIN, 'external' => true, 'privileged' => false])));
        self::insert(self::ORG, self::ADMIN, 'org_admin');   // das Modul meldet nichts, der Core kennt die Rolle
        $this->assertTrue(AuthMode::requiresSecondFactor(new GenericUser(['id' => self::ADMIN, 'external' => true, 'privileged' => false])));
        $this->assertTrue(LocalStanding::externalWithRole(self::PERSON));

        $request = $this->signedIn(self::PERSON);
        $request->session()->put([SessionTimeout::STARTED => now()->getTimestamp(), SessionTimeout::SEEN => now()->subMinutes(31)->getTimestamp()]);
        $this->assertSame(302, (new SessionTimeout)->handle($request, fn () => response('ok'))->getStatusCode());

        $id = self::platformRole(self::PERSON, 'user_admin');
        $this->assertFalse(AuthMode::allowsLocal($user));
        DB::table('access_platform_assignments')->where('id', $id)->delete();
        BesideAccounts::$other = true;
        $this->assertFalse(AuthMode::allowsLocal($user));
        BesideAccounts::$other = false;
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertFalse(AuthMode::allowsLocal($user));
    }

    /** MX16: Zugriffe nennen die Quelle; die lokale Anmeldung eines verknüpften Kontos steht im Protokoll. */
    public function test_log_names_the_source(): void
    {
        self::platformRole(self::PERSON, 'moderation');
        $request = $this->signedIn(self::PERSON);
        $claim = AccessSession::platformClaim($request, self::PERSON, CarbonImmutable::now()->getTimestamp());
        AccessCheck::decidePlatform($claim, 'proposals.moderate');
        $this->assertSame('local', $this->entries[array_key_last($this->entries)]['source'] ?? null);

        IdentityLinks::link(self::identity(), self::PERSON);
        AuthMode::localLoginSucceeded(new GenericUser(['id' => self::PERSON]));
        $this->assertSame(1, self::logged('auth.local_login_linked'));
    }
}
