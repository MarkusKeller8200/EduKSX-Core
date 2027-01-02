<?php

namespace EduKSX\Core\Tests\Feature\Access;

use DateTimeInterface;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\RoleRequest;
use EduKSX\Core\Access\RoleRequestAccounts;
use EduKSX\Core\Access\RoleRequestChanged;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Vier-Augen-Vergabe sensibler Rollen als optionaler Baustein (#49), Verhalten wie Registry (#43). */
final class RoleRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000aa';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/role-requests');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'terms.read' => ['scope_action' => 'read'],
                'users.manage' => ['scope_action' => 'admin'],
                'roles.confirm' => ['scope_action' => 'admin'],
            ],
            'roles' => [
                'reader' => ['terms.read'],
                'editor' => ['reader'],
                'admin' => ['editor', 'users.manage', 'roles.confirm'],
                'school_head' => ['reader', 'roles.confirm'],
            ],
        ]);
        $app['config']->set('eduksx.role_requests', [
            'roles' => ['admin', 'school_head'],
            'request_ability' => 'users.manage',
            'confirm_ability' => 'roles.confirm',
            'approver_role_days' => 7,
            'table' => 'role_requests',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rr_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('role', 20);
            $t->boolean('active')->default(true);
            $t->timestamp('role_changed_at')->nullable();
            $t->uuid('created_by_id')->nullable();
        });
        $this->app->bind(RoleRequestAccounts::class, TestAccounts::class);
        Abilities::registerGates(fn (RrUser $u): array => [$u->role]);
    }

    protected function tearDown(): void
    {
        RoleRequests::denyUsing(null);
        parent::tearDown();
    }

    private function make(string $n, string $role, array $extra = []): RrUser
    {
        $user = new RrUser;
        $user->forceFill(['id' => sprintf('0193a1b2-0000-7000-8000-%012d', (int) $n), 'role' => $role] + $extra)->save();

        return $user->refresh();
    }

    private function service(): RoleRequests
    {
        return app(RoleRequests::class);
    }

    /** @param  callable(): void  $step */
    private function assertDenied(callable $step, string $message): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, implode(' ', $e->validator->errors()->all()));
        }
    }

    public function test_antrag_und_bestaetigung_durch_zweite_person(): void
    {
        Event::fake([RoleRequestChanged::class]);
        $admin = $this->make('1', 'admin');
        $head = $this->make('2', 'school_head');
        $target = $this->make('3', 'editor');

        $request = $this->service()->request($admin, $target, 'admin', 'RRB 2026/17');
        $this->assertSame('pending', $request->status);
        $this->assertSame('editor', $request->previous_role);
        $this->assertDenied(fn () => $this->service()->approve($admin, $request), 'zweite Person');

        $this->service()->approve($head, $request);
        $this->assertSame('admin', $target->fresh()?->role);
        $this->assertSame('approved', $request->fresh()?->status);
        $this->assertSame($head->id, $request->fresh()?->decided_by_id);
        Event::assertDispatched(RoleRequestChanged::class, fn ($e) => $e->kind === 'approved');
        $this->assertSame(['roles.requested', 'roles.approved', 'roles.changed'], DB::table('security_events')->orderBy('id')->pluck('action')->all());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_regeln_beim_antrag(): void
    {
        $admin = $this->make('1', 'admin');
        $editor = $this->make('2', 'editor');
        $target = $this->make('3', 'editor');

        $this->assertDenied(fn () => $this->service()->request($admin, $target, 'editor', 'A1'), 'kein Antrag vorgesehen');
        $this->assertDenied(fn () => $this->service()->request($editor, $target, 'admin', 'A1'), 'fehlt das Recht');
        $this->assertDenied(fn () => $this->service()->request($admin, $admin, 'school_head', 'A1'), 'eigene Konto');
        $this->assertDenied(fn () => $this->service()->request($admin, $target, 'admin', 'Frau Muster, bitte'), 'Geschäfts- oder Beschlussnummer');
        $this->service()->request($admin, $target, 'admin', 'A1');
        $this->assertDenied(fn () => $this->service()->request($admin, $target, 'school_head', 'A2'), 'bereits ein Antrag offen');
    }

    public function test_keine_strohmaenner_und_keine_frisch_ernannten(): void
    {
        $admin = $this->make('1', 'admin');
        $fresh = $this->make('2', 'school_head', ['role_changed_at' => now()->subDays(2)]);
        $straw = $this->make('4', 'school_head', ['created_by_id' => $admin->id]);
        $target = $this->make('3', 'editor');
        $request = $this->service()->request($admin, $target, 'admin', 'A1');

        $this->assertDenied(fn () => $this->service()->approve($fresh, $request), 'in den letzten 7 Tagen');
        $this->assertDenied(fn () => $this->service()->approve($straw, $request), 'angelegt wurde');
        $this->assertDenied(fn () => $this->service()->approve($target, $request), 'eigene Konto');
        $this->assertSame('editor', $target->fresh()?->role);
    }

    public function test_bestaetigen_prueft_zielperson_und_antragsteller_neu(): void
    {
        $admin = $this->make('1', 'admin');
        $head = $this->make('2', 'school_head');
        $target = $this->make('3', 'editor');

        $request = $this->service()->request($admin, $target, 'admin', 'A1');
        $target->forceFill(['role' => 'reader'])->save();
        $this->assertDenied(fn () => $this->service()->approve($head, $request), 'Rolle des Kontos hat sich');

        $target->forceFill(['role' => 'editor'])->save();
        $admin->forceFill(['role' => 'editor'])->save();
        $this->assertDenied(fn () => $this->service()->approve($head, $request), 'nicht mehr berechtigt');
    }

    public function test_zurueckziehen_ablehnen_verfall_und_loeschfrist(): void
    {
        Event::fake([RoleRequestChanged::class]);
        $admin = $this->make('1', 'admin');
        $head = $this->make('2', 'school_head');
        $target = $this->make('3', 'editor');

        $first = $this->service()->request($admin, $target, 'admin', 'A1');
        $this->service()->reject($admin, $first);
        $this->assertNull($first->fresh()?->decided_by_id);
        Event::assertDispatched(RoleRequestChanged::class, fn ($e) => $e->kind === 'withdrawn');

        $second = $this->service()->request($admin, $target, 'admin', 'A2');
        $this->service()->reject($head, $second);
        $this->assertSame($head->id, $second->fresh()?->decided_by_id);

        $third = $this->service()->request($admin, $target, 'admin', 'A3');
        $this->travel(29)->days();
        $this->assertTrue($third->fresh()?->isOpen());
        $this->travel(2)->days();
        $this->assertDenied(fn () => $this->service()->approve($head, $third), 'verfallen');
        $this->assertSame('expired', $third->fresh()?->status);

        $fourth = $this->service()->request($admin, $target, 'school_head', 'A4');
        $this->assertSame(1, $this->service()->expireRequestedBy($admin->id));
        $this->assertSame('expired', $fourth->fresh()?->status);

        // abgelehnte 30 Tage nach dem Entscheid (#679), verfallene 30 Tage nach dem Verfall (#678)
        $this->travel(29)->days();
        $this->assertSame(2, RoleRequests::prune());
        $this->assertEqualsCanonicalizing([$third->id, $fourth->id], RoleRequest::query()->pluck('id')->all());
        $this->travel(2)->days();
        $this->artisan('eduksx:rollenantraege', ['--prune' => true])->assertSuccessful();
        $this->assertSame(0, RoleRequest::query()->count());
    }

    /** #678: Ab Werk 30 Tage, nie länger; entschiedene und verfallene Anträge verschwinden nach 30 Tagen, auch bei längerer Einstellung (#679). */
    public function test_frist_30_tage_und_loeschung_nach_30_tagen(): void
    {
        $this->freezeSecond();   // sonst entscheidet ein Sekundenwechsel, ob die Frist schon um ist
        config(['eduksx.role_requests.valid_days' => 90]);
        $this->assertSame(30, RoleRequests::validDays());
        config(['eduksx.role_requests.valid_days' => null]);
        $this->assertSame(1, RoleRequests::validDays());
        config(['eduksx.role_requests.valid_days' => 30]);
        $admin = $this->make('1', 'admin');
        $target = $this->make('3', 'editor');
        $rejected = $this->service()->request($admin, $target, 'admin', 'A1');
        $this->service()->reject($admin, $rejected);
        $open = $this->service()->request($admin, $target, 'admin', 'A2');

        $this->travel(30)->days();
        $this->artisan('eduksx:rollenantraege', ['--prune' => true])->assertSuccessful();
        $this->assertSame('expired', $open->fresh()?->status);
        $this->assertSame('rejected', $rejected->fresh()?->status);
        $this->travel(31)->days();
        $this->artisan('eduksx:rollenantraege', ['--prune' => true])->assertSuccessful();
        $this->assertSame(0, RoleRequest::query()->count());
    }

    /** Der stündliche Lauf schreibt den Verfall ins Protokoll, auch wenn niemand den Antrag öffnet (#678). */
    public function test_verfall_steht_im_protokoll(): void
    {
        $request = $this->service()->request($this->make('1', 'admin'), $this->make('3', 'editor'), 'admin', 'A1');
        $this->travel(31)->days();
        $this->artisan('eduksx:rollenantraege')->assertSuccessful();
        $this->assertSame('expired', $request->fresh()?->status);
        $entry = DB::table('security_events')->where('action', 'roles.request_expired')->sole();
        $this->assertSame(['user_id' => $request->target_user_id, 'role_request_id' => $request->id, 'reason' => 'overdue'], json_decode((string) $entry->details, true));
    }

    public function test_sperre_des_moduls_zum_beispiel_testmodus(): void
    {
        RoleRequests::denyUsing(fn (Authenticatable $actor, ?Authenticatable $target): ?string => $target?->getAuthIdentifier() === sprintf('0193a1b2-0000-7000-8000-%012d', 9) ? 'Testpersonen nur für Testpersonen.' : null);
        $admin = $this->make('1', 'admin');
        $persona = $this->make('9', 'editor');
        $this->assertDenied(fn () => $this->service()->request($admin, $persona, 'admin', 'A1'), 'Testpersonen');
    }

    public function test_datenbank_erlaubt_nur_einen_offenen_antrag_und_keine_selbstbestaetigung(): void
    {
        $row = ['target_user_id' => 't', 'requested_role' => 'admin', 'previous_role' => 'editor', 'mandate_reference' => 'A1',
            'requested_by_id' => 'r', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('role_requests')->insert(['id' => '0193a1b2-0000-7000-8000-00000000d001'] + $row);
        try {
            // eigene Teil-Transaktion: unter PostgreSQL bricht der Fehler sonst die Testtransaktion ab
            DB::transaction(fn () => DB::table('role_requests')->insert(['id' => '0193a1b2-0000-7000-8000-00000000d002'] + $row));
            $this->fail('zweiter offener Antrag');
        } catch (QueryException) {
        }
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('role_requests')->insert(['id' => '0193a1b2-0000-7000-8000-00000000d003', 'target_user_id' => 'x', 'requested_by_id' => 'x'] + $row));
    }

    public function test_datenklassen_fuer_alle_spalten(): void
    {
        foreach (Schema::getColumnListing('role_requests') as $column) {
            $this->assertTrue(DataClasses::has('role_requests', $column), $column);
        }
    }
}

final class RrUser extends User
{
    protected $table = 'rr_users';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['role_changed_at' => 'datetime', 'active' => 'boolean'];
}

final class TestAccounts implements RoleRequestAccounts
{
    public function find(string $id, bool $lock = false): ?Authenticatable
    {
        return RrUser::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id);
    }

    public function role(Authenticatable $account): string
    {
        return (string) $account->role;
    }

    public function isActive(Authenticatable $account): bool
    {
        return (bool) $account->active;
    }

    public function assignRole(Authenticatable $account, string $role): void
    {
        $account->forceFill(['role' => $role, 'role_changed_at' => now()])->save();
    }

    public function roleChangedAt(Authenticatable $account): ?DateTimeInterface
    {
        return $account->role_changed_at;
    }

    public function createdBy(Authenticatable $account): ?string
    {
        return $account->created_by_id;
    }

    public function organizationId(Authenticatable $account): ?string
    {
        return '0193a1b2-0000-7000-8000-0000000000aa';
    }
}
