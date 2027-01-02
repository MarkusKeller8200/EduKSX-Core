<?php

namespace EduKSX\Core\Tests\Feature\Trash;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Data\RecordsDataChanges;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Eloquent\BelongsToOrganization;
use EduKSX\Core\Eloquent\OptimisticLocking;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Retention\RetentionRun;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use EduKSX\Core\Trash\Trash;
use EduKSX\Core\Trash\Trashable;
use EduKSX\Core\Trash\TrashEntry;
use EduKSX\Core\Trash\TrashKind;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Papierkorb mit Frist (#657). Alle Daten erfunden. */
final class TrashTest extends TestCase
{
    use RefreshDatabase;

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    private const PERSON = '0f1e2d3c-0000-4000-8000-0000000000c1';

    private bool $mayRestore = true;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'processing-restrictions', 'history'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-03-01 03:10:00');
        foreach (['trash_notes', 'trash_rooms'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table): void {
                $t->uuid('id')->primary();
                if ($table === 'trash_notes') {
                    $t->uuid('organization_id');
                    $t->unsignedInteger('lock_version')->default(1);
                }
                $t->string('name');
                $t->timestamps();
                $t->timestamp('deleted_at')->nullable()->index();
                $t->uuid('deleted_by_id')->nullable();
            });
        }
        config(['eduksx.retention.enabled' => true, 'eduksx.trash.restore_ability' => 'trash.restore']);
        $this->actingAs(new GenericUser(['id' => self::PERSON]));
        Gate::define('trash.restore', fn (): bool => $this->mayRestore);
        RetentionRun::organizationsUsing(fn (): array => [self::A, self::B]);
        DataChanges::resolveActorUsing(fn (): Actor => new Actor('editor', self::PERSON));
        TrashedNotes::$allowed = true;
        TrashedNotes::$hidden = TrashedNotes::$held = null;
        Trash::register(new TrashedNotes);
        Trash::register(new TrashedRooms);
    }

    protected function tearDown(): void
    {
        Trash::reset();
        RetentionRun::reset();
        TableKinds::reset();
        DataChanges::resolveActorUsing(null);
        CarbonImmutable::setTestNow();
        Schema::dropIfExists('trash_notes');
        Schema::dropIfExists('trash_rooms');
        parent::tearDown();
    }

    private function note(string $name = 'Notiz', string $organization = self::A): TrashNote
    {
        return OrganizationContext::run($organization, fn (): TrashNote => TrashNote::query()->create(['name' => $name])->refresh());
    }

    /** @return list<string> */
    private function titles(?string $kind = null, string $organization = self::A): array
    {
        return OrganizationContext::run($organization, fn (): array => array_map(fn (TrashEntry $e): string => $e->title, Trash::page($kind)['entries']));
    }

    public function test_deleting_keeps_who_and_when_and_leaves_the_content_date(): void
    {
        $note = $this->note();
        $changed = (string) $note->updated_at;
        CarbonImmutable::setTestNow('2027-03-02 08:00:00');
        $note->delete();

        $row = DB::table('trash_notes')->first();
        $this->assertSame([self::PERSON, $changed, 2], [$row->deleted_by_id, $row->updated_at, (int) $row->lock_version]);
        $this->assertStringStartsWith('2027-03-02 08:00:00', $row->deleted_at);
        $this->assertSame([2, self::PERSON, false], [$note->lock_version, $note->deleted_by_id, $note->isDirty()]);
        $this->assertSame(['created', 'deleted'], DB::table('data_changes')->orderBy('id')->pluck('action')->all());

        // nochmals löschen verlängert die Frist nicht
        CarbonImmutable::setTestNow('2027-03-09 08:00:00');
        $this->assertFalse($note->delete());
        $this->assertStringStartsWith('2027-03-02 08:00:00', DB::table('trash_notes')->value('deleted_at'));
        $this->assertSame(2, DB::table('data_changes')->count());
    }

    /** KONZEPT-ADMINSEITEN E4-8 (#681): Ansehen und Wiederherstellen sind getrennt, auch ohne Seite. */
    public function test_restoring_needs_the_own_right_of_the_administration(): void
    {
        $note = $this->note();
        $note->delete();
        $restore = fn (): Model => OrganizationContext::run(self::A, fn (): Model => Trash::restore('notes', $note->id));
        $this->mayRestore = false;
        $this->assertSame(['Notiz'], $this->titles());
        try {
            $restore();
            $this->fail('Ohne das eigene Recht wiederhergestellt.');
        } catch (ModelNotFoundException) {
        }
        config(['eduksx.trash.restore_ability' => null, 'eduksx.system.checks' => ['trash']]);
        $this->mayRestore = true;
        $this->assertStringContainsString('restore_ability', implode(' ', array_map(fn (SystemCheck $c): string => $c->hint, SystemChecks::run())));
        $this->expectException(LogicException::class);
        $restore();
    }

    public function test_restoring_removes_the_person_and_counts_the_version(): void
    {
        $note = $this->note();
        $changed = (string) $note->updated_at;
        $note->delete();
        CarbonImmutable::setTestNow('2027-03-02 08:00:00');
        $restored = OrganizationContext::run(self::A, fn (): Model => Trash::restore('notes', $note->id));

        $row = DB::table('trash_notes')->first();
        $this->assertSame([null, null, $changed, 3], [$row->deleted_at, $row->deleted_by_id, $row->updated_at, (int) $row->lock_version]);
        $this->assertTrue($restored->timestamps);
        $this->assertSame(['created', 'deleted', 'restored'], DB::table('data_changes')->orderBy('id')->pluck('action')->all());
        $this->assertSame([], $this->titles());
    }

    public function test_model_without_version(): void
    {
        $room = TrashRoom::query()->create(['name' => 'Zimmer 1']);
        DataChanges::resolveActorUsing(fn (): Actor => new Actor('service', self::PERSON));
        $room->delete();
        $this->assertNull($room->refresh()->deleted_by_id, 'ein Dienst ist keine Person');
        $this->assertTrue($room->restore());
        $this->assertSame([null, null], [$room->refresh()->deleted_at, $room->deleted_by_id]);
    }

    /** Wer gleichzeitig arbeitet, erhält einen Konflikt statt einer stillen Änderung. */
    public function test_conflicts(): void
    {
        $note = $this->note();
        $other = OrganizationContext::run(self::A, fn (): TrashNote => TrashNote::query()->findOrFail($note->id));
        $other->name = 'geändert';
        $other->save();
        $this->assertStale(fn () => $note->delete());
        $this->assertNull(DB::table('trash_notes')->value('deleted_at'));

        $other->delete();
        $late = OrganizationContext::run(self::A, fn (): TrashNote => TrashNote::withTrashed()->findOrFail($note->id));
        $other->restore();
        $this->assertStale(fn () => $late->restore());

        $room = TrashRoom::query()->create(['name' => 'Zimmer 1']);
        $same = TrashRoom::query()->findOrFail($room->id);
        $room->delete();
        $this->assertStale(fn () => $same->delete());
        DB::table('trash_rooms')->delete();
        $this->assertStale(fn () => $room->restore());
    }

    private function assertStale(\Closure $step): void
    {
        try {
            $step();
            $this->fail('StaleModel erwartet');
        } catch (StaleModel) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_list_over_several_tables_newest_first(): void
    {
        foreach (['Erste' => 1, 'Dritte' => 3] as $name => $day) {
            $note = $this->note($name);
            CarbonImmutable::setTestNow("2027-03-0{$day} 09:00:00");
            $note->delete();
        }
        $this->note('Fremd', self::B)->delete();
        $this->note('Nicht gelöscht');
        $room = TrashRoom::query()->create(['name' => 'Zimmer']);
        CarbonImmutable::setTestNow('2027-03-02 09:00:00');
        $room->delete();

        $this->assertSame(['Dritte', 'Zimmer', 'Erste'], $this->titles());
        $this->assertSame(['Zimmer'], $this->titles('rooms'));
        $this->assertSame([], $this->titles('unbekannt'));
        $this->assertSame(['Fremd', 'Zimmer'], $this->titles(organization: self::B));

        [$first, $second] = OrganizationContext::run(self::A, fn (): array => [Trash::page(perPage: 2), Trash::page(page: 2, perPage: 2)]);
        $this->assertSame([2, true, 1, false], [count($first['entries']), $first['more'], count($second['entries']), $second['more']]);
        $this->assertSame(['kind' => 'notes', 'kind_label' => 'Notizen', 'id' => $first['entries'][0]->id, 'title' => 'Dritte', 'deleted_at' => '2027-03-03T09:00:00Z',
            'deleted_by_id' => self::PERSON, 'purge_at' => '2027-04-02T09:00:00Z', 'restricted' => false], $first['entries'][0]->toArray());
    }

    public function test_without_the_right_nothing_is_visible_or_restorable(): void
    {
        $note = $this->note();
        $note->delete();
        $other = $this->note('Andere');
        $other->delete();
        TrashedNotes::$hidden = $other->id;
        $this->assertSame(['Notiz'], $this->titles());
        $this->assertNotFound('notes', $other->id);

        TrashedNotes::$allowed = false;
        $this->assertSame([], $this->titles());
        $this->assertSame([], $this->titles('notes'));
        $this->assertNotFound('notes', $note->id);

        TrashedNotes::$allowed = true;
        $this->assertNotFound('unbekannt', $note->id);
        $this->assertNotFound('notes', 'keine-uuid');
        $this->assertNotFound('notes', $note->id, self::B);
        $this->assertNotFound('notes', $this->note('Da')->id);
    }

    /** B13 EB3, EB4: sichtbar mit Hinweis, aber nicht wiederherstellbar. */
    public function test_restricted_entry_cannot_be_restored(): void
    {
        $note = $this->note();
        $note->delete();
        $this->note('Frei')->delete();
        DB::table('processing_restrictions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::A, 'resource' => 'notes', 'record_id' => $note->id,
            'case_ref' => 'G-2027-1', 'review_on' => '2027-06-01', 'created_at' => now(), 'updated_at' => now()]);
        $entries = OrganizationContext::run(self::A, fn (): array => Trash::page()['entries']);
        $this->assertEqualsCanonicalizing([['Notiz', true], ['Frei', false]], array_map(fn (TrashEntry $entry): array => [$entry->title, $entry->restricted], $entries));
        try {
            OrganizationContext::run(self::A, fn (): Model => Trash::restore('notes', $note->id));
            $this->fail('Wiederherstellen trotz eingeschränkter Bearbeitung');
        } catch (ProblemException) {
            $this->assertNotNull(DB::table('trash_notes')->where('id', $note->id)->value('deleted_at'));
            $this->assertSame(1, DB::table('security_events')->where('action', 'access.processing.write_refused')->count());
        }
    }

    public function test_table_with_organization_needs_the_trait_even_if_not_declared(): void
    {
        Schema::table('trash_rooms', fn (Blueprint $t) => $t->uuid('organization_id')->nullable());
        $room = TrashRoom::query()->create(['name' => 'Zimmer']);
        $room->delete();
        foreach ([fn () => Trash::page('rooms'), fn () => Trash::restore('rooms', $room->id)] as $call) {
            try {
                $call();
                $this->fail('ohne Trennung der Organisationen');
            } catch (LogicException $e) {
                $this->assertStringContainsString('BelongsToOrganization', $e->getMessage());
            }
        }
    }

    private function assertNotFound(string $kind, string $id, string $organization = self::A): void
    {
        try {
            OrganizationContext::run($organization, fn (): Model => Trash::restore($kind, $id));
            $this->fail('404 erwartet');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_retention_run_deletes_after_the_deadline_only(): void
    {
        $old = $this->note('Alt');
        $old->delete();
        $held = $this->note('Gesperrt');
        $held->delete();
        $restricted = $this->note('Eingeschränkt', self::B);
        $restricted->delete();
        $room = TrashRoom::query()->create(['name' => 'Zimmer']);
        $room->delete();
        DB::table('processing_restrictions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::B, 'resource' => 'notes', 'record_id' => $restricted->id,
            'case_ref' => 'G-2027-1', 'review_on' => '2027-06-01', 'created_at' => now(), 'updated_at' => now()]);
        CarbonImmutable::setTestNow('2027-03-02 03:10:00');
        $this->note('Neu')->delete();
        TrashedNotes::$held = $held->id;

        CarbonImmutable::setTestNow('2027-03-31 03:09:59');
        $this->assertSame(0, RetentionRun::run()->total());
        $preview = RetentionRun::preview(2)->toArray();
        $this->assertSame(['category' => 'trash_notes', 'label' => 'Papierkorb: Notizen', 'deadline' => '30 Tage nach dem Löschen', 'active' => true, 'count' => 0, 'soon' => 2], $preview['rows'][0]);

        CarbonImmutable::setTestNow('2027-03-31 03:10:00');
        $report = RetentionRun::run();
        $this->assertSame([2, 2, 0], [$report->total(), $report->waiting, $report->failed]);
        $this->assertEqualsCanonicalizing(['Gesperrt', 'Eingeschränkt', 'Neu'], DB::table('trash_notes')->pluck('name')->all());
        $this->assertSame(0, DB::table('trash_rooms')->count());
        $this->assertStringNotContainsString('Alt', (string) DB::table('security_events')->pluck('details')->implode(' '));
    }

    public function test_purge_that_keeps_the_entry_is_a_failure(): void
    {
        $this->note()->delete();
        TrashedNotes::$allowed = true;
        Trash::register(new class extends TrashedNotes
        {
            public function purge(Model $entry): void {}
        });
        CarbonImmutable::setTestNow('2027-05-01 03:10:00');
        $report = RetentionRun::run();
        $this->assertSame([0, 1], [$report->total(), $report->failed]);
    }

    public function test_deadline_is_set_in_one_place(): void
    {
        foreach ([[7, 7], ['14', 14], ['', 30], ['abc', 30], [0, 30], [-5, 30], ['1.5', 30], [null, 30]] as [$value, $days]) {
            config(['eduksx.trash.days' => $value]);
            $this->assertSame($days, Trash::days());
        }
        config(['eduksx.trash.days' => 1]);
        $this->assertSame('1 Tag nach dem Löschen', RetentionRun::categories()[0]->deadline());
    }

    public function test_system_check(): void
    {
        config(['eduksx.system.checks' => ['trash']]);
        $check = fn (): array => [SystemChecks::run()[0]->status, SystemChecks::run()[0]->hint];
        $this->assertSame([SystemCheck::OK, 'Endgültig gelöscht nach 30 Tagen.'], $check());
        config(['eduksx.retention.paused' => ['trash_notes']]);
        $this->assertStringContainsString('1 Arten sind im Löschlauf angehalten', $check()[1]);
        config(['eduksx.retention.enabled' => false]);
        $this->assertStringContainsString('wird nichts gelöscht', $check()[1]);
        config(['eduksx.trash.days' => 'x']);
        $this->assertSame(SystemCheck::WARNING, $check()[0]);
        Trash::reset();
        $this->assertSame([], SystemChecks::run());
    }

    public function test_registration_is_checked(): void
    {
        foreach ([['Falsch', TrashNote::class], ['plain', TrashPlain::class]] as [$key, $model]) {
            try {
                Trash::register(new TrashedCustom($key, $model));
                $this->fail('Anmeldung sollte scheitern');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // Tabelle einer Organisation ohne den Trait: nie alle Schulen zeigen
        TableKinds::define(['trash_rooms' => 'organization']);
        $this->expectException(LogicException::class);
        Trash::page('rooms');
    }
}

/**
 * @property string $id
 * @property string $name
 * @property int $lock_version
 */
final class TrashNote extends Model
{
    use BelongsToOrganization, HasUuids, OptimisticLocking, RecordsDataChanges, Trashable;

    protected $table = 'trash_notes';

    protected $guarded = [];
}

/** @property string $id */
final class TrashRoom extends Model
{
    use HasUuids, Trashable;

    protected $table = 'trash_rooms';

    protected $guarded = [];
}

final class TrashPlain extends Model {}

class TrashedNotes extends TrashKind
{
    public static bool $allowed = true;

    public static ?string $hidden = null;

    public static ?string $held = null;

    public function key(): string
    {
        return 'notes';
    }

    public function label(): string
    {
        return 'Notizen';
    }

    public function model(): string
    {
        return TrashNote::class;
    }

    public function title(Model $entry): string
    {
        return (string) $entry->getAttribute('name');
    }

    public function allowed(): bool
    {
        return self::$allowed;
    }

    public function allowedFor(Model $entry): bool
    {
        return $entry->getKey() !== self::$hidden;
    }

    public function held(Model $entry): bool
    {
        return $entry->getKey() === self::$held;
    }

    public function resource(): ?string
    {
        return 'notes';
    }
}

final class TrashedRooms extends TrashedNotes
{
    public function key(): string
    {
        return 'rooms';
    }

    public function label(): string
    {
        return 'Zimmer';
    }

    public function model(): string
    {
        return TrashRoom::class;
    }

    public function resource(): ?string
    {
        return null;
    }
}

final class TrashedCustom extends TrashKind
{
    /** @param  class-string<Model>  $model */
    public function __construct(private readonly string $key, private readonly string $model) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Test';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function title(Model $entry): string
    {
        return '';
    }

    public function allowed(): bool
    {
        return true;
    }

    public function resource(): ?string
    {
        return null;
    }
}
