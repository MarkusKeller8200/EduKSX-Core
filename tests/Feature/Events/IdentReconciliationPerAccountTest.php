<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ModuleAssignment;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Bestandsabgleich je Konto ohne Organisation (KONZEPT-BESTANDSABGLEICH BA17, KONZEPT-ROLLEN GR8, #488). Alle Subjekte, Konten und
 * Organisationen erfunden.
 */
final class IdentReconciliationPerAccountTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const STATE = '0193a1b2-0000-7000-8000-00000000d001';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private RestingAccounts $accounts;

    /** @var array<string, string> Subjekt → Status bei Ident (Vorgabe active) */
    private array $ident = [];

    /** @var array<string, mixed> Zusatz in jedem Eintrag der Antwort */
    private array $extra = [];

    private string $stateId = self::STATE;

    private ?string $refuse = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.ident_reconciliation', ['enabled' => true, 'ident_url' => self::ISSUER, 'token' => 'dienst-token-erfunden-0123456789', 'delete_unknown' => true, 'per_account' => true]);
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        foreach (['federation', 'security', 'ident-reconciliation'] as $directory) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$directory);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-23 02:00:00');
        $this->accounts = new RestingAccounts;
        Federation::accountsUsing($this->accounts);
        Http::fake([self::ISSUER.'/*' => function (HttpRequest $request) {
            if ($this->refuse !== null) {
                return Http::response(['title' => 'Fehler', 'code' => $this->refuse], 422);
            }

            return Http::response(['issuer' => self::ISSUER, 'state_id' => $this->stateId, 'generated_at' => '2026-12-23T02:00:00Z',
                'accounts' => array_map(fn (array $a): array => $a + ['status' => $this->ident[$a['subject']] ?? 'active'] + $this->extra, $request->data()['accounts'])]);
        }]);
        foreach (range(1, 8) as $n) {   // genug Konten, damit die Notbremse nicht hält
            IdentityLinks::link(new Identity('ident', self::ISSUER, 'sub-000'.$n), $this->acc($n));
        }
        $this->accounts->fromIdent = array_map($this->acc(...), range(1, 7));   // Konto 8 bestand schon vorher
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function acc(int $n): string
    {
        return sprintf('0193a1b2-0000-7000-8000-0000000a%04d', $n);
    }

    /** @return array{result: string, reason: ?string, pairs: int, suspended: int, released: int, executed: int, failed: int, held: bool, id: string} */
    private function runAfter(int $hours): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours($hours));

        return IdentReconciliation::run();
    }

    private function marks(): int
    {
        return DB::table(IdentReconciliation::MARKS)->count();
    }

    public function test_fragt_je_konto_ohne_organisation(): void
    {
        $this->assertSame(8, IdentReconciliation::run()['pairs']);

        $this->assertSame([], $this->accounts->calls);
        Http::assertSent(fn (HttpRequest $request): bool => $request->data()['accounts'][0] === ['subject' => 'sub-0001'] && ! str_contains($request->body(), 'organization_id'));
    }

    #[DataProvider('gone')]
    public function test_konto_aus_ident_ruht_und_wird_erst_nach_30_tagen_geloescht(string $status): void
    {
        $this->ident['sub-0001'] = $status;
        IdentReconciliation::run();

        $this->assertSame([['rest', $this->acc(1)]], $this->accounts->calls);
        $this->assertTrue(IdentReconciliation::isResting($this->acc(1)));
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1)));
        $row = DB::table('security_events')->where('action', 'account.suspended_by_reconciliation')->sole();
        $this->assertNull($row->organization_id);

        $this->assertSame(0, $this->runAfter(25)['executed'], 'bestätigt, aber noch im Ruhen');
        $this->assertSame(0, $this->runAfter(29 * 24 - 2)['executed']);
        $this->assertSame(1, $this->runAfter(2)['executed']);
        $this->assertSame([['rest', $this->acc(1)], ['delete', $this->acc(1)]], $this->accounts->calls);
        $this->assertNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0001'));
        $this->assertSame(0, $this->marks());
    }

    /** @return array<string, array{string}> */
    public static function gone(): array
    {
        return ['ausgetreten' => ['removed'], 'Zugangsrolle entzogen' => ['unassigned']];
    }

    public function test_vorbestehendes_konto_ruht_nicht_und_verliert_nur_die_verknuepfung(): void
    {
        $this->ident['sub-0008'] = 'removed';
        $this->assertSame(0, IdentReconciliation::run()['suspended']);
        $this->assertFalse(IdentReconciliation::isResting($this->acc(8)));
        $this->assertSame([['endingLink', $this->acc(8)]], $this->accounts->calls, 'Sitzungen aus Ident enden sofort (VK5)');
        $this->assertSame(0, $this->runAfter(29 * 24)['executed']);
        $this->assertNotNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0008'));

        $this->assertSame(1, $this->runAfter(24)['executed']);
        $this->assertSame([['endingLink', $this->acc(8)], ['linkChanged', $this->acc(8), 'unlinked']], $this->accounts->calls, 'das Konto selbst bleibt unberührt');
        $this->assertSame('blocked', IdentityLinks::identityBlock(new Identity('ident', self::ISSUER, 'sub-0008')), 'kein neues Konto bis zur Freigabe (VK14 d)');
        $this->assertNull(DB::table(IdentityLinks::BLOCKS)->value('triggered_by_ids'));
        $this->assertNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0008'));
        $this->assertSame(0, $this->marks());
        $row = DB::table('security_events')->where('action', 'identity.unlinked')->sole();
        $this->assertSame('automatic', json_decode($row->details, true)['confirmation'], 'der Folgelauf bestätigt (VK4 h)');
        $this->assertSame('[]', DB::table(IdentityLinks::BLOCKS)->value('involved_ids'), 'der Ausschluss trifft niemanden');
        $this->assertSame(0, DB::table('security_events')->where('action', 'identity.unlink_confirmed')->count());
    }

    public function test_active_hebt_das_ruhen_auf(): void
    {
        $this->ident = ['sub-0001' => 'removed', 'sub-0008' => 'unassigned'];
        IdentReconciliation::run();
        $this->ident = [];

        $this->assertSame(1, $this->runAfter(1)['released']);
        $this->assertSame([['rest', $this->acc(1)], ['endingLink', $this->acc(8)], ['wake', $this->acc(1)]], $this->accounts->calls);
        $this->assertSame(0, $this->marks());
    }

    public function test_nach_unknown_laesst_sich_das_ruhen_weiter_aufheben(): void
    {
        $this->ident['sub-0001'] = 'removed';
        IdentReconciliation::run();
        $this->ident['sub-0001'] = 'unknown';
        $this->runAfter(1);
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1)));
        $this->ident = [];
        $this->runAfter(1);

        $this->assertEqualsCanonicalizing(['rest', 'suspend', 'release', 'wake'], array_column($this->accounts->calls, 0));
        $this->assertSame(0, $this->marks());
    }

    public function test_nur_anmeldung_laesst_nur_unknown_wirken(): void
    {
        config(['eduksx.federation.login_only' => true]);
        $this->ident = ['sub-0001' => 'removed', 'sub-0002' => 'unassigned', 'sub-0003' => 'unknown'];
        IdentReconciliation::run();

        $this->assertSame([['suspend', $this->acc(3), '']], $this->accounts->calls);
        $this->assertSame(1, $this->marks());
    }

    public function test_antwort_mit_organisation_wird_verworfen(): void
    {
        $this->ident['sub-0001'] = 'removed';
        $this->extra = ['organization_id' => self::ORG];
        $result = IdentReconciliation::run();

        $this->assertSame(['failed', 'invalid'], [$result['result'], $result['reason']]);
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, $this->marks());
        $this->assertStringNotContainsString(self::ORG, DB::table('security_events')->get()->toJson().DB::table(IdentReconciliation::RUNS)->get()->toJson());
    }

    public function test_falsche_form_ist_ein_einrichtungsfehler_ohne_wirkung(): void
    {
        $this->refuse = 'account_form_not_allowed';
        $this->assertSame('form_not_allowed', IdentReconciliation::run()['reason']);
        $this->assertStringContainsString('per_account', implode(' ', array_column(IdentReconciliation::health(), 1)));

        $this->refuse = 'validation_failed';
        $this->assertSame('unreachable', $this->runAfter(1)['reason']);
        $this->assertStringNotContainsString('per_account', implode(' ', array_column(IdentReconciliation::health(), 1)));
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_notbremse_zaehlt_ohne_organisation_und_haelt_das_loeschen(): void
    {
        foreach (range(1, 6) as $n) {
            $this->ident['sub-000'.$n] = 'removed';
        }
        $first = IdentReconciliation::run();
        $this->assertTrue($first['held']);
        $this->assertSame(6, $first['suspended']);
        $this->assertSame([IdentReconciliation::ACCOUNT_SCOPE => ['removed' => 6]], IdentReconciliation::holds()[0]['counts']);
        $this->artisan('eduksx:bestandsabgleich', ['--status' => true])->expectsOutputToContain('alle (ohne Organisation)')->assertSuccessful();

        $this->assertSame(0, $this->runAfter(31 * 24)['executed']);
    }

    /** VK14 d: Wer gehaltene Läufe und damit Schritt 2 freigibt, gibt das neue Verknüpfen nicht selbst frei. */
    public function test_wer_schritt_2_bestaetigt_gibt_das_verknuepfen_nicht_frei(): void
    {
        $operator = '0193a1b2-0000-7000-8000-0000000c0001';
        $other = '0193a1b2-0000-7000-8000-0000000c0002';
        $this->accounts->fromIdent = array_map($this->acc(...), range(3, 7));
        foreach (range(1, 6) as $n) {
            $this->ident['sub-000'.$n] = 'removed';
        }
        $run = IdentReconciliation::run();
        $this->assertTrue($run['held']);
        IdentReconciliation::release($run['id'], strtoupper($operator), 'Austritte geprüft');
        $people = fn (): array => DB::table(IdentReconciliation::MARKS)->whereNotNull('confirmed_by_ids')->pluck('confirmed_by_ids', 'account_id')->map(fn (string $ids): array => json_decode($ids, true))->sortKeys()->all();
        $this->assertSame([$this->acc(1) => [$operator], $this->acc(2) => [$operator]], $people(), 'nur wo die Verknüpfung gelöst wird');

        $this->assertSame(6, $this->runAfter(31 * 24)['executed']);
        $until = CarbonImmutable::now()->addDays(7);
        try {
            IdentityLinks::release(self::ISSUER, $this->acc(1), $until, $operator);
            $this->fail('Die bestätigende Person hätte abgewiesen werden müssen');
        } catch (FederationFailed $e) {
            $this->assertSame('release_by_other', $e->reason);
        }
        $this->assertTrue(IdentityLinks::release(self::ISSUER, $this->acc(1), $until, $other));

        // VK4 h: Der Eintrag nennt die Art, ein zweiter mit derselben Vorgangsnummer die Person
        $unlinked = DB::table('security_events')->where('action', 'identity.unlinked')->where('target_id', $this->acc(1))->sole();
        $confirmed = DB::table('security_events')->where('action', 'identity.unlink_confirmed')->where('target_id', $this->acc(1))->sole();
        $details = json_decode($unlinked->details, true);
        $this->assertSame('person', $details['confirmation']);
        $this->assertSame($details['case'], json_decode($confirmed->details, true)['case']);
        $this->assertSame($operator, $confirmed->actor_id);
        $this->assertSame([$operator, $other], IdentityLinks::releaseFor(self::ISSUER, $this->acc(1))['involved']);
    }

    /** VK4 h: Ist nicht feststellbar, wie Schritt 2 bestätigt wurde, entscheidet niemand anstelle der Person. */
    public function test_unbekannte_bestaetigung_schliesst_alle_aus(): void
    {
        $this->ident['sub-0008'] = 'removed';
        IdentReconciliation::run();
        Schema::table(IdentReconciliation::MARKS, fn (Blueprint $t) => $t->dropColumn('confirmed_by_ids'));
        $this->assertSame(1, $this->runAfter(31 * 24)['executed']);

        $this->assertSame('unknown', json_decode(DB::table('security_events')->where('action', 'identity.unlinked')->sole()->details, true)['confirmation']);
        $this->assertTrue(IdentityLinks::release(self::ISSUER, $this->acc(8), CarbonImmutable::now()->addDays(7), '0193a1b2-0000-7000-8000-0000000c0002'));
        $this->assertNull(IdentityLinks::releaseFor(self::ISSUER, $this->acc(8))['involved']);
    }

    public function test_geloeschtes_konto_steht_nicht_mehr_als_bestaetigend(): void
    {
        $operator = '0193a1b2-0000-7000-8000-0000000c0001';
        $this->accounts->fromIdent = [];
        foreach (range(1, 6) as $n) {
            $this->ident['sub-000'.$n] = 'removed';
        }
        IdentReconciliation::release(IdentReconciliation::run()['id'], $operator, 'Austritte geprüft');
        $this->assertSame(6, DB::table(IdentReconciliation::MARKS)->whereNotNull('confirmed_by_ids')->count());
        SecurityLog::forget($operator);
        $this->assertSame(['[]'], DB::table(IdentReconciliation::MARKS)->pluck('confirmed_by_ids')->unique()->values()->all(), 'bestätigt hat eine Person, nicht der Folgelauf');
        $this->assertSame(6, $this->marks());
        $this->runAfter(31 * 24);
        $this->assertSame(6, DB::table('security_events')->where('action', 'identity.unlinked')->where('details', 'like', '%"person"%')->count());
        $this->assertSame(0, DB::table('security_events')->where('action', 'identity.unlink_confirmed')->count());
    }

    /** VK4 h: Nach einer Wiederherstellung oder einem Wechsel der Stand-Kennung steht nicht «automatisch», wo eine Person freigegeben hat. */
    #[DataProvider('restarts')]
    public function test_bestaetigung_bleibt_wenn_die_frist_neu_beginnt(bool $restore): void
    {
        $this->accounts->fromIdent = [];
        $operator = '0193a1b2-0000-7000-8000-0000000c0001';
        foreach (range(1, 6) as $n) {
            $this->ident['sub-000'.$n] = 'removed';
        }
        IdentReconciliation::release(IdentReconciliation::run()['id'], $operator, 'Austritte geprüft');
        if ($restore) {
            IdentReconciliation::markRestored();
        } else {
            $this->stateId = '0193a1b2-0000-7000-8000-00000000d002';
            $this->assertSame('state_changed', $this->runAfter(1)['result']);
        }
        $this->assertSame(6, $this->runAfter(31 * 24)['executed']);

        $this->assertSame(6, DB::table('security_events')->where('action', 'identity.unlinked')->where('details', 'like', '%"person"%')->count());
        $this->assertSame(6, DB::table('security_events')->where('action', 'identity.unlink_confirmed')->where('actor_id', $operator)->count());
    }

    /** @return array<string, array{bool}> */
    public static function restarts(): array
    {
        return ['Wiederherstellung' => [true], 'Stand-Kennung' => [false]];
    }

    public function test_wechsel_der_stand_kennung_beginnt_die_frist_neu(): void
    {
        $this->ident['sub-0001'] = 'removed';
        IdentReconciliation::run();
        $this->stateId = '0193a1b2-0000-7000-8000-00000000d002';
        $this->assertSame('state_changed', $this->runAfter(29 * 24)['result']);

        $this->assertSame(0, $this->runAfter(48)['executed']);
        $this->assertTrue(IdentReconciliation::isResting($this->acc(1)));
    }

    public function test_anmeldung_mit_rolle_hebt_das_ruhen_auf_ohne_rolle_nicht(): void
    {
        $this->ident['sub-0001'] = 'removed';
        IdentReconciliation::run();
        $identity = new Identity('ident', self::ISSUER, 'sub-0001');
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        try {
            FederatedLogin::complete($request, $identity, $this->accounts);
            $this->fail('FederationFailed erwartet');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }

        FederatedLogin::complete($request, $identity, $this->accounts, [], new ModuleAssignment(self::ORG, ['reader'], []));
        $this->assertSame(['wake', $this->acc(1)], $this->accounts->calls[1]);
        $this->assertFalse(IdentReconciliation::isResting($this->acc(1)));
        $this->assertNull(DB::table('security_events')->where('action', 'account.released_by_reconciliation')->sole()->organization_id);
    }

    /** GR8: Meldet sich die Person an, während der Lauf schon läuft, bleibt ihr Konto; ebenso nach einer Übernahme. */
    public function test_rueckkehr_waehrend_des_laufs_verhindert_die_loeschung(): void
    {
        $this->ident = ['sub-0001' => 'removed', 'sub-0002' => 'removed', 'sub-0008' => 'removed'];
        IdentReconciliation::run();
        $this->ident['sub-0003'] = 'removed';   // das Ruhen dieses Kontos liegt im Lauf zwischen dem Lesen der Vermerke und Schritt 2
        $this->accounts->onRest = function (): void {
            DB::table(IdentReconciliation::MARKS)->whereIn('account_id', [$this->acc(1), $this->acc(8)])->delete();   // wie FederatedLogin::wake()
            $this->accounts->fromIdent = array_diff($this->accounts->fromIdent, [$this->acc(2)]);   // übernommen
        };
        $this->assertSame(0, $this->runAfter(31 * 24)['executed']);
        $this->assertNotContains('delete', array_column($this->accounts->calls, 0));
        $this->assertNotNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0008'));
    }

    /** BA6, GR8: Meldet Ident zwischendurch «unbekannt», war das Ruhen nicht bestätigt; die Frist beginnt danach neu. */
    public function test_unknown_dazwischen_beginnt_die_frist_neu(): void
    {
        config(['eduksx.ident_reconciliation.delete_unknown' => false]);
        $this->ident = ['sub-0001' => 'removed', 'sub-0008' => 'removed'];
        IdentReconciliation::run();
        $this->ident = ['sub-0001' => 'unknown', 'sub-0008' => 'unknown'];
        $this->runAfter(20 * 24);
        $this->ident = ['sub-0001' => 'removed', 'sub-0008' => 'removed'];
        $this->assertSame(0, $this->runAfter(11 * 24)['executed']);
        $this->assertSame(0, $this->runAfter(29 * 24)['executed']);
        $this->assertSame(2, $this->runAfter(24)['executed']);
    }

    /** GR8: Auf den Entzug der Rolle folgt der Austritt: Die mitgeteilte Frist läuft weiter, ohne zweites Ruhen. */
    public function test_wechsel_zwischen_entzug_und_austritt_behaelt_die_frist(): void
    {
        $this->ident['sub-0001'] = 'unassigned';
        IdentReconciliation::run();
        $this->ident['sub-0001'] = 'removed';
        $this->assertSame(0, $this->runAfter(25 * 24)['suspended']);
        $this->assertSame(1, $this->runAfter(5 * 24)['executed']);
        $this->assertSame(['rest', 'delete'], array_column($this->accounts->calls, 0));
    }

    public function test_vermerke_aufheben_beendet_das_ruhen(): void
    {
        $this->ident = ['sub-0001' => 'removed', 'sub-0008' => 'removed'];
        IdentReconciliation::run();

        $this->assertSame(2, IdentReconciliation::releaseAll('0193a1b2-0000-7000-8000-00000000c0de', 'Abgleich wird ausgeschaltet'));
        $this->assertSame([['rest', $this->acc(1)], ['endingLink', $this->acc(8)], ['wake', $this->acc(1)]], $this->accounts->calls);
    }

    /** #495: Ein Ereignis (Ende an einer von zwei Schulen) lässt das Konto ohne Vermerk ruhen; `active` weckt es. */
    public function test_active_weckt_ein_nach_einem_ereignis_ruhendes_konto(): void
    {
        foreach ([1, 2, 3, 8] as $n) {
            $this->accounts->rest($this->acc($n));
        }
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());
        $this->accounts->rest($this->acc(4));   // Ereignis gleichzeitig mit dem Lauf: Die Auskunft könnte älter sein
        $this->accounts->calls = [];
        $this->ident = ['sub-0002' => 'removed', 'sub-0003' => 'unknown'];

        $this->assertSame(2, IdentReconciliation::run()['released']);
        $this->assertSame([['wake', $this->acc(1)], ['wake', $this->acc(8)]], array_values(array_filter($this->accounts->calls, fn (array $c): bool => $c[0] === 'wake')));
        $this->assertSame(2, DB::table('security_events')->where('action', 'account.released_by_reconciliation')->count());

        $this->accounts->calls = [];
        $this->assertSame(1, $this->runAfter(1)['released'], 'nur noch das vierte Konto');
        $this->assertSame([['wake', $this->acc(4)]], $this->accounts->calls);
    }

    /** Endet auch die zweite Schule, während der Lauf fragt, ist `active` überholt. */
    public function test_neuer_anlass_waehrend_des_laufs_haelt_das_ruhen(): void
    {
        $this->ident = ['sub-0003' => 'removed', 'sub-0004' => 'removed'];   // mit Vermerk
        IdentReconciliation::run();
        $this->ident = [];
        $this->accounts->rest($this->acc(1));
        $this->accounts->rest($this->acc(2));
        $this->accounts->onWakeResting = function (): void {
            $this->accounts->rest($this->acc(1));
            $this->accounts->rest($this->acc(3));
        };

        $this->assertSame(2, $this->runAfter(1)['released']);
        $this->assertEqualsCanonicalizing([$this->acc(1), $this->acc(3)], array_keys($this->accounts->resting));
        $this->assertSame(0, $this->marks());

        $this->accounts->onWakeResting = null;
        $this->assertSame(2, $this->runAfter(1)['released'], 'ohne neuen Anlass weckt der nächste Lauf');
    }

    /** VK10: Bei ungeklärter Verknüpfung weckt der Lauf nichts. */
    public function test_konto_mit_ungeklaerter_verknuepfung_bleibt_im_ruhen(): void
    {
        IdentityLinks::markUnclear(self::ISSUER, $this->acc(1));
        $this->accounts->rest($this->acc(1));

        $this->assertSame(0, $this->runAfter(1)['released']);
        $this->assertArrayHasKey($this->acc(1), $this->accounts->resting);
    }

    public function test_gewechselte_stand_kennung_weckt_nichts(): void
    {
        IdentReconciliation::run();
        $this->accounts->rest($this->acc(1));
        $this->stateId = '0193a1b2-0000-7000-8000-00000000d002';

        $this->assertSame(['state_changed', 0], array_values(array_intersect_key($this->runAfter(1), ['result' => 1, 'released' => 1])));
        $this->assertNotContains('wake', array_column($this->accounts->calls, 0));
    }

    /** VK5: Eine laufende Sitzung aus Ident endet auch ohne eigene Umsetzung im Modul. */
    public function test_sitzung_eines_vorbestehenden_kontos_aus_ident_endet_sofort(): void
    {
        config(['eduksx.federation.routes' => true, 'eduksx.federation.backchannel_logout' => true]);
        $session = fn (int $n): array => FederatedSessions::describe(new Identity('ident', self::ISSUER, 'sub-000'.$n));
        [$gone, $other] = [$session(8), $session(7)];
        $this->ident['sub-0008'] = 'unassigned';
        $this->runAfter(1);

        $this->assertTrue(FederatedSessions::loggedOut($gone));
        $this->assertFalse(FederatedSessions::loggedOut($other));
    }

    public function test_ohne_umsetzung_im_modul_nicht_eingerichtet(): void
    {
        Federation::accountsUsing(new ReconciledAccounts);

        $this->assertStringContainsString('RestsAccounts', (string) IdentReconciliation::misconfiguration());
    }

    /** BA17: Bis zum angekündigten Lösen ist die Anmeldung über Ident ohne Rolle gesperrt, auch für Gäste. */
    public function test_angekuendigtes_loesen_sperrt_die_anmeldung_ohne_rolle(): void
    {
        $this->ident['sub-0008'] = 'removed';
        IdentReconciliation::run();
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        $this->expectException(FederationFailed::class);
        $this->expectExceptionMessage('account_locked');
        FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0008'), $this->accounts);
    }
}
