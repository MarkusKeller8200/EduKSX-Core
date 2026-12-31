<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Access\RoleHandover;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Lokal geführte Rollen als Vorschläge an Ident übergeben (F135, #528; Architektur KONZEPT-ROLLEN §8n). Nur erfundene Konten. */
final class RoleHandoverTest extends BesideIdentTestCase
{
    private const TRANSFER = '0193a1b2-0000-7000-8000-00000000c001';

    private const URL = self::ISSUER.'/portal/uebernahme?transfer='.self::TRANSFER;

    private const PATH = '/rechte/uebergabe';

    /** @var array<string, mixed>|int Abweichung der Antwort oder Fehlerstatus */
    private array|int $answer = [];

    /** @var array<string, string> */
    private array $names = [self::ADMIN => 'Aus Beispiel', self::PERSON => 'Eva <b>Muster</b>', self::STAFF => 'Ohne Verknüpfung', self::EMERGENCY => 'Notfall'];

    /** @var list<array{string, list<string>}> */
    private array $asked = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('app.timezone', 'Europe/Zurich');
        $config->set('app.locale', 'de');
        $config->set('eduksx.access_admin.enabled', true);
        $config->set('eduksx.access_admin.middleware', ['web']);
        $config->set('eduksx.access_state.token', 'dienst-token');
        $config->set('eduksx.access_handover', ['organizations' => strtoupper(self::LED).', kaputt', 'token' => 'uebergabe-token']);
        $access = $config->get('eduksx.access');
        $config->set('eduksx.access', [...$access, 'roles' => [...$access['roles'], 'editor' => ['terms.read']],
            'function_roles' => [...$access['function_roles'], 'pedagogy.teacher' => ['reader', 'editor'], 'administration.clerk' => ['reader']]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        RoleHandover::using(function (string $organization, array $accounts): array {
            $this->asked[] = [$organization, $accounts];

            return $this->names;
        });
        IdentTransitions::lead(self::LED);
        IdentityLinks::link(self::identity(), self::ADMIN);
        IdentityLinks::link(self::identity('sub-2'), self::PERSON);
        Http::fake(fn (ClientRequest $r) => is_int($this->answer) ? Http::response('{}', $this->answer) : Http::response([...['transfer_id' => self::TRANSFER, 'organization_id' => $r['organization_id'],
            'module' => 'glossary', 'nonce' => $r['nonce'], 'state' => 'awaiting_confirmation', 'received' => count($r['proposals']), 'expires_at' => '2026-12-23T08:10:00Z'], ...$this->answer], 202));
    }

    protected function tearDown(): void
    {
        RoleHandover::using(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $with */
    private static function claim(string $source = 'org_admin', array $with = []): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now, 'sid' => 's-1', ...$with];
        $claims['eduksx_orgs'] = [['id' => self::LED, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => self::LED, 'version' => '1', 'actor' => 'person', 'modules' => ['glossary' => [
            ['role' => 'reader', 'assignment' => 'i-1', 'source_role' => $source, 'scopes' => ['organization' => self::LED], 'inherited' => false]]]];

        return RoleClaim::read($claims, 'glossary', self::LED, 'client-1', CarbonImmutable::now());
    }

    private function viaIdent(?RoleClaim $claim = null, string $account = self::ADMIN, ?string $provider = 'ident'): Request
    {
        $request = $this->signedIn($account, $provider);
        $request->attributes->set(AccessGates::ROLE_CLAIM, $claim ?? self::claim());

        return $request;
    }

    private function browser(string $source = 'org_admin'): static
    {
        $this->flushSession();
        $this->signedIn(self::ADMIN);
        Event::forget(RouteMatched::class);
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $event->request->attributes->set(AccessGates::ROLE_CLAIM, self::claim($source)));

        return $this->withSession([Federation::SESSION_PROVIDER => 'ident']);
    }

    /** @param  array<string, mixed>  $with */
    private static function row(string $subject, string $role = 'administration.clerk', array $with = [], string $organization = self::LED): string
    {
        $id = self::insert($organization, $subject, $role);
        if ($with !== []) {
            DB::table('access_assignments')->where('id', $id)->update($with);
        }

        return $id;
    }

    /** @return list<string> */
    private function reasons(): array
    {
        $overview = RoleHandover::overview($this->viaIdent());
        $this->assertNotNull($overview);
        $this->assertSame([], $overview['ready']);

        return array_column($overview['held'], 'reason');
    }

    /** UE2, UE4: Vorschau mit Namen, übergeben nur Kennung, Modulrolle, Organisation und Enddatum. */
    public function test_preview_and_handover(): void
    {
        $a = self::row(self::PERSON, 'pedagogy.teacher', ['valid_until' => '2027-07-31 22:00:00', 'dormant_at' => '2026-12-01 00:00:00', 'dormant_reason' => 'linked']);
        self::row(self::STAFF);
        self::row(self::PERSON, organization: self::ORG);   // andere Organisation

        $overview = RoleHandover::overview($this->viaIdent());
        $this->assertSame([
            ['key' => $a.'.editor', 'name' => 'Eva <b>Muster</b>', 'role' => 'editor', 'until' => '2027-07-31', 'dormant' => true],
            ['key' => $a.'.reader', 'name' => 'Eva <b>Muster</b>', 'role' => 'reader', 'until' => '2027-07-31', 'dormant' => true],
        ], $overview['ready'] ?? null);
        $this->assertSame([['name' => 'Ohne Verknüpfung', 'role' => 'reader', 'reason' => 'not_linked']], $overview['held'] ?? null);
        $this->assertSame(self::LED, $this->asked[0][0]);
        $this->assertEqualsCanonicalizing([self::PERSON, self::STAFF], $this->asked[0][1]);
        Http::assertNothingSent();

        $before = DB::table('access_assignments')->orderBy('id')->get()->all();
        $this->assertSame(['url' => self::URL, 'problem' => null], RoleHandover::start($this->viaIdent(), [$a.'.reader', $a.'.reader']));
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === self::ISSUER.'/api/v1/access/proposals' && $r->hasHeader('Authorization', 'Bearer uebergabe-token')
            && $r['organization_id'] === self::LED && $r['proposals'] === [['sub' => 'sub-2', 'role' => 'reader', 'scopes' => ['organization' => self::LED], 'valid_until' => '2027-07-31']]
            && array_keys($r->data()) === ['organization_id', 'nonce', 'proposals']);
        $this->assertEquals($before, DB::table('access_assignments')->orderBy('id')->get()->all());   // UE8

        $log = DB::table(SecurityLog::table())->where('action', 'access.handover.started')->get();
        $this->assertCount(1, $log);
        $this->assertSame('ok', $log[0]->result);
        $this->assertSame(['source' => 'local', 'count' => 1], array_intersect_key((array) json_decode((string) $log[0]->details, true), ['source' => 1, 'count' => 1]));
        $raw = (string) json_encode($log);
        foreach ([self::PERSON, 'sub-2', 'reader', 'Muster'] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }

    /** UE4, UE5: was nie übergeben wird, mit Grund. */
    public function test_reasons(): void
    {
        $id = self::row(self::EMERGENCY);
        $this->assertSame(['emergency'], $this->reasons());
        DB::table('access_assignments')->where('id', $id)->update(['subject' => self::PERSON, 'dormant_at' => '2026-09-24 08:00:00', 'dormant_reason' => 'organization']);   // genau 90 Tage
        $this->assertSame(['too_old'], $this->reasons());
        DB::table('access_assignments')->where('id', $id)->update(['dormant_at' => '2026-09-24 08:00:01']);
        $this->assertCount(1, RoleHandover::overview($this->viaIdent())['ready'] ?? []);
        DB::table('access_assignments')->where('id', $id)->update(['dormant_at' => null, 'dormant_reason' => null, 'state' => 'suspended']);
        $this->assertSame(['blocked'], $this->reasons());
        DB::table('access_assignments')->where('id', $id)->update(['state' => 'active', 'scopes' => json_encode(['organization' => self::LED, 'class' => 'k-1'])]);
        $this->assertSame(['scope'], $this->reasons());
        DB::table('access_assignments')->where('id', $id)->update(['scopes' => json_encode(['organization' => self::LED]), 'function_role' => 'leadership.school_head']);
        $this->assertSame(['no_role'], $this->reasons());
        Http::assertNothingSent();
    }

    /** Gesperrt in Ident oder lokal: nie (UE5). */
    public function test_locked_accounts_stay_out(): void
    {
        self::row(self::PERSON);
        foreach ([['sub-2', 'ident'], [self::PERSON, 'local']] as [$id, $source]) {
            $entry = (string) Str::uuid7();
            DB::table('access_state_entries')->insert(['id' => $entry, 'organization_id' => self::LED, 'source' => $source, 'kind' => AccessState::ACCOUNT, 'entry_id' => $id, 'effect' => 'locked',
                'security_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->assertSame(['blocked'], $this->reasons(), $source);
            DB::table('access_state_entries')->where('id', $entry)->delete();
        }
    }

    /** @return array<string, array{string, string|null}> Ende in UTC, letzter Tag in Ident */
    public static function ends(): array
    {
        return ['Mitternacht in Zürich' => ['2027-07-31 22:00:00', '2027-07-31'], 'Tagesende in UTC' => ['2027-07-31 23:59:59', '2027-07-31'], 'Tagesende in Zürich' => ['2027-07-31 21:59:59', '2027-07-31'],
            'Mittag' => ['2027-07-31 10:00:00', '2027-07-30'], 'heute' => ['2026-12-23 22:59:59', '2026-12-23'], 'heute Mittag' => ['2026-12-23 12:00:00', null]];
    }

    /** UE5: in Ident nie länger als bisher. */
    #[DataProvider('ends')]
    public function test_never_longer(string $end, ?string $day): void
    {
        self::row(self::PERSON, with: ['valid_until' => $end]);
        if ($day === null) {
            $this->assertSame(['ending'], $this->reasons());

            return;
        }
        $this->assertSame([$day], array_column(RoleHandover::overview($this->viaIdent())['ready'] ?? [], 'until'));
    }

    /** UE5: Die 90 Tage laufen auch, wenn der tägliche Lauf das Ruhen nie vermerkt hat. */
    public function test_dormancy_without_daily_run(): void
    {
        $id = self::row(self::PERSON);
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['started_at' => '2026-11-23 08:00:00']);   // vor 30 Tagen
        $this->assertSame([true], array_column(RoleHandover::overview($this->viaIdent())['ready'] ?? [], 'dormant'));
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['started_at' => '2026-08-25 08:00:00']);   // vor 120 Tagen
        $this->assertSame(['too_old'], $this->reasons());
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->update(['started_at' => '2026-09-24 08:00:00']);   // vor 90 Tagen
        $this->assertCount(1, RoleHandover::overview($this->viaIdent())['ready'] ?? []);
        DB::table('access_assignments')->where('id', $id)->update(['sensitive' => true, 'decided_by_id' => 'konto-b', 'decided_at' => now()]);   // ruht ab sofort
        $this->assertSame(['too_old'], $this->reasons());
    }

    /** UE5: Zwei Organisationen im Modul für eine in Ident: Aus einer Rolle für eine würde eine für beide. */
    public function test_several_organizations_for_one(): void
    {
        self::row(self::PERSON);
        IdentTransitions::lead(self::ORG, self::LED);
        $this->assertNull(RoleHandover::overview($this->viaIdent()));
    }

    /** UE5: Wartet im Modul ein Recht der Rolle auf die Freigabe, geht sie nicht mit. */
    public function test_unreleased_rights(): void
    {
        self::row(self::PERSON);
        config(['eduksx.access_mappings.enabled' => true]);
        $this->assertSame(['not_released'], $this->reasons());
    }

    /** Das allgemeine Dienst-Token des Moduls genügt nie (UE3). */
    public function test_general_token(): void
    {
        config(['eduksx.access_handover.token' => 'dienst-token']);
        $this->assertFalse(RoleHandover::available());
    }

    /** Ohne Hinweis: Dienste, Beantragtes, Entzogenes, Abgelaufenes, Künftiges, Delegiertes und Konten, die das Modul nicht nennt. */
    public function test_never_mentioned(): void
    {
        self::row('dienst-1', with: ['actor' => 'service', 'function_role' => null, 'module_roles' => '["reader"]']);
        self::row(self::PERSON, with: ['state' => 'revoked', 'ended_at' => '2026-12-01 00:00:00']);
        self::row(self::PERSON, with: ['state' => 'requested']);
        self::row(self::PERSON, with: ['valid_until' => '2026-12-23 08:00:00']);
        self::row(self::PERSON, with: ['valid_from' => '2026-12-24 00:00:00']);
        self::row(self::PERSON, with: ['delegated_from' => self::ORG]);
        self::row(self::ADMIN2);
        $this->assertSame(['ready' => [], 'held' => []], RoleHandover::overview($this->viaIdent()));
    }

    /** UE7: je Konto und Rolle ein Eintrag, der am längsten gültige. */
    public function test_one_entry_per_role(): void
    {
        self::row(self::PERSON, with: ['valid_until' => '2027-01-31 23:00:00']);
        $longest = self::row(self::PERSON);
        self::row(self::PERSON, with: ['valid_until' => '2027-02-28 23:00:00']);
        $ready = RoleHandover::overview($this->viaIdent())['ready'] ?? [];
        $this->assertSame([[$longest.'.reader', null]], array_map(fn (array $each): array => [$each['key'], $each['until']], $ready));
        RoleHandover::start($this->viaIdent(), [$longest.'.reader']);
        Http::assertSent(fn (ClientRequest $r): bool => ! array_key_exists('valid_until', $r['proposals'][0]));
    }

    /** UE2: nur über Ident, mit Recht und zweitem Faktor, nie mit Notfallkonto. */
    public function test_who(): void
    {
        $id = self::row(self::PERSON);
        $refused = [
            'lokal' => fn (): Request => $this->viaIdent(provider: null),
            'Notfallkonto' => fn (): Request => $this->viaIdent(account: self::EMERGENCY),
            'andere Person' => fn (): Request => $this->viaIdent(account: self::PERSON),
            'ohne Recht' => fn (): Request => $this->viaIdent(self::claim('pedagogy.teacher')),
            'ohne zweiten Faktor' => fn (): Request => $this->viaIdent(self::claim(with: ['amr' => ['pwd']])),
            'ohne Token' => fn (): Request => $this->signedIn(self::ADMIN, 'ident'),
        ];
        foreach ($refused as $name => $request) {
            $this->assertFalse(RoleHandover::offered($request()), $name);
            $this->assertNull(RoleHandover::overview($request()), $name);
            $this->assertSame(['url' => null, 'problem' => 'not_possible'], RoleHandover::start($request(), [$id.'.reader']), $name);
        }
        $this->assertTrue(RoleHandover::offered($this->viaIdent()));
        Http::assertNothingSent();
        $this->assertSame([], $this->asked);
    }

    /** UE13: ab Werk aus; nur für eingeschaltete Schulen und mit eigenem Token. */
    public function test_off_by_default(): void
    {
        $given = config('eduksx.access_handover');
        foreach ([['organizations' => ''], ['token' => null], ['token' => '']] as $without) {
            config(['eduksx.access_handover' => [...$given, ...$without]]);
            $this->assertFalse(RoleHandover::available());
            $this->browser()->get(self::PATH)->assertNotFound();
            $this->browser()->post(self::PATH)->assertNotFound();
        }
        config(['eduksx.access_handover' => [...$given, 'organizations' => [self::ORG]]]);
        $this->assertTrue(RoleHandover::available());
        $this->assertNull(RoleHandover::overview($this->viaIdent()));
        config(['eduksx.access_handover' => $given]);
        RoleHandover::using(null);
        $this->assertFalse(RoleHandover::available());
        $this->assertSame(['organizations' => '', 'token' => null], (require __DIR__.'/../../../config/eduksx.php')['access_handover']);
    }

    /** UE5, #633: Ohne Schule beim Konto gibt es keine Übergabe, auch nicht auf direktem Weg; vor dem Anschluss ein Hinweis. */
    public function test_module_without_school_on_the_account(): void
    {
        $id = self::row(self::PERSON);
        $this->assertFalse(RoleHandover::reassignmentNotice(self::ORG), 'andere Module: kein Hinweis');
        config(['eduksx.ident_reconciliation.per_account' => true]);
        $this->assertFalse(RoleHandover::available());
        $this->assertFalse(RoleHandover::offered($this->viaIdent()));
        $this->assertNull(RoleHandover::overview($this->viaIdent()));
        $this->assertSame(['url' => null, 'problem' => 'not_possible'], RoleHandover::start($this->viaIdent(), [$id.'.reader']));
        $this->browser()->get(self::PATH)->assertNotFound();
        $this->browser()->post(self::PATH, ['rollen' => [$id.'.reader']])->assertNotFound();
        Http::assertNothingSent();
        $this->assertSame([], $this->asked);
        $this->assertTrue(RoleHandover::reassignmentNotice(self::ORG));
        $this->assertFalse(RoleHandover::reassignmentNotice(self::LED), 'nach dem Anschluss: kein Hinweis');
        config(['eduksx.federation.providers' => []]);
        $this->assertFalse(RoleHandover::reassignmentNotice(self::ORG), 'ohne Ident: kein Hinweis');
    }

    /** Veralteter Stand von Ident: keine Übergabe. */
    public function test_stale_state(): void
    {
        self::row(self::PERSON);
        DB::table('access_states')->where('organization_id', self::LED)->update(['synced_at' => '2026-12-23 07:00:00']);
        $this->assertNull(RoleHandover::overview($this->viaIdent()));
    }

    /** Nach dem Zurückspielen einer Sicherung könnte Entzogenes wieder da sein: bis zum Pflichtlauf keine Übergabe. */
    public function test_restored_backup(): void
    {
        self::row(self::PERSON);
        $path = sys_get_temp_dir().'/eduksx-ruhe-'.bin2hex(random_bytes(4));
        config(['eduksx.rest_register.key' => ErasureRegister::generateKey(), 'eduksx.rest_register.path' => $path]);
        RestRegister::initialize();
        $this->assertNotNull(RoleHandover::overview($this->viaIdent()));
        DB::table('access_rest_register')->update(['pending_at' => now('UTC'), 'pending_reason' => 'restored']);
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->assertNull(RoleHandover::overview($this->viaIdent()));
        File::deleteDirectory($path);
    }

    /** Die Auswahl gilt nur, wenn alles daraus noch übergeben werden darf. */
    public function test_selection(): void
    {
        $id = self::row(self::PERSON);
        $other = self::row(self::STAFF);
        foreach ([[], [$id.'.reader', $other.'.reader'], [$id.'.editor'], [['x']], array_map(strval(...), range(1, 201))] as $selected) {
            $this->assertSame('selection', RoleHandover::start($this->viaIdent(), $selected)['problem']);
        }
        Http::assertNothingSent();
        $this->assertSame(['denied'], DB::table(SecurityLog::table())->where('action', 'access.handover.started')->distinct()->pluck('result')->all());
    }

    /** @return array<string, array{array<string, mixed>|int, string}> */
    public static function answers(): array
    {
        return [
            'aus' => [503, 'unavailable'], 'verloren' => [500, 'unavailable'], 'Einmalwert' => [409, 'unavailable'], 'nicht freigegeben' => [404, 'not_possible'], 'Token' => [403, 'not_possible'],
            'ungültig' => [422, 'not_possible'], 'zu viele' => [429, 'limit_reached'], 'andere Schule' => [['organization_id' => self::ORG], 'unavailable'], 'anderes Modul' => [['module' => 'registry'], 'unavailable'],
            'anderer Einmalwert' => [['nonce' => 'AAAAAAAAAAAAAAAAAAAAAA'], 'unavailable'], 'andere Anzahl' => [['received' => 7], 'unavailable'], 'Form' => [['transfer_id' => '../x'], 'unavailable'],
        ];
    }

    /** @param  array<string, mixed>|int  $answer */
    #[DataProvider('answers')]
    public function test_failures(array|int $answer, string $problem): void
    {
        $id = self::row(self::PERSON);
        $this->answer = $answer;
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.json_encode($message->context);
        });
        $this->assertSame(['url' => null, 'problem' => $problem], RoleHandover::start($this->viaIdent(), [$id.'.reader']));
        $this->assertNotSame([], $lines);
        $this->assertStringNotContainsString('sub-', implode($lines));
        $this->assertStringNotContainsString('uebergabe-token', implode($lines));
        $row = DB::table(SecurityLog::table())->where('action', 'access.handover.started')->sole();
        $this->assertSame($problem === 'unavailable' ? 'failed' : 'denied', $row->result);
    }

    public function test_page(): void
    {
        $id = self::row(self::PERSON);
        self::row(self::STAFF);
        $page = $this->browser()->get(self::PATH)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Rollen an Ident übergeben')->assertSee('Eva &lt;b&gt;Muster&lt;/b&gt;', false)->assertSee('Das Konto ist noch nicht verknüpft')->assertSee('value="'.$id.'.reader"', false);
        $this->assertStringNotContainsString('sub-', (string) $page->getContent());
        $this->browser()->post(self::PATH, ['rollen' => [$id.'.reader']])->assertRedirect(self::URL);
        $this->browser()->post(self::PATH)->assertRedirect(self::PATH)->assertSessionHasErrors('rollen');
        $this->browser()->post(self::PATH, ['rollen' => 'x'])->assertRedirect(self::PATH);
        $this->browser('pedagogy.teacher')->get(self::PATH)->assertForbidden();
        $this->browser('pedagogy.teacher')->post(self::PATH, ['rollen' => [$id.'.reader']])->assertForbidden();
        DB::table('access_assignments')->delete();
        $this->browser()->get(self::PATH)->assertOk()->assertSee('Zurzeit gibt es keine Rolle');
        Http::assertSentCount(1);
    }

    /** Alle Texte liegen in jeder Sprache vor. */
    public function test_texts(): void
    {
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            $this->assertTrue(app('translator')->hasForLocale('eduksx::access.reassign_in_ident', $locale), $locale);
            foreach ([...array_map(fn (string $r): string => 'reason_'.$r, RoleHandover::REASONS), 'problem_selection', 'problem_not_possible', 'problem_limit_reached', 'problem_unavailable'] as $key) {
                $this->assertTrue(app('translator')->hasForLocale('eduksx::access.handover_'.$key, $locale), "$locale $key");
            }
        }
    }
}
