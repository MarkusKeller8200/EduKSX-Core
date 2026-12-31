<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessOrigin;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Geltungsbereiche per Verweis im Token (EduKSX-Architektur KONZEPT-IDENT IA14 und IA16, SP24, SP26; #561): Das Token
 * nennt weder Kind noch Beziehung, der Core löst sie über `v2/access-assignment` auf. Alle Angaben sind erfunden.
 */
final class ScopesByReferenceTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000c0193';

    /** @var list<array<string, mixed>> */
    private array $audit = [];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $ability = fn (array $override = []): array => [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
            'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class', 'pupil', 'relation'], 'label' => 'Recht',
        ], ...$override];
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => false, 'ident_url' => 'https://ident.example', 'token' => 'test-token-nur-fuer-tests']);
        $app['config']->set('eduksx.access', [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => [
                'pupils.read' => $ability(),
                'pupils.list' => $ability(['scope_types' => ['organization', 'class']]),
                'pupils.merge' => $ability(['step_up' => true]),
                'pupils.read_protected' => $ability(['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true]),
            ],
            'roles' => ['reader' => ['pupils.read', 'pupils.list', 'pupils.merge'], 'specialist' => ['pupils.read_protected']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['specialist']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        Http::preventStrayRequests();
        Cache::flush();
        AccessAudit::using(function (array $entry): void {
            $this->audit[] = $entry;
        });
        self::state(5);
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function state(int $version): void
    {
        AccessState::applyState(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => $version, 'configuration_version' => '42',
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'released' => ReleasedState::of(), 'entries' => []]);
    }

    /**
     * @param  list<array<string, mixed>>  $entries  Abweichungen je Eintrag; ohne Angabe der Verweis aus dem Beispiel des Schemas
     */
    private static function claim(array $entries = [[]], bool $secondFactor = false): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/verweis-einzelnes-kind.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        if ($secondFactor) {
            $claims['amr'] = ['pwd', 'mfa'];
            $claims['auth_time'] = $claims['iat'];
        }
        $example = $claims['eduksx_roles']['modules']['registry'][0];
        $claims['eduksx_roles']['modules']['registry'] = array_map(fn (array $entry): array => array_filter([...$example, ...$entry], fn (mixed $value): bool => $value !== null), $entries);

        return RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
    }

    /**
     * @param  array<string, string>  $scopes
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function origin(array $scopes = ['pupil' => 'kind-1'], array $override = []): array
    {
        $origin = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/access-assignment/valid/klassenlehrperson.json'), true, flags: JSON_THROW_ON_ERROR);

        return [...$origin, 'assignment' => 'a-17', 'scopes' => $scopes, ...$override];
    }

    /** @param  array<string, list<string>>  $scopes */
    private static function request(string $ability = 'pupils.read', array $scopes = ['pupil' => ['kind-1'], 'class' => ['class-3a']]): AccessRequest
    {
        return new AccessRequest($ability, self::ORG, $scopes, [self::RECORD]);
    }

    /** IA14: Die Zuweisung zu einem Kind wirkt nur für dieses Kind; Ident wird je Token einmal gefragt. */
    public function test_reference_works_only_for_this_pupil(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim();
        $this->assertTrue($claim->entries[0]->scopesByReference);
        $this->assertSame([], $claim->entries[0]->scopes);

        $decision = AccessCheck::decide($claim, self::request());
        $this->assertTrue($decision->allowed);
        $this->assertSame(['pupil' => 'kind-1'], $decision->paths[0]['scopes']);
        $this->assertFalse(AccessCheck::decide($claim, self::request(scopes: ['pupil' => ['kind-2'], 'class' => ['class-3a']]))->allowed);
        $this->assertTrue(AccessCheck::shows($claim, self::request()));
        $this->assertSame([['pupil' => 'kind-1']], AccessCheck::scopes($claim, self::request(), ['pupil', 'class']));
        Http::assertSentCount(1);
    }

    /** IA14, R21: Die Bereiche aus dem Token gelten zusätzlich zum Verweis. */
    public function test_scopes_of_the_token_still_apply(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin(['class' => 'class-3a', 'pupil' => 'kind-1']))]);
        $claim = self::claim([['scopes' => ['class' => 'class-3a']]]);

        $this->assertTrue(AccessCheck::decide($claim, self::request())->allowed);
        $this->assertFalse(AccessCheck::decide($claim, self::request(scopes: ['pupil' => ['kind-1'], 'class' => ['class-3b']]))->allowed);
    }

    /** Der Core fragt Ident nur, wenn die Auflösung etwas ändern kann. */
    public function test_ident_is_asked_only_when_it_matters(): void
    {
        Http::fake();
        $claim = self::claim();
        $this->assertFalse(AccessCheck::decide($claim, self::request(scopes: ['class' => ['class-3a']]))->allowed, 'Objekt ohne Kind');
        $this->assertFalse(AccessCheck::decide($claim, self::request('pupils.list'))->allowed, 'Recht gilt nie für ein einzelnes Kind');
        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide($claim, self::request('pupils.merge'))->reason);
        $this->assertSame([], AccessCheck::scopes($claim, self::request(), ['class']));
        $both = self::claim([[], ['assignment' => 'a-23', 'scopes' => ['class' => 'class-3a'], 'scopes_by_reference' => null]]);
        $this->assertTrue(AccessCheck::decide($both, self::request())->allowed, 'ein anderer Weg genügt');
        $wrong = self::claim([['scopes' => ['class' => 'class-3b']]]);
        $this->assertFalse(AccessCheck::decide($wrong, self::request())->allowed, 'andere Klasse');
        Http::assertNothingSent();
    }

    /** IA14: Ist Ident nicht erreichbar, gibt der Eintrag kein Recht; die übrigen Einträge gelten weiter, und es wird nicht bei jeder Prüfung gewartet. */
    public function test_unreachable_ident_gives_no_right(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()->pushFailedConnection()->push(self::origin())]);
        $claim = self::claim([[], ['assignment' => 'a-23', 'scopes' => ['class' => 'class-3c'], 'scopes_by_reference' => null]]);

        $decision = AccessCheck::decide($claim, self::request());
        $this->assertFalse($decision->allowed);
        $this->assertContains(['assignment' => 'a-17', 'role' => 'reader', 'reason' => AccessDecision::SCOPE_UNRESOLVED], $decision->rejected);
        $this->assertSame([['class' => 'class-3c']], AccessCheck::scopes($claim, self::request(), ['pupil', 'class']));
        Http::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessOrigin::PAUSE + 1));
        $this->assertTrue(AccessCheck::decide($claim, self::request())->allowed);
        Http::assertSentCount(2);
    }

    /** IA14, IA16, R34: Bei jeder unpassenden Antwort gibt der Eintrag kein Recht, auch bei einer beendeten Zuweisung in alter und neuer Form. */
    public function test_unfitting_answers_give_no_right(): void
    {
        $ended = fn (string $state): array => ['organization_id' => self::ORG, 'module' => 'registry', 'assignment' => 'a-17', 'state' => $state, 'ended_at' => '2026-12-17T22:30:30Z'];
        $answers = [
            'nur die Klasse' => [self::origin(['class' => 'class-3a'])],
            'mehr als der Verweis' => [self::origin(['class' => 'class-3a', 'pupil' => 'kind-1'])],
            'andere Person' => [self::origin(override: ['actor' => ['type' => 'person', 'subject' => '999']])],
            'andere Version' => [self::origin(override: ['configuration_version' => '41'])],
            'gesperrt' => [self::origin(override: ['state' => 'locked'])],
            'entzogen, volle Form' => [self::origin(override: ['state' => 'revoked'])],
            'entzogen' => [$ended('revoked')],
            'abgelaufen' => [$ended('expired')],
            'unbekannt' => [[], 404],
            'Störung' => [[], 503],
        ];
        foreach ($answers as $case => $answer) {
            Cache::flush();
            Http::swap(new Factory);
            Http::fake(['ident.example/*' => Http::response(...$answer)]);
            $claim = self::claim();
            $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed, $case);
            $this->assertSame([], AccessCheck::scopes($claim, self::request(), ['pupil', 'class']), $case);
            $this->assertNull(AccessOrigin::scopes($claim, 'a-17'), $case);
            $this->assertSame([[], []], [AccessCheck::effectiveRights($claim)[0][1], $claim->entries[0]->scopes], $case);
        }
    }

    /** R37, E66: Eine Sperre geht auch über einen schon aufgelösten Verweis. */
    public function test_lock_and_stale_state_win(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim();
        $this->assertTrue(AccessCheck::decide($claim, self::request())->allowed);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(200));
        $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed, 'Sperrstand veraltet');
        self::state(6);
        $this->assertTrue(AccessCheck::decide($claim, self::request())->allowed);
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 7, 'changes' => [['kind' => 'assignment', 'effect' => 'locked', 'id' => 'a-17']]]);
        $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed);
    }

    /** E77 h: Bei erhöhtem Schutz lösen sich Recht und Grundrecht über denselben Verweis auf. */
    public function test_elevated_ability_with_reference(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim([[], ['role' => 'specialist', 'source_role' => 'pedagogy.class_teacher']], true);

        $this->assertTrue(AccessCheck::decide($claim, self::request('pupils.read_protected'))->allowed);
        $this->assertFalse(AccessCheck::decide($claim, self::request('pupils.read_protected', ['pupil' => ['kind-2']]))->allowed);
        $this->assertFalse(AccessCheck::decide(self::claim([['role' => 'specialist']], true), self::request('pupils.read_protected'))->allowed, 'ohne Grundrecht');
    }

    /** Ein Verweis neben `organization` gilt nie für die ganze Organisation, auch nicht in der Rechteverwaltung. */
    public function test_reference_is_never_the_whole_organization(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin(['organization' => strtoupper(self::ORG), 'pupil' => 'kind-1']))]);
        $entry = ['source_role' => 'board.president', 'scopes' => ['organization' => self::ORG]];
        $right = 'access.approvals.approve';

        $this->assertNotNull(ClaimAuthority::templateEntry(self::claim([[...$entry, 'scopes_by_reference' => null]]), $right));
        $this->assertNull(ClaimAuthority::templateEntry(self::claim([$entry]), $right));
        $this->assertFalse(AccessCheck::decide(self::claim([$entry]), self::request(scopes: ['pupil' => ['kind-2']]))->allowed);
        $this->assertTrue(AccessCheck::decide(self::claim([$entry]), self::request())->allowed);
    }

    /** IA14: Verweis, Kind und Klasse stehen weder im Protokoll noch in Meldungen; vorgehalten wird nur, was der Core für die Prüfung braucht. */
    public function test_reference_is_not_logged(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.json_encode($message->context);
        });
        Http::fake(['ident.example/*' => Http::sequence()->push(self::origin(['class' => 'class-3a']))->push(self::origin())]);
        $claim = self::claim();
        $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed);
        $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed);
        Http::assertSentCount(1);   // nach einem Fehlschlag nicht bei jeder Prüfung nachfragen
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessOrigin::PAUSE + 1));
        $this->assertTrue(AccessCheck::decide($claim, self::request())->allowed);

        $written = json_encode([$this->audit, $lines]);
        $this->assertCount(3, $this->audit);
        foreach (['reference', 'kind-1', 'class-3a', 'pupil"'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, (string) $written);
        }
    }

    /** Vorgehalten wird verschlüsselt; Abgelaufenes verschwindet auch aus einem eigenen Speicher in der Datenbank. */
    public function test_kept_scopes_are_encrypted_and_pruned(): void
    {
        config(['cache.stores.herkunft' => ['driver' => 'database', 'connection' => null, 'table' => 'cache_origin'], 'eduksx.access_state.origin_store' => 'herkunft']);
        Schema::create('cache_origin', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $this->assertTrue(AccessCheck::decide(self::claim(), self::request())->allowed);

        $row = DB::table('cache_origin')->sole();
        $this->assertStringNotContainsString('kind-1', $row->value);
        $this->assertStringNotContainsString('a-17', $row->key);
        $this->assertSame(0, AccessOrigin::prune());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(RoleClaim::MAX_LIFETIME));
        $this->assertSame(1, AccessOrigin::prune());
        $this->assertSame(0, DB::table('cache_origin')->count());
    }
}
