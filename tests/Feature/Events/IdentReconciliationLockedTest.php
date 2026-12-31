<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Nach Schritt 2 gesperrte Konten bei `active` wecken (KONZEPT-ROLLEN GR11, #502). Alle Werte erfunden. */
final class IdentReconciliationLockedTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private const ORG2 = '0193a1b2-0000-7000-8000-0000000b0002';

    private const A = '0193a1b2-0000-7000-8000-0000000a0001';

    private LockingAccounts $accounts;

    /** @var array<string, string> Subjekt|Organisation → Status */
    private array $ident = [];

    private string $stateId = '0193a1b2-0000-7000-8000-00000000d001';

    /** während der Anfrage, vor der Antwort */
    private ?\Closure $meanwhile = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.ident_reconciliation', array_merge((array) $app['config']->get('eduksx.ident_reconciliation'), [
            'enabled' => true, 'ident_url' => self::ISSUER, 'token' => 'dienst-token-erfunden-0123456789', 'delete_unknown' => true]));
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        foreach (['federation', 'security', 'ident-reconciliation'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-18 02:00:00');
        $this->accounts = new LockingAccounts;
        Federation::accountsUsing($this->accounts);
        Http::fake([self::ISSUER.'/*' => function (HttpRequest $request) {
            ($this->meanwhile ?? fn () => null)();
            $accounts = array_map(fn (array $pair): array => $pair + ['status' => $this->ident[$pair['subject'].'|'.$pair['organization_id']] ?? 'active'], $request->data()['accounts']);

            return Http::response(['issuer' => self::ISSUER, 'state_id' => $this->stateId, 'generated_at' => '2026-12-18T02:00:00Z', 'accounts' => $accounts]);
        }]);
        IdentityLinks::link(new Identity('ident', self::ISSUER, 'sub-0001'), self::A);
        $this->accounts->memberships[self::A] = [self::ORG];
        foreach (range(2, 8) as $n) {
            $id = sprintf('0193a1b2-0000-7000-8000-0000000a%04d', $n);
            IdentityLinks::link(new Identity('ident', self::ISSUER, sprintf('sub-%04d', $n)), $id);
            $this->accounts->memberships[$id] = [self::ORG];
        }
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function runLater(int $hours = 24): array
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours($hours)->addSecond());

        return IdentReconciliation::run();
    }

    /** Entzug, Bestätigung, Schritt 2: Das Modul hat gesperrt. */
    private function locked(string $status = 'unassigned'): void
    {
        $this->ident['sub-0001|'.self::ORG] = $status;
        IdentReconciliation::run();
        $this->assertSame(1, $this->runLater()['executed']);
        $this->assertSame([], $this->accounts->memberships[self::A]);
        $this->accounts->calls = [];
    }

    private function marks(): int
    {
        return DB::table(IdentReconciliation::MARKS)->count();
    }

    /** Über Konten einer auf die lokale Anmeldung zurückgekehrten Organisation entscheidet Ident nicht mehr (KONZEPT-ANMELDUNG AU4, #632). */
    public function test_returned_organization_is_left_out(): void
    {
        foreach (glob(__DIR__.'/../../../database/migrations/access-{state,assignments}/*.php', GLOB_BRACE) ?: [] as $file) {
            (require $file)->up();
        }
        $this->accounts->memberships[self::A] = [self::ORG, self::ORG2];
        IdentTransitions::giveBack(self::ORG);
        $this->ident = ['sub-0001|'.self::ORG => 'removed', 'sub-0002|'.self::ORG => 'unknown'];
        $result = IdentReconciliation::run();
        $this->assertSame(1, $result['pairs'], 'nur die andere Organisation des ersten Kontos');
        $this->assertSame(0, $result['suspended']);

        // in Ident gelöscht: gesperrt, aber nicht gelöscht, weil das Konto auch zur zurückgekehrten Organisation gehört
        $this->ident['sub-0001|'.self::ORG2] = 'unknown';
        IdentReconciliation::run();
        $this->assertFalse($this->runLater()['held']);
        $this->assertSame(['suspend'], array_values(array_unique(array_column($this->accounts->calls, 0))));
    }

    public function test_active_weckt_und_steht_im_protokoll(): void
    {
        $this->locked();
        unset($this->ident['sub-0001|'.self::ORG]);
        $result = $this->runLater();

        $this->assertSame([['wakeMemberships', self::A, self::ORG]], $this->accounts->calls);
        $this->assertSame([1, 7, 0], [$result['released'], $result['pairs'], $result['executed']]);
        $event = DB::table('security_events')->where('action', 'membership.released_by_reconciliation')->sole();
        $this->assertStringNotContainsString('sub-0001', (string) json_encode($event));
        $this->assertSame(8, $this->runLater()['pairs'], 'danach wieder eine gewöhnliche Zugehörigkeit');
        $this->assertCount(1, $this->accounts->calls);
    }

    public function test_weiter_ohne_zugehoerigkeit_kein_vermerk_kein_schritt_2_keine_notbremse(): void
    {
        $this->locked();
        foreach (['unassigned', 'removed', 'removed'] as $status) {
            $this->ident['sub-0001|'.self::ORG] = $status;
            $result = $this->runLater();
            $this->assertSame(['ok', false, 0, 0, 0, 0], [$result['result'], $result['held'], $result['suspended'], $result['released'], $result['executed'], $this->marks()]);
        }
        $this->assertSame([], $this->accounts->calls);
        $run = DB::table(IdentReconciliation::RUNS)->orderByDesc('started_at')->first();
        $this->assertNotNull($run);
        $this->assertSame([0, 0], [(int) $run->removed, (int) $run->new_removed]);
        $this->assertSame(1, DB::table('security_events')->where('action', 'membership.removed_by_ident')->count());
    }

    public function test_viele_gesperrte_loesen_die_notbremse_nicht_aus_und_verduennen_sie_nicht(): void
    {
        foreach (range(1, 8) as $n) {
            $id = sprintf('0193a1b2-0000-7000-8000-0000000a%04d', $n);
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = 'removed';
            $this->accounts->memberships[$id] = [];
            $this->accounts->locked[$id][self::ORG] = CarbonImmutable::now()->subDay();
        }
        $result = IdentReconciliation::run();
        $this->assertSame(['ok', false, 0, 0], [$result['result'], $result['held'], $result['pairs'], $this->marks()]);
    }

    /** Die Person ist in Ident gelöscht: BA6 gilt auch für ein gesperrtes Konto. */
    public function test_unknown_wirkt_wie_bei_jedem_konto(): void
    {
        $this->locked();
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        $this->runLater();
        $this->assertSame([['suspend', self::A, '']], $this->accounts->calls);
        $this->assertSame(1, $this->runLater()['executed']);
        $this->assertSame(['delete', self::A], $this->accounts->calls[1]);
    }

    public function test_unknown_aufgehoben_und_geweckt_im_selben_lauf(): void
    {
        $this->locked();
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        $this->runLater(1);
        unset($this->ident['sub-0001|'.self::ORG]);
        $this->runLater(1);
        $this->assertSame([['suspend', self::A, ''], ['release', self::A, ''], ['wakeMemberships', self::A, self::ORG]], $this->accounts->calls);
        $this->assertSame(0, $this->marks());
    }

    public function test_neuer_anlass_waehrend_des_laufs_haelt_die_sperre(): void
    {
        $this->locked();
        unset($this->ident['sub-0001|'.self::ORG]);
        $this->meanwhile = fn () => $this->accounts->locked[self::A][self::ORG] = CarbonImmutable::now()->addSecond();
        $this->assertSame(0, $this->runLater()['released']);
        $this->assertSame([], $this->accounts->calls);
        $this->meanwhile = null;
        $this->assertSame(1, $this->runLater()['released']);
    }

    public function test_andere_stand_kennung_und_ungeklaerte_verknuepfung_wecken_nicht(): void
    {
        $this->locked();
        unset($this->ident['sub-0001|'.self::ORG]);
        $this->stateId = '0193a1b2-0000-7000-8000-00000000d002';
        $this->assertSame('state_changed', $this->runLater()['result']);
        IdentityLinks::markUnclear(self::ISSUER, self::A);
        $this->assertSame(0, $this->runLater()['released']);
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_fehler_des_moduls_zaehlt_und_der_lauf_geht_weiter(): void
    {
        $this->locked();
        unset($this->ident['sub-0001|'.self::ORG]);
        $this->accounts->failWaking = true;
        $result = $this->runLater();
        $this->assertSame(['ok', 1, 0], [$result['result'], $result['failed'], $result['released']]);
    }

    /** Nennt das Modul ein Konto schon nach Schritt 1, läuft die Bestätigung trotzdem weiter. */
    public function test_offener_vermerk_geht_vor(): void
    {
        $this->accounts->memberships[self::A] = [self::ORG, self::ORG2];
        $this->ident['sub-0001|'.self::ORG] = 'removed';
        $this->ident['sub-0001|'.self::ORG2] = 'removed';
        IdentReconciliation::run();
        $this->assertSame(2, $this->marks());
        $this->accounts->locked[self::A] = [self::ORG => CarbonImmutable::now(), self::ORG2 => CarbonImmutable::now()];
        $this->accounts->calls = [];
        unset($this->ident['sub-0001|'.self::ORG2]);
        $this->assertSame(1, $this->runLater()['executed']);
        $this->assertSame([['release', self::A, self::ORG2], ['removeMembership', self::A, self::ORG]], $this->accounts->calls);
        $this->assertSame(0, $this->marks());
    }

    public function test_nur_die_gemeldete_organisation(): void
    {
        $this->accounts->memberships[self::A] = [self::ORG];
        $this->accounts->locked[self::A] = [self::ORG2 => CarbonImmutable::now()->subDay()];
        $this->ident['sub-0001|'.self::ORG] = 'removed';
        $result = $this->runLater();
        $this->assertSame([1, 1], [$result['suspended'], $result['released']]);
        $this->assertSame([['suspend', self::A, self::ORG], ['wakeMemberships', self::A, self::ORG2]], $this->accounts->calls);
    }

    /** Gelöschte Personen mit gesperrtem Konto zählen für `unknown` auf beiden Seiten; die Bremse hält nur Schritt 2. */
    public function test_notbremse_bei_unknown_und_wecken_trotz_bremse(): void
    {
        foreach (range(1, 4) as $n) {
            $id = sprintf('0193a1b2-0000-7000-8000-0000000a%04d', $n);
            $this->accounts->memberships[$id] = [];
            $this->accounts->locked[$id][self::ORG] = CarbonImmutable::now()->subDay();
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = $n <= 3 ? 'unknown' : 'active';
        }
        $result = IdentReconciliation::run();
        $this->assertSame([true, 7, 3, 1], [$result['held'], $result['pairs'], $result['suspended'], $result['released']]);
        $this->assertSame(['unknown' => 3], IdentReconciliation::holds()[0]['counts'][self::ORG]);
    }
}
