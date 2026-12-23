<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Events\IdentAccountStatusClient;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Events\IdentReconciliationFailed;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountReconciliation;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Tests\TestCase;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bestandsabgleich mit Ident (KONZEPT-BESTANDSABGLEICH, #310): zwei Schritte, Notbremse, Stand-Kennung, ungültige
 * Antworten, Pflichtlauf. Alle Subjekte, Konten und Organisationen erfunden.
 */
final class IdentReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const STATE = '0193a1b2-0000-7000-8000-00000000d001';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private const ORG2 = '0193a1b2-0000-7000-8000-0000000b0002';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000c0de';

    private ReconciledAccounts $accounts;

    /** @var array<string, string> Subjekt|Organisation → Status bei Ident (Vorgabe active) */
    private array $ident = [];

    private string $stateId = self::STATE;

    private ?string $answerIssuer = null;

    private int $httpStatus = 200;

    private bool $dropOne = false;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.federation.providers', ['ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.ident_reconciliation.enabled', true);
        $app['config']->set('eduksx.ident_reconciliation.ident_url', 'https://ident.example.test');
        $app['config']->set('eduksx.ident_reconciliation.token', 'dienst-token-erfunden-0123456789');
        $app['config']->set('eduksx.ident_reconciliation.delete_unknown', true);
        $app['config']->set('cache.default', 'array');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/ident-reconciliation');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-18 02:00:00');
        $this->accounts = new ReconciledAccounts;
        Federation::accountsUsing($this->accounts);
        Http::fake(['https://ident.example.test/*' => fn (HttpRequest $request) => $this->answer($request)]);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function answer(HttpRequest $request): PromiseInterface
    {
        if ($this->httpStatus !== 200) {
            return Http::response(['title' => 'Fehler'], $this->httpStatus);
        }
        $accounts = [];
        foreach ($request->data()['accounts'] as $pair) {
            $accounts[] = $pair + ['status' => $this->ident[$pair['subject'].'|'.$pair['organization_id']] ?? 'active'];
        }
        if ($this->dropOne) {
            array_pop($accounts);
        }

        return Http::response(['issuer' => $this->answerIssuer ?? self::ISSUER, 'state_id' => $this->stateId, 'generated_at' => '2026-12-18T02:00:00Z', 'accounts' => $accounts]);
    }

    /** Konto mit Verknüpfung und Zugehörigkeiten anlegen. */
    private function account(string $accountId, string $subject, string ...$organizations): void
    {
        IdentityLinks::link(new Identity('ident', self::ISSUER, $subject), $accountId);
        $this->accounts->memberships[$accountId] = $organizations === [] ? [self::ORG] : $organizations;
    }

    private function later(int $hours): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours($hours));
    }

    /** @return list<string> */
    private function actions(): array
    {
        return DB::table('security_events')->orderBy('id')->pluck('action')->map(fn ($a): string => (string) $a)->all();
    }

    private function acc(int $n): string
    {
        return sprintf('0193a1b2-0000-7000-8000-0000000a%04d', $n);
    }

    public function test_tabellen_mit_abschliessender_feldliste_und_registriert(): void
    {
        $columns = Schema::getColumnListing(IdentReconciliation::MARKS);
        sort($columns);
        $this->assertSame(['account_id', 'created_at', 'first_seen_at', 'id', 'organization_id', 'recount', 'run_id', 'state_id', 'status', 'updated_at'], $columns);
        foreach ([IdentReconciliation::MARKS, IdentReconciliation::RUNS, IdentReconciliation::SETTINGS] as $table) {
            $this->assertSame([], array_values(array_diff(Schema::getColumnListing($table), array_keys(DataClasses::CORE[$table]))), $table);
            $this->assertArrayHasKey($table, CoreDescriptions::TABLES);
            $this->assertSame(TableKind::Helper, TableKinds::of($table));
        }
    }

    public function test_alles_aktiv_ohne_wirkung_und_nur_paare_von_ident(): void
    {
        $this->account($this->acc(1), 'sub-0001', self::ORG, self::ORG2);
        IdentityLinks::link(new Identity('anderer', 'https://login.example.test', 'sub-fremd'), $this->acc(2));
        $this->accounts->memberships[$this->acc(2)] = [self::ORG];

        $result = IdentReconciliation::run();

        $this->assertSame('ok', $result['result']);
        $this->assertSame(2, $result['pairs']);
        $this->assertSame([], $this->accounts->calls);
        Http::assertSent(function (HttpRequest $request): bool {
            $body = $request->data();

            return $request->method() === 'POST' && $request->url() === 'https://ident.example.test/api/v1/accounts/status'
                && $request->hasHeader('Authorization', 'Bearer dienst-token-erfunden-0123456789')
                && $body['issuer'] === self::ISSUER && count($body['accounts']) === 2
                && ! str_contains($request->url(), 'sub-');
        });
    }

    public function test_unknown_sperrt_sofort_und_loescht_erst_nach_bestaetigung(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->account($this->acc(2), 'sub-0002');
        $this->account($this->acc(3), 'sub-0003');
        $this->account($this->acc(4), 'sub-0004');
        $this->ident['sub-0001|'.self::ORG] = 'unknown';

        IdentReconciliation::run();
        $this->assertSame([['suspend', $this->acc(1), '']], $this->accounts->calls);
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1)));
        $this->assertTrue(IdentReconciliation::loginBlocked($this->acc(1)));
        $this->assertNotNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0001'));

        $this->later(23);
        IdentReconciliation::run();
        $this->assertCount(1, $this->accounts->calls, 'vor 24 Stunden keine Löschung');

        $this->later(2);
        IdentReconciliation::run();
        $this->assertSame(['delete', $this->acc(1)], $this->accounts->calls[1]);
        $this->assertNull(IdentityLinks::accountForSubject(self::ISSUER, 'sub-0001'));
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1)), 'Vermerk mit dem Konto gelöscht (C1)');
        $row = DB::table('security_events')->where('action', 'account.deleted_by_ident')->first();
        $this->assertNotNull($row);
        $this->assertSame('reconciliation', json_decode((string) $row->details, true)['origin']);
    }

    public function test_konto_mit_mehreren_verknuepfungen_wird_gesperrt_aber_nie_geloescht(): void
    {
        foreach ([1, 2, 3, 4] as $n) {
            $this->account($this->acc($n), 'sub-000'.$n);
        }
        Schema::table('identity_links', fn (Blueprint $t) => $t->dropUnique('identity_links_account_issuer_unique'));   // Bestand von vor #453
        DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-0009', 'account_id' => $this->acc(1), 'linked_at' => CarbonImmutable::now()]);
        $this->ident['sub-0009|'.self::ORG] = 'unknown';

        IdentReconciliation::run();
        $this->later(25);
        IdentReconciliation::run();
        $this->assertSame([['suspend', $this->acc(1), '']], $this->accounts->calls);
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1)));
    }

    public function test_unknown_bleibt_gesperrt_solange_die_loeschung_aus_ist(): void
    {
        config()->set('eduksx.ident_reconciliation.delete_unknown', false);
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';

        IdentReconciliation::run();
        $this->later(25);
        IdentReconciliation::run();

        $this->assertSame([['suspend', $this->acc(1), '']], $this->accounts->calls);
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1)));
        $this->assertContains('warning', array_column(IdentReconciliation::health(), 0));
    }

    public function test_removed_laesst_ruhen_und_entzieht_nach_bestaetigung(): void
    {
        $this->account($this->acc(1), 'sub-0001', self::ORG, self::ORG2);
        foreach (range(2, 6) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG2] = 'removed';

        IdentReconciliation::run();
        $this->assertSame([['suspend', $this->acc(1), self::ORG2]], $this->accounts->calls);
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1), self::ORG2));
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1), self::ORG));
        $this->assertFalse(IdentReconciliation::loginBlocked($this->acc(1)));

        $this->later(25);
        IdentReconciliation::run();
        $this->assertSame(['removeMembership', $this->acc(1), self::ORG2], $this->accounts->calls[1]);
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1), self::ORG2));
        $this->assertContains('membership.removed_by_ident', $this->actions());
    }

    public function test_unassigned_mit_lokaler_zuweisung_ohne_wirkung_sonst_wie_removed(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->account($this->acc(2), 'sub-0002');
        foreach (range(3, 8) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unassigned';
        $this->ident['sub-0002|'.self::ORG] = 'unassigned';
        $this->accounts->local[$this->acc(1).'|'.self::ORG] = true;

        IdentReconciliation::run();

        $this->assertSame([['suspend', $this->acc(2), self::ORG]], $this->accounts->calls);
    }

    public function test_active_hebt_nur_den_eigenen_vermerk_auf(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();

        unset($this->ident['sub-0001|'.self::ORG]);
        $this->later(1);
        $result = IdentReconciliation::run();

        $this->assertSame(1, $result['released']);
        $this->assertSame([['suspend', $this->acc(1), ''], ['release', $this->acc(1), '']], $this->accounts->calls);
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1)));
        $this->assertContains('account.released_by_reconciliation', $this->actions());
    }

    public function test_notbremse_haelt_schritt_2_sperren_gelten_trotzdem_freigabe_fuehrt_aus(): void
    {
        foreach (range(1, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = $n <= 3 ? 'unknown' : 'active';
        }

        $first = IdentReconciliation::run();
        $this->assertTrue($first['held']);
        $this->assertSame(3, $first['suspended'], 'Schritt 1 gilt trotz Notbremse');
        $this->assertNotNull(IdentReconciliation::heldSince());
        $hold = IdentReconciliation::holds()[0];
        $this->assertSame(['unknown' => 3], $hold['counts'][self::ORG]);

        $this->later(25);
        $second = IdentReconciliation::run();
        $this->assertSame(0, $second['executed'], 'gehaltener Lauf: keine Löschung');

        $this->assertSame(1, IdentReconciliation::release($hold['id'], self::PERSON, 'Rücksprache mit der Schule, Löschungen bestätigt'));
        $third = IdentReconciliation::run();
        $this->assertSame(3, $third['executed']);
        $released = DB::table('security_events')->where('action', 'ident_reconciliation.released')->first();
        $this->assertNotNull($released);
        $this->assertSame(self::PERSON, $released->actor_id);
    }

    public function test_verwerfen_laesst_sperren_und_zaehlt_neu(): void
    {
        foreach (range(1, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = $n <= 3 ? 'unknown' : 'active';
        }
        IdentReconciliation::run();

        $this->assertSame(1, IdentReconciliation::discard(IdentReconciliation::holds()[0]['id'], self::PERSON, 'Stand bei Ident wird geprüft'));
        $this->assertSame(0, DB::table(IdentReconciliation::RUNS)->whereNotNull('held_counts')->count(), 'Zahlen je Organisation nach dem Entscheid gelöscht (D3)');
        $this->assertTrue(IdentReconciliation::isSuspended($this->acc(1)), 'Sperre bleibt (C3)');

        $this->later(25);
        $next = IdentReconciliation::run();
        $this->assertTrue($next['held'], 'die Paare zählen wieder als neu');
        $this->assertSame(0, $next['executed']);
    }

    public function test_entscheide_verlangen_person_und_grund(): void
    {
        $this->expectException(InvalidArgumentException::class);
        IdentReconciliation::release('0193a1b2-0000-7000-8000-00000000ab01', 'betrieb', 'Grund');
    }

    public function test_schwellen_hoechstens_vierfach(): void
    {
        IdentReconciliation::setThresholds(['unknown_count' => 8], self::PERSON, 'grosser Bestand');
        $this->assertSame(8, IdentReconciliation::thresholds()['unknown_count']);
        $this->assertContains('ident_reconciliation.thresholds_changed', $this->actions());

        $this->expectException(InvalidArgumentException::class);
        IdentReconciliation::setThresholds(['unknown_count' => 9], self::PERSON, 'zu hoch');
    }

    public function test_wechsel_der_stand_kennung_aendert_nichts_und_meldet_es(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();

        $this->later(25);
        unset($this->ident['sub-0001|'.self::ORG]);
        $this->stateId = '0193a1b2-0000-7000-8000-00000000d002';
        $result = IdentReconciliation::run();

        $this->assertSame('state_changed', $result['result']);
        $this->assertSame([['suspend', $this->acc(1), '']], $this->accounts->calls, 'keine Aufhebung, keine Löschung');
        $this->assertContains('ident_reconciliation.state_changed', $this->actions());

        // Bestätigung beginnt neu: erneut unknown mit neuer Kennung, nach 24 Stunden ausgeführt
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        $this->later(1);
        IdentReconciliation::run();
        $this->assertCount(1, $this->accounts->calls);
        $this->later(24);
        IdentReconciliation::run();
        $this->assertSame(['delete', $this->acc(1)], $this->accounts->calls[1]);
    }

    public function test_ungueltige_antwort_oder_ident_nicht_erreichbar_aendert_nichts(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->ident['sub-0001|'.self::ORG] = 'unknown';

        $this->answerIssuer = 'https://falsch.example.test';
        $this->assertSame('invalid', IdentReconciliation::run()['reason']);
        $this->answerIssuer = null;
        $this->dropOne = true;
        $this->assertSame('invalid', IdentReconciliation::run()['reason']);
        $this->dropOne = false;
        $this->httpStatus = 503;
        $this->assertSame('unreachable', IdentReconciliation::run()['reason']);

        $this->assertSame([], $this->accounts->calls);
        $this->assertNull(IdentReconciliation::lastSuccess());
    }

    public function test_frist_ohne_erfolgreichen_lauf(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->httpStatus = 503;
        IdentReconciliation::run();

        $this->assertSame('warning', IdentReconciliation::health(CarbonImmutable::now()->addDays(4))[0][0]);
        $this->assertSame('error', IdentReconciliation::health(CarbonImmutable::now()->addDays(8))[0][0]);
    }

    public function test_pflichtlauf_nach_dem_zurueckspielen(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();
        $this->later(30);

        $this->httpStatus = 503;
        IdentReconciliation::markRestored();
        $this->assertTrue(IdentReconciliation::restorePending());
        $this->assertTrue(IdentReconciliation::loginBlocked($this->acc(2)), 'Anmeldung über Ident gesperrt, bis ein Lauf gelingt');
        $this->assertTrue(IdentReconciliation::due());

        $this->httpStatus = 200;
        $result = IdentReconciliation::run();
        $this->assertFalse(IdentReconciliation::restorePending());
        $this->assertSame(0, $result['executed'], 'alte Vermerke: Bestätigung beginnt nach dem Zurückspielen neu (C8)');
        $this->assertFalse(IdentReconciliation::loginBlocked($this->acc(2)));
    }

    public function test_kein_subjekt_in_protokoll_laeufen_und_fehlern(): void
    {
        $this->account($this->acc(1), 'sub-geheim-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-geheim-%04d', $n));
        }
        $this->ident['sub-geheim-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();
        $this->later(25);
        IdentReconciliation::run();
        $this->dropOne = true;
        IdentReconciliation::run();

        $dump = json_encode([DB::table('security_events')->get(), DB::table(IdentReconciliation::RUNS)->get(), DB::table(IdentReconciliation::MARKS)->get(), IdentReconciliation::health(), IdentReconciliation::counts()]);
        $this->assertStringNotContainsString('sub-geheim', (string) $dump);
    }

    public function test_entfernte_zugehoerigkeit_loescht_nur_den_vermerk(): void
    {
        $this->account($this->acc(1), 'sub-0001', self::ORG, self::ORG2);
        foreach (range(2, 6) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG2] = 'removed';
        IdentReconciliation::run();

        $this->accounts->memberships[$this->acc(1)] = [self::ORG];   // im Modul entfernt
        $this->later(1);
        IdentReconciliation::run();

        $this->assertSame([['suspend', $this->acc(1), self::ORG2]], $this->accounts->calls, 'kein release()');
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1), self::ORG2));
    }

    public function test_fehler_im_modul_beendet_den_lauf_ohne_personendaten(): void
    {
        $this->account($this->acc(1), 'sub-geheim-0001');
        $this->accounts->failOn = 'hasLocalAssignment';
        $this->ident['sub-geheim-0001|'.self::ORG] = 'unassigned';
        Log::spy();

        $result = IdentReconciliation::run();

        $this->assertSame('failed', $result['result']);
        $this->assertSame('module', $result['reason']);
        $this->assertSame(0, DB::table(IdentReconciliation::RUNS)->where('result', 'running')->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.ident_reconciliation.failed' && ! str_contains((string) json_encode($context), 'geheim'));
    }

    public function test_entscheid_gilt_nur_bis_zum_genannten_lauf(): void
    {
        foreach (range(1, 8) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = $n <= 3 ? 'unknown' : 'active';
        }
        IdentReconciliation::run();
        $first = IdentReconciliation::holds()[0]['id'];
        foreach (range(4, 6) as $n) {
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = 'unknown';
        }
        $this->later(1);
        IdentReconciliation::run();
        $this->assertCount(2, IdentReconciliation::holds());

        IdentReconciliation::release($first, self::PERSON, 'erster Lauf geprüft');

        $this->assertCount(1, IdentReconciliation::holds(), 'der spätere Lauf bleibt gehalten');
        $this->expectException(InvalidArgumentException::class);
        IdentReconciliation::release($first, self::PERSON, 'schon entschieden');
    }

    public function test_noch_kein_erfolgreicher_lauf_ist_eine_warnung(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->httpStatus = 503;
        IdentReconciliation::run();

        $this->assertSame('warning', IdentReconciliation::health()[0][0]);
    }

    public function test_ausgeschaltet_mit_vermerken_warnt_und_laesst_sich_aufraeumen(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();
        config()->set('eduksx.ident_reconciliation.enabled', false);
        config()->set('eduksx.federation.ident_provider', null);

        $this->assertSame('warning', IdentReconciliation::health()[0][0]);
        $this->assertSame(1, IdentReconciliation::releaseAll(self::PERSON, 'Abgleich ausgeschaltet'));
        $this->assertSame([], IdentReconciliation::health());
        $this->assertContains('ident_reconciliation.marks_released', $this->actions());
    }

    public function test_befehl_status_entscheid_schwelle_und_zeitplan(): void
    {
        foreach (range(1, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = $n <= 3 ? 'unknown' : 'active';
        }
        $this->artisan('eduksx:bestandsabgleich')->expectsOutputToContain('held')->assertExitCode(0);
        $hold = IdentReconciliation::holds()[0]['id'];
        $this->artisan('eduksx:bestandsabgleich', ['--status' => true])->expectsOutputToContain('Gehalten: Lauf '.$hold)->assertExitCode(0);
        $this->artisan('eduksx:bestandsabgleich', ['--freigeben' => true, '--lauf' => $hold, '--person' => 'betrieb', '--grund' => 'x'])->assertExitCode(2);
        $this->artisan('eduksx:bestandsabgleich', ['--verwerfen' => true, '--lauf' => $hold, '--person' => self::PERSON, '--grund' => 'Stand prüfen'])->expectsOutputToContain('1 Lauf/Läufe entschieden')->assertExitCode(0);
        $this->artisan('eduksx:bestandsabgleich', ['--schwelle' => ['unknown_count=8'], '--person' => self::PERSON, '--grund' => 'grosser Bestand'])->expectsOutput('Schwellen geändert.')->assertExitCode(0);
        $this->assertSame(8, IdentReconciliation::thresholds()['unknown_count']);
        $this->artisan('eduksx:bestandsabgleich', ['--schwelle' => ['gibtsnicht=1'], '--person' => self::PERSON, '--grund' => 'x'])->assertExitCode(2);
        $this->artisan('eduksx:bestandsabgleich', ['--falls-faellig' => true])->assertExitCode(0);
        $this->artisan('eduksx:bestandsabgleich', ['--vermerke-aufheben' => true, '--person' => self::PERSON, '--grund' => 'Test'])->expectsOutputToContain('Vermerk(e) aufgehoben')->assertExitCode(0);
        $this->httpStatus = 503;
        $this->artisan('eduksx:bestandsabgleich')->assertExitCode(1);
    }

    public function test_anmeldung_ueber_ident_gesperrt_bei_unknown_und_offenem_pflichtlauf(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        foreach (range(2, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();
        $request = Request::create('/anmelden/extern/rueckruf');
        $request->setLaravelSession($this->app['session.store']);

        try {
            FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0001'), $this->accounts);
            $this->fail('Vermerk unknown');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }
        $this->assertSame(302, FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0002'), $this->accounts)->getStatusCode());

        DB::table(IdentReconciliation::SETTINGS)->update(['restore_pending_at' => CarbonImmutable::now()]);
        try {
            FederatedLogin::complete($request, new Identity('ident', self::ISSUER, 'sub-0002'), $this->accounts);
            $this->fail('Pflichtlauf offen');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }
    }

    public function test_faellig_ab_der_startzeit_der_instanz(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $slot = IdentReconciliation::slotMinutes();
        $this->assertGreaterThanOrEqual(0, $slot);
        $this->assertLessThan(240, $slot);

        $start = CarbonImmutable::parse('2026-12-19 00:00:00', 'UTC')->addMinutes(60 + $slot);
        CarbonImmutable::setTestNow($start->subMinute());
        IdentReconciliation::run();
        $this->assertFalse(IdentReconciliation::due(), 'vor der Startzeit schon gelaufen');
        CarbonImmutable::setTestNow($start->addMinute());
        $this->assertTrue(IdentReconciliation::due());

        config()->set('eduksx.ident_reconciliation.hourly', true);
        IdentReconciliation::run();
        $this->assertFalse(IdentReconciliation::due());
        CarbonImmutable::setTestNow($start->addMinutes(61));
        $this->assertTrue(IdentReconciliation::due());
    }

    public function test_ohne_kontomodell_mit_abgleich_nicht_eingerichtet(): void
    {
        Federation::accountsUsing(new LifecycleOnlyAccounts);
        $this->assertStringContainsString('AccountReconciliation', (string) IdentReconciliation::misconfiguration());
        $this->assertSame('error', IdentReconciliation::health()[0][0]);

        $this->expectException(IdentReconciliationFailed::class);
        IdentReconciliation::run();
    }

    public function test_anmeldung_ueber_ident_ohne_abgleich_meldet_die_systempruefung(): void
    {
        config()->set('eduksx.ident_reconciliation.enabled', false);
        $this->assertStringContainsString('Bestandsabgleich nicht', (string) IdentReconciliation::misconfiguration());
        $this->assertFalse(IdentReconciliation::due());
    }

    public function test_client_lehnt_leere_anfrage_ab(): void
    {
        $this->expectException(IdentReconciliationFailed::class);
        IdentAccountStatusClient::status(self::ISSUER, []);
    }

    public function test_client_meldet_fehlende_einrichtung_und_herkunft_des_tokens(): void
    {
        $this->assertTrue(IdentAccountStatusClient::configured());
        $this->assertSame('own', IdentAccountStatusClient::tokenSource());

        config(['eduksx.ident_reconciliation.token' => null, 'eduksx.access_state.token' => 'sperrstand-token-erfunden-0123']);
        $this->assertSame('access_state', IdentAccountStatusClient::tokenSource());
        $this->assertContains('warning', array_column(IdentReconciliation::health(), 0));

        config(['eduksx.access_state.token' => null]);
        $this->assertSame('none', IdentAccountStatusClient::tokenSource());
        config(['eduksx.ident_reconciliation.ident_url' => 'http://ident.example.test']);
        $this->assertFalse(IdentAccountStatusClient::configured());
        try {
            IdentAccountStatusClient::status(self::ISSUER, [['subject' => 'sub-0001', 'organization_id' => self::ORG]]);
            $this->fail('nicht eingerichtet');
        } catch (IdentReconciliationFailed $e) {
            $this->assertSame('not_configured', $e->reason);
        }
    }

    public function test_client_prueft_anfrage_und_antwort(): void
    {
        try {
            IdentAccountStatusClient::status(self::ISSUER, [['subject' => 'sub-0001', 'organization_id' => self::ORG, 'name' => 'nicht erlaubt']]);
            $this->fail('ungültige Anfrage');
        } catch (IdentReconciliationFailed $e) {
            $this->assertSame('request_invalid', $e->reason);
        }

        $this->httpStatus = 503;
        try {
            IdentAccountStatusClient::status(self::ISSUER, [['subject' => 'sub-0001', 'organization_id' => self::ORG]]);
            $this->fail('nicht erreichbar');
        } catch (IdentReconciliationFailed $e) {
            $this->assertSame('unreachable', $e->reason);
            $this->assertStringNotContainsString('sub-0001', $e->getMessage());
        }
    }

    public function test_notbremse_rechnet_mit_anzahl_und_anteil(): void
    {
        $this->assertFalse(IdentReconciliation::tripped(2, 0, 100), 'höchstens zwei neue unknown halten nicht');
        $this->assertTrue(IdentReconciliation::tripped(3, 0, 100));
        $this->assertFalse(IdentReconciliation::tripped(3, 0, 1000), 'unter 1 %');
        $this->assertFalse(IdentReconciliation::tripped(0, 5, 50));
        $this->assertTrue(IdentReconciliation::tripped(0, 6, 50));
        $this->assertSame(0, IdentReconciliation::openHolds());
    }

    // ── Mutationstests (Core #377): Grenzwerte, Texte, Zahlen eines Laufs, Zeitplan, Befunde ─────────────────────────

    private function insertRun(CarbonImmutable $startedAt, string $result = 'ok'): void
    {
        DB::table(IdentReconciliation::RUNS)->insert(['id' => (string) Str::uuid7(), 'started_at' => $startedAt->toDateTimeString(), 'mandatory' => false, 'result' => $result]);
    }

    private function insertMark(string $accountId, string $organizationId, string $status = 'unknown'): void
    {
        DB::table(IdentReconciliation::MARKS)->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $accountId, 'organization_id' => $organizationId, 'status' => $status,
            'state_id' => self::STATE, 'run_id' => '0193a1b2-0000-7000-8000-00000000d0aa',
            'first_seen_at' => '2026-12-18 02:00:00', 'recount' => false, 'created_at' => '2026-12-18 02:00:00', 'updated_at' => '2026-12-18 02:00:00',
        ]);
    }

    private function insertRestorePending(): void
    {
        DB::table(IdentReconciliation::SETTINGS)->insert([
            'id' => 1, 'unknown_count' => 2, 'unknown_percent' => 1, 'removed_count' => 5, 'removed_percent' => 5,
            'restore_pending_at' => '2026-12-18 02:00:00', 'created_at' => '2026-12-18 02:00:00', 'updated_at' => '2026-12-18 02:00:00',
        ]);
    }

    /** Neue Konten mit der Antwort «unknown» in allen genannten Organisationen (Vorgabe: ORG). */
    private function unknownAccounts(int $count, string ...$organizations): void
    {
        $organizations = $organizations === [] ? [self::ORG] : $organizations;
        foreach (range(1, $count) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n), ...$organizations);
            foreach ($organizations as $organization) {
                $this->ident[sprintf('sub-%04d|', $n).$organization] = 'unknown';
            }
        }
    }

    /** @return array<string, int> */
    private function runCounts(string $runId): array
    {
        $row = (array) DB::table(IdentReconciliation::RUNS)->where('id', $runId)->first();

        return array_map(intval(...), array_intersect_key($row, array_flip(['pairs', 'active', 'unassigned', 'removed', 'unknown', 'new_unknown', 'new_removed', 'suspended', 'released', 'executed', 'failed', 'without_membership'])));
    }

    public function test_startzeit_der_instanz_hat_einen_festen_wert(): void
    {
        $this->assertSame(49, IdentReconciliation::slotMinutes());

        config(['app.key' => 'base64:'.base64_encode(str_repeat('u', 32))]);
        $this->assertSame((int) (hexdec(substr(hash('sha256', 'base64:'.base64_encode(str_repeat('u', 32)).'|demo|ident-reconciliation'), 0, 7)) % 240), IdentReconciliation::slotMinutes());
    }

    public function test_taeglich_faellig_genau_ab_der_startzeit_nach_dem_letzten_lauf(): void
    {
        $slot = CarbonImmutable::parse('2026-12-19 00:00:00', 'UTC')->addMinutes(60 + IdentReconciliation::slotMinutes());
        $now = $slot->addHours(3);

        $this->assertTrue(IdentReconciliation::due($now), 'noch nie gelaufen');

        $this->insertRun($slot->subSecond());
        $this->assertTrue(IdentReconciliation::due($now), 'letzter Lauf vor der Startzeit von heute');

        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($slot);
        $this->assertFalse(IdentReconciliation::due($now), 'Lauf genau zur Startzeit zählt');

        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($slot->addMinute());
        $this->assertFalse(IdentReconciliation::due($now));

        // vor der Startzeit gilt die von gestern
        $before = $slot->subMinute();
        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($slot->subDay()->subSecond());
        $this->assertTrue(IdentReconciliation::due($before));
        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($slot->subDay());
        $this->assertFalse(IdentReconciliation::due($before));
    }

    public function test_stuendlich_faellig_nach_55_minuten(): void
    {
        config(['eduksx.ident_reconciliation.hourly' => true]);
        $now = CarbonImmutable::parse('2026-12-19 12:00:00', 'UTC');
        $this->assertTrue(IdentReconciliation::due($now), 'noch nie gelaufen');

        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($now->subMinutes(55));
        $this->assertTrue(IdentReconciliation::due($now), 'genau 55 Minuten');

        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($now->subMinutes(54)->subSeconds(30));
        $this->assertFalse(IdentReconciliation::due($now), 'noch keine 55 Minuten');

        DB::table(IdentReconciliation::RUNS)->delete();
        $this->insertRun($now->subMinutes(56));
        $this->assertTrue(IdentReconciliation::due($now));
    }

    public function test_offener_pflichtlauf_macht_faellig_und_ausgeschaltet_nie(): void
    {
        $slot = CarbonImmutable::parse('2026-12-19 00:00:00', 'UTC')->addMinutes(60 + IdentReconciliation::slotMinutes());
        $this->insertRun($slot->addMinute());
        $this->assertFalse(IdentReconciliation::due($slot->addHours(3)));

        $this->insertRestorePending();
        $this->assertTrue(IdentReconciliation::due($slot->addHours(3)), 'Pflichtlauf offen');

        config(['eduksx.ident_reconciliation.enabled' => false]);
        $this->assertFalse(IdentReconciliation::due($slot->addHours(3)));
    }

    public function test_notbremse_an_den_grenzen(): void
    {
        $this->assertFalse(IdentReconciliation::tripped(2, 0, 1), 'genau die Anzahl hält nicht');
        $this->assertTrue(IdentReconciliation::tripped(3, 0, 1));
        $this->assertFalse(IdentReconciliation::tripped(3, 0, 300), 'genau 1 % hält nicht');
        $this->assertTrue(IdentReconciliation::tripped(3, 0, 299));
        $this->assertFalse(IdentReconciliation::tripped(0, 5, 1), 'genau die Anzahl hält nicht');
        $this->assertTrue(IdentReconciliation::tripped(0, 6, 1));
        $this->assertFalse(IdentReconciliation::tripped(0, 6, 120), 'genau 5 % hält nicht');
        $this->assertTrue(IdentReconciliation::tripped(0, 6, 119));
        $this->assertFalse(IdentReconciliation::tripped(2, 5, 1), 'beide Arten unter der Anzahl');
        $this->assertFalse(IdentReconciliation::tripped(3, 6, 1_000_000), 'beide Arten unter dem Anteil');
        $this->assertFalse(IdentReconciliation::tripped(10_000, 0, 1_000_000), 'genau 1 % bei grossem Bestand');
        $this->assertTrue(IdentReconciliation::tripped(10_001, 0, 1_000_000));
    }

    public function test_vermerke_gelten_unabhaengig_von_der_schreibweise_der_kennungen(): void
    {
        $this->insertMark('Konto-ABC-1', self::ORG);
        $this->insertMark('Konto-ABC-1', '00000000-0000-0000-0000-000000000000');
        $this->insertMark('Konto-XYZ-2', self::ORG2);

        $this->assertTrue(IdentReconciliation::isSuspended('KONTO-abc-1', strtoupper(self::ORG)));
        $this->assertTrue(IdentReconciliation::isSuspended('KONTO-abc-1'), 'Vermerk für das ganze Konto');
        $this->assertTrue(IdentReconciliation::isSuspended('KONTO-abc-1', self::ORG2), 'ein gesperrtes Konto gilt in jeder Organisation');
        $this->assertFalse(IdentReconciliation::isSuspended('Konto-XYZ-2'), 'nur die Zugehörigkeit, nicht das Konto');
        $this->assertTrue(IdentReconciliation::isSuspended('Konto-XYZ-2', self::ORG2));
        $this->assertFalse(IdentReconciliation::isSuspended('Konto-XYZ-2', 'keine-uuid'));
        $this->assertTrue(IdentReconciliation::loginBlocked('KONTO-ABC-1'));
        $this->assertFalse(IdentReconciliation::loginBlocked('Konto-XYZ-2'));

        $this->assertSame(1, IdentReconciliation::forgetMembership('KONTO-ABC-1', strtoupper(self::ORG)));
        $this->assertSame(0, IdentReconciliation::forgetMembership('KONTO-ABC-1', strtoupper(self::ORG)));
        $this->assertSame(1, IdentReconciliation::forgetAccount('konto-abc-1'), 'der Vermerk für das ganze Konto');
        $this->assertSame(0, IdentReconciliation::forgetAccount('konto-abc-1'));
        $this->assertSame(1, DB::table(IdentReconciliation::MARKS)->count());
    }

    public function test_ohne_tabelle_der_vermerke_bleibt_alles_ohne_wirkung(): void
    {
        $this->assertTrue(IdentReconciliation::installed());
        Schema::drop(IdentReconciliation::MARKS);

        $this->assertFalse(IdentReconciliation::installed(), 'jede der drei Tabellen gehört dazu');
        $this->assertSame('Tabellen des Bestandsabgleichs fehlen: vendor:publish --tag=eduksx-ident-reconciliation-migrations und migrieren.', IdentReconciliation::misconfiguration());
        $this->assertSame([['error', (string) IdentReconciliation::misconfiguration()]], IdentReconciliation::health());
        $this->assertFalse(IdentReconciliation::isSuspended($this->acc(1)));
        $this->assertFalse(IdentReconciliation::loginBlocked($this->acc(1)));
        $this->assertFalse(IdentReconciliation::restorePending());
        $this->assertFalse(IdentReconciliation::due());
        $this->assertSame(0, IdentReconciliation::forgetAccount($this->acc(1)));
        $this->assertSame(0, IdentReconciliation::forgetMembership($this->acc(1), self::ORG));
        $this->assertSame(['unknown' => 0, 'removed' => 0, 'unassigned' => 0, 'unconfirmed' => 0, 'without_membership' => 0], IdentReconciliation::counts());
        $this->assertSame([], IdentReconciliation::holds());
        $this->assertSame(0, IdentReconciliation::openHolds());
        $this->assertNull(IdentReconciliation::heldSince());
        $this->assertNull(IdentReconciliation::lastSuccess());
        $this->assertSame(IdentReconciliation::DEFAULT_THRESHOLDS, IdentReconciliation::thresholds());
        $this->assertSame(0, IdentReconciliation::releaseAll(self::PERSON, 'Tabelle fehlt'));

        IdentReconciliation::markRestored();
        $this->assertSame(0, DB::table(IdentReconciliation::RUNS)->count(), 'ohne Tabellen kein Lauf');
        $this->assertNotContains('ident_reconciliation.restore_pending', $this->actions());
    }

    public function test_zaehler_bei_leeren_tabellen_sind_null(): void
    {
        $this->assertSame(['unknown' => 0, 'removed' => 0, 'unassigned' => 0, 'unconfirmed' => 0, 'without_membership' => 0], IdentReconciliation::counts());
        $this->assertSame([], IdentReconciliation::holds());
        $this->assertSame(IdentReconciliation::DEFAULT_THRESHOLDS, IdentReconciliation::thresholds());
    }

    public function test_nicht_eingeschaltet_oder_laufend_wirft_mit_festem_grund_und_text(): void
    {
        config(['eduksx.ident_reconciliation.enabled' => false]);
        try {
            IdentReconciliation::run();
            $this->fail('nicht eingerichtet');
        } catch (IdentReconciliationFailed $e) {
            $this->assertSame('not_configured', $e->reason);
            $this->assertSame((string) IdentReconciliation::misconfiguration(), $e->getMessage());
        }
        $this->assertSame(0, DB::table(IdentReconciliation::RUNS)->count());

        config(['eduksx.ident_reconciliation.enabled' => true]);
        $lock = Cache::lock('eduksx:ident-reconciliation', 60);
        $this->assertTrue($lock->get());
        try {
            IdentReconciliation::run();
            $this->fail('läuft schon');
        } catch (IdentReconciliationFailed $e) {
            $this->assertSame('busy', $e->reason);
            $this->assertSame('Bestandsabgleich: Es läuft schon ein Lauf.', $e->getMessage());
        }
        $lock->release();

        $this->account($this->acc(1), 'sub-0001');
        $this->assertSame('ok', IdentReconciliation::run()['result'], 'die Sperre wird nach dem Lauf freigegeben');
        $this->assertSame('ok', IdentReconciliation::run()['result']);
    }

    public function test_lauf_haelt_alle_zahlen_fest_und_raeumt_alte_laeufe_auf(): void
    {
        $this->insertRun(CarbonImmutable::now()->subDays(366), 'failed');
        $this->insertRun(CarbonImmutable::now()->subDays(364), 'failed');
        $keptId = (string) DB::table(IdentReconciliation::RUNS)->orderByDesc('started_at')->value('id');
        $this->account($this->acc(1), 'sub-0001', self::ORG, self::ORG2);
        $this->account($this->acc(2), 'sub-0002', self::ORG, self::ORG2);
        $this->account($this->acc(3), 'sub-0003', self::ORG);
        // Zugehörigkeiten mit Ungültigem, Doppeltem und Grossschreibung: nur eine gültige Organisation bleibt
        $this->account($this->acc(4), 'sub-0004', self::ORG, 'keine-uuid', IdentReconciliation::ACCOUNT_SCOPE, strtoupper(self::ORG));
        $this->account($this->acc(5), 'sub-0005');
        $this->account($this->acc(6), 'sub-0006');
        $this->accounts->memberships[$this->acc(6)] = [];
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        $this->ident['sub-0001|'.self::ORG2] = 'unknown';
        $this->ident['sub-0002|'.self::ORG2] = 'removed';
        $this->ident['sub-0003|'.self::ORG] = 'unassigned';

        $result = IdentReconciliation::run();

        $this->assertSame(['result' => 'ok', 'reason' => null, 'pairs' => 7, 'suspended' => 3, 'released' => 0, 'executed' => 0, 'failed' => 0, 'held' => false], array_diff_key($result, ['id' => 0]));
        $this->assertTrue(Str::isUuid($result['id']));
        $this->assertSame(
            ['pairs' => 7, 'active' => 3, 'unassigned' => 1, 'removed' => 1, 'unknown' => 2, 'new_unknown' => 2, 'new_removed' => 2, 'suspended' => 3, 'released' => 0, 'executed' => 0, 'failed' => 0, 'without_membership' => 1],
            $this->runCounts($result['id']),
        );
        $run = DB::table(IdentReconciliation::RUNS)->where('id', $result['id'])->first();
        $this->assertSame('ok', $run->result);
        $this->assertSame('2026-12-18 02:00:00', $run->started_at);
        $this->assertSame('2026-12-18 02:00:00', $run->finished_at);
        $this->assertSame(strtolower(self::STATE), $run->state_id);
        $this->assertFalse((bool) $run->mandatory);
        $this->assertTrue(DB::table(IdentReconciliation::RUNS)->where('id', $keptId)->exists(), 'jüngerer Lauf bleibt');
        $this->assertSame(2, DB::table(IdentReconciliation::RUNS)->count(), 'Lauf vor mehr als einem Jahr gelöscht');

        $marks = DB::table(IdentReconciliation::MARKS)->orderBy('status')->get();
        $this->assertSame(
            [[$this->acc(2), self::ORG2, 'removed'], [$this->acc(3), self::ORG, 'unassigned'], [$this->acc(1), IdentReconciliation::ACCOUNT_SCOPE, 'unknown']],
            $marks->map(fn ($m): array => [$m->account_id, $m->organization_id, $m->status])->all(),
        );
        foreach ($marks as $mark) {
            $this->assertSame($result['id'], $mark->run_id);
            $this->assertSame(strtolower(self::STATE), $mark->state_id);
            $this->assertSame('2026-12-18 02:00:00', $mark->first_seen_at);
            $this->assertFalse((bool) $mark->recount);
        }
        $actions = array_count_values(array_diff($this->actions(), ['ident_reconciliation.completed']));
        ksort($actions);
        $this->assertSame(['account.suspended_by_reconciliation' => 1, 'membership.suspended_by_reconciliation' => 2], $actions);
        $completed = DB::table('security_events')->where('action', 'ident_reconciliation.completed')->first();
        $details = json_decode((string) $completed->details, true);
        $this->assertEquals(['pairs' => 7, 'active' => 3, 'unassigned' => 1, 'removed' => 1, 'unknown' => 2, 'suspended' => 3, 'released' => 0, 'executed' => 0, 'failed' => 0], array_intersect_key($details, array_flip(['pairs', 'active', 'unassigned', 'removed', 'unknown', 'suspended', 'released', 'executed', 'failed'])));
        $this->assertArrayHasKey('run', $details);

        $this->assertSame(['unknown' => 1, 'removed' => 1, 'unassigned' => 1, 'unconfirmed' => 3, 'without_membership' => 1], IdentReconciliation::counts());
        CarbonImmutable::setTestNow('2026-12-19 01:59:59');
        $this->assertSame(3, IdentReconciliation::counts()['unconfirmed'], 'noch keine 24 Stunden');
        CarbonImmutable::setTestNow('2026-12-19 02:00:00');
        $this->assertSame(0, IdentReconciliation::counts()['unconfirmed'], 'genau 24 Stunden gelten als bestätigt');
    }

    public function test_nur_der_pflichtlauf_ist_als_zwingend_vermerkt(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->assertFalse((bool) DB::table(IdentReconciliation::RUNS)->where('id', IdentReconciliation::run()['id'])->value('mandatory'));
        $this->assertTrue((bool) DB::table(IdentReconciliation::RUNS)->where('id', IdentReconciliation::run(true)['id'])->value('mandatory'));
    }

    public function test_ausfuehrung_genau_nach_24_stunden(): void
    {
        foreach (range(1, 4) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
        }
        $this->ident['sub-0001|'.self::ORG] = 'unknown';
        IdentReconciliation::run();

        CarbonImmutable::setTestNow('2026-12-19 01:59:59');
        $this->assertSame(0, IdentReconciliation::run()['executed'], '23:59:59 Stunden');
        CarbonImmutable::setTestNow('2026-12-19 02:00:00');
        $this->assertSame(1, IdentReconciliation::run()['executed'], 'genau 24 Stunden');
        $this->assertSame(['delete', $this->acc(1)], $this->accounts->calls[1]);
    }

    public function test_notbremse_haelt_unknown_je_organisation_sortiert_und_protokolliert(): void
    {
        $this->unknownAccounts(3, self::ORG2, self::ORG);
        Log::spy();

        $result = IdentReconciliation::run();

        $this->assertSame('held', $result['result']);
        $this->assertTrue($result['held']);
        $this->assertSame(3, $result['suspended']);
        $this->assertSame(6, $this->runCounts($result['id'])['new_unknown'], 'je Paar des Kontos');
        $this->assertSame([self::ORG => ['unknown' => 3], self::ORG2 => ['unknown' => 3]], IdentReconciliation::holds()[0]['counts'], 'nach Organisation sortiert');
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.halted', ['new_unknown' => 6, 'new_removed' => 0]);
        $halted = DB::table('security_events')->where('action', 'ident_reconciliation.halted')->first();
        $this->assertNotNull($halted);
        $details = json_decode((string) $halted->details, true);
        $this->assertEquals(['new_unknown' => 6, 'new_removed' => 0, 'pairs' => 6], array_intersect_key($details, array_flip(['new_unknown', 'new_removed', 'pairs'])));
        $this->assertArrayHasKey('run', $details);
    }

    public function test_notbremse_haelt_entzuege_und_zaehlt_sie_je_organisation(): void
    {
        foreach (range(1, 6) as $n) {
            $this->account($this->acc($n), sprintf('sub-%04d', $n));
            $this->ident[sprintf('sub-%04d|', $n).self::ORG] = 'removed';
        }
        Log::spy();

        $result = IdentReconciliation::run();

        $this->assertTrue($result['held']);
        $this->assertSame(6, $result['suspended']);
        $this->assertSame(6, $this->runCounts($result['id'])['new_removed']);
        $this->assertSame([self::ORG => ['removed' => 6]], IdentReconciliation::holds()[0]['counts']);
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.halted', ['new_unknown' => 0, 'new_removed' => 6]);
    }

    public function test_gehaltene_notbremse_eskaliert_erst_nach_sieben_tagen(): void
    {
        $this->unknownAccounts(3);
        Log::spy();
        IdentReconciliation::run();
        Log::shouldNotHaveReceived('warning', ['eduksx.ident_reconciliation.escalated', ['reason' => 'held']]);

        $this->later(24 * 7);
        IdentReconciliation::run();
        Log::shouldNotHaveReceived('warning', ['eduksx.ident_reconciliation.escalated', ['reason' => 'held']]);

        $this->later(1);
        IdentReconciliation::run();
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.escalated', ['reason' => 'held']);
    }

    public function test_ohne_erfolg_eskaliert_der_lauf_erst_nach_sieben_tagen(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->httpStatus = 503;
        Log::spy();

        IdentReconciliation::run();
        $this->later(24 * 7);
        IdentReconciliation::run();
        Log::shouldNotHaveReceived('warning', ['eduksx.ident_reconciliation.escalated', ['reason' => 'no_success']]);

        $this->later(1);
        IdentReconciliation::run();
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.escalated', ['reason' => 'no_success']);
    }

    public function test_wechsel_der_stand_kennung_ersetzt_gehaltene_laeufe_und_meldet_die_zahl_der_vermerke(): void
    {
        $this->unknownAccounts(3);
        IdentReconciliation::run();
        $heldId = IdentReconciliation::holds()[0]['id'];
        $newState = '0193a1b2-0000-7000-8000-00000000d002';
        $this->stateId = $newState;
        $this->later(1);
        Log::spy();

        $result = IdentReconciliation::run();

        $this->assertSame('state_changed', $result['result']);
        $held = DB::table(IdentReconciliation::RUNS)->where('id', $heldId)->first();
        $this->assertSame('superseded', $held->decision);
        $this->assertSame('2026-12-18 03:00:00', $held->decided_at);
        $this->assertSame(0, IdentReconciliation::openHolds());
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.state_changed');
        $event = DB::table('security_events')->where('action', 'ident_reconciliation.state_changed')->first();
        $this->assertNotNull($event);
        $this->assertEquals(['marks' => 3], json_decode((string) $event->details, true));
        $this->assertSame([$newState], DB::table(IdentReconciliation::MARKS)->pluck('state_id')->unique()->values()->all());
        $this->assertSame(['2026-12-18 03:00:00'], DB::table(IdentReconciliation::MARKS)->pluck('first_seen_at')->unique()->values()->all());
    }

    public function test_entscheid_nennt_person_grund_und_laeufe_und_loescht_die_zahlen(): void
    {
        $this->unknownAccounts(3);
        $id = IdentReconciliation::run()['id'];

        $count = IdentReconciliation::release(strtoupper($id), strtoupper(self::PERSON), '  Rücksprache mit der Schule  ');

        $this->assertSame(1, $count);
        $run = DB::table(IdentReconciliation::RUNS)->where('id', $id)->first();
        $this->assertSame('released', $run->decision);
        $this->assertSame('2026-12-18 02:00:00', $run->decided_at);
        $this->assertNull($run->held_counts);
        $event = DB::table('security_events')->where('action', 'ident_reconciliation.released')->first();
        $this->assertSame(self::PERSON, $event->actor_id);
        $this->assertSame('Rücksprache mit der Schule', $event->reason);
        $this->assertCount(1, json_decode((string) $event->details, true)['runs']);
    }

    public function test_verwerfen_setzt_die_vermerke_des_laufs_zurueck(): void
    {
        $this->unknownAccounts(3);
        $id = IdentReconciliation::run()['id'];
        $this->later(5);

        IdentReconciliation::discard($id, self::PERSON, 'Stand wird geprüft');

        $marks = DB::table(IdentReconciliation::MARKS)->get();
        $this->assertCount(3, $marks);
        foreach ($marks as $mark) {
            $this->assertTrue((bool) $mark->recount);
            $this->assertSame('2026-12-18 07:00:00', $mark->first_seen_at);
        }
        $this->assertSame('discarded', DB::table(IdentReconciliation::RUNS)->where('id', $id)->value('decision'));
        $this->assertNotNull(DB::table('security_events')->where('action', 'ident_reconciliation.discarded')->first());
    }

    public function test_entscheide_pruefen_kennung_person_und_grund_mit_festen_texten(): void
    {
        $this->unknownAccounts(3);
        $id = IdentReconciliation::run()['id'];
        $messages = [];
        foreach ([
            [$id, 'betrieb', 'Grund'],
            [$id, self::PERSON, '   '],
            [$id, self::PERSON, str_repeat('a', 501)],
            ['keine-uuid', self::PERSON, 'Grund'],
            ['0193a1b2-0000-7000-8000-00000000ffff', self::PERSON, 'Grund'],
        ] as [$run, $person, $reason]) {
            try {
                IdentReconciliation::release($run, $person, $reason);
                $this->fail('nicht abgewiesen');
            } catch (InvalidArgumentException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame([
            'Handelnde Person: UUID des Kontos der Person im Betrieb.',
            'Grund: Pflicht, höchstens 500 Zeichen, ohne Namen von Personen.',
            'Grund: Pflicht, höchstens 500 Zeichen, ohne Namen von Personen.',
            'Lauf: Kennung eines gehaltenen, nicht entschiedenen Laufs aus --status.',
            'Lauf: Kennung eines gehaltenen, nicht entschiedenen Laufs aus --status.',
        ], $messages);
        $this->assertSame(1, IdentReconciliation::openHolds());

        $this->assertSame(1, IdentReconciliation::release($id, self::PERSON, str_repeat('ä', 500)), '500 Zeichen sind erlaubt, auch wenn es mehr Bytes sind');
    }

    public function test_ohne_sicherheitsprotokoll_keine_entscheide(): void
    {
        $this->unknownAccounts(3);
        $id = IdentReconciliation::run()['id'];
        Schema::drop('security_events');

        try {
            IdentReconciliation::release($id, self::PERSON, 'Grund');
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Ohne Sicherheitsprotokoll keine Entscheide zum Bestandsabgleich.', $e->getMessage());
        }
    }

    public function test_schwellen_an_den_grenzen_mit_festen_texten(): void
    {
        $messages = [];
        foreach ([['unknown_count', 9], ['unknown_count', -1], ['unknown_percent', 4.01], ['removed_count', 21], ['removed_percent', 20.5], ['removed_percent', 'viel'], ['gibtsnicht', 1]] as [$key, $value]) {
            try {
                IdentReconciliation::setThresholds([$key => $value], self::PERSON, 'Grenzwert prüfen');
                $this->fail('nicht abgewiesen: '.$key);
            } catch (InvalidArgumentException $e) {
                $messages[] = $e->getMessage();
            }
        }
        $this->assertSame([
            'Schwelle «unknown_count»: 0 bis höchstens das Vierfache der Vorgabe (8).',
            'Schwelle «unknown_count»: 0 bis höchstens das Vierfache der Vorgabe (8).',
            'Schwelle «unknown_percent»: 0 bis höchstens das Vierfache der Vorgabe (4).',
            'Schwelle «removed_count»: 0 bis höchstens das Vierfache der Vorgabe (20).',
            'Schwelle «removed_percent»: 0 bis höchstens das Vierfache der Vorgabe (20).',
            'Schwelle «removed_percent»: 0 bis höchstens das Vierfache der Vorgabe (20).',
            'Schwelle «gibtsnicht»: 0 bis höchstens das Vierfache der Vorgabe (0).',
        ], $messages);
        $this->assertSame(IdentReconciliation::DEFAULT_THRESHOLDS, IdentReconciliation::thresholds());

        IdentReconciliation::setThresholds(['unknown_count' => 8, 'removed_count' => '20', 'unknown_percent' => 4.0, 'removed_percent' => 0], self::PERSON, 'Obergrenzen');
        $this->assertSame(['unknown_count' => 8, 'unknown_percent' => 4.0, 'removed_count' => 20, 'removed_percent' => 0.0], IdentReconciliation::thresholds());
        IdentReconciliation::setThresholds(['unknown_count' => 0], self::PERSON, 'Untergrenze');
        $this->assertSame(0, IdentReconciliation::thresholds()['unknown_count']);
    }

    public function test_schwellen_werden_gerundet_gespeichert_und_mit_alt_und_neu_protokolliert(): void
    {
        IdentReconciliation::setThresholds(['unknown_percent' => 2.345, 'removed_count' => '7'], self::PERSON, 'Bestand wächst');

        $this->assertSame(['unknown_count' => 2, 'unknown_percent' => 2.35, 'removed_count' => 7, 'removed_percent' => 5.0], IdentReconciliation::thresholds());
        $event = DB::table('security_events')->where('action', 'ident_reconciliation.thresholds_changed')->first();
        $details = json_decode((string) $event->details, true);
        $this->assertEquals(['unknown_count' => 2, 'unknown_percent' => 1.0, 'removed_count' => 5, 'removed_percent' => 5.0], $details['old']);
        $this->assertEquals(['unknown_count' => 2, 'unknown_percent' => 2.35, 'removed_count' => 7, 'removed_percent' => 5.0], $details['new']);
        $this->assertSame('Bestand wächst', $event->reason);
        $this->assertSame(self::PERSON, $event->actor_id);
    }

    public function test_pflichtlauf_wird_vermerkt_protokolliert_und_sofort_versucht(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->httpStatus = 503;

        IdentReconciliation::markRestored();

        $this->assertTrue(IdentReconciliation::restorePending(), 'der erste Versuch scheitert, der Pflichtlauf bleibt offen');
        $this->assertContains('ident_reconciliation.restore_pending', $this->actions());
        $run = DB::table(IdentReconciliation::RUNS)->first();
        $this->assertNotNull($run, 'erster Versuch');
        $this->assertTrue((bool) $run->mandatory);
        $this->assertSame('failed', $run->result);
        $this->assertSame('unreachable', $run->reason);
    }

    public function test_pflichtlauf_der_nicht_starten_kann_wird_nur_protokolliert(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $lock = Cache::lock('eduksx:ident-reconciliation', 60);
        $this->assertTrue($lock->get());
        Log::spy();

        IdentReconciliation::markRestored();

        $this->assertTrue(IdentReconciliation::restorePending());
        Log::shouldHaveReceived('warning')->with('eduksx.ident_reconciliation.mandatory_failed', ['error' => 'busy']);
        $lock->release();
    }

    public function test_befund_ohne_lauf_und_nach_erfolg(): void
    {
        $this->assertSame([['warning', 'Noch kein Lauf des Bestandsabgleichs.']], IdentReconciliation::health());

        $this->account($this->acc(1), 'sub-0001');
        IdentReconciliation::run();

        $this->assertSame([['ok', 'letzter erfolgreicher Lauf 2026-12-18 02:00:00 UTC']], IdentReconciliation::health());
    }

    public function test_befund_ohne_erfolg_an_den_grenzen_von_drei_und_sieben_tagen(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->httpStatus = 503;
        IdentReconciliation::run();
        $start = CarbonImmutable::now();
        $noRun = [['warning', 'Noch kein erfolgreicher Lauf des Bestandsabgleichs.']];
        $warn = [['warning', 'Seit mehr als 3 Tagen kein erfolgreicher Lauf (BA12).']];
        $error = [['error', 'Seit mehr als 7 Tagen kein erfolgreicher Lauf: an die projektverantwortliche Person melden (BA12).']];

        $this->assertSame($noRun, IdentReconciliation::health($start->addDays(3)));
        $this->assertSame($warn, IdentReconciliation::health($start->addDays(3)->addSecond()));
        $this->assertSame($warn, IdentReconciliation::health($start->addDays(7)));
        $this->assertSame($error, IdentReconciliation::health($start->addDays(7)->addSecond()));
    }

    public function test_befund_offener_pflichtlauf(): void
    {
        $this->insertRestorePending();
        $this->assertSame(
            [['error', 'Pflichtlauf nach dem Zurückspielen offen: Anmeldung über Ident gesperrt, bis ein Lauf gelingt.'], ['warning', 'Noch kein Lauf des Bestandsabgleichs.']],
            IdentReconciliation::health(),
        );
    }

    public function test_befund_ohne_zugehoerigkeit_und_mit_token_des_sperrstands(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->accounts->memberships[$this->acc(1)] = [];
        IdentReconciliation::run();

        $this->assertSame([['warning', 'Verknüpfte Konten ohne Zugehörigkeit im letzten Lauf: nach der Frist des Moduls löschen (K2, 30 Tage).']], IdentReconciliation::health());

        config(['eduksx.ident_reconciliation.token' => null, 'eduksx.access_state.token' => 'sperrstand-token-erfunden-0123']);
        $this->assertSame(
            [['warning', 'Bestandsabgleich nutzt das Dienst-Token des Sperrstands; es braucht zusätzlich den Scope ident:accounts.status (eigenes Token empfohlen).'], ['warning', 'Verknüpfte Konten ohne Zugehörigkeit im letzten Lauf: nach der Frist des Moduls löschen (K2, 30 Tage).']],
            IdentReconciliation::health(),
        );
    }

    public function test_befund_gehaltene_notbremse_und_gesperrte_unknown(): void
    {
        $this->unknownAccounts(3);
        IdentReconciliation::run();
        $start = CarbonImmutable::now();
        $held = ['warning', 'Notbremse hält: freigeben oder verwerfen nach Rücksprache mit der Organisation (eduksx:bestandsabgleich --status).'];

        $this->assertSame([$held], IdentReconciliation::health());

        config(['eduksx.ident_reconciliation.delete_unknown' => false]);
        $this->assertSame([$held, ['warning', 'Konten mit Status unknown bleiben gesperrt: Löschung erst nach Klärung der Subjekte (eduksx.ident_reconciliation.delete_unknown).']], IdentReconciliation::health());

        config(['eduksx.ident_reconciliation.delete_unknown' => true]);
        $this->assertSame([['warning', 'Seit mehr als 3 Tagen kein erfolgreicher Lauf (BA12).'], $held], IdentReconciliation::health($start->addDays(7)));
        $this->assertSame(
            [['error', 'Seit mehr als 7 Tagen kein erfolgreicher Lauf: an die projektverantwortliche Person melden (BA12).'], ['error', 'Notbremse hält seit mehr als 7 Tagen: an die projektverantwortliche Person melden (BA16).']],
            IdentReconciliation::health($start->addDays(7)->addSecond()),
        );
    }

    public function test_ausgeschaltet_mit_vermerken_meldet_den_festen_text(): void
    {
        $this->insertMark($this->acc(1), self::ORG);
        config(['eduksx.ident_reconciliation.enabled' => false, 'eduksx.federation.ident_provider' => null]);

        $this->assertSame([['warning', 'Bestandsabgleich ausgeschaltet, aber Vermerke bestehen: einschalten oder mit eduksx:bestandsabgleich --vermerke-aufheben aufheben.']], IdentReconciliation::health());
    }

    public function test_misconfiguration_texte_und_installiert(): void
    {
        $this->assertNull(IdentReconciliation::misconfiguration());
        $this->assertTrue(IdentReconciliation::installed());

        config(['eduksx.ident_reconciliation.enabled' => false]);
        $this->assertSame('Anmeldung über Ident ist eingeschaltet, der Bestandsabgleich nicht (eduksx.ident_reconciliation.enabled).', IdentReconciliation::misconfiguration());
        config(['eduksx.ident_reconciliation.enabled' => true, 'eduksx.ident_reconciliation.token' => null, 'eduksx.access_state.token' => null]);
        $this->assertSame('Adresse (https) oder Dienst-Token für den Bestandsabgleich fehlt (eduksx.ident_reconciliation).', IdentReconciliation::misconfiguration());
        config(['eduksx.federation.ident_provider' => null]);
        $this->assertNull(IdentReconciliation::misconfiguration(), 'ohne Anbieter für Ident ist der Abgleich kein Thema');
        $this->assertFalse(IdentReconciliation::enabled());
    }

    public function test_antwort_mit_gemischter_schreibweise_der_organisation_und_der_stand_kennung_gilt(): void
    {
        $this->account($this->acc(1), 'sub-0001');
        $this->ident['sub-0001|'.self::ORG] = 'active';
        $this->stateId = strtoupper(self::STATE);

        $first = IdentReconciliation::run();
        $second = IdentReconciliation::run();

        $this->assertSame('ok', $first['result']);
        $this->assertSame('ok', $second['result'], 'Stand-Kennung ohne Rücksicht auf Gross- und Kleinschreibung gleich');
        $this->assertSame(strtolower(self::STATE), DB::table(IdentReconciliation::RUNS)->where('id', $second['id'])->value('state_id'));
    }
}

/** Kontomodell ohne Bestandsabgleich: nur Ereignisse. */
class LifecycleOnlyAccounts implements AccountLifecycle, AccountResolver
{
    public function find(string $accountId): ?Authenticatable
    {
        return new GenericUser(['id' => $accountId]);
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return false;
    }

    public function verifyPassword(Authenticatable $account, #[\SensitiveParameter] string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, #[\SensitiveParameter] string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return new RedirectResponse('/start');
    }

    /** @var list<list<string>> */
    public array $calls = [];

    public function lock(string $accountId): void
    {
        $this->calls[] = ['lock', $accountId];
    }

    public function delete(string $accountId): void
    {
        $this->calls[] = ['delete', $accountId];
    }

    public function removeMembership(string $accountId, string $organizationId): void
    {
        $this->calls[] = ['removeMembership', $accountId, $organizationId];
    }

    public function removeOrganization(string $organizationId): void
    {
        $this->calls[] = ['removeOrganization', $organizationId];
    }
}

/** Kontomodell im Speicher mit Bestandsabgleich: Zugehörigkeiten, lokale Zuweisungen, Aufrufe. */
final class ReconciledAccounts extends LifecycleOnlyAccounts implements AccountReconciliation
{
    /** @var array<string, list<string>> */
    public array $memberships = [];

    /** @var array<string, true> Konto|Organisation */
    public array $local = [];

    public function memberships(array $accountIds): array
    {
        return array_intersect_key($this->memberships, array_flip($accountIds));
    }

    public ?string $failOn = null;

    public function hasLocalAssignment(string $accountId, string $organizationId): bool
    {
        if ($this->failOn === 'hasLocalAssignment') {
            throw new \RuntimeException('Fehler mit sub-geheim-0001 im Text');
        }

        return isset($this->local[$accountId.'|'.$organizationId]);
    }

    public function suspend(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['suspend', $accountId, (string) $organizationId];
    }

    public function release(string $accountId, ?string $organizationId): void
    {
        $this->calls[] = ['release', $accountId, (string) $organizationId];
    }
}
