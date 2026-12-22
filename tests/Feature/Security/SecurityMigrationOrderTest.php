<?php

namespace EduKSX\Core\Tests\Feature\Security;

use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Migrationen des Sicherheitsprotokolls einzeln und in anderer Reihenfolge übernommen (Core #404). */
final class SecurityMigrationOrderTest extends TestCase
{
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const CREATE = '2026_11_26_000200_create_security_events_table';

    private const TARGET = '2026_12_18_000500_add_target_and_result_to_security_events';

    private const RETENTION = '2026_12_18_000800_add_retention_to_security_events';

    private const REQUESTS = '2026_12_18_000900_create_security_hold_requests_table';

    private const ERASABLE = '2026_12_19_000100_add_erasable_to_security_events';

    private const SALTS = '2026_12_21_000200_add_ref_salts_to_security_events';

    private const COMPLETE = '2026_12_22_000100_complete_security_log_columns';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/processing-restrictions');
    }

    /** Tabellen des Protokolls neu anlegen, nur mit diesen Migrationen in dieser Reihenfolge. */
    private function rebuild(string ...$migrations): void
    {
        foreach (['security_hold_requests', 'security_target_ends', 'security_hold_entries', 'security_holds', 'security_events'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->migrate(...$migrations);
    }

    private function migrate(string ...$migrations): void
    {
        foreach ($migrations as $migration) {
            (require __DIR__.'/../../../database/migrations/security/'.$migration.'.php')->up();
        }
    }

    private function restricted(): string
    {
        return SecurityLog::step('access.processing.restricted', ['type' => ProcessingRestrictions::TARGET, 'id' => self::RECORD], 'ok', self::ORG, [], null, null, ['name' => 'record', 'value' => 'pupils/'.self::RECORD]);
    }

    public function test_leerbare_angabe_vor_der_aufbewahrung(): void
    {
        $this->rebuild(self::CREATE, self::ERASABLE, self::TARGET, self::RETENTION, self::REQUESTS);
        Schema::table('security_hold_entries', fn (Blueprint $t) => $t->dropColumn('clear_erasable'));   // Stand mit den Migrationen bis 0.10.0

        $this->migrate(self::COMPLETE);

        $this->assertTrue(Schema::hasColumn('security_hold_entries', 'clear_erasable'));
        $event = $this->restricted();
        $hold = SecurityHolds::place(self::ORG, 'G-1', 'incident', ['event_ids' => [$event]], now()->addDays(30));
        $this->assertSame(['cleared' => 0, 'deferred' => 1], SecurityLog::clearErasable('access.processing.', self::ORG, ['pupils/'.self::RECORD]));
        $this->assertSame('pupils/'.self::RECORD, DB::table('security_events')->where('event_id', $event)->value('erasable_value'));

        SecurityHolds::release(self::ORG, $hold);

        $row = DB::table('security_events')->where('event_id', $event)->first();
        $this->assertNull($row?->erasable_value);
        $this->assertNull($row->erased_at, 'nur die Angabe ist leer, der Eintrag bleibt');
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** Spalte samt Regel entfernen; SQLite baut dafür nichts neu, die Regel hängt an der Spalte. */
    private function dropTargetSalt(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('alter table "security_events" drop constraint "security_events_target_salt_check"');
        }
        DB::statement('alter table "security_events" drop column "target_salt"');
    }

    /** Die ergänzende Migration lief schon, bevor die fehlenden dazukommen: Diese legen alles selbst an. */
    public function test_abschluss_vor_den_uebrigen(): void
    {
        $this->rebuild(self::CREATE, self::ERASABLE, self::SALTS, self::COMPLETE, self::TARGET, self::RETENTION);

        $this->assertTrue(Schema::hasColumn('security_hold_entries', 'clear_erasable'));
        $this->assertTrue(Schema::hasColumn('security_events', 'target_salt'));
        $this->assertTrue(Schema::hasIndex('security_events', 'security_events_target_index'));

        $this->rebuild(self::CREATE, self::RETENTION, self::COMPLETE, self::TARGET);
        $this->assertTrue(Schema::hasIndex('security_events', 'security_events_target_index'));
        $this->assertDatabaseConforms();
    }

    public function test_salz_vor_dem_ziel(): void
    {
        $this->rebuild(self::CREATE, self::RETENTION, self::SALTS, self::TARGET);
        // Stand mit den Migrationen bis 0.10.0: Salz und Index fehlen
        Schema::table('security_events', fn (Blueprint $t) => $t->dropIndex('security_events_target_index'));
        $this->dropTargetSalt();

        $this->migrate(self::COMPLETE);

        $this->assertTrue(Schema::hasIndex('security_events', 'security_events_target_index'));
        SecurityLog::step('access.assignment.granted', ['type' => 'assignment', 'id' => 'a-1'], 'ok', self::ORG);
        $this->assertNotNull(DB::table('security_events')->value('target_salt'));
        $this->assertTrue(SecurityLog::verify()['valid']);
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('security_events')->update(['target_id' => null]));   // Regel gilt wie bei der ursprünglichen Migration
    }

    public function test_vollstaendiger_und_unvollstaendiger_stand_bleiben_unveraendert(): void
    {
        $columns = fn (): array => [Schema::getColumnListing('security_events'), Schema::getColumnListing('security_hold_entries'), array_column(Schema::getIndexes('security_events'), 'name')];
        $before = $columns();
        $this->migrate(self::COMPLETE, self::COMPLETE);
        $this->assertSame($before, $columns());

        $this->rebuild(self::CREATE);
        $before = Schema::getColumnListing('security_events');
        $this->migrate(self::COMPLETE);
        $this->assertSame($before, Schema::getColumnListing('security_events'));

        Schema::drop('security_events');
        $this->migrate(self::COMPLETE);
        $this->assertFalse(Schema::hasTable('security_events'));
    }

    public function test_leeren_ohne_loeschmarke(): void
    {
        $this->rebuild(self::CREATE, self::TARGET, self::ERASABLE);
        $this->assertFalse(SecurityRetention::installed());

        $this->restricted();
        $this->assertSame(['cleared' => 1, 'deferred' => 0], SecurityLog::clearErasable('access.processing.', self::ORG, ['pupils/'.self::RECORD]));
        $this->restricted();
        $this->assertSame(['cleared' => 1, 'deferred' => 0], SecurityLog::clearErasableEndingWith([self::RECORD]));
        $this->restricted();
        $this->assertFalse(ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD));

        $this->assertSame(0, DB::table('security_events')->whereNotNull('erasable_value')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** Neuer Code, aber die ergänzende Migration ist noch nicht gelaufen: Der Halt geht trotzdem vor. */
    public function test_halt_geht_vor_auch_ohne_die_spalte(): void
    {
        $this->rebuild(self::CREATE, self::ERASABLE, self::TARGET, self::RETENTION);
        Schema::table('security_hold_entries', fn (Blueprint $t) => $t->dropColumn('clear_erasable'));
        $event = $this->restricted();
        $hold = SecurityHolds::place(self::ORG, 'G-1', 'incident', ['event_ids' => [$event]], now()->addDays(30));

        $this->assertSame(['cleared' => 0, 'deferred' => 1], SecurityLog::clearErasable('access.processing.', self::ORG, ['pupils/'.self::RECORD]));
        $this->assertNotNull(DB::table('security_events')->where('event_id', $event)->value('erasable_value'));

        SecurityHolds::release(self::ORG, $hold);
        $this->assertSame(0, DB::table('security_events')->whereNotNull('erasable_value')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }
}
