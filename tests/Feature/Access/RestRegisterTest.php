<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Federation\IdentityLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Ruheregister und Sperre bis zum Pflichtlauf (Architektur MX6; F108 k, #442). Nur erfundene Konten. */
final class RestRegisterTest extends BesideIdentTestCase
{
    private const TABLES = ['access_assignments', 'access_platform_assignments', 'access_rest_register', 'access_ident_transitions', 'identity_links'];

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->root = sys_get_temp_dir().'/eduksx-ruhe-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.rest_register', ['key' => ErasureRegister::generateKey(), 'previous_keys' => [], 'path' => $this->root.'/ruhe']);
        $app['config']->set('eduksx.erasure.key', ErasureRegister::generateKey());
        $app['config']->set('eduksx.erasure.path', $this->root.'/loesch');
    }

    protected function setUp(): void
    {
        parent::setUp();
        RestRegister::initialize();
    }

    protected function tearDown(): void
    {
        if (app()->maintenanceMode()->active()) {
            app()->maintenanceMode()->deactivate();
        }
        $root = $this->root;
        parent::tearDown();
        File::deleteDirectory($root);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = array_map(fn (object $row): array => (array) $row, DB::table($table)->get()->all());
        }

        return $rows;
    }

    /** Datenbank ohne den Befehl des Core zurückspielen. */
    private function putBack(array $rows): void
    {
        foreach ($rows as $table => $content) {
            DB::table($table)->delete();
            DB::table($table)->insert($content);
        }
        $this->aged();
    }

    /** Die letzte Zeile liegt länger zurück als die Toleranz für laufende Transaktionen. */
    private function aged(): void
    {
        foreach (glob($this->root.'/ruhe/register-*.jsonl') ?: [] as $file) {
            touch($file, time() - 60);
        }
    }

    public function test_restored_database_wakes_nothing(): void
    {
        $linked = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $other = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        $led = self::insert(self::LED, self::ADMIN, 'org_admin');
        $emergency = EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $backup = self::snapshot();

        $at = CarbonImmutable::now();
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentTransitions::lead(self::LED, null, 1);
        CarbonImmutable::setTestNow($at->addDays(20));
        self::synced(self::LED);
        $this->assertFalse(RestRegister::paused());
        $this->putBack($backup);

        // sofort: nur das Notfallkonto wirkt, niemand vergibt oder entsperrt
        $this->assertTrue(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::ADMIN));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        self::refused(fn () => Assignments::installFirstAdmin(self::LED, self::ADMIN2));

        RestRegister::restored();
        $this->assertFalse(RestRegister::behind());
        $row = DB::table('access_assignments')->where('id', $linked)->first();
        $this->assertSame('register', $row->dormant_reason);
        $this->assertSame($at->format('Y-m-d H:i:s'), substr((string) $row->dormant_at, 0, 19));   // die Frist läuft weiter
        $this->assertNotNull(DB::table('access_assignments')->where('id', $led)->value('dormant_at'));
        $this->assertSame($at->getTimestamp(), IdentTransitions::ledSince(self::LED)?->getTimestamp());
        $this->assertTrue(RestRegister::paused());   // bis zum Pflichtlauf

        $this->assertTrue(RestRegister::release());
        $this->assertFalse(RestRegister::paused());
        $this->assertArrayHasKey($other, Assignments::effective(self::ORG, self::ADMIN));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        $this->assertSame($emergency, PlatformAssignments::effective(self::EMERGENCY)[0]['id']);
        $this->assertSame(1, self::logged('access.rest_register.applied'));
    }

    public function test_unlinked_account_is_not_linked_again(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        $backup = self::snapshot();
        IdentityLinks::unlink(self::identity());
        $new = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
        $this->assertTrue(IdentityLinks::isLinked(self::ADMIN));
        $this->assertNull(Assignments::state($new));
    }

    public function test_removed_emergency_role_stays_removed(): void
    {
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $backup = self::snapshot();
        EmergencyRole::remove(self::EMERGENCY, 'GS-2026-18');
        $this->putBack($backup);
        DB::table('access_state_entries')->delete();   // Umzug: der Sperrstand kommt auch aus der Sicherung
        RestRegister::restored();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
    }

    /** Rücknahme der Transaktion: Ein überzähliger Eintrag lässt höchstens ruhen, ein lockernder entsteht gar nicht. */
    public function test_rollback_never_loosens(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        IdentityLinks::link(self::identity(), self::PERSON);
        $entries = RestRegister::status()['entries'];
        try {
            DB::transaction(function (): void {
                IdentityLinks::unlink(self::identity());
                throw new \RuntimeException('Abbruch');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($entries, RestRegister::status()['entries']);
        $this->aged();
        $this->assertFalse(RestRegister::behind());
    }

    /** Fällt das Register aus, wirkt nur das Notfallkonto, und nichts Schützendes geschieht ohne Eintrag. */
    public function test_unavailable_register(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity('sub-2'), self::STAFF);
        File::move($this->root.'/ruhe/register.json', $this->root.'/weg.json');
        File::delete(glob($this->root.'/ruhe/register-*.jsonl') ?: []);
        $this->assertTrue(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        try {
            IdentityLinks::link(self::identity(), self::PERSON);
            $this->fail('Ohne Register keine Verknüpfung.');
        } catch (ErasureRegisterUnavailable) {
        }
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
        $this->assertFileDoesNotExist($this->root.'/ruhe/register.json');
        $this->artisan('eduksx:ruheregister')->assertFailed();
    }

    /** Kennt die Datenbank das Register nicht, hilft nur der ausdrückliche Auftrag. */
    public function test_everything_rests_only_by_order(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity(), self::ADMIN);
        DB::table('access_rest_register')->delete();
        $this->assertTrue(RestRegister::paused());
        $this->artisan('eduksx:ruheregister', ['--anwenden' => true])->assertFailed();
        $this->assertNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
        $this->artisan('eduksx:ruheregister', ['--alles-ruhen' => true])->assertFailed();   // ohne Auftrag
        $this->artisan('eduksx:ruheregister', ['--alles-ruhen' => true, '--auftrag' => 'GS-2026-20'])->assertSuccessful();
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        $this->aged();
        $this->assertFalse(RestRegister::behind());
        $this->artisan('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-21'])->assertSuccessful();
        $this->artisan('eduksx:ruheregister')->assertSuccessful();
        $this->assertFalse(RestRegister::paused());
    }

    /** Der Lauf jede Minute erkennt eine ohne den Befehl zurückgespielte Datenbank. */
    public function test_minutely_run_applies_the_register(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $backup = self::snapshot();
        DormantAssignments::restAccount(self::PERSON);
        $this->putBack($backup);
        $this->artisan('eduksx:zugriffsstand');
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertTrue(RestRegister::status()['pending']);
    }

    /** Ganzer Weg mit dem Zurückspielen des Core: prüfen, anwenden, sperren. */
    public function test_core_restore_applies_the_register(): void
    {
        $keys = BackupCipher::generateKeypair();
        config(['eduksx.backups.path' => $this->root.'/core', 'eduksx.backups.work_path' => $this->root.'/arbeit', 'eduksx.backups.public_key' => $keys['public_key'],
            'eduksx.backups.features.restore_command' => true]);
        ErasureRegister::initialize();
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $manifest = BackupWriter::create('manual', new Actor('user', self::ADMIN));
        IdentityLinks::link(self::identity(), self::PERSON);
        BackupRestore::run($manifest['id'], $keys['keypair'], false, Actor::console());
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertTrue(RestRegister::paused());

        File::append((glob($this->root.'/ruhe/register-*.jsonl') ?: [''])[0], "kaputt\n");
        $this->expectException(BackupRefused::class);
        BackupRestore::run($manifest['id'], $keys['keypair'], true, Actor::console());
    }

    /** Eine Zeile nennt nur Art, ID und Zeitpunkt, verschlüsselt. */
    public function test_register_content_is_sealed(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $raw = (string) file_get_contents((glob($this->root.'/ruhe/register-*.jsonl') ?: [''])[0]);
        $this->assertStringNotContainsString(self::PERSON, $raw);
        $this->assertStringNotContainsString('sub-1', $raw);
        $this->assertSame(1, substr_count($raw, "\n"));
    }
}
