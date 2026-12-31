<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\IgnoresDepartures;
use EduKSX\Core\Federation\SuspensionDeclined;
use EduKSX\Core\Federation\WakesMemberships;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Ausnahmen des Moduls im Bestandsabgleich (KONZEPT-BESTANDSABGLEICH BA19 #484, BA20 #496). Alle Werte erfunden. */
final class IdentReconciliationExceptionsTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private const ORG2 = '0193a1b2-0000-7000-8000-0000000b0002';

    private const A = '0193a1b2-0000-7000-8000-0000000a0001';

    private const B = '0193a1b2-0000-7000-8000-0000000a0002';

    private ExceptionAccounts $accounts;

    /** @var array<string, string> Subjekt|Organisation → Status */
    private array $ident = [];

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
        $this->accounts = new ExceptionAccounts;
        Federation::accountsUsing($this->accounts);
        $this->account(self::A, 'sub-a');
        $this->account(self::B, 'sub-b');
        Http::fake([self::ISSUER.'/*' => fn (HttpRequest $request) => Http::response(['issuer' => self::ISSUER, 'state_id' => '0193a1b2-0000-7000-8000-00000000d001', 'generated_at' => '2026-12-18T02:00:00Z',
            'accounts' => array_map(fn (array $pair): array => $pair + ['status' => $this->ident[$pair['subject'].'|'.$pair['organization_id']] ?? 'active'], $request->data()['accounts'])])]);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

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
    private static function actions(string $like): array
    {
        return DB::table('security_events')->where('action', 'like', $like)->orderBy('id')->pluck('action')->map(strval(...))->all();
    }

    /** @return list<string> */
    private static function texts(string $status): array
    {
        return array_column(array_filter(IdentReconciliation::health(), fn (array $row): bool => $row[0] === $status), 1);
    }

    // ── BA19: nur `unknown` zählt (#484) ────────────────────────────────────────────────────────────────────────────

    public function test_departure_does_not_count(): void
    {
        $this->accounts->only = [self::A => [strtoupper(self::ORG)]];
        foreach (['removed', 'unassigned'] as $status) {
            $this->ident = ['sub-a|'.self::ORG => $status];
            $run = IdentReconciliation::run();
            $this->assertSame(['ok', 1, 0, 0, 0], [$run['result'], $run['pairs'], $run['suspended'], $run['executed'], $run['failed']]);
            $this->later(25);
        }
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(IdentReconciliation::MARKS)->count());
        $this->assertSame([], self::actions('%membership%'));
        $row = DB::table(IdentReconciliation::RUNS)->orderByDesc('id')->first();
        $this->assertSame([0, 0, 0, 1], [(int) $row->removed, (int) $row->unassigned, (int) $row->new_removed, (int) $row->only_unknown]);
        $this->assertSame(['only_unknown' => 1, 'declined' => 0, 'declined_unknown' => 0], IdentReconciliation::exceptions());
        $this->assertStringContainsString('Für 1 Konto zählt ein Austritt in Ident nicht', self::texts('ok')[1]);
        $this->artisan('eduksx:bestandsabgleich', ['--status' => true])->expectsOutputToContain('für die ein Austritt nicht zählt: 1')->assertSuccessful();
        $this->assertStringNotContainsString(self::A, (string) json_encode(IdentReconciliation::health()));
    }

    public function test_unknown_still_works(): void
    {
        $this->accounts->only = [self::A => [self::ORG]];
        $this->ident = ['sub-a|'.self::ORG => 'unknown'];
        $this->assertSame(1, IdentReconciliation::run()['suspended']);
        $this->assertTrue(IdentReconciliation::isSuspended(self::A));
        $this->later(25);
        IdentReconciliation::run();
        $this->assertContains(['delete', self::A], array_map(fn (array $c): array => array_slice($c, 0, 2), $this->accounts->calls));
    }

    /** Nur die genannte Zugehörigkeit; ein früherer Vermerk fällt weg. */
    public function test_only_this_membership(): void
    {
        $this->accounts->memberships[self::A] = [self::ORG, self::ORG2];
        $this->ident = ['sub-a|'.self::ORG => 'removed', 'sub-a|'.self::ORG2 => 'removed'];
        IdentReconciliation::run();
        $this->assertSame(2, DB::table(IdentReconciliation::MARKS)->count());

        $this->accounts->only = [self::A => [self::ORG, '0193a1b2-0000-7000-8000-0000000b0099']];
        $this->accounts->calls = [];
        $this->later(1);
        IdentReconciliation::run();
        $this->assertSame([['release', self::A, self::ORG]], $this->accounts->calls);
        $this->assertSame([self::ORG2], DB::table(IdentReconciliation::MARKS)->pluck('organization_id')->all());
        $this->assertFalse(IdentReconciliation::isSuspended(self::A, self::ORG));
    }

    /** Nennt das Modul die Zugehörigkeit nach Schritt 1 schon als gesperrt, gilt die Kennzeichnung auch dort. */
    public function test_locked_membership_with_open_mark(): void
    {
        $this->ident = ['sub-a|'.self::ORG => 'removed'];
        IdentReconciliation::run();
        $this->accounts->locked = $this->accounts->only = [self::A => [self::ORG]];
        $this->later(25);
        $this->assertSame([0, 1], [($run = IdentReconciliation::run())['executed'], $run['released']]);
        $this->later(1);
        IdentReconciliation::run();   // ohne Vermerk zählt die Sperre nach Schritt 2, nicht die Kennzeichnung
        $this->assertSame(0, IdentReconciliation::exceptions()['only_unknown']);
    }

    /** Viele Austritte lösen die Notbremse dort nicht aus. */
    public function test_no_emergency_brake(): void
    {
        for ($i = 10; $i < 20; $i++) {
            $id = "0193a1b2-0000-7000-8000-0000000a00{$i}";
            $this->account($id, "sub-{$i}");
            $this->accounts->only[$id] = [self::ORG];
            $this->ident["sub-{$i}|".self::ORG] = 'removed';
        }
        $this->assertFalse(IdentReconciliation::run()['held']);
        $this->accounts->only = [];
        $this->later(1);
        $this->assertTrue(IdentReconciliation::run()['held']);
    }

    // ── BA20: das Modul sperrt absichtlich nicht (#496) ─────────────────────────────────────────────────────────────

    /** Nach dem Zurückspielen endet der Pflichtlauf trotz des letzten Kontos der Verwaltung. */
    public function test_declined_account_does_not_hold_the_mandatory_run(): void
    {
        $this->accounts->lastAdmins = [self::A];
        $this->ident = ['sub-a|'.self::ORG => 'unknown', 'sub-b|'.self::ORG => 'unknown'];
        $warnings = [];
        Log::listen(function ($message) use (&$warnings): void {
            $warnings[$message->message] = $message->context;
        });
        IdentReconciliation::markRestored();

        $this->assertFalse(IdentReconciliation::restorePending());
        $this->assertFalse(IdentReconciliation::loginBlocked(self::A));
        $this->assertTrue(IdentReconciliation::loginBlocked(self::B));
        $this->assertSame(['accounts' => 1, 'unknown' => 1], $warnings['eduksx.ident_reconciliation.declined'] ?? null);
        $event = DB::table('security_events')->where('action', 'account.suspension_declined')->sole();
        $this->assertSame(['reconciliation', 'unknown'], [json_decode((string) $event->details, true)['origin'], json_decode((string) $event->details, true)['status']]);
        $this->assertSame(['only_unknown' => 0, 'declined' => 1, 'declined_unknown' => 1], IdentReconciliation::exceptions());
        $this->assertStringContainsString('1 Konto bleibt offen und ungelöscht, obwohl Ident die Person nicht mehr kennt', implode(' ', self::texts('warning')));
        $this->assertStringNotContainsString('sperrt das Modul absichtlich nicht', implode(' ', self::texts('warning')));
        $this->artisan('eduksx:bestandsabgleich', ['--status' => true])->expectsOutputToContain('absichtlich nicht gesperrt: 1')->expectsOutputToContain('in Ident nicht mehr vorhanden: 1')->assertSuccessful();

        // kein Schritt 2, solange das Modul ablehnt; jede Ablehnung steht im Protokoll
        $this->later(25);
        $run = IdentReconciliation::run();
        $this->assertSame(['ok', 0, 1], [$run['result'], $run['failed'], $run['executed']]);
        $this->assertNotContains(['delete', self::A], array_map(fn (array $c): array => array_slice($c, 0, 2), $this->accounts->calls));
        $this->assertCount(2, self::actions('account.suspension_declined'));

        // geklärt: ab jetzt wie jedes Konto, mit neuer Bestätigung
        $this->accounts->lastAdmins = [];
        $this->later(1);
        $this->assertSame([1, 0], [($run = IdentReconciliation::run())['suspended'], $run['executed']]);
        $this->assertSame(0, IdentReconciliation::exceptions()['declined']);
    }

    /** Jeder andere Fehler hält den Pflichtlauf offen, auch neben einer Ablehnung. */
    public function test_other_failures_still_hold(): void
    {
        $this->accounts->declines = [self::A];
        $this->accounts->breaks = [self::B];
        $this->ident = ['sub-a|'.self::ORG => 'unknown', 'sub-b|'.self::ORG => 'unknown'];
        IdentReconciliation::markRestored();
        $this->assertTrue(IdentReconciliation::restorePending());
    }

    /** Auch eine Zugehörigkeit lässt sich ablehnen; für die Notbremse zählt das nicht. */
    public function test_declined_memberships_do_not_trip_the_brake(): void
    {
        for ($i = 10; $i < 20; $i++) {
            $id = "0193a1b2-0000-7000-8000-0000000a00{$i}";
            $this->account($id, "sub-{$i}");
            $this->accounts->declines[] = $id;
            $this->ident["sub-{$i}|".self::ORG] = $i < 15 ? 'removed' : 'unassigned';
        }
        $run = IdentReconciliation::run();
        $this->assertSame([false, 0, 0], [$run['held'], $run['suspended'], $run['failed']]);
        $this->assertSame(10, IdentReconciliation::exceptions()['declined']);
        $this->assertSame(0, IdentReconciliation::exceptions()['declined_unknown']);
        $this->assertStringContainsString('10 Konten sperrt das Modul absichtlich nicht', implode(' ', self::texts('warning')));
        $this->assertCount(10, self::actions('membership.suspension_declined'));
        $row = DB::table(IdentReconciliation::RUNS)->first();
        $this->assertSame([0, 0], [(int) $row->new_unknown, (int) $row->new_removed]);
    }

    /** Galt schon ein Vermerk und lehnt das Modul beim nächsten Anlass ab, fällt er weg: Sonst bliebe das Konto gesperrt. */
    public function test_declined_later_lifts_the_mark(): void
    {
        $this->ident = ['sub-a|'.self::ORG => 'removed'];
        IdentReconciliation::run();
        $this->accounts->declines = [self::A];
        $this->ident = ['sub-a|'.self::ORG => 'unassigned'];
        $this->later(1);
        IdentReconciliation::run();
        $this->assertFalse(IdentReconciliation::isSuspended(self::A, self::ORG));
        $this->assertContains(['release', self::A, self::ORG], $this->accounts->calls);
        $this->assertSame(['membership.suspended_by_reconciliation', 'membership.suspension_declined', 'membership.released_by_reconciliation'], self::actions('membership.%'));
    }

    /** Scheitert Schritt 1 nach dem Verwerfen erneut, folgt kein Schritt 2 aus dem alten Vermerk; dasselbe bei einer Ablehnung. */
    public function test_no_second_step_after_failed_or_declined_first_step(): void
    {
        $this->accounts->memberships[self::A] = [self::ORG, self::ORG2];
        $this->ident = ['sub-a|'.self::ORG => 'removed', 'sub-b|'.self::ORG => 'removed'];
        IdentReconciliation::run();
        DB::table(IdentReconciliation::MARKS)->where('account_id', self::B)->update(['recount' => true]);
        $this->accounts->breaks = [self::B];
        $this->accounts->declines = [self::A];
        $this->ident['sub-a|'.self::ORG2] = 'removed';   // neu und abgelehnt: auch für die erste Organisation kein Schritt 2
        $this->later(25);
        $run = IdentReconciliation::run();
        $this->assertSame([0, 1], [$run['executed'], $run['failed']]);
    }

    /** Ein Fehler in Schritt 1 gegenüber einer Organisation hält Schritt 2 auch gegenüber der anderen auf (#623). */
    public function test_failure_at_one_organization_stops_the_second_step_everywhere(): void
    {
        $this->accounts->memberships[self::A] = [self::ORG, self::ORG2];
        $this->ident = ['sub-a|'.self::ORG => 'removed'];
        IdentReconciliation::run();
        $this->accounts->breaks = [self::A];
        $this->ident['sub-a|'.self::ORG2] = 'removed';
        $this->later(25);
        $this->assertSame([0, 1], [($run = IdentReconciliation::run())['executed'], $run['failed']]);
        $this->accounts->breaks = [];
        $this->later(1);
        $this->assertSame([1, 1, 0], [($run = IdentReconciliation::run())['executed'], $run['suspended'], $run['failed']]);
    }

    /** Kennt Ident das Konto nicht mehr, genügt eine gewöhnliche Ablehnung nicht: Die Löschung unterbliebe ohne Frist (#623). */
    public function test_unknown_needs_the_last_administrator(): void
    {
        $this->accounts->declines = [self::A];
        $this->ident = ['sub-a|'.self::ORG => 'unknown'];
        IdentReconciliation::markRestored();
        $this->assertTrue(IdentReconciliation::restorePending());
        $this->assertSame(1, IdentReconciliation::run()['failed']);
        $this->assertSame([], self::actions('account.suspension_declined'));
        $this->assertSame(0, IdentReconciliation::exceptions()['declined']);
    }

    /** Zwei «letzte» Konten derselben Organisation widersprechen sich; in verschiedenen sind sie möglich (#623). */
    public function test_one_last_administrator_per_organization(): void
    {
        $this->accounts->lastAdmins = [self::A, self::B];
        $this->ident = ['sub-a|'.self::ORG => 'unknown', 'sub-b|'.self::ORG => 'unknown'];
        $this->assertSame(1, IdentReconciliation::run()['failed']);
        $this->assertSame(1, IdentReconciliation::exceptions()['declined_unknown']);

        $this->accounts->memberships[self::B] = [self::ORG2];
        $this->ident = ['sub-a|'.self::ORG => 'unknown', 'sub-b|'.self::ORG2 => 'unknown'];
        $this->later(1);
        $this->assertSame(0, IdentReconciliation::run()['failed']);
        $this->assertSame(2, IdentReconciliation::exceptions()['declined_unknown']);
    }

    /** Ohne Sicherheitsprotokoll bliebe eine Ablehnung unbemerkt und gilt darum als Fehler (#623). */
    public function test_declining_needs_the_security_log(): void
    {
        $this->accounts->declines = [self::A];
        $this->ident = ['sub-a|'.self::ORG => 'removed'];
        Schema::drop('security_events');
        $this->assertSame(1, IdentReconciliation::run()['failed']);
        $this->assertSame(0, IdentReconciliation::exceptions()['declined']);
    }

    /** Ohne die neuen Spalten bleibt alles wie bisher; eine Ablehnung wäre sonst unbemerkt. */
    public function test_without_the_migration(): void
    {
        Schema::table(IdentReconciliation::RUNS, fn (Blueprint $t) => $t->dropColumn('only_unknown'));
        Schema::table(IdentReconciliation::RUNS, fn (Blueprint $t) => $t->dropColumn('declined'));
        Schema::table(IdentReconciliation::RUNS, fn (Blueprint $t) => $t->dropColumn('declined_unknown'));
        $this->assertStringContainsString('Spalten des Bestandsabgleichs fehlen', (string) IdentReconciliation::misconfiguration());

        Federation::accountsUsing(new ReconciledAccounts);
        $this->assertNull(IdentReconciliation::misconfiguration());
        $this->assertSame('ok', IdentReconciliation::run()['result']);
        $this->assertSame(['only_unknown' => 0, 'declined' => 0, 'declined_unknown' => 0], IdentReconciliation::exceptions());

        $declining = new class extends ReconciledAccounts
        {
            public function suspend(string $accountId, ?string $organizationId): void
            {
                throw SuspensionDeclined::lastAdministrator();
            }
        };
        $declining->memberships = $this->accounts->memberships;
        Federation::accountsUsing($declining);
        $this->ident = ['sub-a|'.self::ORG => 'unknown'];
        IdentReconciliation::markRestored();
        $this->assertTrue(IdentReconciliation::restorePending());
    }
}

