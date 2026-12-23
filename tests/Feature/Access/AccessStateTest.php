<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ClaimEntry;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;

/**
 * Lokaler Sperr- und Sicherheitsversionsstand (docs/KONZEPT-ROLLEN.md «Claim und Entzug», «Abgrenzung Ident und
 * Core»). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessStateTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const SUB = '312845729384756201';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $changes  [Art, Wirkung, ID]
     * @return array<string, mixed>
     */
    private static function event(int $version, array $changes, string $organization = self::ORG, string $module = 'registry'): array
    {
        return [
            'organization_id' => $organization,
            'module' => $module,
            'security_version' => $version,
            'changes' => array_map(fn (array $c): array => ['kind' => $c[0], 'effect' => $c[1], 'id' => $c[2]], $changes),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $entries  [Art, Wirkung, ID, Version]
     * @return array<string, mixed>
     */
    private static function state(int $version, array $entries = [], ?int $since = null, string $configuration = '42'): array
    {
        $state = [
            'organization_id' => self::ORG,
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => $configuration,
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => $since === null,
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => $e[3], 'effective_at' => '2026-12-17T22:30:00Z'], $entries),
        ];

        return $since === null ? $state : $state + ['since' => $since];
    }

    private static function claim(?string $sid = null): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        $claims['eduksx_roles']['modules']['registry'][0]['delegated'] = true;
        $claims['eduksx_roles']['modules']['registry'][0]['delegated_from'] = 'a-99';
        $claims['eduksx_roles']['modules']['registry'][0]['assignment'] = 'a-40';
        if ($sid !== null) {
            $claims['sid'] = $sid;
        }

        return RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
    }

    /** R38: Ohne lokalen Stand gilt er als veraltet; es ist nichts gesperrt. */
    public function test_without_state_is_stale(): void
    {
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertNull(AccessState::securityVersion(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
    }

    /** E52: Der vollständige Stand aus dem Abgleich wird übernommen; die Beispiele aus dem Architektur-Repo passen. */
    public function test_complete_state_is_taken_over(): void
    {
        $state = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/access-state/valid/vollstaendiger-stand.json'), flags: JSON_THROW_ON_ERROR);

        $this->assertTrue(AccessState::applyState($state));
        $this->assertSame(118, AccessState::securityVersion(self::ORG));
        $this->assertSame('42', AccessState::configurationVersion(self::ORG));
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-31'));
        $this->assertFalse(AccessState::isBlocked(self::OTHER, AccessState::ACCOUNT, self::SUB), 'R22: nie über Organisationen hinweg');
    }

    /** E52: Ein vollständiger Stand ersetzt die bisherigen Einträge. */
    public function test_complete_state_replaces_entries(): void
    {
        AccessState::applyState(self::state(5, [['assignment', 'locked', 'a-1', 5]]));
        AccessState::applyState(self::state(9, [['assignment', 'revoked', 'a-2', 9]]));

        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-1'));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-2'));
        $this->assertSame(1, DB::table('access_state_entries')->count());
    }

    /** E52: Änderungen seit einer Version schliessen an den lokalen Stand an; eine Aufhebung hebt die Sperre auf. */
    public function test_changes_since_are_applied(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 5]]));

        $this->assertTrue(AccessState::applyState(self::state(7, [['account', 'unlocked', self::SUB, 6], ['role', 'revoked', 'pedagogy.teacher', 7]], since: 5, configuration: '43')));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ROLE, 'pedagogy.teacher'));
        $this->assertSame(7, AccessState::securityVersion(self::ORG));
        $this->assertSame('43', AccessState::configurationVersion(self::ORG));
    }

    /** E52: Schliesst die Antwort nicht an den lokalen Stand an, wird nichts übernommen (vollständigen Stand holen). */
    public function test_changes_that_do_not_connect_are_refused(): void
    {
        AccessState::applyState(self::state(5));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(200));

        $this->assertFalse(AccessState::applyState(self::state(9, [['account', 'locked', self::SUB, 9]], since: 7)));
        $this->assertSame(5, AccessState::securityVersion(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isStale(self::ORG), 'eine abgelehnte Antwort gilt nicht als Abgleich');
    }

    /** R39: Der Stand geht nie zurück; eine ältere Antwort hebt keine Sperre auf. */
    public function test_older_state_never_lifts_a_block(): void
    {
        AccessState::applyState(self::state(9, [['account', 'locked', self::SUB, 9]]));

        $this->assertFalse(AccessState::applyState(self::state(8)));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(9, AccessState::securityVersion(self::ORG));
    }

    /** R39: Ein vollständiger Stand, der eine schon gemeldete neuere Sperre noch nicht kennt, hebt sie nicht auf. */
    public function test_complete_state_keeps_newer_blocks_from_events(): void
    {
        AccessState::applyState(self::state(5));
        AccessState::applyEvent(self::event(7, [['account', 'locked', self::SUB]]));

        $this->assertFalse(AccessState::applyState(self::state(6, [['assignment', 'locked', 'a-1', 6]])));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-1'));
        $this->assertTrue(AccessState::isStale(self::ORG), 'die Lücke bleibt offen');

        $this->assertTrue(AccessState::applyState(self::state(7, [['account', 'locked', self::SUB, 7]])));
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-1'));
    }

    /** R38: Eine alte (zwischengespeicherte) oder vordatierte Antwort gilt nicht als Abgleich. */
    public function test_outdated_answer_is_not_a_sync(): void
    {
        foreach (['2026-12-17T22:28:59Z', '2026-12-17T22:32:01Z'] as $generatedAt) {
            $state = self::state(5, [['account', 'locked', self::SUB, 5]]);
            $state['generated_at'] = $generatedAt;

            $this->assertFalse(AccessState::applyState($state));
        }
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
    }

    /** E52: Führt Ident den Stand, schreibt der Core nie selbst; der Schalter «lokal» gilt nur ohne Adresse von Ident. */
    public function test_record_is_refused_outside_local_operation(): void
    {
        config(['eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => 'https://ident.example']);
        $this->assertFalse(AccessState::local());
        $this->assertTrue(AccessState::isStale(self::ORG));

        $this->expectException(LogicException::class);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::SUB);
    }

    /** R34: Eine Antwort, die nicht der Form entspricht oder für ein anderes Modul gilt, wird abgewiesen. */
    public function test_invalid_state_is_rejected(): void
    {
        $state = self::state(5);
        $state['module'] = 'glossary';
        try {
            AccessState::applyState($state);
            $this->fail('Fremdes Modul hätte abgewiesen werden müssen.');
        } catch (InvalidArgumentException) {
            $this->assertNull(AccessState::securityVersion(self::ORG));
        }
        unset($state['entries']);
        $this->expectException(InvalidSchemaData::class);
        AccessState::applyState($state);
    }

    /** R38: Der Stand veraltet, wenn der letzte erfolgreiche Abgleich mehr als 2 Minuten zurückliegt. */
    public function test_state_becomes_stale_after_two_minutes(): void
    {
        AccessState::applyState(self::state(5));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:33:00Z'));
        $this->assertFalse(AccessState::isStale(self::ORG));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:33:01Z'));
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertTrue(AccessState::applyState(self::state(5, since: 5)));
        $this->assertFalse(AccessState::isStale(self::ORG));
    }

    /** R18, E52: Eine Meldung von Ident wirkt sofort; die Sicherheitsversion steigt lückenlos. */
    public function test_event_takes_effect_immediately(): void
    {
        AccessState::applyState(self::state(5));

        $this->assertSame(AccessState::APPLIED, AccessState::applyEvent(self::event(6, [['assignment', 'locked', 'a-31'], ['account', 'locked', self::SUB]])));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-31'));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(6, AccessState::securityVersion(self::ORG));
        $this->assertFalse(AccessState::isStale(self::ORG));
    }

    /** E52: Core hängt sich an das S4-Ereignis `ident.access.changed`, wenn der Baustein ein ist. */
    public function test_listens_to_platform_event(): void
    {
        AccessState::applyState(self::state(5));
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e1', AccessState::EVENT, 'https://ident.example', '2026-12-17T22:30:00Z', null, self::event(6, [['module', 'locked', 'registry']]));
        Event::dispatch($event->eventName(), $event);

        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::MODULE, 'registry'));
    }

    /** E52: Eine Lücke in der Versionsfolge: Die Sperre wirkt trotzdem, der Stand ist veraltet, bis der Abgleich sie schliesst. */
    public function test_gap_blocks_and_marks_state_stale(): void
    {
        AccessState::applyState(self::state(5));

        $this->assertSame(AccessState::GAP, AccessState::applyEvent(self::event(8, [['account', 'locked', self::SUB]])));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(5, AccessState::securityVersion(self::ORG), 'lückenlos bekannt ist nur Version 5');
        $this->assertTrue(AccessState::isStale(self::ORG));

        // die fehlende Meldung trifft verspätet ein: Die neuere Sperre bleibt, die Lücke bleibt bis zum Abgleich
        $this->assertSame(AccessState::GAP, AccessState::applyEvent(self::event(6, [['account', 'unlocked', self::SUB]])));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isStale(self::ORG));

        $this->assertTrue(AccessState::applyState(self::state(8, [['account', 'locked', self::SUB, 8]], since: 6)));
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertSame(8, AccessState::securityVersion(self::ORG));
    }

    /** S4: Alte und doppelte Meldungen ändern nichts; Meldungen für ein anderes Modul auch nicht. */
    public function test_old_and_foreign_events_are_ignored(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 5]]));

        $this->assertSame(AccessState::IGNORED, AccessState::applyEvent(self::event(5, [['account', 'unlocked', self::SUB]])));
        $this->assertSame(AccessState::IGNORED, AccessState::applyEvent(self::event(6, [['account', 'unlocked', self::SUB]], module: 'glossary')));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(5, AccessState::securityVersion(self::ORG));
    }

    /** R34: Eine nicht lesbare Meldung gibt nichts frei; der Stand der Organisation gilt als lückenhaft. */
    public function test_invalid_event_marks_state_stale(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 5]]));
        $invalid = [
            self::event(6, [['account', 'frei', self::SUB]]),
            self::event(6, [['configuration', 'locked', '43']]),
            self::event(6, [['account', 'unlocked', 'person@schule.example']]),
            self::event(6, []),
            ['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => '6', 'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => self::SUB]]],
        ];
        foreach ($invalid as $data) {
            $this->assertSame(AccessState::INVALID, AccessState::applyEvent($data));
        }

        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(5, AccessState::securityVersion(self::ORG));
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertSame(AccessState::INVALID, AccessState::applyEvent(['organization_id' => 'keine-uuid']));
    }

    /** R30: Eine neue Konfigurationsversion aus der Meldung wird geführt. */
    public function test_event_carries_configuration_version(): void
    {
        AccessState::applyState(self::state(118));
        $event = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/event/valid/access-changed-konfiguration.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(AccessState::EVENT, $event['type']);
        $this->assertSame(AccessState::APPLIED, AccessState::applyEvent($event['data']));
        $this->assertSame('43', AccessState::configurationVersion(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::CONFIGURATION, '43'));
    }

    /** R44, E52: Im lokalen Betrieb schreibt der lokale Baustein unmittelbar; der Stand veraltet nie. */
    public function test_local_operation_records_directly(): void
    {
        config(['eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => null]);

        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertSame(1, AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::SUB));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(2, AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::SUB));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertSame(3, AccessState::record(self::ORG, AccessState::CONFIGURATION, 'replaced', '7'));
        $this->assertSame('7', AccessState::configurationVersion(self::ORG));

        $this->expectException(InvalidArgumentException::class);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'replaced', self::SUB);
    }

    /** R18, R38: Einträge des Claims mit gesperrter Zuweisung, Quellrolle oder Quellzuweisung einer Delegation entfallen. */
    public function test_allowed_drops_blocked_entries(): void
    {
        $claim = self::claim();
        $this->assertCount(4, AccessState::allowed($claim));

        AccessState::applyState(self::state(3, [['assignment', 'revoked', 'a-23', 1], ['role', 'locked', 'pedagogy.class_teacher', 2], ['assignment', 'locked', 'a-99', 3], ['guest_session', 'revoked', 'a-17', 3]]));

        $this->assertSame([], array_map(fn (ClaimEntry $e): string => $e->assignment.' '.$e->role, AccessState::allowed($claim)));

        AccessState::applyState(self::state(4, [['assignment', 'revoked', 'a-23', 1]]));
        $this->assertSame(['a-40 reader', 'a-17 class_teacher'], array_map(fn (ClaimEntry $e): string => $e->assignment.' '.$e->role, AccessState::allowed($claim)));
    }

    /** E56: Eine gesperrte oder entzogene Gastsitzung (`sid`) gilt nie; andere Sitzungen sind nicht betroffen. */
    public function test_allowed_is_empty_for_blocked_guest_session(): void
    {
        AccessState::applyState(self::state(1, [['guest_session', 'revoked', 's-7', 1]]));

        $this->assertSame([], AccessState::allowed(self::claim('s-7')));
        $this->assertCount(4, AccessState::allowed(self::claim('s-8')));
        $this->assertCount(4, AccessState::allowed(self::claim()));
        $this->assertSame('s-7', self::claim('s-7')->sessionId);
    }

    /** E56, R29: Weicht die Version im Claim von der bekannten Konfigurationsversion ab, gilt das Token nicht mehr. */
    public function test_allowed_is_empty_when_configuration_version_differs(): void
    {
        $claim = self::claim();
        AccessState::applyState(self::state(1));
        $this->assertTrue(AccessState::versionMatches($claim));
        $this->assertCount(4, AccessState::allowed($claim));

        AccessState::applyEvent(self::event(2, [['configuration', 'replaced', '43']]));
        $this->assertFalse(AccessState::versionMatches($claim));
        $this->assertSame([], AccessState::allowed($claim));
    }

    /** E57: Aufgehobene Sperren und abgelöste Konfigurationsversionen fallen weg, sobald sie nicht mehr gebraucht werden. */
    public function test_lifted_blocks_and_old_versions_are_removed(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 4]]));
        AccessState::applyEvent(self::event(6, [['account', 'unlocked', self::SUB], ['configuration', 'replaced', '43']]));
        $this->assertSame(['configuration' => '43'], DB::table('access_state_entries')->pluck('entry_id', 'kind')->all());

        AccessState::applyEvent(self::event(7, [['configuration', 'replaced', '44']]));
        $this->assertSame(['configuration' => '44'], DB::table('access_state_entries')->pluck('entry_id', 'kind')->all());

        // bei einer Lücke bleibt die Aufhebung liegen, bis die lückenlose Version sie erreicht (sie schützt vor älteren Meldungen)
        AccessState::applyEvent(self::event(9, [['assignment', 'unlocked', 'a-1']]));
        $this->assertSame(2, DB::table('access_state_entries')->count());
        AccessState::applyState(self::state(9, [], since: 7, configuration: '44'));
        $this->assertSame(1, DB::table('access_state_entries')->count());
    }

    /** E57: Einträge gelöschter Konten und Organisationen werden vorgemerkt und fallen weg, sobald kein altes Token mehr gilt. */
    public function test_deleted_accounts_and_organizations_are_purged(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 4], ['assignment', 'locked', 'a-1', 5]]));
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e2', 'ident.user.deleted', 'https://ident.example', '2026-12-17T22:30:00Z', null, ['user_id' => '0193a1b2-0000-7000-8000-00000000b001', 'subject' => self::SUB]);
        Event::dispatch($event->eventName(), $event);

        $this->assertSame(0, AccessState::purge());
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB), 'die Sperre bleibt, solange ein altes Token gelten kann');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::PURGE_AFTER));
        $this->assertSame(1, AccessState::purge());
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-1'));

        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e3', 'ident.organization.deleted', 'https://ident.example', '2026-12-17T22:30:00Z', null, ['organization_id' => self::ORG]);
        Event::dispatch($event->eventName(), $event);
        $this->assertSame([], AccessState::organizations(), 'fällt sofort aus dem Abgleich');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::PURGE_AFTER));
        $this->assertSame(2, AccessState::purge());
        $this->assertNull(AccessState::securityVersion(self::ORG));
    }

    /** R18: Ist das Konto oder das Modul gesperrt, gilt kein Eintrag des Claims; nach Ablauf des Tokens ohnehin keiner. */
    public function test_allowed_is_empty_for_blocked_account_or_module(): void
    {
        $claim = self::claim();
        AccessState::applyState(self::state(1, [['account', 'locked', self::SUB, 1]]));
        $this->assertSame([], AccessState::allowed($claim));

        AccessState::applyState(self::state(2, [['module', 'locked', 'registry', 2]]));
        $this->assertSame([], AccessState::allowed($claim));

        AccessState::applyState(self::state(3, [['module', 'locked', 'glossary', 3]]));
        $this->assertCount(4, AccessState::allowed($claim));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(400));
        $this->assertSame([], AccessState::allowed($claim));
    }
}
