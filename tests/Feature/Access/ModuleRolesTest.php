<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignableRoles;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\ListsModulePeople;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\ModuleRoles;
use EduKSX\Core\Access\RightsOverview;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Rollen im Modul vergeben, gespeichert in Ident (E121, #509; Architektur KONZEPT-ROLLEN §8m VM1 bis VM22). Nur erfundene Konten. */
final class ModuleRolesTest extends BesideIdentTestCase
{
    private const STEP = '0193a1b2-0000-7000-8000-00000000b001';

    private const PATH = '/rechte/rollen-vergeben';

    private const URL = self::ISSUER.'/rollen/'.self::STEP;

    /** @var array<string, mixed>|int Antwort oder Fehlerstatus */
    private array|int $people = [];

    /** @var array<string, mixed>|int */
    private array|int $started = ['id' => self::STEP, 'url' => self::URL, 'expires_at' => '2026-12-23T08:10:00Z'];

    /** @var array<string, mixed>|int */
    private array|int $outcome = ['id' => self::STEP, 'state' => 'done', 'outcome' => 'assigned'];

    private SchoolPeople $school;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('app.timezone', 'Europe/Zurich');
        $config->set('app.locale', 'de');
        $config->set('eduksx.access_admin.enabled', true);
        $config->set('eduksx.access_admin.middleware', ['web']);
        $config->set('eduksx.access_state.token', 'dienst-token');
        $access = $config->get('eduksx.access');
        $config->set('eduksx.access', [...$access, 'roles' => [...$access['roles'], 'editor' => ['terms.read'], 'lead' => ['terms.read']], 'assignable_roles' => ['editor']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame([], AccessManifest::problems(config('eduksx.access')));
        self::released(['editor']);
        RightsOverview::using(new OverviewTexts);
        RightsOverviewTest::$contact = ['type' => 'email', 'value' => 'rechte@schule.example'];
        ModuleRoles::using($this->school = new SchoolPeople([self::ADMIN => 'Aus Beispiel', self::PERSON => 'Eva <b>Muster</b>', self::STAFF => 'Ohne Verknüpfung']));
        IdentityLinks::link(self::identity(), self::ADMIN);
        IdentityLinks::link(self::identity('sub-2'), self::PERSON);
        $this->people = self::answer();
        Http::fake(fn (ClientRequest $request) => match (true) {
            str_ends_with($request->url(), '/access/module-roles/people') => self::reply($this->people, 200),
            str_ends_with($request->url(), '/access/module-roles/steps') => self::reply($this->started, 201),
            default => self::reply($this->outcome, 200),
        });
    }

    protected function tearDown(): void
    {
        ModuleRoles::using(null);
        RightsOverview::using(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>|int  $answer */
    private static function reply(array|int $answer, int $status): mixed
    {
        return is_int($answer) ? Http::response('{}', $answer) : Http::response($answer, $status);
    }

    /** @param  list<string>  $roles */
    private static function released(array $roles): void
    {
        AccessState::applyState(['organization_id' => self::LED, 'module' => 'glossary', 'security_version' => 2, 'configuration_version' => '2', 'generated_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true, 'released' => ['roles' => ReleasedState::of()['roles']] + ($roles === [] ? [] : ['assignable_roles' => $roles]), 'entries' => []]);
    }

    /** @return array<string, mixed> */
    private static function answer(): array
    {
        return [
            'organization' => self::LED,
            'people' => [
                ['id' => 'sub-1', 'self' => true, 'roles' => [self::role('reader')], 'assignable' => []],
                ['id' => 'sub-2', 'self' => false, 'roles' => [self::role('reader'), self::role('editor', ['sources' => [['origin' => 'module', 'valid_from' => '2026-12-01T00:00:00Z', 'valid_until' => '2027-06-30T22:00:00Z']],
                    'actions' => ['revoke', 'suspend', 'assign']])], 'assignable' => []],
            ],
            'assignable_roles' => [['role' => 'editor', 'second_person' => true], ['role' => 'noch_unbekannt', 'second_person' => false]],
            'review_pending' => false,
            'limits' => ['earliest_end' => '2026-12-23', 'assign_until' => '2027-12-23', 'suspend_alone_until' => '2027-01-22', 'suspend_until' => '2027-03-23'],
        ];
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private static function role(string $role, array $with = []): array
    {
        return ['role' => $role, 'sources' => [['origin' => 'function', 'valid_from' => null, 'valid_until' => null]], 'state' => 'active', 'pending' => null, 'suspension' => null, 'actions' => [], ...$with];
    }

    /** @param  array<string, mixed>  $entry */
    private static function claim(string $actor = 'person', array $entry = ['role' => 'reader', 'assignment' => 'i-1', 'source_role' => 'pedagogy.teacher']): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now, 'sid' => 's-1'];
        $claims['eduksx_orgs'] = [['id' => self::LED, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => self::LED, 'version' => '2', 'actor' => $actor, 'modules' => ['glossary' => [
            ['scopes' => ['organization' => self::LED], 'inherited' => false, ...$entry]]]];

        return RoleClaim::read($claims, 'glossary', self::LED, 'client-1', CarbonImmutable::now());
    }

    private function viaIdent(): Request
    {
        $request = $this->signedIn(self::ADMIN, 'ident');
        $request->attributes->set(AccessGates::ROLE_CLAIM, self::claim());

        return $request;
    }

    /** Anfragen über die Routen, angemeldet über Ident. */
    private function browser(): static
    {
        $this->flushSession();
        $this->signedIn(self::ADMIN);
        Event::forget(RouteMatched::class);
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $event->request->attributes->set(AccessGates::ROLE_CLAIM, self::claim()));

        return $this->withSession([Federation::SESSION_PROVIDER => 'ident']);
    }

    /** @return array<string, mixed> */
    private static function assign(string $person = self::PERSON): array
    {
        return ['action' => 'assign', 'person' => $person, 'role' => 'editor', 'until' => '2027-06-30'];
    }

    /** @return list<array{action: string, target: ?string, result: ?string, details: array<string, mixed>, raw: string}> */
    private static function security(): array
    {
        return DB::table(SecurityLog::table())->where('action', 'like', 'access.module_role.%')->orderBy('id')->get()->map(fn (object $row): array => [
            'action' => $row->action, 'target' => $row->subject_id ?? null, 'result' => $row->result, 'details' => json_decode((string) $row->details, true), 'raw' => json_encode($row)])->all();
    }

    /** VM5, VM8, VM19: Form von EduKSX-UI, ohne Kennungen; unbekannte Rollen und Personen ohne Verknüpfung fehlen. */
    public function test_people_in_the_form_of_the_page(): void
    {
        $page = ModuleRoles::people($this->viaIdent(), '  Eva ', 1);

        $this->assertNull($page['problem']);
        $this->assertTrue($page['more']);
        $this->assertSame([[self::LED, 'Eva', 1]], $this->school->asked);
        $data = $page['data'];
        $this->assertSame(['name' => 'Schule Beispiel'], $data['organization']);
        $this->assertSame([self::ADMIN, self::PERSON], array_column($data['people'], 'id'));
        $this->assertSame([true, false], array_column($data['people'], 'self'));
        $this->assertSame(['role' => 'editor', 'name' => 'Redaktion', 'description' => null, 'sources' => [['origin' => 'module', 'valid_from' => '2026-12-01', 'valid_until' => '2027-06-30']],
            'state' => 'active', 'pending' => null, 'suspension' => null, 'actions' => ['revoke', 'suspend']], $data['people'][1]['roles'][1]);
        $this->assertSame(['editor'], $data['people'][1]['assignable']);   // verlängern heisst neu vergeben
        $this->assertSame([['role' => 'editor', 'name' => 'Redaktion', 'description' => null, 'second_person' => true]], $data['assignable_roles']);
        $this->assertSame(['type' => 'email', 'value' => 'rechte@schule.example'], $data['contact']);
        $this->assertStringNotContainsString('sub-', (string) json_encode($page));
        Http::assertSent(fn (ClientRequest $r): bool => $r->data() === ['organization_id' => self::LED, 'actor' => 'sub-1', 'subjects' => ['sub-1', 'sub-2']] && $r->hasHeader('Authorization', 'Bearer dienst-token'));
        $this->assertSame([], self::security());
    }

    /** VM4: an der eigenen Person nie ein Schritt, auch wenn Ident ihn nennt. */
    public function test_no_steps_on_the_own_person(): void
    {
        $this->people['people'][0] = ['id' => 'sub-1', 'self' => false, 'roles' => [self::role('editor', ['actions' => ['revoke']])], 'assignable' => ['editor']];

        $own = ModuleRoles::people($this->viaIdent())['data']['people'][0];
        $this->assertTrue($own['self']);
        $this->assertSame([[], []], [$own['roles'][0]['actions'], $own['assignable']]);
        $this->assertSame(['url' => null, 'problem' => 'not_possible'], ModuleRoles::start($this->viaIdent(), self::assign(self::ADMIN), self::PATH));
        Http::assertSentCount(1);
    }

    /** Ohne Treffer fragt das Modul nur nach der eigenen Person: Ob jemand vergeben darf, sagt allein Ident. */
    public function test_empty_list_still_asks_ident(): void
    {
        $this->school->people = [];
        $this->people['people'] = [self::answer()['people'][0]];

        $this->assertSame([], ModuleRoles::people($this->viaIdent())['data']['people']);
        $this->people = 403;
        $this->assertSame(['data' => null, 'problem' => 'not_possible', 'more' => false], ModuleRoles::people($this->viaIdent()));
        Http::assertSent(fn (ClientRequest $r): bool => $r['subjects'] === ['sub-1']);
    }

    /** VM1: nie aus einer lokalen Sitzung, nie mit einem Notfallkonto, nie als Gast, nie mit fremder Verknüpfung. */
    public function test_only_in_a_session_through_ident(): void
    {
        $local = $this->signedIn(self::ADMIN);
        $local->attributes->set(AccessGates::ROLE_CLAIM, self::claim());
        $sessions = ['lokal' => $local];
        $emergency = $this->signedIn(self::EMERGENCY, 'ident');
        $emergency->attributes->set(AccessGates::ROLE_CLAIM, self::claim());
        foreach ([...$sessions, 'Notfallkonto' => $emergency] as $name => $request) {
            $this->assertRefused($request, $name);
        }
        $other = $this->signedIn(self::PERSON, 'ident');   // Konto und Token gehören nicht zusammen
        $other->attributes->set(AccessGates::ROLE_CLAIM, self::claim());
        $this->assertRefused($other, 'andere Person');
        $guest = $this->signedIn(self::ADMIN, 'ident');
        $guest->attributes->set(AccessGates::ROLE_CLAIM, self::claim('guest'));
        $this->assertRefused($guest, 'Gast');
        $this->assertRefused($this->signedIn(self::ADMIN, 'ident'), 'ohne Token');
        Http::assertNothingSent();
    }

    private function assertRefused(Request $request, string $name): void
    {
        $this->assertFalse(ModuleRoles::offered($request), $name);
        $this->assertSame('not_possible', ModuleRoles::people($request)['problem'], $name);
        $this->assertSame('not_possible', ModuleRoles::start($request, self::assign(), self::PATH)['problem'], $name);
    }

    /** VM19: Angeboten wird nur, was das Manifest kennzeichnet und die Schule freigegeben hat. */
    public function test_marked_and_released(): void
    {
        $this->assertTrue(ModuleRoles::offered($this->viaIdent()));
        config(['eduksx.access.assignable_roles' => ['editor', 'lead']]);
        $this->assertSame(['editor'], AssignableRoles::released(self::LED));

        self::released([]);
        $this->assertTrue(ModuleRoles::available());
        $this->assertFalse(ModuleRoles::offered($this->viaIdent()));
        $this->assertSame('not_possible', ModuleRoles::people($this->viaIdent())['problem']);
        $this->assertArrayNotHasKey(AssignableRoles::RELEASED, (array) AccessState::released(self::LED));

        self::released(['editor']);
        config(['eduksx.access.assignable_roles' => []]);   // entfernt wirkt sofort
        $this->assertSame('not_possible', ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH)['problem']);
        config(['eduksx.access.assignable_roles' => null]);
        Http::assertNothingSent();
    }

    /** @return array<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function unexpected(): array
    {
        return [
            'andere Organisation' => [fn (array $a): array => ['organization' => self::ORG] + $a],
            'Person fehlt' => [fn (array $a): array => ['people' => [$a['people'][0]]] + $a],
            'unbekannter Zustand' => [function (array $a): array {
                $a['people'][1]['roles'][0]['state'] = 'neu';

                return $a;
            }],
            'unbekannte Herkunft' => [function (array $a): array {
                $a['people'][1]['roles'][0]['sources'][0]['origin'] = 'local';

                return $a;
            }],
            'Ende ohne Zeitzone' => [function (array $a): array {
                $a['people'][1]['roles'][0]['sources'][0]['valid_until'] = '2027-06-30';

                return $a;
            }],
            'Frist fehlt' => [function (array $a): array {
                unset($a['limits']['suspend_until']);

                return $a;
            }],
            'Fristen fehlen' => [fn (array $a): array => ['limits' => null] + $a],
            'zweite Person fehlt' => [fn (array $a): array => ['assignable_roles' => [['role' => 'editor']]] + $a],
            'Rolle ohne Namen' => [fn (array $a): array => ['assignable_roles' => [['second_person' => true]]] + $a],
            'Rollen als Zuordnung' => [fn (array $a): array => ['assignable_roles' => ['editor' => ['role' => 'editor', 'second_person' => true]]] + $a],
            'eigene Person unbekannt' => [function (array $a): array {
                unset($a['people'][1]['self']);

                return $a;
            }],
            'Aussetzung ohne Ende' => [function (array $a): array {
                $a['people'][1]['roles'][0]['suspension'] = ['since' => '2026-12-01'];

                return $a;
            }],
            'Aussetzung ohne Beginn' => [function (array $a): array {
                $a['people'][1]['roles'][0]['suspension'] = ['until' => '2027-01-10'];

                return $a;
            }],
            'Aussetzung als Text' => [function (array $a): array {
                $a['people'][1]['roles'][0]['suspension'] = '2027-01-10';

                return $a;
            }],
            'Zeitpunkt mit Zusatz' => [function (array $a): array {
                $a['people'][1]['roles'][0]['sources'][0]['valid_from'] = '2026-12-01T00:00:00Z ';

                return $a;
            }],
            'Sichtung fehlt' => [function (array $a): array {
                unset($a['review_pending']);

                return $a;
            }],
        ];
    }

    /** VM10: ausgesetzte Rolle mit Beginn und Ende; verlängern lässt sich nur, was die Schule freigegeben hat. */
    public function test_suspended_and_not_offered(): void
    {
        $this->people['people'][1]['roles'] = [self::role('editor', ['state' => 'suspended', 'suspension' => ['since' => '2026-12-01', 'until' => '2027-01-10'], 'actions' => ['resume', 'delete']])];
        $this->people['people'][1]['assignable'] = ['lead', 'noch_unbekannt'];
        $person = ModuleRoles::people($this->viaIdent())['data']['people'][1];
        $this->assertSame([['since' => '2026-12-01', 'until' => '2027-01-10'], ['resume'], []], [$person['roles'][0]['suspension'], $person['roles'][0]['actions'], $person['assignable']]);
    }

    public function test_search_and_page_are_bounded(): void
    {
        ModuleRoles::people($this->viaIdent(), '   ', -3);
        ModuleRoles::people($this->viaIdent(), str_repeat('ä', 150));
        $this->assertSame([[self::LED, null, 1], [self::LED, str_repeat('ä', 100), 1]], $this->school->asked);
    }

    /** VM14: Das Protokoll unterscheidet Ablehnung und Störung; das Betriebsprotokoll nennt nur die Art des Fehlers. */
    public function test_refusals_and_failures_in_the_log(): void
    {
        Log::spy();
        $this->started = 403;
        ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH);
        Log::shouldNotHaveReceived('warning');
        $this->started = 503;
        ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH);
        $log = self::security();
        $this->assertSame(['denied', 'failed'], array_column($log, 'result'));
        $this->assertSame([['assign', 'not_possible'], ['assign', 'unavailable']], array_map(fn (array $row): array => [$row['details']['step'] ?? null, $row['details']['reason'] ?? null], $log));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.access.module_roles_failed' && array_keys($context) === ['reason']
            && ! str_contains((string) json_encode($context), 'sub-'))->once();
    }

    public function test_results_of_the_outcomes_in_the_log(): void
    {
        foreach (['cancelled' => null, 'unavailable' => 'failed', 'limit_reached' => 'denied', 'revoked' => 'ok'] as $outcome => $result) {
            $request = $this->viaIdent();
            ModuleRoles::start($request, self::assign(), self::PATH);
            $request->query->set(ModuleRoles::RETURN_PARAMETER, self::STEP);
            $this->outcome = ['id' => self::STEP, 'state' => 'done', 'outcome' => $outcome];
            ModuleRoles::outcome($request);
            $log = self::security();
            $this->assertSame([$outcome, $result], [end($log)['details']['outcome'] ?? null, end($log)['result']]);
        }
    }

    /** Die Sitzung merkt sich nur die letzten fünf Schritte. */
    public function test_session_keeps_the_last_five_steps(): void
    {
        $request = $this->viaIdent();
        $ids = array_map(fn (int $i): string => substr(self::STEP, 0, -1).$i, range(1, 6));
        foreach ($ids as $id) {
            $this->started = ['id' => $id, 'url' => self::URL, 'expires_at' => '2026-12-23T08:10:00Z'];
            ModuleRoles::start($request, self::assign(), self::PATH);
        }
        $shown = [];
        foreach ($ids as $id) {
            $request->query->set(ModuleRoles::RETURN_PARAMETER, $id);
            $this->outcome = ['id' => $id, 'state' => 'done', 'outcome' => 'assigned'];
            $shown[] = ModuleRoles::outcome($request);
        }
        $this->assertSame([null, ...array_fill(0, 5, 'assigned')], $shown);
    }

    /** Eine halbe Liste könnte eine Rolle verschweigen: Unerwartetes weist die ganze Antwort ab. */
    #[DataProvider('unexpected')]
    public function test_unexpected_answer_is_refused(callable $change): void
    {
        $this->people = $change(self::answer());

        $this->assertSame(['data' => null, 'problem' => 'unavailable', 'more' => false], ModuleRoles::people($this->viaIdent()));
    }

    public function test_failures_have_fixed_codes(): void
    {
        foreach ([403 => 'not_possible', 404 => 'not_possible', 422 => 'not_possible', 503 => 'unavailable', 500 => 'unavailable', 401 => 'unavailable'] as $status => $problem) {
            [$this->people, $this->started] = [$status, $status];
            $this->assertSame($problem, ModuleRoles::people($this->viaIdent())['problem'], (string) $status);
            $this->assertSame(['url' => null, 'problem' => $problem], ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH), (string) $status);
        }
    }

    public function test_page_size_and_frequency_are_limited(): void
    {
        for ($i = 0; $i < ModuleRoles::PER_MINUTE; $i++) {
            ModuleRoles::people($this->viaIdent());
        }
        try {
            ModuleRoles::people($this->viaIdent());
            $this->fail('Erwartet: zu viele Abfragen.');
        } catch (ThrottleRequestsException $e) {
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }
        $this->travel(61)->seconds();
        $this->school->people = array_fill_keys(array_map(fn (int $i): string => 'k-'.$i, range(0, ModuleRoles::MAX_PEOPLE)), 'Beispiel');
        $this->expectException(LogicException::class);
        ModuleRoles::people($this->viaIdent());
    }

    /** VM7, VM14: Der Schritt nennt die Seite von Ident; das Protokoll nennt weder Person noch Rolle noch Grund. */
    public function test_step_leads_to_ident_and_back(): void
    {
        $request = $this->viaIdent();
        $step = ['action' => 'suspend', 'person' => self::PERSON, 'role' => 'editor', 'until' => '2027-01-15', 'reason' => 'long_absence'];
        $this->assertSame(['url' => self::URL, 'problem' => null], ModuleRoles::start($request, $step, self::PATH));
        Http::assertSent(fn (ClientRequest $r): bool => $r->data() == ['organization_id' => self::LED, 'actor' => 'sub-1', 'subject' => 'sub-2', 'role' => 'editor', 'action' => 'suspend',
            'until' => '2027-01-15', 'reason' => 'long_absence', 'return_path' => self::PATH]);

        $request->query->set(ModuleRoles::RETURN_PARAMETER, self::STEP);
        $this->outcome = ['id' => self::STEP, 'state' => 'open', 'outcome' => null];
        $this->assertNull(ModuleRoles::outcome($request));
        $this->outcome = ['id' => self::STEP, 'state' => 'done', 'outcome' => 'suspended'];
        $this->assertSame('suspended', ModuleRoles::outcome($request));
        $this->assertNull(ModuleRoles::outcome($request));   // jeder Ausgang erscheint einmal

        $log = self::security();
        $this->assertSame(['access.module_role.started', 'access.module_role.finished'], array_column($log, 'action'));
        $this->assertSame(['ok', 'ok'], array_column($log, 'result'));
        $this->assertSame(['source' => 'ident', 'step' => 'suspend', 'outcome' => 'suspended'], array_intersect_key($log[1]['details'], ['source' => 1, 'step' => 1, 'outcome' => 1]));
        foreach ($log as $row) {
            $this->assertStringContainsString(self::STEP, $row['raw']);
            foreach ([self::PERSON, 'sub-2', 'editor', 'long_absence', '2027-01-15'] as $private) {
                $this->assertStringNotContainsString($private, $row['raw']);
            }
        }
    }

    public function test_outcomes(): void
    {
        foreach (['requested' => 'requested', 'cancelled' => 'cancelled', 'limit_reached' => 'limit_reached', 'neu_bei_ident' => 'not_possible'] as $answer => $shown) {
            $request = $this->viaIdent();
            ModuleRoles::start($request, self::assign(), self::PATH);
            $request->query->set(ModuleRoles::RETURN_PARAMETER, strtoupper(self::STEP));
            $this->outcome = ['id' => self::STEP, 'state' => 'done', 'outcome' => $answer];
            $this->assertSame($shown, ModuleRoles::outcome($request));
        }
        $request = $this->viaIdent();
        ModuleRoles::start($request, self::assign(), self::PATH);
        $request->query->set(ModuleRoles::RETURN_PARAMETER, self::STEP);
        $this->outcome = 503;
        $this->assertSame('unavailable', ModuleRoles::outcome($request));
        $this->outcome = ['id' => self::STEP, 'state' => 'done', 'outcome' => 'assigned'];
        $this->assertSame('assigned', ModuleRoles::outcome($request));   // erneut laden holt den Ausgang nach

        $foreign = $this->viaIdent();   // andere Sitzung
        $foreign->query->set(ModuleRoles::RETURN_PARAMETER, self::STEP);
        $sent = count(Http::recorded());
        $this->assertNull(ModuleRoles::outcome($foreign));
        $this->assertCount($sent, Http::recorded());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidSteps(): array
    {
        return [
            'Schritt' => [['action' => 'delete']], 'fremdes Konto' => [['person' => self::ADMIN2]], 'ohne Verknüpfung' => [['person' => self::STAFF]], 'ohne Person' => [['person' => null]],
            'Rolle nicht vergebbar' => [['role' => 'lead']], 'Rolle unbekannt' => [['role' => 'frei erfunden']], 'ohne Ende' => [['until' => null]], 'kein Tag' => [['until' => '2027-02-30']],
            'Zeitpunkt' => [['until' => '2027-06-30T00:00:00Z']], 'freier Grund' => [['action' => 'suspend', 'reason' => 'Notiz zur Person']], 'Liste' => [['person' => [self::PERSON]]],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('invalidSteps')]
    public function test_invalid_steps_never_reach_ident(array $change): void
    {
        $this->assertSame(['url' => null, 'problem' => 'not_possible'], ModuleRoles::start($this->viaIdent(), [...self::assign(), ...$change], self::PATH));
        Http::assertNothingSent();
        $log = self::security();
        $this->assertSame(['denied'], array_column($log, 'result'));
        $this->assertStringNotContainsString('Notiz', $log[0]['raw']);
    }

    /** Entziehen und Aufheben gehen auch, wenn die Rolle nicht mehr vergebbar ist. */
    public function test_revoke_a_role_that_is_no_longer_assignable(): void
    {
        $this->assertSame(self::URL, ModuleRoles::start($this->viaIdent(), ['action' => 'revoke', 'person' => self::PERSON, 'role' => 'lead', 'until' => '2027-01-01'], self::PATH)['url']);
        Http::assertSent(fn (ClientRequest $r): bool => ! isset($r['until']));
    }

    /** Nur ein Schritt mit gültiger Kennung und Adresse gilt; Gross- und Kleinschreibung spielt dabei keine Rolle. */
    public function test_form_of_the_started_step(): void
    {
        foreach ([['url' => self::URL], ['id' => 'kein-schritt', 'url' => self::URL], ['id' => [self::STEP], 'url' => self::URL], ['id' => self::STEP], ['id' => self::STEP, 'url' => [self::URL]],
            ['id' => self::STEP, 'url' => 'https://name@ident.example.test/rollen/1'], ['id' => self::STEP, 'url' => 'https:///']] as $answer) {
            $this->started = $answer;
            $this->assertSame(['url' => null, 'problem' => 'unavailable'], ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH), (string) json_encode($answer));
        }

        $url = 'HTTPS://IDENT.example.test:443/rollen/1';
        $this->started = ['id' => strtoupper(self::STEP), 'url' => $url];
        $request = $this->viaIdent();
        $this->assertSame(['url' => $url, 'problem' => null], ModuleRoles::start($request, self::assign(), self::PATH));
        $request->query->set(ModuleRoles::RETURN_PARAMETER, self::STEP);
        $this->assertSame('assigned', ModuleRoles::outcome($request));
    }

    /** Eine unklare Antwort zum Ausgang gilt nie als Erfolg, und gefragt wird genau nach diesem Schritt. */
    public function test_form_of_the_outcome(): void
    {
        $request = $this->viaIdent();
        ModuleRoles::start($request, self::assign(), self::PATH);
        $request->query->set(ModuleRoles::RETURN_PARAMETER, strtoupper(self::STEP));
        $valid = ['id' => self::STEP, 'state' => 'done', 'outcome' => 'assigned'];
        foreach ([['id' => '0193a1b2-0000-7000-8000-00000000b002'], ['id' => null], ['id' => [self::STEP]], ['state' => 'fertig'], ['state' => null], ['outcome' => null], ['outcome' => ['assigned']]] as $change) {
            $this->outcome = [...$valid, ...$change];
            $this->assertSame('unavailable', ModuleRoles::outcome($request), (string) json_encode($change));
        }
        $this->outcome = [...$valid, 'id' => strtoupper(self::STEP)];
        $this->assertSame('assigned', ModuleRoles::outcome($request));
        Http::assertSent(fn (ClientRequest $r): bool => $r->method() === 'GET' && str_ends_with($r->url(), '/api/v1/access/module-roles/steps/'.self::STEP));
    }

    /** Weitergeleitet wird nur zu Ident selbst. */
    public function test_foreign_address_is_refused(): void
    {
        foreach (['https://anders.example/rollen/1', 'http://ident.example.test/rollen/1', 'https://ident.example.test@anders.example/', 'https://ident.example.test:8443/rollen/1', '//ident.example.test/1', 'javascript:1', null] as $url) {
            $this->started = ['id' => self::STEP, 'url' => $url];
            $this->assertSame(['url' => null, 'problem' => 'unavailable'], ModuleRoles::start($this->viaIdent(), self::assign(), self::PATH), (string) $url);
        }
        foreach (['https://anders.example', '//anders.example', '/pfad mit leer', 'ohne'] as $path) {
            try {
                ModuleRoles::start($this->viaIdent(), self::assign(), $path);
                $this->fail($path);
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_page(): void
    {
        $page = $this->browser()->get(self::PATH)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Eva &lt;b&gt;Muster', false)->assertSee('Schule Beispiel')->assertSee('mailto:rechte@schule.example')->assertSee('Weitere Personen')
            ->assertSee('max="2027-12-23"', false)->assertSee('mit zweiter Person')->assertSee('aria-current="page"', false);
        $this->assertStringNotContainsString('sub-', (string) $page->getContent());
        $this->assertStringNotContainsString('eduksx::access.', (string) $page->getContent());

        // Suche und Blättern stehen nie in der Adresse
        $this->browser()->post(self::PATH, ['suche' => 'Eva', 'seite' => '2'])->assertOk()->assertSee('value="Eva"', false)->assertSee('Vorherige Personen');
        $this->assertSame([self::LED, 'Eva', 2], end($this->school->asked));
        $this->assertStringNotContainsString('Eva', (string) json_encode(session()->except(['_token'])));   // das zufällige Token kann «Eva» enthalten

        $this->people['review_pending'] = true;
        $this->browser()->get(self::PATH)->assertSee('warten auf die Sichtung')->assertDontSee('/vergeben"', false)->assertDontSee('/aussetzen"', false)->assertSee('/entziehen"', false);
        $this->people = 403;
        $this->browser()->get(self::PATH)->assertOk()->assertSee('die die Schule dafür bestimmt hat')->assertDontSee('role="search"', false);
        $this->people = 503;
        $this->browser()->get(self::PATH)->assertOk()->assertSee('zurzeit nicht verfügbar');
    }

    public function test_steps_through_the_page(): void
    {
        $this->browser()->post(self::PATH.'/vergeben', ['person' => self::PERSON, 'rolle' => 'editor', 'bis' => '2027-06-30'])->assertRedirect(self::URL);
        Http::assertSent(fn (ClientRequest $r): bool => ($r['return_path'] ?? null) === self::PATH);
        $this->get(self::PATH.'?ident_step='.self::STEP)->assertOk()->assertSee('Rolle vergeben. Ist die Person angemeldet');
        $this->get(self::PATH.'?ident_step='.self::STEP)->assertOk()->assertDontSee('Rolle vergeben. Ist die Person angemeldet');

        $this->browser()->from(self::PATH)->post(self::PATH.'/aussetzen', ['person' => self::PERSON, 'rolle' => 'editor', 'bis' => '2027-01-15', 'grund' => 'frei'])->assertRedirect(self::PATH)->assertSessionHasErrors('schritt');
        $this->browser()->post(self::PATH.'/loeschen')->assertNotFound();
    }

    /** Ohne Einrichtung gibt es weder Seite noch Einstieg; die Seite hängt nicht am lokalen Betrieb der Rechteverwaltung. */
    public function test_page_only_when_the_module_set_it_up(): void
    {
        $this->browser()->get(self::PATH)->assertSee('href="'.url(self::PATH).'"', false);
        RightsOverview::using(null);
        $this->assertFalse(ModuleRoles::available());   // ohne Bezeichnungen
        RightsOverview::using(new OverviewTexts);
        ModuleRoles::using(null);
        $this->browser()->get(self::PATH)->assertNotFound();
        $this->browser()->post(self::PATH.'/vergeben')->assertNotFound();
        $this->assertFalse(ModuleRoles::offered($this->viaIdent()));
    }

    /** VM3, VM18, VM19: Regeln des Schlüssels; er zählt zur Version des Manifests, aber nicht zum lokalen Stand. */
    public function test_manifest_rules(): void
    {
        $manifest = config('eduksx.access');
        $problems = fn (mixed $marked, array $with = []): array => AccessManifest::problems([...$manifest, ...$with, 'assignable_roles' => $marked]);
        $this->assertSame([], $problems([]));
        $this->assertCount(1, $problems(['a' => 'editor']));
        $this->assertCount(1, $problems(['editor', 'editor']));
        $this->assertCount(1, $problems(['gibt_es_nicht']));
        $this->assertCount(1, $problems(['moderation']));   // Plattformrolle
        $this->assertCount(2, $problems(['gibt_es_nicht', 'gibt_es_nicht']));   // doppelt und unbekannt, je einmal
        $this->assertCount(1, $problems(['editor', 7]));
        $this->assertSame(['editor'], AssignableRoles::of([...$manifest, 'assignable_roles' => ['editor', 'gibt_es_nicht', 7, 'editor']]));
        $this->assertSame([], AssignableRoles::of([...$manifest, 'mode' => 'platform']));
        $ability = $manifest['abilities']['terms.read'];
        foreach ([['sensitive' => true, 'expiry_required' => true, 'approval' => true, 'step_up' => true, 'protection' => 'privileged', 'inheritable' => false, 'delegable' => false], ['elevated' => true]] as $change) {
            $changed = [...$manifest['abilities'], 'terms.secret' => [...$ability, ...$change, 'label' => 'Geschützt']];
            $this->assertNotSame([], preg_grep('/VM3/', $problems(['lead'], ['abilities' => $changed, 'roles' => [...$manifest['roles'], 'lead' => ['terms.secret']]])));
        }
        $without = array_diff_key($manifest, ['assignable_roles' => 1]);
        $this->assertNotSame(AccessManifest::fingerprint($manifest), AccessManifest::fingerprint($without));
        $this->assertSame(ManifestRelease::snapshot($without), ManifestRelease::snapshot($manifest));
    }

    /** VM4: Eine im Modul vergebene Rolle gibt keine Befugnis in der Rechteverwaltung. */
    public function test_module_assignment_gives_no_authority(): void
    {
        $request = $this->viaIdent();
        $this->assertSame(['i-1'], array_keys(ClaimAuthority::assignments(self::LED, self::ADMIN)));
        $request->attributes->set(AccessGates::ROLE_CLAIM, self::claim(entry: ['role' => 'editor', 'assignment' => 'm-1', 'origin' => 'module', 'valid_until' => '2027-06-30T22:00:00Z']));
        $this->assertSame([], ClaimAuthority::assignments(self::LED, self::ADMIN));
    }

    /** Wer nur diese Seite sieht, kommt vom Anfang der Rechteverwaltung direkt dorthin. */
    public function test_start_of_the_administration_leads_here(): void
    {
        $this->browser()->get('/rechte')->assertRedirect(self::PATH);
    }

    /** VM22 h: Der Entzug einer Zuweisung sperrt nur sie. Das Konto ruht nicht, die übrigen Rollen gelten unter neuer Kennung weiter. */
    public function test_revoked_assignment_never_rests_the_account(): void
    {
        $before = DB::table(Federation::TABLE)->count();
        AccessState::applyState(['organization_id' => self::LED, 'module' => 'glossary', 'security_version' => 3, 'configuration_version' => '2', 'generated_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true, 'released' => ReleasedState::of(), 'entries' => [['kind' => 'assignment', 'effect' => 'revoked', 'id' => 'i-1', 'security_version' => 3, 'effective_at' => now('UTC')->format('Y-m-d\TH:i:s\Z')]]]);

        $this->assertFalse(self::reads(self::LED, self::claim())->allowed);
        $renewed = self::claim(entry: ['role' => 'reader', 'assignment' => 'i-2', 'source_role' => 'pedagogy.teacher']);
        $this->assertTrue(self::reads(self::LED, $renewed)->allowed);
        $this->assertSame($before, DB::table(Federation::TABLE)->count());
        $this->assertSame(0, DB::table(SecurityLog::table())->where('action', 'like', 'federation.%')->count());
        $this->assertTrue(ModuleRoles::offered($this->viaIdent()));
    }
}

/** Personen eines erfundenen Moduls. */
final class SchoolPeople implements ListsModulePeople
{
    /** @var list<array{string, string|null, int}> */
    public array $asked = [];

    /** @param  array<string, string>  $people */
    public function __construct(public array $people) {}

    public function people(string $organizationId, ?string $search, int $page): array
    {
        $this->asked[] = [$organizationId, $search, $page];
        $people = [];
        foreach ($this->people as $account => $name) {
            $people[] = ['account' => (string) $account, 'name' => $name];
        }

        return ['people' => $people, 'more' => $people !== []];
    }

    public function includes(string $organizationId, string $account): bool
    {
        return isset($this->people[$account]);
    }
}
