<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessRecord;
use EduKSX\Core\Access\AccessScoped;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Gates von Laravel nach dem neuen Rollenmodell (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung», F8;
 * #148). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessGatesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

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
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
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

    /**
     * Passend zum Beispiel «zwei-zuweisungen» des Claims: Modulrollen `reader`, `class_teacher`, `editor`.
     *
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.write' => self::ability('Lernende bearbeiten', ['inheritable' => false, 'protection' => 'privileged']),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false, 'actors' => ['person', 'guest']]),
                'pupils.merge' => self::ability('Lernende zusammenführen', ['inheritable' => false, 'protection' => 'privileged', 'step_up' => true]),
                'pupils.read_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz lesen', ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => ['pupils.contact', 'pupils.read_protected'], 'editor' => ['pupils.write', 'pupils.merge']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher']],
        ];
    }

    /**
     * @param  array<string, mixed>  $override  Abweichungen an den Claims des Tokens
     */
    private static function claim(array $override = []): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        unset($claims['acr'], $claims['amr'], $claims['auth_time']);
        $claims = [...$claims, ...$override];

        return RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $entries  [Art, Wirkung, ID, Version]
     */
    private static function state(int $version, array $entries = [], string $configuration = '42'): void
    {
        AccessState::applyState([
            'organization_id' => self::ORG,
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => $configuration,
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true, 'released' => ReleasedState::of(),
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => $e[3], 'effective_at' => '2026-12-17T22:30:00Z'], $entries),
        ]);
    }

    private static function user(): GenericUser
    {
        return new GenericUser(['id' => 1]);
    }

    /** @param  array<string, list<string>>  $scopes */
    private static function object(array $scopes): AccessScoped
    {
        return new class($scopes) implements AccessScoped
        {
            /** @param  array<string, list<string>>  $scopes */
            public function __construct(private array $scopes) {}

            public function accessScopes(): array
            {
                return $this->scopes;
            }
        };
    }

    /** R33, R27: Das Gate entscheidet auf dem Server über Claim, Geltungsbereich und Sperrstand; das Objekt nennt seine Geltungsbereiche. */
    public function test_gate_decides_by_claim_and_scopes(): void
    {
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $gate = Gate::forUser(self::user());

        $this->assertTrue($gate->allows('pupils.read', self::object(['class' => ['class-3a']])));
        $this->assertTrue($gate->allows('pupils.read', [['site' => ['site-nord'], 'level' => ['cycle-3']]]));
        $this->assertFalse($gate->allows('pupils.read', self::object(['class' => ['class-1b']])), 'R17, R21: ausserhalb');
        $this->assertFalse($gate->allows('pupils.read'), 'R34: ohne Objekt nur Wege für die ganze Organisation');
        $this->assertFalse($gate->allows('pupils.delete', self::object(['class' => ['class-3a']])), 'R34: unbekanntes Recht');

        $decision = AccessGates::decide(fn (): RoleClaim => $claim, self::user(), 'pupils.read', self::object(['class' => ['class-3a']]));
        $this->assertSame(['a-17'], array_column($decision->paths, 'assignment'));
    }

    /** R38: Eine Sperre wirkt beim nächsten Aufruf des Gates. */
    public function test_gate_follows_the_block_state(): void
    {
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $object = self::object(['class' => ['class-3a']]);
        $this->assertTrue(Gate::forUser(self::user())->allows('pupils.read', $object));

        self::state(6, [['account', 'locked', self::SUB, 6]]);
        $this->assertFalse(Gate::forUser(self::user())->allows('pupils.read', $object));
    }

    /** R34: Ohne Claim, ohne Person oder mit einem Argument, das keine Geltungsbereiche nennt, wird verweigert. */
    public function test_gate_denies_without_claim_or_with_unknown_subject(): void
    {
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (mixed $user): ?RoleClaim => $user instanceof GenericUser && $user->getAuthIdentifier() === 1 ? $claim : null);

        $this->assertFalse(Gate::forUser(new GenericUser(['id' => 2]))->allows('pupils.read', self::object(['class' => ['class-3a']])));
        $this->assertFalse(Gate::forUser(null)->allows('pupils.read', self::object(['class' => ['class-3a']])));
        $gate = Gate::forUser(self::user());
        foreach (['class-3a', 7, new \stdClass, [['class' => 'class-3a']], [['klasse' => ['class-3a']]], [['class' => [3]]], [[['class-3a']]]] as $subject) {
            $this->assertFalse($gate->allows('pupils.read', $subject));
        }
        $this->assertSame(AccessDecision::NO_PATH, AccessGates::decide(fn (): ?RoleClaim => null, self::user(), 'pupils.read')->reason);
    }

    /** F8, R34: Gates entstehen nur aus einem gültigen Manifest nach Schema 2; es gibt keinen Super-Admin daran vorbei. */
    public function test_gates_need_a_valid_manifest(): void
    {
        config(['eduksx.access' => ['abilities' => ['terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen']], 'roles' => ['reader' => ['terms.read']]]]);

        try {
            AccessGates::register(fn (): ?RoleClaim => null);
            $this->fail('Ohne Schema 2 dürfen keine Gates nach dem neuen Modell entstehen.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('access.schema', $e->getMessage());
        }
        $this->assertFalse(Gate::has('terms.read'));
    }

    /** E77 k, E77 d: Für erhöhten Schutz nennt das Objekt seine Referenz; ohne sie oder ohne zweiten Faktor verweigert das Gate. */
    public function test_gate_passes_the_record_for_elevated_rights(): void
    {
        self::state(5);
        $claim = self::claim(['amr' => ['mfa']]);
        AccessGates::register(fn (): RoleClaim => $claim);
        $gate = Gate::forUser(self::user());
        $record = new class implements AccessRecord, AccessScoped
        {
            public function accessScopes(): array
            {
                return ['class' => ['class-3a']];
            }

            public function accessRecord(): string
            {
                return '0193a1b2-0000-7000-8000-0000000c0193';
            }
        };

        $this->assertTrue($gate->allows('pupils.read_protected', $record));
        $this->assertFalse($gate->allows('pupils.read_protected', self::object(['class' => ['class-3a']])), 'ohne Referenz');
        $plain = self::claim();
        $this->assertSame(AccessDecision::SECOND_FACTOR, AccessGates::decide(fn (): RoleClaim => $plain, self::user(), 'pupils.read_protected', $record)->reason);
    }

    /** E107 (#431): Eine Prüfung für die Anzeige rechnet wie das Gate und schreibt nie ins Protokoll; die Aktion schon. */
    public function test_display_check_leaves_no_entry_and_the_action_is_logged(): void
    {
        self::state(5);
        $log = [];
        AccessAudit::using(function (array $entry) use (&$log): void {
            $log[] = $entry['ability'];
        });
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->actingAs(self::user());
        $inside = self::object(['class' => ['class-3a']]);

        $this->assertTrue(AccessGates::shows('pupils.read', $inside));
        $this->assertTrue(AccessGates::shows('pupils.read', ['site' => ['site-nord'], 'level' => ['cycle-3']]));
        $this->assertTrue(AccessGates::shows('pupils.read', [['site' => ['site-nord'], 'level' => ['cycle-3']]]), 'Schreibweise des Gates');
        $this->assertTrue(AccessGates::shows('pupils.read', [$inside]));
        $this->assertFalse(AccessGates::shows('pupils.read', []));
        $this->assertFalse(AccessGates::shows('pupils.read', [['class' => ['class-1b']]]));
        $this->assertFalse(AccessGates::shows('pupils.read', self::object(['class' => ['class-1b']])), 'R21: ausserhalb');
        $this->assertFalse(AccessGates::shows('pupils.read'), 'R34: ohne Objekt nur Wege für die ganze Organisation');
        $this->assertFalse(AccessGates::shows('pupils.delete', $inside), 'R34: unbekanntes Recht');
        $this->assertFalse(AccessGates::shows('pupils.read', 'class-3a'), 'R34: unverständliches Objekt');
        $this->assertSame([], $log);

        $this->assertTrue(Gate::allows('pupils.read', $inside));
        $this->assertFalse(Gate::allows('pupils.read'));
        $this->assertSame(['pupils.read', 'pupils.read'], $log, 'Zugriff und Ablehnung stehen im Protokoll');
    }

    /** E107, E68: Ein fehlendes Protokoll ändert die Anzeige nicht, die Aktion wird verweigert. */
    public function test_display_check_never_replaces_the_gate_without_a_log(): void
    {
        self::state(5);
        AccessAudit::using(null);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->actingAs(self::user());
        $object = self::object(['class' => ['class-3a']]);

        $this->assertTrue(AccessGates::shows('pupils.read', $object));
        $this->assertFalse(Gate::allows('pupils.read', $object));
    }

    /** E107: Der Knopf bleibt sichtbar, auch wenn die Bestätigung mit dem zweiten Faktor fehlt; die Aktion verlangt sie. */
    public function test_display_check_assumes_the_second_factor(): void
    {
        $manifest = self::manifest();
        $manifest['roles']['reader'][] = 'pupils.merge';
        $manifest['abilities']['pupils.merge']['inheritable'] = true;
        config(['eduksx.access' => $manifest]);
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->actingAs(self::user());
        $object = self::object(['class' => ['class-3a']]);

        $this->assertTrue(AccessGates::shows('pupils.merge', $object));
        $this->assertSame(AccessDecision::STEP_UP, AccessGates::decide(fn (): RoleClaim => $claim, self::user(), 'pupils.merge', $object)->reason);
    }

    /** E107, R38: Sperren und ein ausgeschalteter Sperrstand gelten auch für die Anzeige. */
    public function test_display_check_follows_the_block_state(): void
    {
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->actingAs(self::user());
        $object = self::object(['class' => ['class-3a']]);
        $this->assertTrue(AccessGates::shows('pupils.read', $object));

        config(['eduksx.access_state.enabled' => false]);
        $this->assertFalse(AccessGates::shows('pupils.read', $object));
        config(['eduksx.access_state.enabled' => true]);
        self::state(6, [['account', 'locked', self::SUB, 6]]);
        $this->assertFalse(AccessGates::shows('pupils.read', $object));
    }

    /** E107, E77 k: Erhöhter Schutz verlangt auch für die Anzeige die Referenz des Datensatzes. */
    public function test_display_check_for_elevated_rights_needs_the_record(): void
    {
        self::state(5);
        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->actingAs(self::user());
        $record = new class implements AccessRecord, AccessScoped
        {
            public function accessScopes(): array
            {
                return ['class' => ['class-3a']];
            }

            public function accessRecord(): string
            {
                return '0193a1b2-0000-7000-8000-0000000c0193';
            }
        };

        $this->assertTrue(AccessGates::shows('pupils.read_protected', $record));
        $this->assertFalse(AccessGates::shows('pupils.read_protected', self::object(['class' => ['class-3a']])));
    }

    /** E107, R34: Ohne registrierte Gates, ohne Person oder ohne Claim zeigt die Seite nichts. */
    public function test_display_check_without_gates_person_or_claim(): void
    {
        self::state(5);
        $object = self::object(['class' => ['class-3a']]);
        $this->actingAs(self::user());
        $this->assertFalse(AccessGates::shows('pupils.read', $object), 'keine Gates registriert');

        AccessGates::register(fn (): ?RoleClaim => null);
        $this->assertFalse(AccessGates::shows('pupils.read', $object), 'ohne Claim');

        $claim = self::claim();
        AccessGates::register(fn (): RoleClaim => $claim);
        $this->assertTrue(AccessGates::shows('pupils.read', $object));
        $this->app['auth']->forgetGuards();
        $this->assertFalse(AccessGates::shows('pupils.read', $object), 'ohne Person');
    }
}
