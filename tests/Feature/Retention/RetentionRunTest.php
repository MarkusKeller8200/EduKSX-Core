<?php

namespace EduKSX\Core\Tests\Feature\Retention;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Access\RestrictedDeletions;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Retention\RetentionCategory;
use EduKSX\Core\Retention\RetentionItem;
use EduKSX\Core\Retention\RetentionRun;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/** Gemeinsamer Löschlauf (#595). Alle Daten erfunden. */
final class RetentionRunTest extends TestCase
{
    use RefreshDatabase;

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'processing-restrictions'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.retention.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-03-01 03:10:00');
        Schema::create('retention_pupils', function (Blueprint $t): void {
            $t->string('id')->primary();
            $t->uuid('organization_id');
            $t->string('name');
            $t->date('due_on');
        });
        RetentionRun::organizationsUsing(fn (): array => [self::A, self::B]);
    }

    protected function tearDown(): void
    {
        RetentionRun::reset();
        CarbonImmutable::setTestNow();
        Schema::dropIfExists('retention_pupils');
        parent::tearDown();
    }

    private function pupil(string $organization, string $dueOn, string $name = 'Lea Muster'): string
    {
        $id = (string) Str::uuid7();
        DB::table('retention_pupils')->insert(['id' => $id, 'organization_id' => $organization, 'name' => $name, 'due_on' => $dueOn]);

        return $id;
    }

    private function restrict(string $organization, string $record): void
    {
        DB::table('processing_restrictions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organization, 'resource' => 'pupils', 'record_id' => $record,
            'case_ref' => 'G-2027-1', 'review_on' => '2027-06-01', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<array<string, mixed>> Einträge im Protokoll mit Angaben */
    private function log(string $action): array
    {
        return array_values(DB::table('security_events')->where('action', $action)->orderBy('id')->get()
            ->map(fn ($row): array => [$row->organization_id, json_decode((string) $row->details, true)])->all());
    }

    public function test_preview_and_run_name_the_same_numbers(): void
    {
        RetentionRun::register(new RetentionPupils);
        $this->pupil(self::A, '2027-02-28');
        $this->pupil(self::A, '2027-03-01');
        $this->pupil(self::B, '2020-01-01');
        $this->pupil(self::B, '2027-03-20');
        $held = $this->pupil(self::A, '2026-01-01', 'Rekurs');
        $restricted = $this->pupil(self::B, '2026-01-01');
        $this->restrict(self::B, $restricted);
        $before = [DB::table('retention_pupils')->get(), DB::table('processing_restrictions')->get()];

        $preview = RetentionRun::preview();

        $this->assertEquals($before, [DB::table('retention_pupils')->get(), DB::table('processing_restrictions')->get()]);
        $this->assertSame(0, DB::table('security_events')->count(), 'Die Vorschau protokolliert nichts.');
        $this->assertSame([['category' => 'pupils', 'label' => 'Austritte', 'deadline' => '5 Jahre nach dem Austritt', 'active' => true, 'count' => 3, 'soon' => 1]], $preview->rows);
        $this->assertSame([3, 2, 0], [$preview->total(), $preview->waiting, $preview->failed]);
        $this->assertSame([1, 1, 1], [RetentionRun::preview(30, self::B)->total(), RetentionRun::preview(30, self::B)->waiting, RetentionRun::preview(30, self::B)->rows[0]['soon']]);

        $run = RetentionRun::run();

        $this->assertSame([$preview->total(), $preview->waiting, $preview->failed], [$run->total(), $run->waiting, $run->failed]);
        $this->assertEqualsCanonicalizing([$held, $restricted], DB::table('retention_pupils')->where('due_on', '<=', '2027-03-01')->pluck('id')->all());
        $this->assertSame(3, DB::table('retention_pupils')->count());
        $this->assertSame(0, RetentionRun::run()->total(), 'ein zweiter Lauf findet nichts mehr');
        $this->assertNull(OrganizationContext::current());
    }

    public function test_evidence_has_only_category_and_count(): void
    {
        RetentionRun::register(new RetentionPupils);
        $ids = [$this->pupil(self::A, '2027-01-01'), $this->pupil(self::A, '2027-01-01'), $this->pupil(self::B, '2027-01-01'), $this->pupil(self::B, '2027-01-01', 'defekt')];

        $this->artisan('eduksx:loeschlauf')->doesntExpectOutputToContain('Lea')->assertFailed();

        $this->assertSame([[self::A, ['category' => 'pupils', 'count' => 2]], [self::B, ['category' => 'pupils', 'count' => 1]]], $this->log('retention.deleted'));
        $this->assertSame([[self::B, ['category' => 'pupils', 'count' => 1, 'errors' => ['RuntimeException']]]], $this->log('retention.failed'));
        $this->assertSame([[null, ['deleted' => 3, 'waiting' => 0, 'failed' => 1]]], $this->log('retention.run'));
        $all = (string) json_encode(DB::table('security_events')->get());
        foreach (['Lea', 'defekt', ...$ids] as $content) {
            $this->assertStringNotContainsString($content, $all);
        }
    }

    public function test_an_error_stops_neither_other_records_nor_categories(): void
    {
        RetentionRun::register(new RetentionBroken);
        RetentionRun::register(new RetentionPupils);
        $bad = $this->pupil(self::A, '2026-01-01', 'defekt');
        $this->pupil(self::A, '2026-02-01');

        $report = RetentionRun::run();

        $this->assertSame([1, 2], [$report->total(), $report->failed]);
        $this->assertSame([$bad], DB::table('retention_pupils')->pluck('id')->all(), 'Der halb gelöschte Datensatz ist wieder ganz.');
        $this->assertSame(0, (int) DB::table('retention_pupils')->where('name', 'halb')->count());
    }

    public function test_grace_after_a_lifted_restriction(): void
    {
        RetentionRun::register(new RetentionPupils);
        $id = $this->pupil(self::A, '2027-02-01');
        DB::table(RestrictedDeletions::TABLE)->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::A, 'resource' => 'pupils', 'record_id' => $id, 'case_refs' => '["G-1"]',
            'lifted_on' => '2027-02-20', 'remaining_days' => 30, 'created_at' => now(), 'updated_at' => now()]);

        $preview = RetentionRun::preview(30);
        $this->assertSame([0, 1, 1], [$preview->total(), $preview->waiting, $preview->rows[0]['soon']]);
        $this->assertNull(DB::table(RestrictedDeletions::TABLE)->value('ends_on'), 'Die Vorschau beginnt keine Nachfrist.');
        $this->assertSame(1, RetentionRun::run()->waiting);
        $this->assertStringStartsWith('2027-03-22', (string) DB::table(RestrictedDeletions::TABLE)->value('ends_on'));
        CarbonImmutable::setTestNow('2027-03-22 03:10:00');
        $this->assertSame([0, 0], [RetentionRun::preview(0)->total(), RetentionRun::run()->total()]);
        CarbonImmutable::setTestNow('2027-03-23 03:10:00');
        $this->assertSame([1, 1], [RetentionRun::preview(0)->total(), RetentionRun::run()->total()]);
        $this->assertSame(0, DB::table(RestrictedDeletions::TABLE)->count(), 'Zur Einschränkung bleibt nichts zurück.');
    }

    public function test_paused_category_only_counts(): void
    {
        config(['eduksx.retention.paused' => ['pupils']]);
        RetentionRun::register(new RetentionPupils);
        $this->pupil(self::A, '2026-01-01');

        $this->artisan('eduksx:loeschlauf')->expectsOutputToContain('angehalten, nicht gelöscht')->assertSuccessful();

        $this->assertSame(1, DB::table('retention_pupils')->count());
        $this->assertSame([], $this->log('retention.deleted'));
        $this->assertSame([[null, ['deleted' => 0, 'waiting' => 0, 'failed' => 0]]], $this->log('retention.run'));
    }

    public function test_category_of_the_whole_installation(): void
    {
        RetentionRun::organizationsUsing(null);
        RetentionRun::register(new RetentionGlobal);
        $this->pupil(self::A, '2026-01-01');

        $this->assertSame([], RetentionRun::preview(30, self::A)->rows, 'gehört keiner Schule');
        $this->assertSame(1, RetentionRun::run()->total());
        $this->assertSame([[null, ['category' => 'global', 'count' => 1]]], $this->log('retention.deleted'));
    }

    public function test_missing_setup_deletes_nothing(): void
    {
        RetentionRun::register(new RetentionPupils);
        $this->pupil(self::A, '2026-01-01');
        RetentionRun::organizationsUsing(null);
        $this->artisan('eduksx:loeschlauf')->expectsOutputToContain('organizationsUsing')->assertFailed();

        RetentionRun::organizationsUsing(fn (): array => [self::A]);
        Schema::drop(RestrictedDeletions::TABLE);
        $this->assertSame([0, 1], [RetentionRun::preview(0)->total(), RetentionRun::preview(0)->failed]);
        $this->assertSame([0, 1], [RetentionRun::run()->total(), RetentionRun::run()->failed]);
        $this->assertSame(1, DB::table('retention_pupils')->count());
    }

    public function test_a_record_before_its_deadline_is_never_deleted(): void
    {
        RetentionRun::register(new RetentionEarly);
        $this->pupil(self::A, '2030-01-01');

        $this->assertSame([0, 1], [RetentionRun::run()->total(), RetentionRun::run()->failed]);
        $this->assertSame(1, DB::table('retention_pupils')->count());
    }

    /** Zwischen Lesen und Löschen vergeht Zeit: Wer wieder eintritt, bleibt. */
    public function test_deadline_is_checked_again_when_deleting(): void
    {
        RetentionRun::register(new RetentionPupils);
        $this->pupil(self::A, '2026-01-01');
        RetentionPupils::$before = fn (RetentionItem $item): int => DB::table('retention_pupils')->where('id', $item->id)->update(['due_on' => '2040-01-01']);
        try {
            $this->assertSame(0, RetentionRun::run()->total());
        } finally {
            RetentionPupils::$before = null;
        }
        $this->assertSame(1, DB::table('retention_pupils')->count());
    }

    public function test_foreign_records_typos_and_a_missing_log_stop_the_deletion(): void
    {
        RetentionRun::register(new RetentionForeign);
        $this->pupil(self::B, '2026-01-01');
        $this->assertSame([1, 2], [RetentionRun::preview(0)->total(), RetentionRun::preview(0)->failed + 1]);

        config(['eduksx.retention.paused' => ['foreigm']]);
        $this->artisan('eduksx:loeschlauf')->expectsOutputToContain('paused')->assertFailed()->run();
        config(['eduksx.retention.paused' => []]);
        $this->assertSame(1, count(DB::table('retention_pupils')->get()));
        Schema::drop('security_events');
        $this->artisan('eduksx:loeschlauf')->expectsOutputToContain('Sicherheitsprotokoll fehlt')->assertFailed()->run();
        $this->assertSame(1, DB::table('retention_pupils')->count());
    }

    public function test_command_schedule_and_key(): void
    {
        $this->assertContains('eduksx-retention', array_map(fn ($event): string => (string) $event->description, app(Schedule::class)->events()));
        RetentionRun::register(new RetentionPupils);
        $this->pupil(self::A, '2027-03-05');
        $this->artisan('eduksx:loeschlauf', ['--vorschau' => true, '--tage' => '7'])->expectsOutputToContain('in 7 Tagen')->assertSuccessful();
        $this->artisan('eduksx:loeschlauf', ['--vorschau' => true, '--tage' => 'x'])->assertFailed();
        $this->assertCount(1, RetentionRun::categories());
        $this->expectException(InvalidArgumentException::class);
        RetentionRun::register(new class extends RetentionPupils
        {
            public function key(): string
            {
                return 'Lea Muster';
            }
        });
    }
}

