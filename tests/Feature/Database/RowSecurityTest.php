<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\OrganizationJob;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Erasure\ErasureGuard;
use EduKSX\Core\Http\Middleware\AuthenticateServiceToken;
use EduKSX\Core\Http\Middleware\ResolveIdentClaims;
use EduKSX\Core\Http\Middleware\ScopeToOrganization;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Service\ServiceCaller;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;

/**
 * Trennung der Organisationen in der Datenbank (#566; Architektur PRUEFAUFTRAG-RLS R1, R2, R4). Mit SQLite laufen nur die Regeln
 * ohne Datenbank; die Trennung selbst prüft PostgreSQL mit einem Zugang ohne Sonderrechte. Alle Daten erfunden.
 */
final class RowSecurityTest extends TestCase
{
    use AssertsConformance;

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    private const ROLE = 'core_rls_test';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // wie das Modul in boot(): erst damit ordnet der Core die Middleware
        if ($this->name() === 'test_requests' || $this->name() === 'test_order_of_middleware') {
            RowSecurity::organizationUsing(fn (Request $request): ?string => $request->query('schule'),
                fn ($account, string $id): bool => $account->getAuthIdentifier() === 'konto-1' && $id === self::A);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rls_notes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('title');
        });
        DB::table('rls_notes')->insert(array_map(fn (string $organization, int $n): array => ['id' => sprintf('0f1e2d3c-0000-4000-8000-1%011d', $n), 'organization_id' => $organization, 'title' => 'Notiz '.$n],
            [self::A, self::A, self::B], [1, 2, 3]));
        RowSecurity::protect('rls_notes');
        TableKinds::define(['rls_notes' => TableKind::Organization]);
        if (RowSecurity::supported()) {
            // der Zugang der Tests ist Superuser und umginge jede Richtlinie
            DB::statement('drop role if exists '.self::ROLE);
            DB::statement('create role '.self::ROLE.' nosuperuser nobypassrls');
            DB::statement('grant usage on schema public to '.self::ROLE);
            DB::statement('grant select, insert, update, delete on rls_notes to '.self::ROLE);
            if (Schema::hasTable(ErasureGuard::TABLE)) {   // liegt von einem früheren Test da; das Modul liest sie bei jeder Anfrage (#653)
                DB::statement('grant select, insert, update on '.ErasureGuard::TABLE.' to '.self::ROLE);
            }
            DB::statement('set role '.self::ROLE);
        }
    }

    protected function tearDown(): void
    {
        RowSecurity::reset();
        TableKinds::reset();
        OrganizationContext::set(null);
        if (RowSecurity::supported()) {
            DB::statement('reset role');
        }
        Schema::dropIfExists('rls_notes');
        if (RowSecurity::supported()) {
            DB::statement('drop owned by '.self::ROLE);
            DB::statement('drop role '.self::ROLE);
        }
        parent::tearDown();
    }

    public function test_context_needs_a_valid_organization(): void
    {
        foreach (['', 'schule-a', '1', self::A."' or true"] as $invalid) {
            try {
                RowSecurity::run($invalid, fn () => $this->fail('läuft ohne Organisation'));
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString('schule-a', $e->getMessage());
            }
        }
        $this->assertNull(RowSecurity::current());
        $this->assertSame(self::A, RowSecurity::run(strtoupper(self::A), fn () => RowSecurity::run(self::A, fn () => RowSecurity::current())));
        try {
            RowSecurity::run(self::A, fn () => RowSecurity::run(self::B, fn () => $this->fail('zwei Organisationen in einer Transaktion')));
        } catch (LogicException) {
            // erwartet
        }
        $this->assertNull(RowSecurity::current());
    }

    /** R1: ohne Filter im Code nur eigene Zeilen, ohne Kontext und danach keine. */
    public function test_only_own_rows_without_a_filter(): void
    {
        $this->needsPostgres();
        $titles = fn (): array => DB::table('rls_notes')->orderBy('title')->pluck('title')->all();
        $this->assertSame([], $titles());
        $this->assertSame(['Notiz 1', 'Notiz 2'], RowSecurity::run(self::A, $titles));
        $this->assertSame(['Notiz 3'], RowSecurity::run(self::B, $titles));
        $this->assertSame([], $titles());
        DB::transaction(function () use ($titles): void {
            RowSecurity::run(self::A, $titles);
            $this->assertSame([], $titles(), 'Kontext gilt in der äusseren Transaktion weiter.');
            try {
                RowSecurity::run(self::A, fn () => throw new RuntimeException('Fehler'));
            } catch (RuntimeException) {
                $this->assertSame([], $titles());
            }
            $this->assertSame(['Notiz 3'], RowSecurity::run(self::B, $titles));
        });
    }

    /** Schritte nach dem COMMIT laufen ohne Kontext und dürfen einen eigenen eröffnen, auch für eine andere Organisation. */
    public function test_after_commit(): void
    {
        $seen = [];
        RowSecurity::run(self::A, function () use (&$seen): void {
            DB::afterCommit(function () use (&$seen): void {
                foreach ([self::A, self::B] as $id) {
                    $seen[] = [RowSecurity::current(), RowSecurity::run($id, fn (): int => DB::table('rls_notes')->count())];
                }
            });
        });
        if (RowSecurity::supported()) {
            $this->assertSame([[null, 2], [null, 1]], $seen);
        }
        $this->assertNull(RowSecurity::current());
    }

    /** R2: Schreiben auf eine fremde Organisation weist PostgreSQL ab, fremde Zeilen sind unerreichbar. */
    public function test_writing_to_another_organization(): void
    {
        $this->needsPostgres();
        foreach ([fn () => DB::table('rls_notes')->insert(['id' => '0f1e2d3c-0000-4000-8000-100000000009', 'organization_id' => self::B, 'title' => 'fremd']),
            fn () => DB::table('rls_notes')->where('title', 'Notiz 1')->update(['organization_id' => self::B])] as $write) {
            try {
                RowSecurity::run(self::A, $write);
                $this->fail('Schreiben auf eine fremde Organisation.');
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode());
            }
        }
        $this->assertSame(0, RowSecurity::run(self::A, fn (): int => DB::table('rls_notes')->where('title', 'Notiz 3')->update(['title' => 'x']) + DB::table('rls_notes')->where('title', 'Notiz 3')->delete()));
        $this->assertSame(['Notiz 3'], RowSecurity::run(self::B, fn () => DB::table('rls_notes')->pluck('title')->all()));
    }

    /** Nach einem abgefangenen Datenbankfehler verwirft PostgreSQL alles: Das darf nie wie ein Erfolg aussehen. */
    public function test_an_aborted_transaction_is_never_a_success(): void
    {
        $this->needsPostgres();
        $this->expectException(QueryException::class);
        RowSecurity::run(self::A, function (): string {
            DB::table('rls_notes')->where('title', 'Notiz 1')->delete();
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
                // im Code abgefangen
            }

            return 'gespeichert';
        });
    }

    /** Befund 3: Mit FORCE änderte eine Datenmigration still 0 Zeilen; hier bricht sie ab, und mit BYPASSRLS läuft sie. */
    public function test_unfiltered_work_fails_loudly(): void
    {
        $this->needsPostgres();
        $change = fn (): int => RowSecurity::unfiltered(fn (): int => DB::table('rls_notes')->update(['title' => 'neu']));
        $this->assertSame(0, DB::table('rls_notes')->update(['title' => 'neu']));
        try {
            $change();
            $this->fail('Ohne BYPASSRLS.');
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->getCode());
        }
        $this->assertFalse(RowSecurity::bypassed());
        $this->assertSame('on', DB::scalar("select current_setting('row_security')"));
        DB::statement('reset role');
        $this->assertTrue(RowSecurity::bypassed());
        $this->assertSame(3, $change());
    }

    /** B5: Sonderrechte über eine zweite Rolle und Eigentum an der Tabelle heben die Trennung auf. */
    public function test_access_of_the_application(): void
    {
        $this->needsPostgres();
        $this->assertSame([], RowSecurity::accessProblems());
        DB::statement('reset role');
        $this->assertCount(2, RowSecurity::accessProblems());
        DB::statement('create role core_rls_mehr nologin bypassrls');
        DB::statement('grant core_rls_mehr to '.self::ROLE);
        DB::statement('grant create on schema public to '.self::ROLE);
        DB::statement('alter table rls_notes owner to '.self::ROLE);
        DB::statement('set role '.self::ROLE);
        try {
            $problems = RowSecurity::accessProblems();
            $this->assertStringContainsString('SET ROLE', $problems[0] ?? '');
            $this->assertStringContainsString('gehören', $problems[1] ?? '');
        } finally {
            DB::statement('reset role');
            DB::statement('drop role core_rls_mehr');
        }
    }

    public function test_conformance(): void
    {
        $this->needsPostgres();
        $this->assertRowSecurityConforms();
        DB::statement('reset role');
        foreach ([
            'alter table rls_notes no force row level security' => 'FORCE',
            'alter table rls_notes disable row level security' => 'ENABLE',
            'drop policy organization_isolation on rls_notes' => 'fehlt oder weicht ab',
            'create policy offen on rls_notes using (true)' => 'offen',
            'alter policy organization_isolation on rls_notes using (true)' => 'fehlt oder weicht ab',
            'alter policy organization_isolation on rls_notes with check (true)' => 'fehlt oder weicht ab',
            'alter policy organization_isolation on rls_notes to '.self::ROLE => 'fehlt oder weicht ab',
        ] as $break => $expected) {
            DB::statement($break);
            try {
                $this->assertRowSecurityConforms();
                $broken = false;
            } catch (AssertionFailedError $e) {
                $broken = str_contains($e->getMessage(), $expected);
            }
            $this->assertTrue($broken, $break);
            DB::statement('drop policy if exists offen on rls_notes');
            RowSecurity::protect('rls_notes');   // wiederholbar
            $this->assertSame([], RowSecurity::problems('rls_notes'));
        }
        DB::statement('create table rls_teil (organization_id uuid not null) partition by hash (organization_id)');
        DB::statement('create table rls_teil_0 partition of rls_teil for values with (modulus 1, remainder 0)');
        RowSecurity::protect('rls_teil');
        TableKinds::define(['rls_teil' => TableKind::Organization]);
        try {
            $this->assertRowSecurityConforms();
            $this->fail('Partition ohne Richtlinie.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('«rls_teil_0»', $e->getMessage());
        } finally {
            Schema::drop('rls_teil');
        }
        RowSecurity::unprotect('rls_notes');
        $this->assertCount(3, RowSecurity::problems('rls_notes'));
        $this->assertCount(1, RowSecurity::problems('gibt_es_nicht'));
        Schema::create('rls_offen', fn (Blueprint $t) => $t->uuid('organization_id')->nullable());
        try {
            RowSecurity::protect('rls_offen');
            $this->fail('organization_id darf nicht leer sein.');
        } catch (InvalidArgumentException) {
            $this->assertCount(3, RowSecurity::problems('rls_offen'));
        } finally {
            Schema::drop('rls_offen');
        }
    }

    /** R4: Aufträge zweier Organisationen nacheinander, einer ohne Organisation. */
    public function test_jobs(): void
    {
        $seen = [];
        $run = function (object $job) use (&$seen): void {
            (new OrganizationJob)->handle($job, function () use (&$seen): void {
                $seen[] = [RowSecurity::current(), OrganizationContext::current(), DB::table('rls_notes')->count()];
            });
        };
        $counts = RowSecurity::supported() ? [2, 1] : [3, 3];   // SQLite: nur der Scope im Code trennt
        OrganizationContext::set('vorher');
        $run(new RowSecurityJob(self::A));
        $run(new RowSecurityJob(self::B));
        $this->assertSame([[self::A, self::A, $counts[0]], [self::B, self::B, $counts[1]]], $seen);
        $this->assertSame('vorher', OrganizationContext::current());
        foreach ([new RowSecurityJob(null), new RowSecurityJob('schule'), new \stdClass] as $job) {
            try {
                $run($job);
                $this->fail('Auftrag ohne Organisation.');
            } catch (InvalidArgumentException) {
                $this->assertCount(2, $seen);
            }
        }
    }

    /** Die Organisation gilt erst nach geprüfter Mitgliedschaft; die gewählte allein genügt nie. */
    public function test_requests(): void
    {
        Route::middleware(['web', 'eduksx.organization'])->group(function (): void {
            Route::get('notizen', fn (): array => [RowSecurity::current(), OrganizationContext::current(), DB::table('rls_notes')->count()]);
            Route::get('notizen/{note}', fn (RowSecurityNote $note): string => $note->title);
            Route::get('liste', fn () => response()->stream(function (): void {
                echo RowSecurity::current().' '.DB::table('rls_notes')->count();
            }));
            Route::post('abgewiesen', function (): never {
                DB::table('rls_notes')->where('title', 'Notiz 1')->update(['title' => 'Eintrag']);
                abort(403);
            });
            Route::post('fehler', fn () => DB::select('select 1/0'));
        });
        Route::middleware([RowSecurityService::class, 'eduksx.organization'])->get('dienst/{organisation}', fn () => RowSecurity::current());
        $user = new GenericUser(['id' => 'konto-1', 'remember_token' => null]);
        $this->actingAs($user);
        $own = RowSecurity::supported() ? 2 : 3;
        $this->get('notizen?schule='.self::A)->assertOk()->assertExactJson([self::A, self::A, $own]);
        foreach (['', '?schule=x', '?schule='.self::B] as $query) {
            $this->get('notizen'.$query)->assertForbidden();
        }
        $this->assertNull(RowSecurity::current());
        $this->assertSame(self::A.' '.$own, $this->get('liste?schule='.self::A)->streamedContent());
        $this->get('notizen/0f1e2d3c-0000-4000-8000-100000000001?schule='.self::A)->assertOk()->assertSee('Notiz 1');
        if (RowSecurity::supported()) {
            $this->get('notizen/0f1e2d3c-0000-4000-8000-100000000003?schule='.self::A)->assertNotFound();
            $this->post('fehler?schule='.self::A)->assertServerError();
        }
        $this->get('dienst/'.self::B)->assertOk()->assertSee(self::B);   // Organisation aus dem Token des Dienstes
        $this->get('dienst/keine')->assertForbidden();
        $this->post('abgewiesen?schule='.self::A)->assertForbidden();
        $this->assertSame(1, RowSecurity::run(self::A, fn (): int => DB::table('rls_notes')->where('title', 'Eintrag')->count()));   // Einträge bleiben
        app('auth')->forgetGuards();
        $this->get('notizen?schule='.self::A)->assertForbidden();
    }

    /** Claim und Token eines Dienstes stehen fest, bevor der Kontext beginnt; Modelle aus der Adresse kommen danach. */
    public function test_order_of_middleware(): void
    {
        $route = Route::middleware(['web', 'eduksx.organization', ResolveIdentClaims::class, 'eduksx.service-token'])->get('reihe', fn () => '');
        $order = array_flip(array_map(fn (mixed $name): string => is_string($name) ? explode(':', $name)[0] : '', app('router')->gatherRouteMiddleware($route)));
        $this->assertLessThan($order[ScopeToOrganization::class], $order[ResolveIdentClaims::class]);
        $this->assertLessThan($order[ScopeToOrganization::class], $order[AuthenticateServiceToken::class]);
        $this->assertLessThan($order[SubstituteBindings::class], $order[ScopeToOrganization::class]);
    }

    public function test_module_must_set_it_up(): void
    {
        $this->expectException(LogicException::class);
        RowSecurity::organizationOf(Request::create('/'));
    }

    private function needsPostgres(): void
    {
        if (! RowSecurity::supported()) {
            $this->markTestSkipped('Row-Level Security gibt es nur mit PostgreSQL.');
        }
    }
}

final class RowSecurityService
{
    public function handle(Request $request, \Closure $next): mixed
    {
        $request->attributes->set(ServiceCaller::ATTRIBUTE, new ServiceCaller('account', '1', [], (string) $request->route('organisation')));

        return $next($request);
    }
}

final class RowSecurityJob
{
    public function __construct(public ?string $organizationId) {}
}

final class RowSecurityNote extends Model
{
    protected $table = 'rls_notes';

    protected $keyType = 'string';

    public $incrementing = false;
}
