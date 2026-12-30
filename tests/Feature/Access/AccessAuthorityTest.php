<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RestrictionWithdrawals;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Seite «Schulpräsidium» (docs/KONZEPT-ROLLEN.md E72, E84 h, HI6, F71 a, F130; #422) im lokalen Betrieb. Jeder Test nennt die
 * Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AccessAuthorityTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const URL = '/rechte/schulpraesidium';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'processing-restrictions'] as $directory) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$directory);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $ability = [
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => 'Lernende lesen',
        ];
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => $ability,
                'pupils.restrict_processing' => [...$ability, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'step_up' => true, 'label' => 'Bearbeitung von Lernenden einschränken'],
            ],
            'roles' => ['reader' => ['pupils.read'], 'restrictor' => ['pupils.restrict_processing', 'pupils.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'governance.subject_access' => ['restrictor']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-30', 'board.president');
        self::role('konto-9', 'governance.security_officer');
        self::role('konto-17', 'pedagogy.teacher');
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function role(string $subject, string $role, string $second = 'konto-30'): string
    {
        return self::approved(Assignments::request(new Assignment(Assignment::PERSON, $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, $second);
    }

    /** @return array<string, string> */
    private static function as(string $account): array
    {
        return ['X-Konto' => $account];
    }

    /** 30 Tage nach der Einrichtung: Ein früherer Wechsel der Zuordnung oder ein Entzug sperrt das Schulpräsidium nicht mehr. */
    private static function settled(): void
    {
        RestrictionWithdrawals::observe();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(AuditHolds::AUTHORITY_BLOCK_DAYS + 1));
    }

    /** Angemeldet mit frischer Bestätigung mit dem zweiten Faktor. */
    private function fresh(string $account): static
    {
        return $this->actingAs(new GenericUser(['id' => $account]))->withSession([StepUp::SESSION => now()->getTimestamp()]);
    }

    private static function events(string $action, string $result): int
    {
        return DB::table('security_events')->where('action', $action)->where('result', $result)->count();
    }

    private static function hold(string $by = 'konto-9'): string
    {
        SecurityLog::step('login.failed', null, 'failed', self::ORG, [], null, new Actor('user', self::PERSON));

        return AuditHolds::request(self::ORG, $by, AuditHolds::PLACE, ['case_ref' => 'ISV-2026-014', 'kind' => SecurityHolds::INCIDENT, 'actor_id' => self::PERSON, 'review_on' => '2027-03-01']);
    }

    /** #422: Nur das Schulpräsidium sieht die Seite und ihren Eintrag in der Navigation; der Versuch anderer steht im Protokoll. */
    public function test_only_the_president_sees_the_page(): void
    {
        foreach (['konto-1', 'konto-9', 'konto-17', 'konto-99'] as $account) {
            $this->get(self::URL, self::as($account))->assertForbidden();
            $this->fresh($account)->post(self::URL.'/entsperren', ['konto' => 'konto-1'], self::as($account))->assertForbidden();
        }
        $this->assertSame(8, self::events('access.authority.viewed', 'denied'));
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Es ist kein Antrag offen.')->assertSee('Organisations-Admin entsperren')->assertSee('aria-current="page"', false);
        $this->get('/rechte/protokoll', self::as('konto-9'))->assertOk()->assertDontSee(self::URL);
    }

    /** HI6, E102 d: Hat sonst niemand das Recht, bestätigt das Schulpräsidium den Halt, mit frischem zweitem Faktor. */
    public function test_president_confirms_a_hold(): void
    {
        self::settled();
        $id = self::hold();
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertSee('Handlungen eines Kontos')->assertSee('2027-03-01')
            ->assertDontSee('ISV-2026-014')->assertDontSee(self::PERSON)->assertDontSee('login.failed');

        $this->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasErrors('schritt');
        $this->fresh('konto-17')->post(self::URL."/halt/{$id}", [], self::as('konto-17'))->assertForbidden();
        $this->assertSame(0, DB::table('security_holds')->count());
        $this->fresh('konto-30')->post(self::URL."/anderes/{$id}", [], self::as('konto-30'))->assertNotFound();

        $this->fresh('konto-30')->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(1, DB::table('security_holds')->count());
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertDontSee('Handlungen eines Kontos');
    }

    /** HI6: Gibt es eine andere Person mit dem Recht, oder wurde es gerade entzogen, geht dieser Weg nicht. */
    public function test_president_does_not_replace_a_second_person(): void
    {
        $second = self::role('konto-10', 'governance.security_officer');
        self::settled();
        $id = self::hold();
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertSee('Es ist kein Antrag offen.')->assertDontSee($id);   // nicht zuständig: nichts zu sehen
        $this->fresh('konto-30')->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertSessionHasErrors('schritt');
        Assignments::revoke($second, 'konto-1');
        RestrictionWithdrawals::observe();
        $this->fresh('konto-30')->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertSessionHasErrors('schritt');
        $this->assertSame(0, DB::table('security_holds')->count());
    }

    /** F130 b: Betrifft der Halt das Schulpräsidium selbst, erfährt es nichts davon, weder in der Liste noch in der Meldung. */
    public function test_president_learns_nothing_about_a_hold_on_itself(): void
    {
        self::settled();
        SecurityLog::step('login.failed', ['type' => 'account', 'id' => 'konto-30'], 'failed', self::ORG, [], null, new Actor('user', self::PERSON));
        $id = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, ['case_ref' => 'ISV-2026-015', 'kind' => SecurityHolds::INCIDENT, 'target' => ['type' => 'account', 'id' => 'konto-30'], 'review_on' => '2027-03-01']);
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertDontSee($id);
        $this->fresh('konto-30')->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertSessionHasErrors('schritt');
        $this->assertStringContainsString('zurzeit nicht möglich', (string) json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Auswahl', (string) json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE));
    }

    /** HI6: Mit dem eigenen Recht bestätigt das Schulpräsidium auf der Seite «Halt»; diese Seite verweist nur dorthin. */
    public function test_president_with_the_right_is_sent_to_the_hold_page(): void
    {
        self::role('konto-5', 'governance.data_owner');
        self::role('konto-30', 'governance.security_officer', 'konto-5');
        $id = self::hold('konto-30');
        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertSee('/rechte/protokoll/halt', false)->assertDontSee("/schulpraesidium/halt/{$id}", false);
        $this->fresh('konto-30')->post(self::URL."/halt/{$id}", [], self::as('konto-30'))->assertSessionHasErrors('schritt');   // eigener Antrag
        $this->assertSame(0, DB::table('security_holds')->count());
    }

    /** E84 h: Das Aufheben der eingeschränkten Bearbeitung; gezeigt werden nur Geschäftsnummer und Zeitpunkt. */
    public function test_president_confirms_the_lift_of_a_restriction(): void
    {
        self::role('konto-10', 'administration.clerk');
        self::role('konto-10', 'governance.subject_access');
        self::settled();
        $claim = self::claim('konto-10');
        $id = ProcessingRestrictions::restrict($claim, 'pupils', self::RECORD, ['class' => ['class-3a']], 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($claim, $id, ['class' => ['class-3a']]);

        $this->get(self::URL, self::as('konto-30'))->assertOk()->assertSee('DS-2026-031')->assertDontSee(self::RECORD)->assertDontSee('konto-10');
        $this->withSession([StepUp::SESSION => 0])->post(self::URL."/einschraenkung/{$id}", [], self::as('konto-30'))->assertSessionHasErrors('schritt');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $this->fresh('konto-30')->post(self::URL."/einschraenkung/{$id}", [], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** E72, F71 a: Das Schulpräsidium entsperrt den einzigen Organisations-Admin, nur mit frischem zweitem Faktor. */
    public function test_president_unlocks_the_only_admin(): void
    {
        self::lock('konto-1');
        // die Seite «Zuweisungen» ist kein zweiter Weg ohne zweiten Faktor und ohne neutrale Antwort (F130 c)
        $this->post('/rechte/zuweisungen/konto/entsperren', ['konto' => 'konto-1'], self::as('konto-30'))->assertForbidden();
        $this->fresh('konto-9')->post(self::URL.'/entsperren', ['konto' => 'konto-1'], self::as('konto-30'))->assertSessionHasErrors('schritt');   // fremde Bestätigung
        $this->withSession([StepUp::SESSION => 0])->post(self::URL.'/entsperren', ['konto' => 'konto-1'], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasErrors('schritt');
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-1'));

        $this->fresh('konto-30')->post(self::URL.'/entsperren', ['konto' => ' konto-1 '], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasNoErrors();
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-1'));
        $entry = DB::table('security_events')->where('action', 'access.account.resumed')->sole();
        $this->assertStringContainsString('"authority":true', (string) $entry->details);
    }

    /** F71 a: Die Antwort ist immer gleich und verrät nichts; andere Konten öffnet dieser Weg nie, auch nicht mit eigenem Recht. */
    public function test_answer_is_neutral_and_other_accounts_stay_locked(): void
    {
        self::role('konto-30', 'org_admin');   // hat damit `access.assignments.suspend`
        AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-1');
        self::lock('konto-1');   // konto-30 bleibt wirksamer Organisations-Admin
        $answers = [];
        foreach (['konto-17', 'konto-1', 'konto-9', 'konto-30', 'gibt-es-nicht'] as $account) {
            $response = $this->fresh('konto-30')->post(self::URL.'/entsperren', ['konto' => $account], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasNoErrors();
            $answers[] = [$response->getStatusCode(), $response->getContent(), session('status')];
            if ($account !== 'konto-30') {   // die eigene Kennung steht bei der Bestätigung mit dem zweiten Faktor
                $this->assertStringNotContainsString($account, (string) json_encode(session()->all()));
            }
        }
        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-17'));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-1'));
        $this->assertSame(5, self::events('access.authority.unlock_refused', 'denied'));
        $this->assertSame(0, self::events('access.account.resumed', 'ok'));
        foreach (DB::table('security_events')->where('action', 'access.authority.unlock_refused')->pluck('details') as $details) {
            $this->assertStringNotContainsString('gibt-es-nicht', (string) $details);
            $this->assertStringNotContainsString('konto-17', (string) $details);
        }
    }

    /** F71 a: Eine E-Mail-Adresse oder ein Name ist keine Kennung; der Hinweis nennt nur die Form, die Eingabe wird nicht behalten. */
    public function test_wrong_form_is_explained(): void
    {
        foreach (['person@schule.example', 'Vorname Name', ''] as $input) {
            $this->fresh('konto-30')->post(self::URL.'/entsperren', ['konto' => $input], self::as('konto-30'))->assertRedirect(self::URL)->assertSessionHasErrors('konto');
            $this->assertNull(session()->getOldInput('konto'));
        }
        $this->fresh('konto-30')->post(self::URL.'/entsperren', ['konto' => ['a']], self::as('konto-30'))->assertSessionHasErrors('konto');
        $this->assertSame(0, self::events('access.authority.unlock_refused', 'denied'));
    }

    /** Sperre wie aus einem Vorfall: Der letzte Organisations-Admin lässt sich sperren, damit niemand mehr entsperren kann (E69). */
    private static function lock(string $account): void
    {
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', $account);
    }

    private static function claim(string $subject): RoleClaim
    {
        return LocalClaim::forAccount(self::ORG, $subject, CarbonImmutable::now()->getTimestamp() - 60);
    }
}