/** Kontomodell mit Ausnahmen. */
final class ExceptionAccounts extends ReconciledAccounts implements IgnoresDepartures, WakesMemberships
{
    /** @var array<string, list<string>> */
    public array $locked = [];

    public function lockedMemberships(array $accountIds): array
    {
        return array_intersect_key($this->locked, array_flip($accountIds));
    }

    public function wakeMemberships(string $organizationId, array $accountIds, CarbonImmutable $before): array
    {
        return [];
    }

    /** @var array<string, list<string>> */
    public array $only = [];

    /** @var list<string> */
    public array $declines = [];

    /** @var list<string> */
    public array $lastAdmins = [];

    /** @var list<string> */
    public array $breaks = [];

    public function onlyUnknownCounts(array $accountIds): array
    {
        return array_intersect_key($this->only, array_flip($accountIds));
    }

    public function suspend(string $accountId, ?string $organizationId): void
    {
        if (in_array($accountId, $this->declines, true)) {
            throw new SuspensionDeclined;
        }
        if (in_array($accountId, $this->lastAdmins, true)) {
            throw SuspensionDeclined::lastAdministrator();
        }
        if (in_array($accountId, $this->breaks, true)) {
            throw new \RuntimeException('Fehler');
        }
        parent::suspend($accountId, $organizationId);
    }
}
