<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentDesk;
use EduKSX\Core\Access\AssignmentEntry;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\AssignmentStep;
use EduKSX\Core\Access\AssignmentWish;
use EduKSX\Core\Access\LocalAssignmentDesk;
use EduKSX\Core\Access\ReviewDesk;
use EduKSX\Core\Access\ReviewEntry;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\StepRefused;
use EduKSX\Core\Testing\AssertsAssignmentDesk;
use EduKSX\Core\Testing\AssertsReviewDesk;
use EduKSX\Core\Testing\AssignmentDeskScene;
use EduKSX\Core\Testing\ReviewDeskScene;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Vertrag der Rechteverwaltung (F138, GV1 bis GV7; #516): gemeinsame Tests für die Tabellen des Core, Seiten mit einer fremden Umsetzung. */
final class AssignmentDeskTest extends TestCase
{
    use AssertsAssignmentDesk;
    use AssertsReviewDesk;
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
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false, 'sensitive' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['contact']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        Assignments::installFirstAdmin(self::OTHER, 'konto-6');
        Assignments::request(new Assignment('person', 'konto-2', self::ORG, 'org_admin', [], ['organization' => self::ORG], new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1');
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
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

    private static function scene(): AssignmentDeskScene
    {
        return new AssignmentDeskScene(app(AssignmentDesk::class), new AccessActor(self::ORG, 'konto-1'), new AccessActor(self::ORG, 'konto-2'),
            new AccessActor(self::OTHER, 'konto-6'), new AccessActor(self::ORG, 'konto-9'), 'konto-30', 'pedagogy.teacher', 'pedagogy.class_teacher',
            fn (): array => self::logged(['access.assignments.viewed', 'access.approvals.viewed'], ['access.assignment.suspended']),
            pupil: ['account' => 'konto-31', 'value' => 'kind-77']);
    }

    /**
     * @param  list<string>  $views
     * @param  list<string>  $steps
     * @return array{ok: int, denied: int, steps: int}
     */
    private static function logged(array $views, array $steps): array
    {
        $count = fn (array $actions, ?string $result): int => DB::table('security_events')->whereIn('action', $actions)
            ->when($result !== null, fn ($query) => $query->where('result', $result))->count();

        return ['ok' => $count($views, 'ok'), 'denied' => $count($views, 'denied'), 'steps' => $count($steps, null)];
    }

    public function test_rights(): void
    {
        $this->assertInstanceOf(LocalAssignmentDesk::class, app(AssignmentDesk::class));
        $this->assertDeskChecksRights(self::scene());
    }

    public function test_organizations(): void
    {
        $this->assertDeskKeepsOrganizationsApart(self::scene());
    }

    public function test_second_person(): void
    {
        $this->assertDeskNeedsSecondPerson(self::scene());
    }

    public function test_own_account(): void
    {
        $this->assertDeskProtectsOwnAccount(self::scene());
    }

    public function test_last_admin(): void
    {
        $this->assertDeskKeepsLastAdmin(self::scene());
    }

    public function test_changes(): void
    {
        $this->assertDeskDetectsChanges(self::scene());
    }

    /** Listen nennen nur, dass es um ein einzelnes Kind geht, nie um welches; wählen lässt es sich hier nicht. */
    public function test_single_pupil_stays_hidden(): void
    {
        Assignments::request(new Assignment('person', 'konto-31', self::ORG, 'pedagogy.teacher', [], ['organization' => self::ORG, 'pupil' => 'kind-77'],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-07-31T00:00:00Z')), 'konto-1');
        $this->assertDeskHidesSinglePupils(self::scene());
        $this->post('/rechte/zuweisungen/konto', ['konto' => 'konto-31'], ['X-Konto' => 'konto-1'])->assertOk()->assertSee('pupil: *')->assertDontSee('kind-77');
    }

    /** GV3: Der Grund nennt, was fehlt, aber nur, wenn sonst alles stimmt. */
    public function test_reason_names_what_is_missing(): void
    {
        $scene = self::scene();
        $wish = fn (string $role, string $type, ?string $value, ?string $until = null): AssignmentWish => new AssignmentWish('konto-30', $role, $type, $value,
            new DateTimeImmutable('2026-12-18T00:00:00Z'), $until !== null ? new DateTimeImmutable($until) : null);
        $this->assertDeskRefuses([StepReason::ExpiryRequired], fn () => $scene->desk->request($scene->admin, $wish('pedagogy.teacher', 'class', 'klasse-1')));
        $this->assertDeskRefuses([StepReason::InvalidInput], fn () => $scene->desk->request($scene->admin, $wish('gibt.es_nicht', 'class', 'klasse-1')));
        $this->assertDeskRefuses([StepReason::BasisRequired], fn () => $scene->desk->request($scene->admin, $wish('provider.it_support', 'organization', null, '2027-01-31T00:00:00Z')));
    }

    private static function review(): ReviewDeskScene
    {
        foreach (['konto-30' => [], 'konto-31' => ['relation' => 'kind-78']] as $account => $scopes) {
            Assignments::request(new Assignment('person', $account, self::ORG, 'pedagogy.teacher', [], ['organization' => self::ORG, ...$scopes], new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1');
        }
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-06-15T08:00:00Z'));   // Durchgang ab 1. Juni

        return new ReviewDeskScene(app(ReviewDesk::class), new AccessActor(self::ORG, 'konto-1'), new AccessActor(self::ORG, 'konto-2'),
            new AccessActor(self::OTHER, 'konto-6'), new AccessActor(self::ORG, 'konto-9'), 'konto-30',
            fn (): array => self::logged(['access.reviews.viewed'], ['access.assignment.reviewed']),
            fn () => Assignments::suspend((string) DB::table('access_assignments')->where('subject', 'konto-30')->value('id'), 'konto-1'),
            ['account' => 'konto-31', 'value' => 'kind-78']);
    }

    public function test_review_rights(): void
    {
        $this->assertReviewChecksRights(self::review());
    }

    public function test_review_organizations(): void
    {
        $this->assertReviewKeepsOrganizationsApart(self::review());
    }

    public function test_review_own_account(): void
    {
        $this->assertReviewProtectsOwnAccount(self::review());
    }

    public function test_review_changes(): void
    {
        $this->assertReviewDetectsChanges(self::review());
    }

    public function test_review_pupils(): void
    {
        $this->assertReviewHidesSinglePupils(self::review());
        $this->get('/rechte/ueberpruefung', ['X-Konto' => 'konto-1'])->assertOk()->assertSee('konto-31')->assertDontSee('kind-78');
    }

    /** GV4, GV7: Die Seite der Überprüfung läuft mit einer anderen Umsetzung und reicht den Stand weiter. */
    public function test_review_page_runs_on_another_implementation(): void
    {
        $desk = new class implements ReviewDesk
        {
            public function mayConfirm(AccessActor $who): bool
            {
                return true;
            }

            public function deadline(AccessActor $who): DateTimeImmutable
            {
                return new DateTimeImmutable('2027-08-31T00:00:00Z');
            }

            public function due(AccessActor $who): array
            {
                return [new ReviewEntry('0193a1b2-0000-7000-8000-0000000000c1', 'v3', 'p-5', 'pedagogy.teacher', ['organization' => $who->organizationId], false, true, 'Mia Muster'),
                    new ReviewEntry('0193a1b2-0000-7000-8000-0000000000c2', 'v1', $who->account, 'org_admin', ['organization' => $who->organizationId], false, false)];
            }

            public function confirm(AccessActor $who, string $id, string $version): void
            {
                throw new StepRefused($version === 'v3' ? StepReason::SignInRequired : StepReason::Changed, '/anmelden/frisch');
            }
        };
        $this->app->instance(ReviewDesk::class, $desk);
        $as = ['X-Konto' => 'konto-9'];
        $this->get('/rechte/ueberpruefung', $as)->assertOk()->assertSee('Mia Muster (p-5)')->assertSee('2027-08-31')->assertSee('value="v3"', false)->assertDontSee('value="v1"', false);
        $this->post('/rechte/ueberpruefung/0193a1b2-0000-7000-8000-0000000000c1', ['stand' => 'v3'], $as)->assertRedirect('/anmelden/frisch');
        $this->post('/rechte/ueberpruefung/0193a1b2-0000-7000-8000-0000000000c1', ['stand' => 'v2'], $as)->assertSessionHasErrors('schritt');
    }

    /** GV1: Das handelnde Konto ist eine Referenz, kein Name und keine Adresse. */
    public function test_actor_is_a_reference(): void
    {
        $this->assertSame(self::ORG, (new AccessActor(strtoupper(self::ORG), 'konto-1'))->organizationId);
        foreach ([[self::ORG, 'person@schule.example'], [self::ORG, ''], [self::ORG, 'system'], ['schule', 'konto-1']] as [$organization, $account]) {
            try {
                new AccessActor($organization, $account);
                $this->fail($account);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** GV6: Die frische Anmeldung liegt immer in derselben Anwendung. */
    public function test_sign_in_stays_in_the_application(): void
    {
        $this->assertSame('/anmelden/frisch?zurueck=1', (new StepRefused(StepReason::SignInRequired, '/anmelden/frisch?zurueck=1'))->signIn);
        foreach (['https://fremd.example/', '//fremd.example', '/\\fremd.example', "/a\nb", 'anmelden', ''] as $address) {
            $this->assertNull((new StepRefused(StepReason::SignInRequired, $address))->signIn, $address);
        }
        $this->assertNull((new StepRefused(StepReason::MissingRight, '/anmelden'))->signIn);
    }

    /** Jeder Grund hat in jeder Sprache einen Text. */
    public function test_every_reason_has_a_text(): void
    {
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            foreach (StepReason::cases() as $reason) {
                $key = 'eduksx::access.reason_'.$reason->value;
                $this->assertNotSame($key, __($key, locale: $locale), $locale);
            }
        }
    }

    /** GV7: Die Seite schickt den gesehenen Stand mit und sagt, wenn er veraltet ist. */
    public function test_page_reports_a_change(): void
    {
        $entry = $this->deskGrant(self::scene());
        $url = '/rechte/zuweisungen/'.$entry->id;
        $form = ['konto' => 'konto-30', 'stand' => $entry->version];
        $this->post('/rechte/zuweisungen/konto', ['konto' => 'konto-30'], ['X-Konto' => 'konto-1'])->assertSee('name="stand" value="'.$entry->version.'"', false);
        $this->post($url.'/sperren', $form, ['X-Konto' => 'konto-2'])->assertSessionHasNoErrors();
        $this->post($url.'/entziehen', [...$form, 'bestaetigt' => '1'], ['X-Konto' => 'konto-1'])->assertSessionHasErrors(['schritt' => 'Jemand anderes hat den Eintrag inzwischen geändert. Bitte den neuen Stand prüfen.']);
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($entry->id));
        $this->post($url.'/entziehen', ['konto' => 'konto-30', 'bestaetigt' => '1'], ['X-Konto' => 'konto-1'])->assertSessionHasErrors('schritt');   // ohne Stand geschieht nichts
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($entry->id));
    }

    /** Weg B, GV4, GV6: Die Seiten laufen mit einer anderen Umsetzung; Namen erscheinen nur auf der Seite und stehen in keiner Tabelle. */
    public function test_pages_run_on_another_implementation(): void
    {
        $desk = new class implements AssignmentDesk
        {
            /** @var list<array{string, string, string}> */
            public array $steps = [];

            public function mayRead(AccessActor $who): bool
            {
                return true;
            }

            public function mayReview(AccessActor $who): bool
            {
                return true;
            }

            public function mayRequest(AccessActor $who): bool
            {
                return true;
            }

            public function roles(AccessActor $who): array
            {
                return ['pedagogy.teacher' => 'Lehrperson'];
            }

            public function scopeTypes(AccessActor $who): array
            {
                return ['organization'];
            }

            public function pending(AccessActor $who): array
            {
                return [new AssignmentEntry('0193a1b2-0000-7000-8000-0000000000a1', 'v1', 'p-5', 'pedagogy.teacher', ['organization' => $who->organizationId], null, 'requested', [AssignmentStep::Approve], name: 'Mia Muster')];
            }

            public function assignments(AccessActor $who, string $account): array
            {
                return [new AssignmentEntry('0193a1b2-0000-7000-8000-0000000000b1', 'v7', $account, 'pedagogy.teacher', ['organization' => $who->organizationId], null, 'effective', [AssignmentStep::Revoke], name: 'Mia Muster')];
            }

            public function request(AccessActor $who, AssignmentWish $wish): bool
            {
                throw new StepRefused(StepReason::SignInRequired, '/anmelden/frisch');
            }

            public function step(AccessActor $who, string $id, AssignmentStep $step, string $version): void
            {
                $this->steps[] = [$id, $step->value, $version];
            }
        };
        $this->app->instance(AssignmentDesk::class, $desk);
        $as = ['X-Konto' => 'konto-9'];   // in den Tabellen des Core ohne Recht: Es entscheidet die Umsetzung
        $this->post('/rechte/zuweisungen/konto', ['konto' => 'p-5'], $as)->assertOk()->assertSee('Mia Muster (p-5)')->assertSee('Lehrperson')
            ->assertSee('0193a1b2-0000-7000-8000-0000000000a1/genehmigen')->assertDontSee('0193a1b2-0000-7000-8000-0000000000a1/ablehnen')->assertSee('0193a1b2-0000-7000-8000-0000000000b1/entziehen')->assertDontSee('0193a1b2-0000-7000-8000-0000000000b1/sperren')
            ->assertDontSee('zuweisungen/konto/sperren')->assertSee('href="'.route('eduksx.access.assignments').'"', false);
        $this->post('/rechte/zuweisungen/0193a1b2-0000-7000-8000-0000000000b1/entziehen', ['konto' => 'p-5', 'stand' => 'v7', 'bestaetigt' => '1'], $as)->assertRedirect('/rechte/zuweisungen')->assertSessionHasNoErrors();
        $this->assertSame([['0193a1b2-0000-7000-8000-0000000000b1', 'revoke', 'v7']], $desk->steps);
        $this->post('/rechte/zuweisungen', ['konto' => 'p-5', 'rolle' => 'pedagogy.teacher', 'bereich_typ' => 'organization', 'gueltig_ab' => '2026-12-18'], $as)->assertRedirect('/anmelden/frisch');
        $this->post('/rechte/zuweisungen/konto/sperren', ['konto' => 'p-5'], ['X-Konto' => 'konto-1'])->assertNotFound();   // Kontosperre gehört zu den Tabellen des Core

        $this->assertStringNotContainsString('Mia Muster', (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        foreach (Schema::getTables() as $table) {
            $this->assertStringNotContainsString('Mia Muster', (string) json_encode(DB::table($table['name'])->get(), JSON_UNESCAPED_UNICODE), $table['name']);
        }
    }
}
