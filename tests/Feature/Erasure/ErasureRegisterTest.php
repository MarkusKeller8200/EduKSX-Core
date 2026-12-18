<?php

namespace EduKSX\Core\Tests\Feature\Erasure;

use Carbon\CarbonImmutable;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Löschregister ausserhalb der Datenbank (DB-Standard B3, KONZEPT-DATENSICHERUNG SI15, SI16; #276). */
final class ErasureRegisterTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '0193a1b2-0000-7000-8000-0000000e0001';

    private const OTHER = '0193a1b2-0000-7000-8000-0000000e0002';

    private const SUB = 'ident-sub-4711';

    private static string $key;

    private string $dir;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$key ??= base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $this->dir = sys_get_temp_dir().'/eduksx-loeschregister-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.erasure.key', self::$key);
        $app['config']->set('eduksx.erasure.path', $this->dir);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('people', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
        });
        Schema::create('enrolments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('person_id');
        });
    }

    protected function tearDown(): void
    {
        ErasureRegister::forget();
        CarbonImmutable::setTestNow();
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function test_entry_is_encrypted_chained_and_without_personal_data(): void
    {
        $entry = ErasureRegister::record('person', self::PERSON, 'request');

        $this->assertNotNull($entry);
        $this->assertSame('person', $entry->kind);
        $files = glob($this->dir.'/register-*.jsonl') ?: [];
        $this->assertCount(1, $files);
        $content = (string) file_get_contents($files[0]);
        $this->assertStringNotContainsString(self::PERSON, $content, 'die ID steht nur verschlüsselt im Register');
        $this->assertStringNotContainsString('person', $content);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        $this->assertSame(0700, fileperms($this->dir) & 0777);

        ErasureRegister::record('person', self::OTHER, 'retention');
        $entries = iterator_to_array(ErasureRegister::read(), false);
        $this->assertSame([self::PERSON, self::OTHER], array_map(fn ($e) => $e->id, $entries));
        $this->assertSame(['request', 'retention'], array_map(fn ($e) => $e->reason, $entries));
        $this->assertSame(2, ErasureRegister::verify()['entries']);
        $this->assertSame(['person' => 2], ErasureRegister::verify()['kinds']);
    }

    public function test_chain_continues_across_month_files(): void
    {
        CarbonImmutable::setTestNow('2026-11-30 12:00:00');
        ErasureRegister::record('person', self::PERSON, 'retention');
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        ErasureRegister::record('person', self::OTHER, 'retention');

        $this->assertCount(2, glob($this->dir.'/register-*.jsonl') ?: []);
        $this->assertSame(2, ErasureRegister::verify()['entries']);

        // eine ganze Monatsdatei zu entfernen bricht die Kette
        unlink($this->dir.'/register-2026-11.jsonl');
        $this->expectException(ErasureRegisterUnavailable::class);
        ErasureRegister::verify();
    }

    public function test_changed_or_removed_lines_are_detected(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');
        ErasureRegister::record('person', self::OTHER, 'retention');
        $file = (glob($this->dir.'/register-*.jsonl') ?: [])[0];
        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        file_put_contents($file, $lines[1]."\n");

        $this->expectException(ErasureRegisterUnavailable::class);
        $this->expectExceptionMessage('Kette');
        ErasureRegister::verify();
    }

    public function test_backdated_entry_goes_into_the_current_file_and_keeps_the_chain(): void
    {
        CarbonImmutable::setTestNow('2026-12-18 09:00:00');
        ErasureRegister::record('person', self::PERSON, 'retention');
        ErasureRegister::record('person', self::OTHER, 'retention', CarbonImmutable::parse('2026-10-01 00:00:00'));

        $this->assertSame([$this->dir.'/register-2026-12.jsonl'], glob($this->dir.'/register-*.jsonl'));
        $entries = iterator_to_array(ErasureRegister::read(), false);
        $this->assertSame('2026-10-01T00:00:00Z', $entries[1]->toArray()['at']);
    }

    public function test_incomplete_last_line_stops_writing(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');
        $file = (glob($this->dir.'/register-*.jsonl') ?: [])[0];
        file_put_contents($file, '{"v":1,"k":"ab', FILE_APPEND);

        $this->expectException(ErasureRegisterUnavailable::class);
        $this->expectExceptionMessage('unvollständig');
        ErasureRegister::record('person', self::OTHER, 'retention');
    }

    public function test_health_shows_setup_and_separate_storage(): void
    {
        $rows = fn (): array => array_column(ErasureRegister::health(), 'status', 'name');

        $this->assertSame('error', $rows()['Eingerichtet'], 'Kopf fehlt');
        ErasureRegister::initialize();
        $this->assertSame('ok', $rows()['Eingerichtet']);
        $this->assertSame('ok', $rows()['Getrennte Ablage'], 'Testordner liegt ausserhalb von storage/');

        config(['eduksx.erasure.path' => null]);
        $this->assertSame('warning', $rows()['Getrennte Ablage']);
        config(['eduksx.erasure.key' => null]);
        $this->assertSame([['name' => 'Eingerichtet', 'status' => 'warning', 'hint' => 'EDUKSX_ERASURE_KEY fehlt: Löschungen werden nicht registriert, Wiederherstellen aus Sicherungen ist gesperrt.']], ErasureRegister::health());
    }

    public function test_failed_apply_is_logged(): void
    {
        ErasureRegister::targets('person', ['people.id']);
        DB::table('people')->insert(['id' => self::PERSON, 'display_name' => 'Testperson A']);
        ErasureRegister::record('person', self::PERSON, 'retention');
        ErasureRegister::onApply('person', fn (array $ids): int => throw new \RuntimeException('Suchindex nicht erreichbar'));

        try {
            ErasureRegister::apply();
            $this->fail('der Fehler des Rückrufs ging verloren');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('failed', DB::table(SecurityLog::table())->where('action', 'erasure.applied')->value('result'));
    }

    public function test_wrong_key_cannot_read(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');
        config(['eduksx.erasure.key' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))]);

        $this->expectException(ErasureRegisterUnavailable::class);
        ErasureRegister::verify();
    }

    public function test_previous_key_still_reads_after_rotation(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');
        config(['eduksx.erasure.previous_keys' => [self::$key], 'eduksx.erasure.key' => ErasureRegister::generateKey()]);
        ErasureRegister::record('person', self::OTHER, 'retention');

        $this->assertSame(2, ErasureRegister::verify()['entries']);
    }

    public function test_without_key_nothing_is_written_and_nothing_is_applied(): void
    {
        config(['eduksx.erasure.key' => null]);

        $this->assertFalse(ErasureRegister::enabled());
        $this->assertNull(ErasureRegister::record('person', self::PERSON, 'retention'));
        $this->assertDirectoryDoesNotExist($this->dir);
        $this->expectException(ErasureRegisterUnavailable::class);
        ErasureRegister::apply();
    }

    public function test_unreachable_register_blocks_apply(): void
    {
        // eingerichtet, aber der Ordner ist weg (Volumen nicht eingebunden): B3 Regel 3
        $this->expectException(ErasureRegisterUnavailable::class);
        $this->expectExceptionMessage('nicht erreichbar');
        ErasureRegister::apply();
    }

    public function test_backup_older_than_register_is_refused(): void
    {
        CarbonImmutable::setTestNow('2026-12-18 10:00:00');
        ErasureRegister::initialize();

        $this->expectException(ErasureRegisterUnavailable::class);
        $this->expectExceptionMessage('N3');
        ErasureRegister::apply(CarbonImmutable::parse('2026-12-17 23:00:00'));
    }

    public function test_invalid_input_is_refused(): void
    {
        foreach ([['Person', self::PERSON, 'retention'], ['person', 'anna@schule.example', 'retention'], ['person', 'Anna Muster', 'retention'], ['person', self::PERSON, 'weil']] as [$kind, $id, $reason]) {
            try {
                ErasureRegister::record($kind, $id, $reason);
                $this->fail("{$kind}/{$reason} wurde angenommen");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ErasureRegister::targets('person', ['people']);
    }

    /** B3 Regel 4: Eine ältere Sicherung zurückspielen – danach sind registrierte Personen in Tabellen, Historie und Index weg. */
    public function test_restored_backup_does_not_revive_deleted_people(): void
    {
        CarbonImmutable::setTestNow('2026-12-18 08:00:00');
        ErasureRegister::initialize();
        ErasureRegister::targets('person', ['people.id', 'enrolments.person_id', 'data_changes.subject_id[subject_type=person]']);
        $index = [self::PERSON => true, self::OTHER => true];
        ErasureRegister::onApply('person', function (array $ids) use (&$index): int {
            $removed = count(array_intersect_key($index, array_flip($ids)));
            $index = array_diff_key($index, array_flip($ids));

            return $removed;
        });
        DB::table('people')->insert([['id' => self::PERSON, 'display_name' => 'Testperson A'], ['id' => self::OTHER, 'display_name' => 'Testperson B']]);
        DB::table('enrolments')->insert(['id' => '0193a1b2-0000-7000-8000-0000000f0001', 'person_id' => self::PERSON]);
        DB::table('data_changes')->insert(['event_id' => '0193a1b2-0000-7000-8000-0000000f0002', 'subject_type' => 'person', 'subject_id' => self::PERSON, 'action' => 'created', 'actor_type' => 'system', 'source' => 'web', 'transaction_id' => '0193a1b2-0000-7000-8000-0000000f0003', 'schema_version' => '1', 'occurred_at' => now()]);
        $backup = ['people' => DB::table('people')->get()->map(fn ($r) => (array) $r)->all(), 'enrolments' => DB::table('enrolments')->get()->map(fn ($r) => (array) $r)->all(), 'data_changes' => DB::table('data_changes')->get()->map(fn ($r) => (array) $r)->all()];
        $backupAt = CarbonImmutable::now();

        // endgültige Löschung nach der Sicherung
        CarbonImmutable::setTestNow('2026-12-18 09:00:00');
        DB::table('enrolments')->where('person_id', self::PERSON)->delete();
        DB::table('data_changes')->where('subject_id', self::PERSON)->delete();
        DB::table('people')->where('id', self::PERSON)->delete();
        ErasureRegister::record('person', self::PERSON, 'request');

        // Sicherung zurückspielen: die Person ist wieder da
        foreach ($backup as $table => $rows) {
            DB::table($table)->delete();
            DB::table($table)->insert($rows);
        }
        $this->assertSame(1, DB::table('people')->where('id', self::PERSON)->count());

        $counts = ErasureRegister::apply($backupAt);

        $this->assertSame(0, DB::table('people')->where('id', self::PERSON)->count());
        $this->assertSame(0, DB::table('enrolments')->where('person_id', self::PERSON)->count());
        $this->assertSame(0, DB::table('data_changes')->where('subject_id', self::PERSON)->count());
        $this->assertSame(1, $counts['data_changes.subject_id[subject_type=person]']);
        $this->assertSame(1, DB::table('people')->where('id', self::OTHER)->count(), 'nicht registrierte Personen bleiben');
        $this->assertSame([self::OTHER => true], $index);
        $this->assertSame(1, $counts['people.id']);
        $this->assertSame(1, $counts['person:extern']);
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'erasure.applied')->count());
    }

    public function test_missing_target_tables_are_skipped(): void
    {
        ErasureRegister::targets('person', ['gibt_es_nicht.id', 'people.gibt_es_nicht']);
        ErasureRegister::record('person', self::PERSON, 'retention');

        $this->assertSame(['gibt_es_nicht.id' => 0, 'people.gibt_es_nicht' => 0], ErasureRegister::apply());
    }

    public function test_ident_deletion_is_registered_and_applied_to_assignments(): void
    {
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e3', 'ident.user.deleted', 'https://ident.example', '2026-12-18T09:00:00Z', null, ['user_id' => '0193a1b2-0000-7000-8000-00000000b001', 'subject' => self::SUB]);
        Event::dispatch($event->eventName(), $event);

        $entries = iterator_to_array(ErasureRegister::read(), false);
        $this->assertCount(1, $entries);
        $this->assertSame(['account', self::SUB, 'source'], [$entries[0]->kind, $entries[0]->id, $entries[0]->reason]);
        $this->assertContains('access_assignments.subject', array_keys(ErasureRegister::apply()));
    }

    public function test_command_checks_and_never_prints_ids(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');

        $this->artisan('eduksx:loeschregister', ['--pruefen' => true])
            ->expectsOutputToContain('In Ordnung: 1 Eintrag')
            ->doesntExpectOutputToContain(self::PERSON)
            ->assertSuccessful();
        $this->artisan('eduksx:loeschregister', ['--anwenden' => true])->assertSuccessful();
        $this->artisan('eduksx:loeschregister', ['--schluessel' => true])->expectsOutputToContain('EDUKSX_ERASURE_KEY=')->assertSuccessful();

        config(['eduksx.erasure.key' => null]);
        $this->artisan('eduksx:loeschregister', ['--pruefen' => true])->assertFailed();
    }

    public function test_unreadable_lines_and_header_are_refused(): void
    {
        ErasureRegister::record('person', self::PERSON, 'retention');
        $file = (glob($this->dir.'/register-*.jsonl') ?: [])[0];
        $line = (file($file, FILE_IGNORE_NEW_LINES) ?: [])[0];

        $row = json_decode($line, true);
        $row['b'] = base64_encode(random_bytes(64));
        file_put_contents($file, json_encode($row)."\n");
        $this->assertRefused('entschlüsseln');

        file_put_contents($file, "{\"v\":2}\n");
        $this->assertRefused('unlesbare Zeile');

        $row['k'] = 'ffffffffffffffff';
        file_put_contents($file, json_encode($row)."\n");
        $this->assertRefused('Schlüssel einer Zeile fehlt');

        file_put_contents($this->dir.'/register.json', '{"format":"eduksx-erasure-register/1","since":"kein Datum"}');
        $this->assertRefused('Kopf ungültig');

        file_put_contents($this->dir.'/register.json', '[]');
        $this->assertRefused('Kopf ungültig');
    }

    public function test_initialize_keeps_header_and_needs_key(): void
    {
        $first = ErasureRegister::initialize();
        $second = ErasureRegister::initialize();
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['since'], $second['since']);

        config(['eduksx.erasure.key' => null]);
        $this->expectException(ErasureRegisterUnavailable::class);
        ErasureRegister::initialize();
    }

    public function test_callback_can_be_removed_and_bad_targets_are_refused(): void
    {
        $calls = 0;
        ErasureRegister::onApply('person', function (array $ids) use (&$calls): int {
            $calls++;

            return count($ids);
        });
        ErasureRegister::onApply('person', null);
        ErasureRegister::record('person', self::PERSON, 'retention');
        ErasureRegister::apply();
        $this->assertSame(0, $calls);

        $this->expectException(InvalidArgumentException::class);
        ErasureRegister::targets('person', ['keine-tabelle']);
    }

    private function assertRefused(string $message): void
    {
        try {
            ErasureRegister::verify();
            $this->fail('Löschregister hätte abgelehnt werden müssen: '.$message);
        } catch (ErasureRegisterUnavailable $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
