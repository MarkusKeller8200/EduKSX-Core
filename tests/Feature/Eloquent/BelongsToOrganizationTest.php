<?php

namespace EduKSX\Core\Tests\Feature\Eloquent;

use EduKSX\Core\Database\OrganizationJob;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Eloquent\BelongsToOrganization;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Testing\AssertsOrganizationScope;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;

/** Trennung der Organisationen im Modell und in Aufträgen (#592). Alle Daten erfunden. */
final class BelongsToOrganizationTest extends TestCase
{
    use AssertsOrganizationScope;

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('scope_notes', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('title');
        });
        Schema::create('scope_jobs', function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        config(['queue.connections.scope' => ['driver' => 'database', 'table' => 'scope_jobs', 'queue' => 'default', 'retry_after' => 90], 'queue.failed.driver' => 'null']);
        foreach ([[self::A, 'A1'], [self::A, 'A2'], [self::B, 'B1']] as [$organization, $title]) {
            OrganizationContext::run($organization, fn () => ScopeNote::query()->create(['title' => $title]));
        }
        ScopeJob::$seen = [];
        ScopeJob::$failures = 0;
        $this->root = sys_get_temp_dir().'/scope-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/app', 0777, true);
    }

    protected function tearDown(): void
    {
        OrganizationContext::set(null);
        array_map('unlink', glob($this->root.'/app/*.php') ?: []);
        rmdir($this->root.'/app');
        rmdir($this->root);
        Schema::dropIfExists('scope_notes');
        Schema::dropIfExists('scope_jobs');
        parent::tearDown();
    }

    /** @return list<string> */
    private function titles(): array
    {
        return array_values(ScopeNote::query()->orderBy('title')->pluck('title')->all());
    }

    /** Keine Änderung über die Abfrage verschiebt eine Zeile, und ein geladenes Modell bleibt bei seiner Schule. */
    public function test_rows_never_change_the_school(): void
    {
        $foreign = OrganizationContext::run(self::B, fn () => ScopeNote::query()->firstOrFail());
        $refused = function (callable $change): void {
            try {
                OrganizationContext::run(self::A, fn () => $change());
                $this->fail('nicht abgewiesen');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Organisation', $e->getMessage());
            }
        };
        $refused(fn () => ScopeNote::query()->update(['organization_id' => self::B]));
        $refused(fn () => ScopeNote::query()->update(['scope_notes.organization_id' => self::B]));
        $refused(fn () => ScopeNote::query()->increment('title', 1, ['organization_id' => self::B]));
        $refused(fn () => ScopeNote::query()->decrement('title', 1, ['organization_id' => self::B]));
        $refused(fn () => ScopeNote::query()->upsert([['id' => (string) Str::uuid7(), 'organization_id' => self::B, 'title' => 'x']], ['id']));
        $refused(fn () => $foreign->update(['title' => 'geändert']));
        $refused(fn () => $foreign->delete());
        $refused(fn () => ScopeNote::query());
        $refused(fn () => ScopeNote::query()->cursor());
        OrganizationContext::run(self::A, fn () => ScopeNote::query()->upsert([['id' => (string) Str::uuid7(), 'organization_id' => self::A, 'title' => 'A3']], ['id'], ['title']));
        $this->assertSame(['A1', 'A2', 'A3'], OrganizationContext::run(self::A, fn () => $this->titles()));
        $this->assertSame(['B1'], OrganizationContext::run(self::B, fn () => $this->titles()));
    }

    public function test_a_school_sees_only_its_own_rows(): void
    {
        $foreign = DB::table('scope_notes')->where('title', 'B1')->value('id');
        OrganizationContext::set(self::A);

        $this->assertSame(['A1', 'A2'], $this->titles());
        $this->assertNull(ScopeNote::query()->find($foreign));
        $this->assertSame(0, ScopeNote::query()->whereKey($foreign)->update(['title' => 'fremd']));
        $this->assertSame(0, ScopeNote::query()->whereKey($foreign)->delete());
        $this->assertSame(2, ScopeNote::query()->where('title', 'A1')->orWhere('title', 'like', '%')->count(), 'auch mit «oder»');
        $this->assertSame(['B1'], OrganizationContext::run(self::B, fn (): array => $this->titles()));
        $this->assertSame(self::A, OrganizationContext::current());
    }

    public function test_without_an_organization_nothing_works(): void
    {
        foreach ([fn () => ScopeNote::query()->count(), fn () => ScopeNote::query()->create(['title' => 'ohne']), fn () => ScopeNote::query()->delete()] as $access) {
            try {
                $access();
                $this->fail('Zugriff ohne Organisation.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('keine laufende Organisation', $e->getMessage());
            }
        }
        $this->assertSame(3, DB::table('scope_notes')->count());
        foreach ([fn () => OrganizationContext::run('', fn () => null), fn () => ScopeNote::query()->inOrganization('')->count()] as $access) {
            try {
                $access();
                $this->fail('leere Organisation');
            } catch (InvalidArgumentException) {
                // erwartet
            }
        }
    }

    public function test_rows_never_change_or_miss_their_organization(): void
    {
        OrganizationContext::set(self::A);
        $note = ScopeNote::query()->create(['title' => 'A3', 'organization_id' => strtoupper(self::A)]);
        $this->assertSame(4, DB::table('scope_notes')->count());
        foreach ([fn () => ScopeNote::query()->create(['title' => 'x', 'organization_id' => self::B]), fn () => ScopeNote::query()->inOrganization(self::B)->create(['title' => 'x', 'organization_id' => self::B]),
            fn () => $note->forceFill(['organization_id' => self::B])->save()] as $write) {
            try {
                $write();
                $this->fail('Zeile einer anderen Organisation.');
            } catch (LogicException $e) {
                $this->assertStringNotContainsString(self::B, $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('scope_notes')->where('organization_id', self::B)->count());

        OrganizationContext::set(null);   // ein Systemlauf gibt die Organisation an
        ScopeNote::query()->create(['title' => 'B2', 'organization_id' => self::B]);
        $this->assertSame(2, DB::table('scope_notes')->where('organization_id', self::B)->count());
    }

    public function test_exactly_two_named_ways(): void
    {
        $this->assertSame(1, ScopeNote::query()->inOrganization(self::B)->count(), 'auch ohne laufende Organisation');
        $this->assertSame(3, ScopeNote::query()->acrossOrganizations()->count());
        OrganizationContext::set(self::A);
        $this->assertSame(['B1'], ScopeNote::query()->inOrganization(self::B)->pluck('title')->all());
        $this->assertSame(3, ScopeNote::query()->acrossOrganizations()->count());
        $this->assertSame(['A1', 'A2'], $this->titles());
    }

    public function test_database_context_and_scope_mean_the_same_organization(): void
    {
        OrganizationContext::set(self::A);
        $this->assertSame(['B1'], RowSecurity::run(self::B, fn (): array => RowSecurity::run(self::B, fn (): array => $this->titles())));
        $this->assertSame(self::A, OrganizationContext::current());
        try {
            RowSecurity::run(self::B, fn () => throw new RuntimeException('Fehler'));
        } catch (RuntimeException) {
            $this->assertSame(self::A, OrganizationContext::current());
        }
    }

    /** Auch nach einem Fehler mit Wiederholung schreibt der Auftrag nur in die Daten seiner Schule. */
    public function test_a_job_keeps_its_school_through_a_retry(): void
    {
        ScopeJob::$failures = 1;
        OrganizationContext::run(self::A, fn () => dispatch(new ScopeJob('Auftrag A'))->onConnection('scope'));
        OrganizationContext::run(self::B, fn () => dispatch(new ScopeJob('Auftrag B'))->onConnection('scope'));
        $this->assertNull(OrganizationContext::current());

        for ($i = 0; $i < 4; $i++) {
            $this->artisan('queue:work', ['connection' => 'scope', '--once' => true, '--tries' => 3, '--sleep' => 0]);
            $this->assertNull(OrganizationContext::current(), 'Die Organisation gilt nach dem Auftrag weiter.');
        }

        $this->assertSame(0, DB::table('scope_jobs')->count());
        $this->assertEqualsCanonicalizing([['Auftrag A', self::A, 1], ['Auftrag A', self::A, 2], ['Auftrag B', self::B, 1]], ScopeJob::$seen);
        $this->assertSame([self::A], DB::table('scope_notes')->where('title', 'Auftrag A')->pluck('organization_id')->all());
        $this->assertSame([self::B], DB::table('scope_notes')->where('title', 'Auftrag B')->pluck('organization_id')->all());
    }

    public function test_a_job_without_a_school_does_not_inherit_one(): void
    {
        dispatch(new ScopeJob('ohne'))->onConnection('scope');
        OrganizationContext::set(self::A);
        $this->artisan('queue:work', ['connection' => 'scope', '--once' => true, '--tries' => 1]);

        $this->assertSame([['ohne', null, 1]], ScopeJob::$seen);
        $this->assertSame(0, DB::table('scope_notes')->where('title', 'ohne')->count());
        $this->assertSame(self::A, OrganizationContext::current());
    }

    public function test_sync_jobs_give_the_school_back(): void
    {
        OrganizationContext::set(self::A);
        dispatch(new ScopeJob('wechselt', switchTo: self::B))->onConnection('sync');
        $this->assertSame(self::A, OrganizationContext::current());

        ScopeJob::$failures = 1;
        try {
            dispatch(new ScopeJob('scheitert', switchTo: self::B))->onConnection('sync');
            $this->fail('kein Fehler');
        } catch (RuntimeException) {
            $this->assertSame(self::A, OrganizationContext::current());
        }

        dispatch(new ScopeJob('aussen', inner: new ScopeJob('innen', switchTo: self::B)))->onConnection('sync');
        $this->assertSame([self::A], DB::table('scope_notes')->where('title', 'aussen')->pluck('organization_id')->all());
    }

    public function test_models_in_a_job_come_from_its_school_only(): void
    {
        $own = ScopeNote::query()->inOrganization(self::A)->where('title', 'A1')->firstOrFail();
        $foreign = ScopeNote::query()->inOrganization(self::B)->firstOrFail();
        OrganizationContext::run(self::A, function () use ($own, $foreign): void {
            dispatch(new ScopeModelJob($own))->onConnection('scope');
            dispatch(new ScopeModelJob($foreign))->onConnection('scope');
        });
        $this->artisan('queue:work', ['connection' => 'scope', '--once' => true]);
        $this->artisan('queue:work', ['connection' => 'scope', '--once' => true, '--tries' => 1]);

        $this->assertSame(1, DB::table('scope_notes')->where('title', 'bearbeitet')->count());
        $this->assertSame('B1', DB::table('scope_notes')->where('organization_id', self::B)->value('title'));
    }

    public function test_database_middleware_uses_the_school_of_the_job(): void
    {
        $seen = null;
        OrganizationContext::run(self::A, function () use (&$seen): void {
            (new OrganizationJob)->handle(new \stdClass, function () use (&$seen): void {
                $seen = RowSecurity::current();
            });
        });
        $this->assertSame(self::A, $seen);
        $this->expectException(InvalidArgumentException::class);
        (new OrganizationJob)->handle(new \stdClass, fn () => null);
    }

    public function test_module_check_finds_every_way_around(): void
    {
        $model = '<?php namespace EduKSX\Core\Tests\Feature\Eloquent; final class ScopeNote {}';
        $this->code(['Note' => $model]);
        $this->assertOrganizationScope(root: $this->root);

        foreach (['ScopeNote::withoutGlobalScope("organization")->get();', 'ScopeNote::query() -> withoutGlobalScopes()->get();', '$q->withoutGlobalScopes([\'organization\'])->get();',
            '(new ScopeNote)->newQueryWithoutScopes();', '$m?->newModelQuery();'] as $line) {
            $this->code(['Note' => $model, 'Run' => '<?php '.$line]);
            $this->assertScopeFails('von Hand');
        }
        $this->code(['Note' => $model, 'Run' => "<?php // ->acrossOrganizations(\n\$q->withoutGlobalScope(SoftDeletingScope::class);"]);
        $this->assertOrganizationScope(root: $this->root);

        $this->code(['Note' => $model, 'Run' => '<?php ScopeNote::query()->acrossOrganizations ()->delete();']);
        $this->assertScopeFails('ohne Begründung');
        $this->assertOrganizationScope(across: ['app/Run.php' => 'Löschen nach Frist'], root: $this->root);
        $this->assertScopeFails('Grund fehlt', ['app/Run.php' => ' ']);
        $this->assertScopeFails('entfernen', ['app/Run.php' => 'Frist', 'app/Alt.php' => 'weg']);

        $this->code(['Open' => '<?php namespace EduKSX\Core\Tests\Feature\Eloquent; class OpenNote {}']);
        $this->assertScopeFails('ohne BelongsToOrganization');
        $this->assertOrganizationScope(without: [OpenNote::class => 'gilt für alle'], root: $this->root);
        $this->code(['Nichts' => '<?php echo 1;']);
        $this->assertScopeFails('Stimmt der Ordner');
    }

    /** @param  array<string, string>  $files */
    private function code(array $files): void
    {
        array_map('unlink', glob($this->root.'/app/*.php') ?: []);
        foreach ($files as $name => $code) {
            file_put_contents($this->root.'/app/'.$name.'.php', $code);
        }
    }

    /** @param  array<string, string>  $across */
    private function assertScopeFails(string $message, array $across = []): void
    {
        try {
            $this->assertOrganizationScope(across: $across, root: $this->root);
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail('Prüfung bleibt grün: '.$message);
    }
}

/** @property string $title */
final class ScopeNote extends Model
{
    use BelongsToOrganization;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'scope_notes';

    protected $keyType = 'string';

    protected $fillable = ['title', 'organization_id'];

    protected static function booted(): void
    {
        self::creating(fn (ScopeNote $note) => $note->setAttribute('id', (string) Str::uuid()));
    }
}

class OpenNote extends Model
{
    protected $table = 'scope_notes';
}

final class ScopeJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    /** @var list<array{string, string|null, int}> */
    public static array $seen = [];

    public static int $failures = 0;

    public function __construct(public string $title, public ?string $switchTo = null, public ?ScopeJob $inner = null) {}

    public function handle(): void
    {
        self::$seen[] = [$this->title, OrganizationContext::current(), $this->attempts()];
        if ($this->switchTo !== null) {
            OrganizationContext::set($this->switchTo);
        }
        if (self::$failures > 0) {
            self::$failures--;
            throw new RuntimeException('Versuch scheitert');
        }
        if ($this->inner !== null) {
            dispatch($this->inner)->onConnection('sync');
        }
        ScopeNote::query()->create(['title' => $this->title]);
    }
}

final class ScopeModelJob implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public ScopeNote $note) {}

    public function handle(): void
    {
        $this->note->update(['title' => 'bearbeitet']);
    }
}