class RetentionPupils extends RetentionCategory
{
    /** @var (Closure(RetentionItem): void)|null */
    public static ?Closure $before = null;

    public function key(): string
    {
        return 'pupils';
    }

    public function label(): string
    {
        return 'Austritte';
    }

    public function deadline(): string
    {
        return '5 Jahre nach dem Austritt';
    }

    public function resource(): ?string
    {
        return 'pupils';
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        foreach (DB::table('retention_pupils')->where('organization_id', OrganizationContext::current())->where('due_on', '<=', $asOf->toDateString())->orderBy('due_on')->get() as $row) {
            yield new RetentionItem((string) $row->id, substr((string) $row->due_on, 0, 10), (string) $row->organization_id);
        }
    }

    public function stillDue(RetentionItem $item, CarbonImmutable $asOf): bool
    {
        if (self::$before !== null) {
            (self::$before)($item);
        }

        return DB::table('retention_pupils')->where('id', $item->id)->where('due_on', '<=', $asOf->toDateString())->lockForUpdate()->exists();
    }

    public function held(RetentionItem $item): bool
    {
        return DB::table('retention_pupils')->where('id', $item->id)->value('name') === 'Rekurs';
    }

    public function delete(RetentionItem $item): bool
    {
        if (DB::table('retention_pupils')->where('id', $item->id)->where('name', 'defekt')->update(['name' => 'halb']) === 1) {
            throw new RuntimeException('Lea Muster lässt sich nicht löschen');
        }

        return DB::table('retention_pupils')->where('id', $item->id)->delete() === 1;
    }
}

