<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\ReleasedRights;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Freigegebener Stand der Rechte bei Rollen aus Ident (Architektur KONZEPT-ROLLEN §8k; E113, #468). */
class ReleasedRightsTest extends BesideIdentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['eduksx.access_state.token' => 'token-1']);
        $this->signedIn(self::PERSON, 'ident');
    }

    /** Update des Moduls: `reader` erhält zusätzlich `terms.write`; freigegeben ist noch der Stand davor. */
    private static function update(): array
    {
        $before = (array) config('eduksx.access');
        config([
            'eduksx.access.abilities' => [...$before['abilities'], 'terms.write' => [...$before['abilities']['terms.read'], 'label' => 'Begriffe bearbeiten', 'inheritable' => false, 'delegable' => false, 'sensitive' => true, 'approval' => true]],
            'eduksx.access.roles.reader' => ['terms.read', 'terms.write'],
        ]);

        return $before;
    }

    /**
     * @param  array<string, mixed>|null  $released
     * @return array<string, mixed>
     */
    private static function state(int $version, ?array $released, string $configuration = '1', ?string $organization = self::LED): array
    {
        return ($organization === null ? ['context' => 'platform'] : ['organization_id' => $organization]) + ['module' => 'glossary', 'security_version' => $version,
            'configuration_version' => $configuration, 'generated_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'entries' => []]
            + ($released === null ? [] : ['released' => $released]);
    }

    private static function claim(string $version = '1', string $organization = self::LED): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now];
        $claims['eduksx_orgs'] = [['id' => $organization, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => $organization, 'version' => $version, 'actor' => 'person', 'modules' => ['glossary' => [
            ['role' => 'reader', 'scopes' => ['organization' => $organization], 'inherited' => false, 'assignment' => 'i-1', 'source_role' => 'pedagogy.teacher']]]];

        return RoleClaim::read($claims, 'glossary', $organization, 'client-1', CarbonImmutable::now());
    }

    private static function decide(string $ability, string $version = '1'): AccessDecision
    {
        return AccessCheck::decide(self::claim($version), new AccessRequest($ability, self::LED, ['organization' => [self::LED]]));
    }

    /** FS4: Ein neues Recht in einer Rolle wartet auf die Freigabe, mit eigenem Grund; die übrigen Rechte der Rolle wirken. */
    public function test_new_right_waits_for_the_release(): void
    {
        $before = self::update();
        $this->assertTrue(AccessState::applyState(self::state(2, ReleasedState::of($before))));

        $this->assertTrue(self::decide('terms.read')->allowed);
        $this->assertSame(AccessDecision::NOT_RELEASED, self::decide('terms.write')->reason);
        $this->assertFalse(AccessCheck::shows(self::claim(), new AccessRequest('terms.write', self::LED, ['organization' => [self::LED]])));
        $this->assertSame([], AccessCheck::scopes(self::claim(), new AccessRequest('terms.write', self::LED), ['organization']));

        $this->assertTrue(AccessState::applyState(self::state(3, ReleasedState::of(), '2')));   // die Schule gibt frei
        $this->assertTrue(self::decide('terms.write', '2')->allowed);
        $this->assertFalse(self::decide('terms.read', '1')->allowed);   // Token mit der früheren Version
    }

    /** FS4: Geänderte Eigenschaften warten wie ein neues Recht; die Bezeichnung zählt nicht. */
    public function test_changed_right_waits_for_the_release(): void
    {
        AccessState::applyState(self::state(2, ReleasedState::of()));
        config(['eduksx.access.abilities' => [...config('eduksx.access.abilities'), 'terms.read' => [...config('eduksx.access.abilities')['terms.read'], 'label' => 'Lesen']]]);
        $this->assertTrue(self::decide('terms.read')->allowed);

        config(['eduksx.access.abilities' => [...config('eduksx.access.abilities'), 'terms.read' => [...config('eduksx.access.abilities')['terms.read'], 'step_up' => true]]]);
        $this->assertSame(AccessDecision::NOT_RELEASED, self::decide('terms.read')->reason);
    }

    /** FS5: Ein leerer Stand ist gültig und gibt nichts frei; ohne Stand oder mit einem aus einer anderen Version gilt dasselbe. */
    public function test_empty_and_unknown_state_release_nothing(): void
    {
        $this->assertTrue(AccessState::applyState(self::state(2, ['roles' => (object) []])));
        $this->assertSame([], AccessState::released(self::LED));
        $this->assertSame(AccessDecision::NOT_RELEASED, self::decide('terms.read')->reason);

        AccessState::applyState(self::state(3, ReleasedState::of()));
        $this->assertTrue(self::decide('terms.read')->allowed);
        AccessState::applyState(self::state(3, null));   // gleiche Version: der gehaltene Stand gilt weiter
        $this->assertTrue(self::decide('terms.read')->allowed);
        AccessState::applyState(self::state(4, null, '2'));   // neue Version ohne Stand: der frühere ist gelöscht
        $this->assertNull(AccessState::released(self::LED));
        $this->assertNull(DB::table('access_states')->where('organization_id', self::LED)->where('access_states.source', 'ident')->value('released'));
        $this->assertSame(AccessDecision::NOT_RELEASED, self::decide('terms.read', '2')->reason);

        AccessState::applyState(self::state(5, ['roles' => (object) []], '3'));
        $this->assertFalse(AccessState::applyState(self::state(4, ReleasedState::of(), '2')), 'ältere Antwort');
        $this->assertSame([], AccessState::released(self::LED));
    }

    /** FS2, FS3: Der Core verlangt den Stand nur, wenn er zur gemeldeten Version keinen kennt. */
    public function test_state_is_requested_only_for_an_unknown_version(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(self::state(1, null))
            ->push(self::state(2, null, '2'))
            ->push(self::state(2, ReleasedState::of(), '2'))]);
        $this->assertTrue(AccessState::sync(self::LED, true));
        $this->assertTrue(AccessState::sync(self::LED, true));
        $this->assertTrue(self::decide('terms.read', '2')->allowed);
        $asked = Http::recorded()->map(fn (array $pair): bool => str_contains($pair[0]->url(), 'released=1'))->all();
        $this->assertSame([false, false, true], $asked);
    }

    /** FS5, FS6: Misslingt der Abruf des Stands oder fehlt er, gelten die Sperren trotzdem; der nächste Lauf verlangt ihn erneut. */
    public function test_locks_apply_without_the_released_state(): void
    {
        $locked = ['entries' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-9', 'security_version' => 2, 'effective_at' => '2026-12-23T07:59:00Z']]] + self::state(2, null, '2');
        Http::fake(['*' => Http::sequence()->push($locked)->pushStatus(503)->push($locked)->push(['released' => ReleasedState::of()] + $locked)]);
        $this->assertFalse(AccessState::sync(self::LED, true));
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, 'sub-9'));
        $this->assertFalse(AccessState::isStale(self::LED));
        $this->assertSame(AccessDecision::NOT_RELEASED, self::decide('terms.read', '2')->reason);

        $this->assertFalse(AccessState::sync(self::LED, true));   // Ident liefert das Feld (noch) nicht
        $this->artisan('eduksx:zugriffsstand', ['--status' => true])->expectsOutputToContain('ohne freigegebenen Stand der Rechte')->assertSuccessful();
        $this->assertTrue(AccessState::sync(self::LED, true));
        $this->assertTrue(self::decide('terms.read', '2')->allowed);
        $this->assertSame([false, true, true, true], Http::recorded()->map(fn (array $pair): bool => str_contains($pair[0]->url(), 'released=1'))->all());
    }

    /** R39: Eine Antwort, die eine schon gemeldete neuere Freigabe noch nicht kennt, macht den früheren Stand nicht wieder gültig. */
    public function test_older_answer_does_not_revive_a_replaced_release(): void
    {
        AccessState::applyEvent(['organization_id' => self::LED, 'module' => 'glossary', 'security_version' => 5, 'changes' => [['kind' => 'configuration', 'effect' => 'replaced', 'id' => '3']]]);
        $this->assertFalse(AccessState::applyState(self::state(4, ReleasedState::of(), '2')));
        $this->assertSame('3', AccessState::configurationVersion(self::LED));
        $this->assertNull(AccessState::released(self::LED));
        $this->assertFalse(self::decide('terms.read', '2')->allowed);
    }

    /** F113 a: Scheitert dauerhaft nur der Abruf mit dem Stand, kommen die Sperren trotzdem an. */
    public function test_locks_arrive_while_the_released_state_keeps_failing(): void
    {
        $locked = ['entries' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-9', 'security_version' => 2, 'effective_at' => '2026-12-23T07:59:00Z']]] + self::state(2, null, '2');
        DB::table('access_states')->where('organization_id', self::LED)->update(['released' => null, 'released_version' => null]);
        Http::fake(fn (Request $request) => str_contains($request->url(), 'released=1') ? Http::response('', 500) : Http::response($locked));
        $this->assertFalse(AccessState::sync(self::LED, true));
        $this->assertTrue(AccessState::isBlocked(self::LED, AccessState::ACCOUNT, 'sub-9'));
        $this->assertFalse(AccessState::isStale(self::LED));
    }

    /** FS3: Meldet Ident eine neue Freigabe, gleicht der Core nach der Antwort sofort ab. */
    public function test_new_release_is_fetched_at_once(): void
    {
        Http::fake(['*' => Http::response(self::state(2, ReleasedState::of(), '2'))]);
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e1', AccessState::EVENT, self::ISSUER, '2026-12-23T08:00:00Z', null,
            ['organization_id' => self::LED, 'module' => 'glossary', 'security_version' => 2, 'changes' => [['kind' => 'configuration', 'effect' => 'replaced', 'id' => '2']]]);
        Event::dispatch($event->eventName(), $event);
        Http::assertNothingSent();
        $this->app->terminate();
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'organization_id='.self::LED));
        $this->assertTrue(self::decide('terms.read', '2')->allowed);
    }

    /** FS7: Eine übergangsweise noch geltende lokale Zuweisung gibt ein Recht nur, wenn es auch in Ident freigegeben ist. */
    public function test_local_assignment_needs_both_releases_where_ident_leads(): void
    {
        $before = self::update();
        AccessState::applyState(self::state(2, ReleasedState::of($before)));
        $grants = fn (string $organization): array => array_map(fn (string $ability): bool => ReleasedRights::grants(ReleasedRights::local($organization), $ability), ['terms.read', 'terms.write']);
        $this->assertSame([true, false], $grants(self::LED));
        $this->assertSame([true, true], $grants(self::ORG), 'lokale Organisation: nur der lokale Stand');
        config(['eduksx.access_mappings.enabled' => true]);   // lokal ist nichts freigegeben
        $this->assertSame([false, false], $grants(self::LED));
        $this->assertTrue(self::decide('terms.read')->allowed, 'Rolle aus Ident: nur der Stand aus Ident');
    }

    /** FS7, MX9: Die lokale Zuweisung gilt im Übergang weiter, aber nur mit den auch in Ident freigegebenen Rechten. */
    public function test_local_claim_in_transition_follows_the_release_of_ident(): void
    {
        self::insert(self::LED, self::ADMIN, 'pedagogy.teacher');
        DB::table('access_ident_transitions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::LED, 'started_at' => '2026-12-20 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $claim = AccessSession::roleClaim($this->signedIn(self::ADMIN), self::LED, self::ADMIN);
        $this->assertNotNull($claim);
        $this->assertTrue(self::reads(self::LED, $claim)->allowed);
        AccessState::applyState(self::state(3, ['roles' => (object) []]));
        $this->assertFalse(self::reads(self::LED, $claim)->allowed);
    }

    /** FS9: Ein Plattformrecht gilt nur in der genehmigten Fassung. */
    public function test_platform_right_needs_the_approved_version(): void
    {
        $claim = self::identPlatformClaim('moderation');
        $this->assertTrue(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        AccessState::applyState(self::state(2, ['roles' => ['user_admin' => ['users.manage' => str_repeat('a', 64)]]], organization: null));
        $this->assertSame(AccessDecision::NOT_RELEASED, AccessCheck::decidePlatform($claim, 'proposals.moderate')->reason);
        $this->assertFalse(AccessCheck::showsPlatform($claim, 'proposals.moderate'));
        $this->assertSame(AccessDecision::UNKNOWN_ABILITY, AccessCheck::decidePlatform($claim, 'gibt.unbekannt')->reason);

        // eine Organisation erhält nur Rollen, die eine Schule freigibt: die fachliche Plattformrolle fehlt, die übrigen Rechte gelten
        $released = ['roles' => (object) array_diff_key((array) ReleasedState::of()['roles'], ['moderation' => true])];
        AccessState::applyState(self::state(2, $released));
        $this->assertTrue(self::decide('terms.read')->allowed);
    }

    /** FS8: Der Umfang eines Notfallzugriffs folgt mit einer Rolle aus Ident dem Stand aus Ident, wo Ident die Organisation führt. */
    public function test_emergency_scope_follows_the_leading_source(): void
    {
        $before = self::update();
        AccessState::applyState(self::state(2, ReleasedState::of($before)));
        $claim = self::identPlatformClaim('platform_admin');
        $this->assertFalse(ReleasedRights::grants(ReleasedRights::forEmergency($claim, self::LED), 'terms.write'));
        $this->assertTrue(ReleasedRights::grants(ReleasedRights::forEmergency($claim, '0193a1b2-0000-7000-8000-0000000000ff'), 'terms.write'), 'lokale Organisation');
        config(['eduksx.access_state.local' => false]);   // nur Ident: jede Organisation folgt Ident
        $this->assertFalse(ReleasedRights::grants(ReleasedRights::forEmergency($claim, '0193a1b2-0000-7000-8000-0000000000ff'), 'terms.write'));
    }

    /** FS10: Nachweis je übernommenem Stand mit Version und Fingerabdruck, ohne Personen; ohne Nachweis gilt der Stand nicht. */
    public function test_adoption_is_logged_once(): void
    {
        AccessState::applyState(self::state(2, ReleasedState::of(), '2'));
        AccessState::applyState(self::state(2, ReleasedState::of(), '2'));
        $rows = DB::table(SecurityLog::table())->where('action', 'access.released_rights.applied')->get();
        $this->assertCount(1, $rows);
        $details = json_decode((string) $rows[0]->details, true);
        $this->assertSame(['configuration_version', 'context', 'fingerprint'], collect($details)->keys()->sort()->values()->all());
        $this->assertSame('2', $details['configuration_version']);

        DB::statement('alter table '.SecurityLog::table().' rename column action to action_weg');
        AccessState::applyState(self::state(3, ReleasedState::of(), '3'));
        $this->assertNull(AccessState::released(self::LED));
        $this->assertSame(3, AccessState::securityVersion(self::LED), 'Sperren gelten trotzdem');
        DB::statement('alter table '.SecurityLog::table().' rename column action_weg to action');
    }
}
