<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Zugriffsprüfung aus Claim, Sperrstand und Manifest (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»,
 * «Claim und Entzug»; #148). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessCheckTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const SUB = '312845729384756201';

    private const TYPES = ['class', 'site', 'level'];

    /** Erfundene Referenz eines Datensatzes (UUID). */
    private const RECORD = '0193a1b2-0000-7000-8000-0000000c0193';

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
        $this->app?->detectEnvironment(fn (): string => 'testing');   // sonst fragt das Zurückrollen der Migrationen nach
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
                'pupils.support' => self::ability('Lernende: Förderplanung lesen', ['inheritable' => false, 'delegable' => false, 'sensitive' => true, 'approval' => true]),
                'pupils.export_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz exportieren', ['export' => true, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true, 'step_up' => true]),
                'pupils.download_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz herunterladen', ['export' => true, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true, 'step_up' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => ['pupils.contact', 'pupils.read_protected', 'pupils.support'], 'editor' => ['pupils.write', 'pupils.merge', 'pupils.export_protected', 'pupils.download_protected']],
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

    /**
     * @param  array<string, list<string>>  $scopes
     */
    private static function request(string $ability = 'pupils.read', array $scopes = ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']], string $organization = self::ORG): AccessRequest
    {
        return new AccessRequest($ability, $organization, $scopes);
    }

    public function test_manifest_of_these_tests_is_valid(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
    }

    /** R27: Mit aktuellem Stand gilt jeder Weg des Claims; die Erklärung nennt beide Zuweisungen. */
    public function test_allows_with_current_state_and_names_both_paths(): void
    {
        self::state(5);

        $decision = AccessCheck::decide(self::claim(), self::request());

        $this->assertTrue($decision->allowed);
        $this->assertSame(['a-17', 'a-23'], array_column($decision->paths, 'assignment'));
        $this->assertSame([['class' => 'class-3a'], ['site' => 'site-nord', 'level' => 'cycle-3']], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));
    }

    /** R17, R21: Ausserhalb aller Geltungsbereiche der Zuweisungen wird verweigert. */
    public function test_denies_outside_the_scopes(): void
    {
        self::state(5);

        $decision = AccessCheck::decide(self::claim(), self::request(scopes: ['class' => ['class-1b'], 'site' => ['site-sued'], 'level' => ['cycle-1']]));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::NO_PATH, $decision->reason);
        $this->assertCount(2, $decision->rejected);
    }

    /** R38: Eine gesperrte Zuweisung fällt als Weg sofort weg, die andere gilt weiter. */
    public function test_blocked_assignment_is_no_path(): void
    {
        self::state(6, [['assignment', 'revoked', 'a-17', 6]]);

        $decision = AccessCheck::decide(self::claim(), self::request());
        $this->assertSame(['a-23'], array_column($decision->paths, 'assignment'));
        $this->assertFalse(AccessCheck::decide(self::claim(), self::request('pupils.contact'))->allowed);
        $this->assertSame([['site' => 'site-nord', 'level' => 'cycle-3']], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));
    }

    /** R38: Ein gesperrtes Konto hat keinen Weg mehr. */
    public function test_blocked_account_is_denied(): void
    {
        self::state(6, [['account', 'locked', self::SUB, 6]]);

        $this->assertFalse(AccessCheck::decide(self::claim(), self::request())->allowed);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));
    }

    /** E56: Weicht die Konfigurationsversion im Claim vom bekannten Stand ab, gilt das Token nicht. */
    public function test_other_configuration_version_is_denied(): void
    {
        self::state(5, configuration: '43');

        $this->assertFalse(AccessCheck::decide(self::claim(), self::request())->allowed);
    }

    /** R38: Bleibt der Abgleich aus, ist der Stand veraltet – normale Rechte gelten weiter, privilegierte nicht. */
    public function test_stale_state_denies_privileged_abilities(): void
    {
        self::state(4);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::STALE_AFTER + 1));
        $this->assertTrue(AccessCheck::decide(self::claim(), self::request())->allowed);
        $this->assertSame(AccessDecision::STALE, AccessCheck::decide(self::claim(), self::request('pupils.write'))->reason);

        self::state(5);
        $this->assertTrue(AccessCheck::decide(self::claim(), self::request('pupils.write'))->allowed);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::STALE_AFTER + 1));
        $this->assertSame(AccessDecision::STALE, AccessCheck::decide(self::claim(), self::request('pupils.write'))->reason);
    }

    /** R22: Ein Claim gilt nur in seiner Organisation. */
    public function test_claim_of_another_organization_is_denied(): void
    {
        self::state(5);

        $this->assertFalse(AccessCheck::decide(self::claim(), self::request(organization: self::OTHER))->allowed);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request(organization: self::OTHER), self::TYPES));
    }

    /** R34: Ohne eingeschalteten Sperrstand oder ohne gültiges Manifest wird alles verweigert. */
    public function test_denies_without_state_or_manifest(): void
    {
        self::state(5);
        $claim = self::claim();

        config(['eduksx.access' => ['abilities' => [], 'roles' => []]]);
        $this->assertSame(AccessDecision::MANIFEST_INVALID, AccessCheck::decide($claim, self::request())->reason);
        $this->assertSame([], AccessCheck::scopes($claim, self::request(), self::TYPES));

        config(['eduksx.access' => self::manifest(), 'eduksx.access_state.enabled' => false]);
        $this->assertSame(AccessDecision::STATE_DISABLED, AccessCheck::decide($claim, self::request())->reason);
        $this->assertSame([], AccessCheck::scopes($claim, self::request(), self::TYPES));
    }

    /** R7: Step-up stammt aus dem Token – zweiter Faktor, höchstens 15 Minuten alt; das Modul kann ihn nicht behaupten. */
    public function test_step_up_comes_from_the_token(): void
    {
        self::state(5);
        $now = CarbonImmutable::now()->getTimestamp();

        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide(self::claim(), self::request('pupils.merge'))->reason);
        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide(self::claim(['auth_time' => $now - 60]), self::request('pupils.merge'))->reason, 'ohne zweiten Faktor');
        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide(self::claim(['amr' => ['mfa'], 'auth_time' => $now - 901]), self::request('pupils.merge'))->reason, 'älter als 15 Minuten');
        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide(self::claim(['amr' => ['mfa']]), self::request('pupils.merge'))->reason, 'ohne Zeitpunkt');
        $this->assertTrue(AccessCheck::decide(self::claim(['amr' => ['mfa'], 'auth_time' => $now - 900]), self::request('pupils.merge'))->allowed);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request('pupils.merge'), self::TYPES));
        $this->assertSame([['site' => 'site-nord', 'level' => 'cycle-3']], AccessCheck::scopes(self::claim(['amr' => ['mfa'], 'auth_time' => $now - 60]), self::request('pupils.merge'), self::TYPES));
    }

    /** E56, R38: Gesperrte Gastsitzung, gesperrtes Modul und gesperrte Quellrolle geben keinen Weg. */
    public function test_blocked_session_module_and_source_role(): void
    {
        self::state(6, [['guest_session', 'revoked', 's-7', 6]]);
        $this->assertFalse(AccessCheck::decide(self::claim(['sid' => 's-7']), self::request())->allowed);
        $this->assertTrue(AccessCheck::decide(self::claim(['sid' => 's-8']), self::request())->allowed);

        self::state(7, [['role', 'locked', 'pedagogy.teacher', 7]]);
        $this->assertFalse(AccessCheck::decide(self::claim(), self::request())->allowed);
        $this->assertTrue(AccessCheck::decide(self::claim(), self::request('pupils.contact'))->allowed, 'andere Quellrolle gilt weiter');

        self::state(8, [['module', 'locked', 'registry', 8]]);
        $this->assertFalse(AccessCheck::decide(self::claim(), self::request('pupils.contact'))->allowed);
    }

    /** R18: Eine abgelaufene Zuweisung ist kein Weg mehr, auch wenn das Token noch gilt; ein abgelaufenes Token gibt nichts. */
    public function test_expired_assignment_and_expired_token(): void
    {
        self::state(5);
        $roles = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR)['eduksx_roles'];
        $roles['modules']['registry'][0]['valid_until'] = $roles['modules']['registry'][1]['valid_until'] = '2026-12-17T22:32:00Z';
        $claim = self::claim(['eduksx_roles' => $roles]);
        $this->assertSame(['a-17', 'a-23'], array_column(AccessCheck::decide($claim, self::request())->paths, 'assignment'));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:32:00Z'));
        $this->assertSame(['a-23'], array_column(AccessCheck::decide($claim, self::request())->paths, 'assignment'));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:36:00Z'));
        $this->assertFalse(AccessCheck::decide($claim, self::request())->allowed);
        $this->assertSame([], AccessCheck::scopes($claim, self::request(), self::TYPES));
    }

    /** E58: Die Organisations-ID wird klein verglichen. */
    public function test_organization_id_is_compared_in_lower_case(): void
    {
        self::state(5);

        $this->assertTrue(AccessCheck::decide(self::claim(), self::request(organization: strtoupper(self::ORG)))->allowed);
    }

    /** E59: Lokaler Betrieb gilt in Produktion nur mit eigener Bestätigung; sonst wird alles verweigert und gemeldet. */
    public function test_local_mode_in_production_needs_confirmation(): void
    {
        config(['eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => null]);
        $local = self::claim(['iss' => LocalClaim::ISSUER]);
        $this->assertSame(AccessDecision::SOURCE, AccessCheck::decide(self::claim(), self::request())->reason, 'ohne Adresse von Ident gilt kein Token von dort (MX21)');
        $this->assertTrue(AccessState::local());
        $this->assertTrue(AccessCheck::decide($local, self::request('pupils.write'))->allowed, 'lokal veraltet der Stand nie');

        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertFalse(AccessState::local());
        $this->assertTrue(AccessState::localUnconfirmed());
        $this->assertSame(AccessDecision::LOCAL_UNCONFIRMED, AccessCheck::decide($local, self::request())->reason);
        $this->assertSame([], AccessCheck::scopes($local, self::request(), self::TYPES));
        $this->artisan('eduksx:zugriffsstand')->expectsOutputToContain('nicht bestätigt')->assertFailed();

        $this->app->detectEnvironment(fn (): string => 'prod');
        $this->assertTrue(AccessState::localUnconfirmed(), 'prod gilt wie production (#463)');

        config(['eduksx.access_state.local_production' => true]);
        $this->assertTrue(AccessState::local());
        $this->assertTrue(AccessCheck::decide($local, self::request('pupils.write'))->allowed);

        config(['eduksx.access_state.local_production' => false, 'eduksx.access_state.ident_url' => 'https://ident.example']);
        $this->assertFalse(AccessState::localUnconfirmed(), 'mit Ident ist der Schalter ohne Wirkung');
        $this->assertSame(AccessDecision::STALE, AccessCheck::decide(self::claim(), self::request('pupils.write'))->reason);
    }

    /** E60, R16: Die Art des Akteurs stammt aus dem Token; ein Recht gilt nur für die Arten, die es nennt. */
    public function test_actor_comes_from_the_token(): void
    {
        self::state(5);
        $roles = fn (string $actor): array => ['eduksx_roles' => ['actor' => $actor] + json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR)['eduksx_roles']];

        $this->assertSame('person', self::claim()->actor);
        $guest = self::claim($roles('guest') + ['sid' => 's-9']);
        $this->assertSame('guest', $guest->actor);
        $this->assertSame(AccessDecision::ACTOR, AccessCheck::decide($guest, self::request())->reason);
        $this->assertSame([], AccessCheck::scopes($guest, self::request(), self::TYPES));
        $this->assertTrue(AccessCheck::decide($guest, self::request('pupils.contact'))->allowed, 'für Gäste zugelassenes Recht');

        // Dienste mit Token von Ident tragen Scopes, nie Rollen (DT1); AccessTokenVerifier prüft sie
        $this->expectException(InvalidRoleClaim::class);
        self::claim($roles('service'));
    }

    /** E33, E68: Ein protokollpflichtiger Entscheid ist gekennzeichnet und geht ohne Rollen und Geltungsbereiche ans Protokoll. */
    public function test_audited_decision_is_marked_and_written(): void
    {
        self::state(5);
        $entries = [];
        AccessAudit::using(function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });

        $decision = AccessCheck::decide(self::claim(), self::request());

        $this->assertTrue($decision->allowed);
        $this->assertTrue($decision->audit);
        $this->assertSame([['ability' => 'pupils.read', 'allowed' => true, 'reason' => AccessDecision::ALLOWED, 'assignments' => ['a-17', 'a-23'], 'actor' => 'person', 'subject' => '312845729384756201', 'organization_id' => self::ORG, 'configuration_version' => '42', 'context' => 'organization', 'source' => 'ident']], $entries);

        $this->assertNotSame([], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));
        $this->assertTrue($entries[1]['query']);
        $this->assertSame(['a-17', 'a-23'], $entries[1]['assignments']);

        // E33: Jede Ablehnung steht im Protokoll, auch die fremde Organisation (R22) und die leere Abfrage
        $other = '0193a1b2-0000-7000-8000-00000000b002';
        $this->assertFalse(AccessCheck::decide(self::claim(), self::request(organization: $other))->allowed);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request(organization: $other), self::TYPES));
        $this->assertSame([false, false], array_column(array_slice($entries, 2), 'allowed'));
        $this->assertSame(self::ORG, $entries[2]['organization_id'], 'Organisation des Tokens, nicht der Frage');
    }

    /** E68, R34: Ohne angeschlossenes Protokoll wird ein protokollpflichtiger Zugriff verweigert, auch in der Abfrage. */
    public function test_audited_access_is_denied_without_audit(): void
    {
        self::state(5);
        AccessAudit::using(null);

        $decision = AccessCheck::decide(self::claim(), self::request());
        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::AUDIT_UNAVAILABLE, $decision->reason);
        $this->assertSame([], $decision->paths);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));

        AccessAudit::using(fn (array $entry) => throw new \RuntimeException('Protokoll nicht erreichbar'));
        $this->assertSame(AccessDecision::AUDIT_UNAVAILABLE, AccessCheck::decide(self::claim(), self::request())->reason);
        $this->assertSame([], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));
    }

    /** E33: Ein normales Recht ohne `audit` braucht kein Protokoll; eine Ablehnung bleibt auch ohne Protokoll eine Ablehnung mit ihrem Grund. */
    public function test_plain_access_needs_no_audit_and_denials_keep_their_reason(): void
    {
        AccessAudit::using(null);
        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['audit'] = false;
        config(['eduksx.access' => $manifest]);
        self::state(5);

        $decision = AccessCheck::decide(self::claim(), self::request());
        $this->assertTrue($decision->allowed);
        $this->assertFalse($decision->audit);
        $this->assertNotSame([], AccessCheck::scopes(self::claim(), self::request(), self::TYPES));

        $denied = AccessCheck::decide(self::claim(), self::request('pupils.read', ['class' => ['class-9z'], 'site' => ['site-sued'], 'level' => ['cycle-1']]));
        $this->assertFalse($denied->allowed);
        $this->assertSame(AccessDecision::NO_PATH, $denied->reason);
        $this->assertTrue($denied->audit);
    }

    /**
     * E77 d, E77 k, E68: Erhöhter Schutz verlangt den zweiten Faktor und die Referenzen der Datensätze; das Protokoll
     * nennt Merkmal, Zweckkategorie und Referenzen, nie einen Feldinhalt.
     */
    public function test_elevated_needs_second_factor_and_records_and_is_logged(): void
    {
        self::state(5);
        $entries = [];
        AccessAudit::using(function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });
        $request = fn (array $records): AccessRequest => new AccessRequest('pupils.read_protected', self::ORG, ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']], $records);
        $mfa = self::claim(['amr' => ['mfa']]);

        $this->assertSame(AccessDecision::SECOND_FACTOR, AccessCheck::decide(self::claim(), $request([self::RECORD]))->reason, 'ohne zweiten Faktor');
        $this->assertSame(AccessDecision::RECORDS_MISSING, AccessCheck::decide($mfa, $request([]))->reason);
        // nur UUID oder ULID: keine Namen, Daten oder Versichertennummern als «Referenz» ins Protokoll (erfundene Werte)
        foreach (['Muster Anna', 'anna.muster', '2014-03-05', '756.0000.0000.00', '7560000000000', 'p-0193'] as $value) {
            $this->assertSame(AccessDecision::RECORDS_MISSING, AccessCheck::decide($mfa, $request([$value]))->reason, $value);
        }
        $this->assertSame(AccessDecision::RECORDS_MISSING, AccessCheck::decide($mfa, $request(array_map(fn (int $i): string => sprintf('0193a1b2-0000-7000-8000-%012d', $i), range(1, AccessCheck::MAX_RECORDS + 1))))->reason);
        $this->assertTrue(AccessCheck::decide($mfa, $request(['01JFA7Z8QW3X5Y6Z7A8B9C0D1E']))->allowed, 'ULID');
        $this->assertSame([], array_filter(array_column($entries, 'records'), fn (array $r): bool => ! in_array($r, [[], [self::RECORD], ['01JFA7Z8QW3X5Y6Z7A8B9C0D1E']], true)), 'ungültige Werte gelangen nie ins Protokoll');

        $entries = [];
        $decision = AccessCheck::decide($mfa, $request([self::RECORD, self::RECORD]));
        $this->assertTrue($decision->allowed);
        $this->assertTrue($decision->audit);
        $this->assertCount(1, $entries);
        $this->assertTrue($entries[0]['elevated']);
        $this->assertSame('functional', $entries[0]['category']);
        $this->assertSame([self::RECORD], $entries[0]['records']);
        $this->assertFalse($entries[0]['export']);

        // das Leserecht allein gibt keine Felder mit erhöhtem Schutz frei; ausserhalb der Klasse kein Weg
        $this->assertFalse(AccessCheck::decide($mfa, new AccessRequest('pupils.read_protected', self::ORG, ['class' => ['class-4b'], 'site' => ['site-sued'], 'level' => ['cycle-2']], ['0193a1b2-0000-7000-8000-0000000c0200']))->allowed);
        $this->assertFalse($entries[1]['allowed']);
        $this->assertSame(['0193a1b2-0000-7000-8000-0000000c0200'], $entries[1]['records']);

        // keine Abfrage über Geltungsbereiche: sie nennt keine Datensätze (E77 k); die Ablehnung steht im Protokoll
        $this->assertSame([], AccessCheck::scopes($mfa, $request([]), self::TYPES));
        $this->assertFalse(end($entries)['allowed']);
        $this->assertSame(AccessDecision::RECORDS_MISSING, end($entries)['reason']);
        $this->assertTrue(end($entries)['query']);

        // E68: ohne Protokoll kein Zugriff
        AccessAudit::using(null);
        $this->assertSame(AccessDecision::AUDIT_UNAVAILABLE, AccessCheck::decide($mfa, $request([self::RECORD]))->reason);
    }

    /** E77 d, E77 l: Ein Export mit erhöhtem Schutz verlangt Step-up und ist im Protokoll als Export gekennzeichnet. */
    public function test_elevated_export_needs_step_up_and_is_marked(): void
    {
        self::state(5);
        $entries = [];
        AccessAudit::using(function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });
        $now = CarbonImmutable::now()->getTimestamp();
        // auch unter einem anderen Namen: massgebend ist die Eigenschaft im Manifest (F128, #296)
        foreach (['pupils.export_protected', 'pupils.download_protected'] as $ability) {
            $request = new AccessRequest($ability, self::ORG, ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']], [self::RECORD]);

            $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decide(self::claim(['amr' => ['mfa']]), $request)->reason);
            $decision = AccessCheck::decide(self::claim(['amr' => ['mfa'], 'auth_time' => $now - 60]), $request);
            $this->assertTrue($decision->allowed);
            $this->assertTrue(end($entries)['export']);
            $this->assertSame(['a-23'], end($entries)['assignments']);
        }
    }

    /** E81, E33: Ein erlaubter Zugriff mit einem besonders schützenswerten Recht ist für das Protokoll gekennzeichnet (5 Jahre), eine Ablehnung nicht. */
    public function test_sensitive_access_is_marked_for_the_log(): void
    {
        self::state(5);
        $entries = [];
        AccessAudit::using(function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });

        $this->assertTrue(AccessCheck::decide(self::claim(), self::request('pupils.support'))->allowed);
        $this->assertTrue($entries[0]['sensitive']);
        $this->assertNotSame([], AccessCheck::scopes(self::claim(), self::request('pupils.support'), self::TYPES));
        $this->assertTrue($entries[1]['sensitive'], 'auch die Abfrage über Geltungsbereiche');

        $this->assertFalse(AccessCheck::decide(self::claim(), self::request('pupils.support', ['class' => ['class-4b'], 'site' => ['site-sued'], 'level' => ['cycle-2']]))->allowed);
        $this->assertArrayNotHasKey('sensitive', $entries[2], 'Ablehnungen bleiben bei 12 Monaten');
        $this->assertTrue(AccessCheck::decide(self::claim(), self::request())->allowed);
        $this->assertArrayNotHasKey('sensitive', $entries[3], 'übrige Rechte');
    }
}
