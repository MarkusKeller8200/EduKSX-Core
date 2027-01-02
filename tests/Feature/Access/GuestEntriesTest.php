<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Access\GuestEntries;
use EduKSX\Core\Access\GuestSession;
use EduKSX\Core\Access\GuestStep;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Zusätzlicher Code in der Sitzung ({@see GuestStep}) und die einzige Ausnahme für besonders schützenswerte Angaben im
 * Zugang ohne Konto ({@see GuestEntries}; EduKSX-Architektur KONZEPT-IDENT UT9 a bis h; Core #570). Jeder Test nennt die
 * Bedingung, die er belegt. Nur erfundene Referenzen.
 */
final class GuestEntriesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const ONE = '0193a1b2-0000-7000-8000-0000000acc01';

    private const TWO = '0193a1b2-0000-7000-8000-0000000acc02';

    private const THREE = '0193a1b2-0000-7000-8000-0000000acc03';

    private const NO_RIGHT = '0193a1b2-0000-7000-8000-0000000acc04';

    private const OTHER_CLASS = '0193a1b2-0000-7000-8000-0000000acc05';

    private const CHILD = '0193a1b2-0000-7000-8000-0000000000d1';

    private const SCOPES = ['transition' => 't-2027', 'sending_organization' => 'so-1', 'transition_class' => 'tc-6a'];

    private const ABILITY = 'special_needs.write_own';

    /** Rückseite: lesen und drucken innerhalb der Klasse (#690) */
    private const CLASS_ABILITIES = ['special_needs.read_class', 'special_needs.print_class'];

    /** @var list<array<string, mixed>> */
    private array $audit = [];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'guest-access'] as $part) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$part);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.guest_access.enabled', true);
        $app['config']->set('eduksx.guest_access.sensitive_entry', true);
        $app['config']->set('eduksx.guest_access.hash_key', str_repeat('k', 40));
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessGates::register(fn (mixed $user): ?RoleClaim => $user instanceof GenericUser ? self::staff((string) $user->getAuthIdentifier()) : null);
        AccessAudit::using(function (array $entry): void {
            $this->audit[] = $entry;
        });
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override  Änderungen am gekennzeichneten Recht
     * @return array<string, mixed>
     */
    private static function manifest(array $override = []): array
    {
        $types = ['organization', 'transition', 'sending_organization', 'transition_class', 'pupil'];
        $plain = [
            'inheritable' => false, 'delegable' => false, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person', 'guest'],
            'sensitive' => false, 'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => $types, 'label' => 'Lernende erfassen',
        ];

        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.write' => $plain,
                GuestEntries::RIGHT => [...$plain, 'actors' => ['person'], 'label' => 'Erfassung ohne Konto freigeben'],
                self::ABILITY => [...$plain, 'actors' => ['guest'], 'sensitive' => true, 'approval' => true, 'label' => 'Förderbedarf erfassen',
                    'guest_entry' => ['purpose' => 'Übergabe an die aufnehmende Schule', 'fields' => ['support_kind']], ...$override],
            ],
            'roles' => ['sender' => ['pupils.write'], 'office' => [GuestEntries::RIGHT], 'clerk' => ['pupils.write']],
            'function_roles' => ['transition.teacher' => ['sender'], 'transition.administration_head' => ['sender'],
                'administration.head' => ['office'], 'administration.clerk' => ['clerk']],
        ];
    }

    private static function later(int $seconds): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addSeconds($seconds));
    }

    /**
     * @param  array<string, string>  $scopes
     * @return array{id: string, token: string}
     */
    private static function issue(string $role = 'transition.teacher', array $scopes = self::SCOPES, string $channel = GuestAccess::MAIL): array
    {
        return GuestAccess::issue(self::ORG, 'transition.teacher', $role, $scopes, CarbonImmutable::now('UTC')->addDays(30), 'uebertritt-2027', $channel);
    }

    /** @param  array{id: string, token: string}  $access */
    private static function open(array $access, string $channel = GuestAccess::SMS): GuestSession
    {
        $session = GuestAccess::redeem($access['token'], (string) GuestAccess::code(self::ORG, $access['id'], $channel));
        self::assertInstanceOf(GuestSession::class, $session);

        return $session;
    }

    private static function by(string $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }

    /** Claim der Schulverwaltung; {@see NO_RIGHT} hat eine Rolle ohne das Recht, {@see OTHER_CLASS} nur in einer andern Klasse. */
    private static function staff(string $id): RoleClaim
    {
        $scopes = $id === self::OTHER_CLASS ? ['transition_class' => 'tc-6b'] : ['organization' => self::ORG];
        $assignment = new Assignment(Assignment::PERSON, $id, self::ORG, $id === self::NO_RIGHT ? 'administration.clerk' : 'administration.head', [], $scopes, new DateTimeImmutable('@0'), null);
        $entries = LocalClaim::entries('0193a1b2-0000-7000-8000-00000000e001', $assignment, self::manifest()['function_roles']);
        $claim = (new ReflectionMethod(LocalClaim::class, 'issue'))->invoke(null, self::ORG, $id, RoleClaim::PERSON, $entries, null, null);
        self::assertInstanceOf(RoleClaim::class, $claim);

        return $claim;
    }

    private static function step(GuestSession $session, string $channel = GuestAccess::PHONE): void
    {
        self::later(61);
        self::assertTrue(GuestStep::confirm($session->id, self::ORG, (string) GuestStep::issue(self::ORG, $session->accessId, $channel)));
    }

    private static function claim(GuestSession $session): RoleClaim
    {
        return LocalClaim::forGuest($session->organizationId, $session->id, $session->accessId, $session->functionRole, $session->scopes, $session->expiresAt);
    }

    /**
     * @param  array<string, string>  $scopes
     * @param  list<string>  $records
     */
    private static function decide(GuestSession $session, array $scopes = self::SCOPES, array $records = [self::CHILD], string $ability = self::ABILITY): AccessDecision
    {
        return AccessCheck::decide(self::claim($session), new AccessRequest($ability, self::ORG, array_map(fn (string $id): array => [$id], $scopes), $records));
    }

    /** Freigegebener Zugang mit frisch bestätigter Sitzung. */
    private static function ready(): GuestSession
    {
        $access = self::issue();
        $batch = GuestEntries::request(self::ORG, [$access['id']], [self::ABILITY], self::by(self::ONE));
        self::assertSame(1, GuestEntries::confirm(self::ORG, $batch, self::by(self::TWO)));
        $session = self::open($access);
        self::step($session);

        return $session;
    }

    /** UT9: Mit allen Bedingungen gilt das Recht je Kind; der Zugriff steht mit dem Datensatz im Protokoll (f). */
    public function test_sending_teacher_may_enter_when_every_condition_holds(): void
    {
        $session = self::ready();
        $decision = self::decide($session);

        $this->assertTrue($decision->allowed, $decision->reason);
        $this->assertSame([$session->accessId], array_column($decision->paths, 'assignment'));
        $entry = end($this->audit);
        $this->assertIsArray($entry);
        $this->assertSame([true, self::ABILITY, [self::CHILD], true], [$entry['allowed'] ?? null, $entry['ability'] ?? null, $entry['records'] ?? null, $entry['sensitive'] ?? null]);
        $this->assertTrue(self::decide($session, ability: 'pupils.write')->allowed, 'gewöhnliche Rechte bleiben, wie sie sind');
    }

    /** UT9 (c, d, e, g, i, k, m), #690: Lesen und drucken innerhalb der Klasse gelten unter denselben Bedingungen, je Kind und je Abruf protokolliert. */
    public function test_reading_and_printing_within_the_class(): void
    {
        $manifest = self::manifest();
        foreach (self::CLASS_ABILITIES as $ability) {
            $manifest['abilities'][$ability] = [...$manifest['abilities'][self::ABILITY], 'label' => 'Rückseite der Klasse'];
        }
        $this->assertSame([], AccessManifest::problems($manifest));
        config(['eduksx.access' => $manifest]);

        $old = self::ready();   // nur mit dem Recht zum Erfassen freigegeben
        $access = self::issue();
        $session = self::open($access);
        self::step($session);
        $batch = GuestEntries::request(self::ORG, [$access['id']], self::CLASS_ABILITIES, self::by(self::ONE));
        foreach (self::CLASS_ABILITIES as $ability) {
            $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($old, ability: $ability)->reason, 'eine ältere Freigabe wächst nicht mit');
            $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($session, ability: $ability)->reason, 'erst eine Person');
        }
        $this->assertSame(1, GuestEntries::confirm(self::ORG, $batch, self::by(self::TWO)));
        foreach (self::CLASS_ABILITIES as $ability) {
            $this->assertSame(AccessDecision::RECORDS_MISSING, self::decide($session, records: [self::CHILD, '0193a1b2-0000-7000-8000-0000000000d2'], ability: $ability)->reason);
            $this->assertFalse(self::decide($session, ['transition_class' => 'tc-6b'] + self::SCOPES, ability: $ability)->allowed);
            $this->assertSame([], AccessCheck::scopes(self::claim($session), new AccessRequest($ability, self::ORG), array_keys(self::SCOPES)), 'nie als Liste');
            $this->audit = [];
            $this->assertTrue(self::decide($session, ability: $ability)->allowed);
            $this->assertTrue(self::decide($session, ability: $ability)->allowed);
            $this->assertSame([[true, $ability, [self::CHILD]], [true, $ability, [self::CHILD]]],
                array_map(fn (array $entry): array => [$entry['allowed'] ?? null, $entry['ability'] ?? null, $entry['records'] ?? null], $this->audit), 'jeder Abruf');
        }
        $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($session)->reason, 'erfassen ist ein eigenes Recht');
        self::later(901);
        foreach (self::CLASS_ABILITIES as $ability) {
            $this->assertSame(AccessDecision::STEP_UP, self::decide($session, ability: $ability)->reason, 'nur in den 15 Minuten');
        }
    }

    /** UT9 (f), E68: Ohne angeschlossenes Protokoll kein Zugriff. */
    public function test_without_audit_no_access(): void
    {
        $session = self::ready();
        AccessAudit::using(function (array $entry): void {
            throw new LogicException('Protokoll nicht erreichbar');
        });

        $this->assertSame(AccessDecision::AUDIT_UNAVAILABLE, self::decide($session)->reason);
    }

    /** UT9 (g): Vorgabe ist aus; ohne Schalter und ohne Freigabe bleibt es bei E44. */
    public function test_default_is_off(): void
    {
        $defaults = require __DIR__.'/../../../config/eduksx.php';
        $this->assertFalse($defaults['guest_access']['sensitive_entry']);

        $session = self::open(self::issue());
        self::step($session);
        $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($session)->reason);

        $session = self::ready();
        config(['eduksx.guest_access.sensitive_entry' => false]);
        $this->assertSame(AccessDecision::ACTOR, self::decide($session)->reason);
        $this->expectException(LogicException::class);
        GuestEntries::request(self::ORG, [$session->accessId], [self::ABILITY], self::by(self::ONE));
    }

    /** UT9 (c): Genau ein Kind je Anfrage, nie eine Liste und nie eine Abfrage über Geltungsbereiche. */
    public function test_only_one_child_per_request(): void
    {
        $session = self::ready();
        foreach ([[], [self::CHILD, '0193a1b2-0000-7000-8000-0000000000d2'], ['Muster']] as $records) {
            $this->assertSame(AccessDecision::RECORDS_MISSING, self::decide($session, records: $records)->reason);
        }
        $this->assertSame([], AccessCheck::scopes(self::claim($session), new AccessRequest(self::ABILITY, self::ORG), array_keys(self::SCOPES)));
    }

    /** UT9 (a): Nur die eigene Klasse in diesem Übertritt. */
    public function test_only_the_own_class(): void
    {
        $session = self::ready();
        $this->assertFalse(self::decide($session, ['transition_class' => 'tc-6b'] + self::SCOPES)->allowed);
        $this->assertFalse(self::decide($session, ['transition' => 't-2026'] + self::SCOPES)->allowed);
        $this->assertFalse(self::decide($session, ['transition_class' => 'tc-6a'])->allowed, 'ein nicht genannter Geltungsbereich verweigert');
    }

    /** UT9 (d): Ohne frischen Code über einen zweiten Kanal bleibt das Recht aus; nach 15 Minuten und in jeder andern Sitzung auch. */
    public function test_fresh_code_over_a_second_channel_is_needed(): void
    {
        $access = self::issue();
        GuestEntries::confirm(self::ORG, GuestEntries::request(self::ORG, [$access['id']], [self::ABILITY], self::by(self::ONE)), self::by(self::TWO));
        $session = self::open($access);
        $this->assertSame(AccessDecision::STEP_UP, self::decide($session)->reason, 'auch kurz nach der Anmeldung');
        $this->assertTrue(AccessCheck::shows(self::claim($session), new AccessRequest(self::ABILITY, self::ORG, array_map(fn (string $id): array => [$id], self::SCOPES), [self::CHILD])));

        // E-Mail ist die Adresse des Links: bestätigt die Sitzung, genügt hier aber nicht
        $codeId = (string) GuestStep::request($session->id, self::ORG, GuestAccess::MAIL);
        $this->assertTrue(GuestStep::confirm($session->id, self::ORG, (string) GuestStep::draw($codeId)));
        $this->assertNotNull(GuestStep::confirmedUntil($session->id, self::ORG));
        $this->assertNull(GuestStep::confirmedUntil($session->id, self::ORG, true));
        $this->assertSame(AccessDecision::STEP_UP, self::decide($session)->reason);

        self::step($session, GuestAccess::IN_PERSON);
        $this->assertTrue(self::decide($session)->allowed);
        $other = self::open($access);
        $this->assertSame(AccessDecision::STEP_UP, self::decide($other)->reason, 'nur in dieser Sitzung');
        self::later(899);
        $this->assertTrue(self::decide($session)->allowed);
        self::later(2);
        $this->assertSame(AccessDecision::STEP_UP, self::decide($session)->reason);
    }

    /** UT9 (d): SMS und Telefon können zur selben Nummer führen und gelten nicht als zwei Kanäle. */
    public function test_phone_is_no_second_channel_for_a_link_by_sms(): void
    {
        $session = self::open(self::issue(channel: GuestAccess::SMS), GuestAccess::MAIL);
        self::step($session, GuestAccess::PHONE);
        $this->assertNull(GuestStep::confirmedUntil($session->id, self::ORG, true));
        self::step($session, GuestAccess::IN_PERSON);
        $this->assertNotNull(GuestStep::confirmedUntil($session->id, self::ORG, true));
    }

    /** UT9 (g), E43: Eine zweite Person bestätigt, gesammelt je Klasse; jede Lehrperson ist einzeln ablehnbar, alles steht im Protokoll. */
    public function test_second_person_confirms_and_may_decline_each_teacher(): void
    {
        [$one, $two] = [self::issue(), self::issue()];
        $batch = GuestEntries::request(self::ORG, [$one['id'], $two['id']], [self::ABILITY], self::by(self::ONE));
        $this->assertSame([$one['id'], $two['id']], array_column(GuestEntries::open(self::ORG), 'guest_access_id'));
        foreach ([self::ONE, strtoupper(self::ONE)] as $same) {
            try {
                GuestEntries::confirm(self::ORG, $batch, self::by($same));
                $this->fail('Dieselbe Person darf nicht bestätigen.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, DB::table('guest_access_entries')->where('state', 'active')->count());

        $this->assertSame(1, GuestEntries::confirm(self::ORG, $batch, self::by(self::TWO), [$two['id']]));
        $this->assertSame(['active', 'declined'], DB::table('guest_access_entries')->orderBy('id')->pluck('state')->all());
        $this->assertSame([], GuestEntries::open(self::ORG));
        $this->assertSame(0, GuestEntries::confirm(self::ORG, $batch, self::by(self::THREE)), 'schon entschieden');
        $log = DB::table('security_events')->where('action', 'like', 'guest_access.entry_%')->orderBy('id')->get();
        $this->assertSame([['guest_access.entry_requested', self::ONE], ['guest_access.entry_requested', self::ONE], ['guest_access.entry_confirmed', self::TWO], ['guest_access.entry_declined', self::TWO]],
            $log->map(fn (object $row): array => [$row->action, $row->actor_id])->all());

        $this->assertTrue(GuestEntries::end(self::ORG, $one['id'], new Actor('user', self::ONE)));
        $this->assertFalse(GuestEntries::end(self::ORG, $one['id'], new Actor('user', self::ONE)));
    }

    /** UT9 (a, b, g): Andere Rollen, andere Klassen, ungekennzeichnete Rechte und Handelnde ohne Konto weist der Antrag ab; es entsteht nichts. */
    public function test_request_refuses_what_does_not_fit(): void
    {
        $teacher = self::issue()['id'];
        $cases = [
            [[self::issue('transition.administration_head')['id']], [self::ABILITY], self::by(self::ONE)],
            [[$teacher, self::issue(scopes: ['transition_class' => 'tc-6b'] + self::SCOPES)['id']], [self::ABILITY], self::by(self::ONE)],
            [[self::issue(scopes: ['pupil' => 'p-1'])['id']], [self::ABILITY], self::by(self::ONE)],
            [[$teacher], ['pupils.write'], self::by(self::ONE)],
            [[$teacher], [], self::by(self::ONE)],
            [[], [self::ABILITY], self::by(self::ONE)],
            [['keine-uuid'], [self::ABILITY], self::by(self::ONE)],
        ];
        foreach ($cases as $index => [$ids, $abilities, $by]) {
            try {
                GuestEntries::request(self::ORG, $ids, $abilities, $by);
                $this->fail("Fall {$index} hätte abgewiesen werden müssen.");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, DB::table('guest_access_entries')->count());
        GuestEntries::request(self::ORG, [$teacher], [self::ABILITY], self::by(self::ONE));
        $this->expectException(InvalidArgumentException::class);
        GuestEntries::request(self::ORG, [$teacher], [self::ABILITY], self::by(self::ONE));
    }

    /** UT9 (g), E43: Beide Personen brauchen das Recht, in dieser Organisation und in der Klasse des Zugangs. */
    public function test_both_persons_need_the_right(): void
    {
        $teacher = self::issue()['id'];
        $batch = GuestEntries::request(self::ORG, [$teacher], [self::ABILITY], self::by(self::ONE));
        $foreign = '0193a1b2-0000-7000-8000-00000000a002';
        $refused = 0;
        foreach ([self::NO_RIGHT, self::OTHER_CLASS] as $id) {
            foreach ([fn () => GuestEntries::confirm(self::ORG, $batch, self::by($id)), fn () => GuestEntries::request(self::ORG, [self::issue()['id']], [self::ABILITY], self::by($id))] as $call) {
                try {
                    $call();
                } catch (AuthorizationException) {
                    $refused++;
                }
            }
        }
        try {
            GuestEntries::request($foreign, [$teacher], [self::ABILITY], self::by(self::ONE));
        } catch (AuthorizationException) {
            $refused++;
        }
        $this->assertSame(5, $refused);
        $this->assertSame(0, GuestEntries::confirm($foreign, $batch, self::by(self::TWO)));
        $this->assertSame(['requested'], DB::table('guest_access_entries')->pluck('state')->all());
    }

    /** UT9 (b): Ändert sich das Recht im Manifest (z. B. mehr Felder), gilt die Freigabe nicht mehr. */
    public function test_changed_ability_needs_a_new_confirmation(): void
    {
        $session = self::ready();
        config(['eduksx.access' => self::manifest(['guest_entry' => ['purpose' => 'Übergabe an die aufnehmende Schule', 'fields' => ['support_kind', 'diagnosis']]])]);

        $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($session)->reason);
    }

    /** UT9 (h): Die Freigabe endet mit dem Zugang; ein neuer Zugang beginnt ohne. Gelöscht wird sie mit dem Zugang. */
    public function test_release_ends_with_the_access(): void
    {
        $session = self::ready();
        GuestAccess::revokePurpose(self::ORG, 'transition.teacher');
        $this->assertFalse(self::decide($session)->allowed);

        $fresh = self::open(self::issue());
        self::step($fresh);
        $this->assertSame(AccessDecision::GUEST_ENTRY, self::decide($fresh)->reason);
        $this->assertTrue(GuestAccess::forget(self::ORG, $session->accessId));
        $this->assertSame(0, DB::table('guest_access_entries')->count());
        $this->assertSame(1, DB::table('guest_access_steps')->count());
    }

    /** UT9 (g): Unbestätigte Anträge verfallen nach 14 Tagen; ein vergessenes Konto bleibt nirgends stehen. */
    public function test_open_requests_expire_and_accounts_are_forgotten(): void
    {
        $session = self::ready();
        $batch = GuestEntries::request(self::ORG, [self::issue()['id']], [self::ABILITY], self::by(self::ONE));
        self::later(14 * 86400);
        $this->assertSame(0, GuestEntries::confirm(self::ORG, $batch, self::by(self::TWO)));
        GuestAccess::purge();
        $this->assertSame(1, DB::table('guest_access_entries')->count());

        GuestEntries::request(self::ORG, [self::issue()['id']], [self::ABILITY], self::by(self::TWO));
        AccountReferences::forget(self::TWO);
        $row = DB::table('guest_access_entries')->get();
        $this->assertCount(1, $row, 'der offene Antrag fällt weg');
        $this->assertSame([$session->accessId, 'active', self::ONE], [$row[0]->guest_access_id, $row[0]->state, $row[0]->requested_by_id]);
        $this->assertTrue(AccountReferences::isForgotten($row[0]->decided_by_id));
    }

    /** UT9 (a, b, c, g), E44: Das Manifest lässt die Kennzeichnung nur in dieser einen Form zu. */
    #[DataProvider('invalidDefinitions')]
    public function test_manifest_allows_the_mark_in_one_form_only(array $override, string $rule): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertStringContainsString($rule, implode(' ', AccessManifest::problems(self::manifest($override))));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidDefinitions(): array
    {
        return [
            'privilegiert' => [['protection' => 'privileged'], 'UT9 b'],
            'nicht besonders schützenswert' => [['sensitive' => false, 'approval' => false], 'UT9 b'],
            'auch für Personen' => [['actors' => ['person', 'guest']], 'UT9 e'],
            'ohne Klasse im Übertritt' => [['scope_types' => ['organization']], 'UT9 a'],
            'ohne Felder' => [['guest_entry' => ['purpose' => 'Übergabe', 'fields' => []]], 'UT9 b'],
            'ohne Zweck' => [['guest_entry' => ['fields' => ['support_kind']]], 'UT9 b'],
            'kein Feldschlüssel' => [['guest_entry' => ['purpose' => 'Übergabe', 'fields' => ['Art der Förderung']]], 'UT9 b'],
        ];
    }

    /** UT9 (b, c, g): Nie in einer Modulrolle, nie als Liste oder Export. */
    public function test_mark_is_never_granted_by_a_role_or_used_for_lists(): void
    {
        $manifest = self::manifest();
        $manifest['roles']['sender'][] = self::ABILITY;
        $this->assertStringContainsString('UT9 g', implode(' ', AccessManifest::problems($manifest)));

        foreach (['list', 'search', 'print', 'export', 'read', 'write_class', 'delete_class', 'export_class', 'list_class'] as $action) {
            $manifest = self::manifest();
            $manifest['abilities']['special_needs.'.$action] = $manifest['abilities'][self::ABILITY];
            $this->assertStringContainsString('UT9 c', implode(' ', AccessManifest::problems($manifest)));
        }
    }

    /** F145 e: Der zusätzliche Code gilt einmal und nur kurz; Fehlversuche sperren den Zugang und beenden die Sitzung. */
    public function test_additional_code_is_single_use_and_counts_failures(): void
    {
        config(['eduksx.guest_access.lock_after' => 3]);
        $access = self::issue();
        $session = self::open($access);
        $this->assertFalse(GuestStep::confirm($session->id, self::ORG, 'ABCDEFGH'), 'ohne offenen Code');
        $codeId = (string) GuestStep::request($session->id, self::ORG, GuestAccess::SMS);
        $this->assertNull(GuestStep::request($session->id, self::ORG, GuestAccess::SMS), 'kein zweiter Code in derselben Minute');
        $code = (string) GuestStep::draw($codeId);
        $this->assertNull(GuestAccess::draw($codeId), 'getrennte Codes');
        $this->assertTrue(GuestStep::confirm($session->id, self::ORG, strtolower($code)));
        $this->assertFalse(GuestStep::confirm($session->id, self::ORG, $code), 'einmal');
        $this->assertNull(GuestStep::draw($codeId));
        $this->assertStringNotContainsString($code, (string) json_encode([DB::table('guest_access_steps')->get(), DB::table('security_events')->get()]));

        self::later(61);
        $late = (string) GuestStep::issue(self::ORG, $access['id'], GuestAccess::PHONE, new Actor('user', self::ONE));
        self::later(601);
        $this->assertFalse(GuestStep::confirm($session->id, self::ORG, $late), 'abgelaufen');
        GuestStep::issue(self::ORG, $access['id'], GuestAccess::PHONE);
        foreach ([1, 2, 3] as $n) {
            $this->assertFalse(GuestStep::confirm($session->id, self::ORG, 'FALSCH00'));
        }
        $this->assertNull(GuestAccess::session($session->id));
        $this->assertNull(GuestStep::confirmedUntil($session->id, self::ORG));
        self::later(61);
        $this->assertNull(GuestStep::issue(self::ORG, $access['id'], GuestAccess::PHONE), 'gesperrt');
        self::later(2 * 86400);
        GuestAccess::purge();
        $this->assertSame(0, DB::table('guest_access_steps')->count());
    }

    /** F145 e: Ein in einer Sitzung angeforderter Code gilt nur dort; unzulässige Kanäle werden abgewiesen. */
    public function test_requested_code_belongs_to_its_session(): void
    {
        $access = self::issue();
        $one = self::open($access);
        self::later(61);
        $two = self::open($access);
        $code = (string) GuestStep::draw((string) GuestStep::request($one->id, self::ORG, GuestAccess::SMS));
        $this->assertFalse(GuestStep::confirm($two->id, self::ORG, $code));
        $this->assertTrue(GuestStep::confirm($one->id, self::ORG, $code));
        $this->assertNull(GuestStep::request($one->id, '0193a1b2-0000-7000-8000-00000000a002', GuestAccess::SMS));

        foreach ([fn () => GuestStep::request($one->id, self::ORG, GuestAccess::PHONE), fn () => GuestStep::issue(self::ORG, $access['id'], GuestAccess::MAIL)] as $call) {
            try {
                $call();
                $this->fail('Kanal wurde angenommen.');
            } catch (InvalidArgumentException) {
            }
        }
    }
}
