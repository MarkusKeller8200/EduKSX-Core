<?php

namespace EduKSX\Core\Tests\Feature\Erasure;

use Carbon\CarbonImmutable;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Erasure\ErasureGuard;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Platform\Health;
use EduKSX\Core\Platform\HealthResult;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Wächter über das Löschregister (#653): zurückgespielte Datenbank erkennen und anhalten, laufende Löschungen nie. */
final class ErasureGuardTest extends TestCase
{
    use RefreshDatabase, WithConsoleEvents;

    private const PERSON = '0193a1b2-0000-7000-8000-0000000e0001';

    private const OTHER = '0193a1b2-0000-7000-8000-0000000e0002';

    private string $dir;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->dir = sys_get_temp_dir().'/eduksx-waechter-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.erasure.key', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $app['config']->set('eduksx.erasure.path', $this->dir);
        $app['config']->set('eduksx.health.checks', ['database']);
        $app['config']->set('eduksx.api_paths', ['api/*']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/erasure');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/personen', fn () => 'Liste')->middleware('web');
        Route::get('/api/personen', fn () => ['data' => []]);
        Route::get('/offen/seite', fn () => 'offen');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-01-10 10:00:00');
        Schema::create('people', fn (Blueprint $table) => $table->uuid('id')->primary());
        DB::table('people')->insert([['id' => self::PERSON], ['id' => self::OTHER]]);
        ErasureRegister::targets('person', ['people.id']);
    }

    protected function tearDown(): void
    {
        ErasureRegister::forget();
        Health::forget();
        CarbonImmutable::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private static function guard(): string
    {
        ErasureGuard::forget();

        return ErasureGuard::status();
    }

    private static function erase(string $id): void
    {
        DB::transaction(function () use ($id): void {
            ErasureRegister::record('person', $id, 'request');
            DB::table('people')->where('id', $id)->delete();
        });
    }

    /** Stand vor der Löschung zurückspielen, ohne den Befehl des Core. */
    private static function restore(?string $position = null): void
    {
        DB::table('people')->insertOrIgnore([['id' => self::PERSON], ['id' => self::OTHER]]);
        DB::table(ErasureGuard::TABLE)->update(['position' => $position]);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ErasureGuard::forget();
    }

    private static function position(): ?string
    {
        $position = DB::table(ErasureGuard::TABLE)->where('id', 1)->value('position');

        return is_string($position) ? $position : null;
    }

    public function test_normal_operation_with_deletions_never_holds(): void
    {
        $this->assertSame(ErasureGuard::OK, self::guard(), 'noch kein Register');
        ErasureRegister::initialize();
        $this->assertSame(ErasureGuard::OK, self::guard(), 'eingerichtet, noch leer');
        foreach ([self::PERSON, self::OTHER] as $id) {
            self::erase($id);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(40));   // andere Monatsdatei
            $this->assertSame(ErasureGuard::OK, self::guard());
        }
        $this->get('/personen')->assertOk();
        $this->get('/health')->assertOk()->assertJsonPath('checks.deletion_register.status', 'ok');
    }

    /** Testliste: ohne den Befehl zurückspielen hält an und meldet es; nach dem Anwenden läuft es, und die Person fehlt. */
    public function test_restored_database_holds_until_applied(): void
    {
        Log::spy();
        self::erase(self::PERSON);
        $before = self::position();
        self::erase(self::OTHER);
        self::restore($before);

        $this->assertSame(ErasureGuard::PENDING, self::guard());
        $this->get('/personen')->assertStatus(503)->assertHeader('Retry-After', '60')->assertHeader('X-Content-Type-Options', 'nosniff')->assertDontSee('Liste');
        $this->get('/api/personen')->assertStatus(503)->assertHeader('Retry-After', '60')->assertJsonPath('code', 'service_unavailable');
        $this->get('/health')->assertStatus(503)->assertJsonPath('status', 'fail')->assertJsonPath('checks.deletion_register.message', ErasureGuard::MESSAGES[ErasureGuard::PENDING]);
        Log::shouldHaveReceived('critical')->once()->with('eduksx.erasure.guard_holds', ['status' => ErasureGuard::PENDING]);
        $this->artisan('eduksx:loeschregister')->expectsOutputToContain('nicht angewendet')->assertFailed();

        $this->artisan('eduksx:loeschregister', ['--anwenden' => true, '--probelauf' => true])->expectsOutputToContain('2 Zeile(n) würden')->assertSuccessful();
        $this->assertSame([2, ErasureGuard::PENDING], [DB::table('people')->count(), self::guard()]);
        $this->artisan('eduksx:loeschregister', ['--anwenden' => true])->assertSuccessful();
        $this->assertSame(ErasureGuard::OK, self::guard());
        $this->assertSame(0, DB::table('people')->count());
        $this->get('/personen')->assertOk();
        $this->get('/health')->assertOk();
        $this->artisan('eduksx:loeschregister')->assertSuccessful();
    }

    public function test_database_without_position_holds_as_soon_as_the_register_has_entries(): void
    {
        self::erase(self::PERSON);
        self::restore();
        $this->assertSame(ErasureGuard::PENDING, self::guard());
        self::erase(self::OTHER);   // eine weitere Löschung verdeckt den Rückstand nicht
        $this->assertNull(self::position());
        $this->assertSame(ErasureGuard::PENDING, self::guard());
        DB::table(ErasureGuard::TABLE)->delete();   // auch ohne Zeile
        $this->assertSame(ErasureGuard::PENDING, self::guard());
        ErasureRegister::apply();
        $this->assertSame(ErasureGuard::OK, self::guard());
    }

    /** Nr. 5: Die Zeile steht vor dem Abschluss der Löschung im Register. */
    public function test_running_deletion_is_no_restore(): void
    {
        self::erase(self::PERSON);
        $before = self::position();
        self::erase(self::OTHER);
        DB::table(ErasureGuard::TABLE)->update(['position' => $before]);   // so sieht es eine andere Anfrage vor dem Abschluss
        foreach ([0 => ErasureGuard::OK, 30 => ErasureGuard::OK, 31 => ErasureGuard::PENDING] as $seconds => $expected) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-10 10:00:00')->addSeconds($seconds));
            $this->assertSame($expected, self::guard(), (string) $seconds);
        }
    }

    public function test_cancelled_deletion_is_no_restore(): void
    {
        self::erase(self::PERSON);
        foreach ([1, 2] as $depth) {
            try {
                DB::transaction(function () use ($depth): void {
                    $step = function (): void {
                        ErasureRegister::record('person', self::OTHER, 'retention');
                        throw new RuntimeException('abgebrochen');
                    };
                    $depth === 1 ? $step() : DB::transaction($step);
                });
            } catch (RuntimeException) {
                // die Löschung gilt nicht
            }
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
            $this->assertSame([ErasureGuard::OK, 1], [self::guard(), DB::table('people')->count()]);
        }
        // mehrere Einträge in einer abgebrochenen Löschung; keiner davon gilt beim nächsten Anwenden
        try {
            DB::transaction(function (): void {
                ErasureRegister::record('person', self::OTHER, 'retention');
                ErasureRegister::record('person', self::OTHER, 'request');
                throw new RuntimeException('abgebrochen');
            });
        } catch (RuntimeException) {
            // die Löschung gilt nicht
        }
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        $this->assertSame([ErasureGuard::OK, 1], [self::guard(), ErasureRegister::verify()['entries']]);
        $this->assertSame(['people.id' => 0], ErasureRegister::preview());
        ErasureRegister::apply();
        $this->assertSame(1, DB::table('people')->count(), 'die Person bleibt');
        // nur ein Teilschritt bricht ab, der Rest gilt
        DB::transaction(function (): void {
            try {
                DB::transaction(function (): void {
                    ErasureRegister::record('person', self::OTHER, 'retention');
                    throw new RuntimeException('abgebrochen');
                });
            } catch (RuntimeException) {
                // weiter mit dem Rest
            }
        });
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        $this->assertSame(ErasureGuard::OK, self::guard());
        self::erase(self::OTHER);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        $this->assertSame(ErasureGuard::OK, self::guard());
    }

    /** @return array<string, array{string}> */
    public static function damages(): array
    {
        return ['Register fehlt' => ['missing'], 'Kopf fehlt' => ['header'], 'letzte Zeile fehlt' => ['shortened'], 'letzte Zeile verändert' => ['changed'], 'anderer Schlüssel' => ['key'], 'kein Schlüssel' => ['nokey']];
    }

    /** Nr. 4: getrennt gemeldet, Anwenden reicht nicht, der Notfallweg hilft. */
    #[DataProvider('damages')]
    public function test_damaged_register_needs_the_emergency_path(string $damage): void
    {
        self::erase(self::PERSON);
        self::erase(self::OTHER);
        $file = (glob($this->dir.'/register-*.jsonl') ?: [])[0];
        $lines = explode("\n", trim((string) file_get_contents($file)));
        match ($damage) {
            'missing' => File::cleanDirectory($this->dir),
            'header' => unlink($this->dir.'/register.json'),
            'shortened' => file_put_contents($file, $lines[0]."\n"),
            'changed' => file_put_contents($file, $lines[0]."\n".str_replace('"b":"', '"b":"AAAA', $lines[1])."\n"),
            'key' => config(['eduksx.erasure.key' => base64_encode(str_repeat('x', SODIUM_CRYPTO_SECRETBOX_KEYBYTES))]),
            default => config(['eduksx.erasure.key' => null]),
        };
        DB::table('people')->insert([['id' => self::PERSON], ['id' => self::OTHER]]);

        $this->assertSame(ErasureGuard::BROKEN, self::guard());
        $this->get('/personen')->assertStatus(503);
        $this->get('/health')->assertStatus(503)->assertJsonPath('checks.deletion_register.message', ErasureGuard::MESSAGES[ErasureGuard::BROKEN]);
        $this->artisan('eduksx:loeschregister', ['--anwenden' => true])->assertFailed();
        $this->assertSame(2, DB::table('people')->count(), 'nicht halb angewendet');
        if ($damage === 'nokey') {
            $this->artisan('eduksx:loeschregister', ['--notfall' => 'GS-2027-1'])->expectsOutputToContain('Schlüssel')->assertFailed();

            return;
        }
        if ($damage === 'header') {
            try {
                ErasureRegister::record('person', self::OTHER, 'request');
                $this->fail('Ein Register ohne Kopf beginnt nicht still neu.');
            } catch (ErasureRegisterUnavailable) {
                $this->assertFileDoesNotExist($this->dir.'/register.json');
            }
        }

        if ($damage === 'key') {
            $this->artisan('eduksx:loeschregister', ['--notfall' => 'GS-2027-1'])->expectsOutputToContain('anderen Schlüssel')->assertFailed();
        }
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDay());
        $this->artisan('eduksx:loeschregister', ['--notfall' => 'GS-2027-1', '--schluessel-verloren' => $damage === 'key'])->expectsOutputToContain('von Hand')->assertSuccessful();
        $this->assertSame(ErasureGuard::OK, self::guard());
        $this->assertSame(in_array($damage, ['shortened', 'changed'], true) ? [self::OTHER] : [self::PERSON, self::OTHER], DB::table('people')->orderBy('id')->pluck('id')->all(), 'angewendet, was sich lesen lässt');
        $row = DB::table(SecurityLog::table())->where('action', 'erasure.recovered')->first();
        $this->assertNotNull($row);
        $this->assertSame('GS-2027-1', $row->reason);
        self::erase(self::OTHER);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        $this->assertSame(ErasureGuard::OK, self::guard(), 'es geht normal weiter');

        // Sicherungen von vor dem Notfall: über den Core gesperrt, auf anderem Weg zurückgespielt nie still in Ordnung
        try {
            ErasureRegister::apply(CarbonImmutable::parse('2027-01-10 12:00:00'));
            $this->fail('Die Sicherung ist älter als der neue Stichtag.');
        } catch (ErasureRegisterUnavailable $e) {
            $this->assertStringContainsString('Stichtag', $e->getMessage());
        }
        foreach ([null, str_repeat('a', 64)] as $position) {
            self::restore($position);
            $this->assertSame(ErasureGuard::BROKEN, self::guard());
            $this->artisan('eduksx:loeschregister', ['--anwenden' => true])->assertFailed();
        }
    }

    public function test_emergency_path_only_when_needed_and_with_reference(): void
    {
        self::erase(self::PERSON);
        try {
            ErasureRegister::recover('GS-2027-1');
            $this->fail('Nicht nötig.');
        } catch (ErasureRegisterUnavailable $e) {
            $this->assertStringContainsString('nicht nötig', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        ErasureRegister::recover('anna@schule.example');
    }

    /** Nr. 3: Ausnahmen je Modul für Seiten, geplante Läufe und Warteschlange. */
    public function test_exceptions_per_module(): void
    {
        config(['eduksx.erasure_guard.tasks' => ['bleibt'], 'eduksx.erasure_guard.paths' => ['health', 'offen/*']]);
        self::erase(self::PERSON);
        self::restore();
        $this->get('/offen/seite')->assertOk();
        $this->get('/personen')->assertStatus(503);

        $ran = [];
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        foreach (['bleibt', 'wartet'] as $name) {
            $schedule->call(function () use (&$ran, $name): void {
                $ran[] = $name;
            })->everyMinute()->name($name);
        }
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertSame(['bleibt'], $ran);
        $this->assertFalse(Event::until(new Looping('database', 'default')), 'die Warteschlange wartet');
        try {
            $this->artisan('queue:work', ['--once' => true])->run();
            $this->fail('Auch ein einzelner Auftrag wartet.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nicht angewendet', $e->getMessage());
        }
        config(['eduksx.erasure_guard.queue' => true]);
        $this->assertNull(Event::until(new Looping('database', 'default')));
        config(['eduksx.erasure_guard.queue' => false]);

        ErasureRegister::apply();
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertSame(['bleibt', 'bleibt', 'wartet'], $ran);
        $this->assertNull(Event::until(new Looping('database', 'default')));
    }

    public function test_switched_off_or_without_table_nothing_changes(): void
    {
        self::erase(self::PERSON);
        self::restore();
        config(['eduksx.erasure_guard.enabled' => false]);
        $this->assertTrue(ErasureGuard::applied());
        $this->get('/personen')->assertOk();
        $this->get('/health')->assertOk()->assertJsonMissingPath('checks.deletion_register');
        $this->assertStringContainsString('Wächter ist aus', (string) json_encode(ErasureRegister::health(), JSON_UNESCAPED_UNICODE));
        config(['eduksx.erasure_guard.enabled' => true]);
        // eine eigene Prüfung des Moduls geht vor (Ident hat ein eigenes Löschregister)
        Health::register('deletion_register', fn (): HealthResult => HealthResult::degraded('eigenes Register'));
        $this->get('/health')->assertOk()->assertJsonPath('checks.deletion_register.message', 'eigenes Register');
    }

    /** Eine Sicherung aus der Zeit vor der Tabelle: anhalten, bis migriert und angewendet ist. */
    public function test_database_from_before_the_table_holds(): void
    {
        self::erase(self::PERSON);
        Schema::drop(ErasureGuard::TABLE);
        (new \ReflectionProperty(KnownTables::class, 'known'))->setValue(null, null);   // neuer Prozess
        $this->assertSame(ErasureGuard::PENDING, self::guard());
        $this->assertFalse(ErasureGuard::applied());
        (require __DIR__.'/../../../database/migrations/erasure/2027_01_01_000600_create_erasure_register_state_table.php')->up();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        $this->assertSame(ErasureGuard::PENDING, self::guard());
        ErasureRegister::apply();
        $this->assertSame(ErasureGuard::OK, self::guard());
    }

    public function test_system_page_names_the_state(): void
    {
        config(['eduksx.system.checks' => ['erasure']]);
        self::erase(self::PERSON);
        $row = fn (): array => array_values(array_filter(array_map(fn ($check): array => [$check->name, $check->status], SystemChecks::run()), fn (array $check): bool => $check[0] === 'Datenbank'))[0];
        $this->assertSame(['Datenbank', 'ok'], $row());
        self::restore();
        $this->assertSame(['Datenbank', 'error'], $row());
    }

    /** Nach dem Zurückspielen über den Core gilt das Register als angewendet, auch wenn währenddessen eine Löschung dazukam. */
    public function test_entry_during_apply_is_applied_too(): void
    {
        self::erase(self::PERSON);
        self::restore();
        $calls = 0;
        ErasureRegister::onApply('person', function () use (&$calls): int {
            if ($calls++ === 0) {
                ErasureRegister::record('person', self::OTHER, 'request');
            }

            return 0;
        });
        ErasureRegister::apply();
        $this->assertSame([2, ErasureGuard::OK, 0], [$calls, self::guard(), DB::table('people')->count()]);
    }

    /** Nr. 5 auf PostgreSQL: Auch eine Löschung, die länger als die Toleranz läuft, gilt nie als Zurückspielen. */
    public function test_long_running_deletion_is_seen_by_its_lock(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('nur PostgreSQL: Zeilensperre zwischen zwei Verbindungen');
        }
        self::erase(self::PERSON);
        self::restore();
        config(['database.connections.zweite' => config('database.connections.pgsql')]);
        $other = DB::connection('zweite');
        try {
            // eigene, festgeschriebene Tabelle: Die Tabelle des Tests sieht die zweite Verbindung nicht
            $other->statement('create schema waechter');
            $other->statement('create table waechter.erasure_register_state (id smallint primary key, position varchar(64), created_at timestamp, updated_at timestamp)');
            $other->table('waechter.erasure_register_state')->insert(['id' => 1]);
            DB::statement('set local search_path = waechter, public');
            $other->beginTransaction();
            $other->table('waechter.erasure_register_state')->where('id', 1)->lockForUpdate()->first();
            $this->assertSame(ErasureGuard::OK, self::guard(), 'die Löschung läuft noch');
            $other->rollBack();
            $this->assertSame(ErasureGuard::PENDING, self::guard());
        } finally {
            DB::rollBack();   // gibt die Tabelle frei
            $other->statement('drop schema if exists waechter cascade');
            $other->disconnect();
            DB::beginTransaction();
        }
    }
}
