<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ProtectedValues;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;

/**
 * Geschützte Werte einzeln anzeigen (EduKSX-Architektur KONZEPT-ROLLEN §5 GW1–GW6, KONZEPT-PROTOKOLLIERUNG §3a; #556).
 */
final class ProtectedValuesTest extends TestCase
{
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000c0193';

    private const SCOPES = ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']];

    private const VALUE = 'erfundener-geheimer-wert';

    private const PROTECTED = 'pupils.read_protected';

    private const SENSITIVE = 'pupils.read_sensitive';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'processing-restrictions'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
        $ability = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
            'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'], 'label' => 'Lernende'];
        $app['config']->set('eduksx.access', [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => [
                'pupils.read' => ['inheritable' => true, 'protection' => 'normal'] + $ability,
                self::PROTECTED => $ability + ['elevated' => true],
                self::SENSITIVE => ['sensitive' => true, 'approval' => true] + $ability,
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => [self::PROTECTED, self::SENSITIVE]],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher']],
        ]);
        $app['config']->set('eduksx.protected_values', [
            self::PROTECTED => ['fields' => ['ahv_number', 'custody']],
            self::SENSITIVE => ['fields' => ['diagnosis'], 'purposes' => ['support_planning', 'emergency_care']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        AccessAudit::toSecurityLog();
        AccessState::applyState([
            'organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 1, 'configuration_version' => '42',
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'released' => ReleasedState::of(), 'entries' => [],
        ]);
        DB::table('security_events')->delete();   // Eintrag zum Übernehmen des Stands
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  int|null  $minutes  Alter der Anmeldung mit zweitem Faktor; null: ohne */
    private static function claim(?int $minutes = 60): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        unset($claims['acr'], $claims['amr'], $claims['auth_time']);
        if ($minutes !== null) {
            $claims = [...$claims, 'amr' => ['mfa'], 'auth_time' => CarbonImmutable::now()->getTimestamp() - $minutes * 60];
        }

        return RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
    }

    /** @param  array<string, list<string>>  $scopes */
    private static function reveal(string $ability, string $field, ?string $purpose = null, ?int $minutes = 60, array $scopes = self::SCOPES): mixed
    {
        return ProtectedValues::reveal(self::claim($minutes), $ability, $field, self::RECORD, $scopes, fn (): string => self::VALUE, $purpose);
    }

    private function assertRefused(int $status, callable $step): void
    {
        try {
            $step();
            $this->fail('Der Wert hätte nicht angezeigt werden dürfen.');
        } catch (ProblemException $e) {
            $this->assertSame($status, $e->status);
            $this->assertSame('no-store, private', $e->headers['Cache-Control'] ?? null);
        }
    }

    /** @return array<string, mixed> */
    private static function details(string $action): array
    {
        $details = json_decode((string) DB::table('security_events')->where('action', $action)->sole()->details, true);

        return is_array($details) ? $details : [];
    }

    public function test_manifest_and_configuration_match(): void
    {
        $this->assertSame([], AccessManifest::problems((array) config('eduksx.access')));
        $this->assertProtectedValuesConform();
        config(['eduksx.protected_values' => [
            'pupils.read' => ['fields' => ['name']], 'teachers.read_protected' => ['fields' => ['x']],
            self::PROTECTED => ['fields' => ['AHV Nummer'], 'purposes' => ['x']], self::SENSITIVE => ['fields' => ['diagnosis']],
        ]]);
        $this->assertCount(5, ProtectedValues::configurationProblems());
        $this->expectException(AssertionFailedError::class);
        $this->assertProtectedValuesConform();
    }

    /** Ein Feld in beiden Gruppen oder ein Recht ohne Schutzstufe umginge zweiten Faktor, Zweck und Protokoll. */
    public function test_ambiguous_configuration_shows_nothing(): void
    {
        $rule = new ReflectionMethod(ProtectedValues::class, 'rule');
        $this->assertFalse($rule->invoke(null, self::PROTECTED, 'custody')['sensitive']);
        config(['eduksx.protected_values' => [self::PROTECTED => ['fields' => ['custody', 'diagnosis']], self::SENSITIVE => ['fields' => ['diagnosis'], 'purposes' => ['emergency_care']]]]);
        $this->assertCount(1, ProtectedValues::configurationProblems());
        $refused = 0;
        foreach ([[self::PROTECTED, 'diagnosis', true], [self::SENSITIVE, 'diagnosis', true], [self::PROTECTED, 'custody', false]] as [$ability, $field, $elevated]) {
            config(['eduksx.access.abilities' => [...config('eduksx.access.abilities'), self::PROTECTED => ['elevated' => $elevated] + config('eduksx.access.abilities')[self::PROTECTED]]]);
            try {
                $rule->invoke(null, $ability, $field);
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }
        $this->assertSame(3, $refused);
    }

    /** GW1, GW2: ohne das Recht steht «geschützt» ohne Knopf; nie, ob ein Wert vorhanden ist. */
    public function test_without_the_right_there_is_no_button(): void
    {
        $this->assertSame(['field' => 'ahv_number', 'revealable' => true, 'second_factor' => false, 'purposes' => []],
            ProtectedValues::describe(self::claim(), self::PROTECTED, 'ahv_number', self::RECORD, self::SCOPES));
        $this->assertSame(['field' => 'diagnosis', 'revealable' => true, 'second_factor' => true, 'purposes' => ['support_planning', 'emergency_care']],
            ProtectedValues::describe(self::claim(), self::SENSITIVE, 'diagnosis', self::RECORD, self::SCOPES));
        $elsewhere = ['class' => ['class-9z'], 'site' => ['site-sued'], 'level' => ['cycle-1']];
        $this->assertSame(['field' => 'diagnosis', 'revealable' => false, 'second_factor' => false, 'purposes' => []],
            ProtectedValues::describe(self::claim(), self::SENSITIVE, 'diagnosis', self::RECORD, $elsewhere));
        $this->assertSame(0, DB::table('security_events')->count(), 'die Ansicht allein ist keine Anzeige');

        $this->assertRefused(403, fn () => self::reveal(self::SENSITIVE, 'diagnosis', 'support_planning', 1, $elsewhere));
        $this->assertSame([self::SENSITIVE, 'diagnosis'], [self::details('access.decision.denied')['ability'], self::details('access.decision.denied')['field']]);
    }

    /** GW5: genau ein Eintrag je Anzeige, vor dem Lesen des Werts, ohne den Wert; Fristen nach Schutzstufe. */
    public function test_each_display_is_one_entry_without_the_value(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logs): void {
            $logs[] = [$log->message, $log->context];
        });
        $before = null;
        ProtectedValues::reveal(self::claim(), self::PROTECTED, 'ahv_number', self::RECORD, self::SCOPES, function () use (&$before): ?string {
            $before = DB::table('security_events')->count();

            return null;
        });
        $this->assertSame(1, $before, 'protokolliert, bevor der Wert gelesen wird');
        $entry = self::details('access.decision.allowed');
        $this->assertSame([self::PROTECTED, 'ahv_number', [self::RECORD], true], [$entry['ability'], $entry['field'], $entry['records'], $entry['elevated']]);
        $this->assertArrayNotHasKey('purpose', $entry);

        $this->assertSame(self::VALUE, self::reveal(self::SENSITIVE, 'diagnosis', 'support_planning', 14));
        $entry = self::details('access.decision.sensitive');
        $this->assertSame(['diagnosis', 'support_planning', [self::RECORD]], [$entry['field'], $entry['purpose'], $entry['records']]);
        $this->assertSame(2, DB::table('security_events')->count());
        $this->assertStringNotContainsString(self::VALUE, (string) json_encode([DB::table('security_events')->get(), $logs]));
        $this->assertSame([365, 1825], [SecurityRetention::days(SecurityRetention::category('access.decision.allowed')), SecurityRetention::days(SecurityRetention::category('access.decision.sensitive'))]);

        // die Kopie beim Betrieb nennt nur Art und Anzahl
        $this->assertSame([['eduksx.security.access.decision.allowed', ['details' => ['display' => true, 'count' => 1]]], ['eduksx.security.access.decision.sensitive', ['details' => ['display' => true, 'count' => 1]]]], $logs);

        // Auskunft zum Datensatz (#299) nennt beide Anzeigen
        $found = SecurityLogReader::record(self::ORG, new AuditPurpose(AuditPurpose::SUBJECT_ACCESS, 'AUS-1'), self::RECORD)['entries'];
        $this->assertSame([['diagnosis', 'support_planning'], ['ahv_number', null]], array_map(fn (array $e): array => [$e['field'], $e['purpose']], $found));
    }

    /** GW1, GW3: besonders schützenswerte Felder nur mit frischem zweitem Faktor und einem Zweck aus der Liste. */
    public function test_sensitive_fields_need_factor_and_purpose(): void
    {
        $this->assertRefused(423, fn () => self::reveal(self::SENSITIVE, 'diagnosis', 'support_planning', 16));
        $this->assertRefused(423, fn () => self::reveal(self::SENSITIVE, 'diagnosis', 'support_planning', null));
        $this->assertRefused(422, fn () => self::reveal(self::SENSITIVE, 'diagnosis', null, 1));
        $this->assertRefused(422, fn () => self::reveal(self::SENSITIVE, 'diagnosis', 'Gespräch mit Lea Muster', 1));
        $this->assertRefused(423, fn () => self::reveal(self::PROTECTED, 'custody', null, null));
        $this->assertStringNotContainsString('Muster', (string) json_encode(DB::table('security_events')->get()));
        $this->assertSame(0, DB::table('security_events')->where('result', 'ok')->count());

        $this->expectException(InvalidArgumentException::class);
        self::reveal(self::PROTECTED, 'diagnosis');   // Feld einer anderen Gruppe
    }

    /** GW5, E68: Lässt sich der Eintrag nicht schreiben, wird nichts angezeigt. */
    public function test_without_log_nothing_is_shown(): void
    {
        $read = false;
        AccessAudit::using(function (array $entry): void {
            throw new LogicException('Protokoll gestört');
        });
        $this->assertRefused(503, fn () => ProtectedValues::reveal(self::claim(), self::PROTECTED, 'ahv_number', self::RECORD, self::SCOPES, function () use (&$read): string {
            $read = true;

            return self::VALUE;
        }));
        $this->assertFalse($read);
    }

    /** DB-Standard B13 EB1: Bei eingeschränkter Bearbeitung wird nichts angezeigt. */
    public function test_restricted_record_shows_nothing(): void
    {
        DB::table('processing_restrictions')->insert(['id' => '0193a1b2-0000-7000-8000-0000000c0777', 'organization_id' => self::ORG, 'resource' => 'pupils', 'record_id' => self::RECORD, 'case_ref' => 'DS-1', 'review_on' => '2027-03-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(ProtectedValues::describe(self::claim(), self::PROTECTED, 'custody', self::RECORD, self::SCOPES)['revealable']);
        $this->assertRefused(403, fn () => self::reveal(self::PROTECTED, 'custody'));
        $this->assertSame('processing_restricted', self::details('access.decision.denied')['reason']);
    }

    /** GW4: Antwort ohne Zwischenspeicher, nur mit POST, ohne Kennung in der Adresse. */
    public function test_response_is_never_stored_and_the_address_names_nothing(): void
    {
        $respond = fn (Request $request) => ProtectedValues::respond($request, self::claim(1), self::SENSITIVE, 'diagnosis', self::RECORD, self::SCOPES, fn (): string => self::VALUE);
        $response = $respond(Request::create('/lernende/geschuetzt', 'POST', ['purpose' => 'emergency_care']));
        $this->assertSame(['data' => ['field' => 'diagnosis', 'value' => self::VALUE]], $response->getData(true));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach (['/lernende/geschuetzt' => 'GET', '/lernende/'.strtoupper(self::RECORD).'/geschuetzt' => 'POST', '/lernende/geschuetzt?feld=diagnosis' => 'POST'] as $uri => $method) {
            try {
                $respond(Request::create($uri, $method));
                $this->fail($uri);
            } catch (LogicException) {
                $this->assertSame(1, DB::table('security_events')->count());
            }
        }
    }
}