final class RetentionBroken extends RetentionPupils
{
    public function key(): string
    {
        return 'broken';
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        if (OrganizationContext::current() === '0f1e2d3c-0000-4000-8000-00000000000b') {
            return [];
        }

        return DB::table('gibt_es_nicht')->get()->map(fn (): RetentionItem => new RetentionItem('x', '2020-01-01'));
    }
}

final class RetentionEarly extends RetentionPupils
{
    public function due(CarbonImmutable $asOf): iterable
    {
        return DB::table('retention_pupils')->where('organization_id', OrganizationContext::current())->get()
            ->map(fn ($row): RetentionItem => new RetentionItem((string) $row->id, substr((string) $row->due_on, 0, 10), (string) $row->organization_id));
    }
}

final class RetentionForeign extends RetentionPupils
{
    public function key(): string
    {
        return 'foreign';
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        return DB::table('retention_pupils')->get()->map(fn ($row): RetentionItem => new RetentionItem((string) $row->id, substr((string) $row->due_on, 0, 10), (string) $row->organization_id));   // ohne Filter
    }
}

final class RetentionGlobal extends RetentionPupils
{
    public function key(): string
    {
        return 'global';
    }

    public function resource(): ?string
    {
        return null;
    }

    public function perOrganization(): bool
    {
        return false;
    }

    public function due(CarbonImmutable $asOf): iterable
    {
        return DB::table('retention_pupils')->get()->map(fn ($row): RetentionItem => new RetentionItem((string) $row->id, substr((string) $row->due_on, 0, 10), (string) $row->organization_id));
    }
}
