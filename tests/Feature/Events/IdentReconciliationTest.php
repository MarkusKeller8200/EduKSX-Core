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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
