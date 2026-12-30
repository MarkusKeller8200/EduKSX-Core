<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Kontoreferenzen der Rechteverwaltung beim Vergessen eines Kontos (docs/KONZEPT-ROLLEN.md E104, F104; F39, F57;
 * EduKSX-Architektur RO22 a; Core #397). Nur erfundene Referenzen.
 */
final class AccountReferencesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::grant('konto-2', 'org_admin', ['organization' => self::ORG]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, string>  $scopes */
    private static function grant(string $subject, string $role, array $scopes, string $grantor = 'konto-1'): string
    {
        return Assignments::request(new Assignment(actor: 'person', subject: $subject, organizationId: self::ORG, functionRole: $role,
            moduleRoles: [], scopes: $scopes, validFrom: new DateTimeImmutable('2026-08-17T00:00:00Z'), validUntil: null,
            basis: null, substituteFor: null, delegatedFrom: null), $grantor);
    }

    /** @return list<string> Tabelle.Spalte, in denen die Kennung noch steht */
    private static function remaining(string $id): array
    {
        $found = [];
        foreach (AccountReferences::COLUMNS as $table => $columns) {
            foreach (Schema::hasTable($table) ? $columns : [] as $column) {
                if (Schema::hasColumn($table, $column) && DB::table($table)->whereRaw('lower("'.$column.'") = ?', [$id])->exists()) {
                    $found[] = $table.'.'.$column;
                }
            }
        }

        return $found;
    }

    /** E104 (F39, RO22 a): Nach dem Vergessen steht die Kennung in keiner Tabelle der Rechteverwaltung mehr; Laufendes endet. */
    public function test_forgotten_account_leaves_only_a_replacement(): void
    {
        $id = self::grant('konto-17', 'pedagogy.principal', ['site' => 'site-nord']);
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
        $this->assertNotSame([], self::remaining('konto-17'));

        SecurityLog::forget('KONTO-17');

        $this->assertSame([], self::remaining('konto-17'));
        $row = DB::table('access_assignments')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertTrue(AccountReferences::isForgotten((string) $row->subject));
        $this->assertSame(1, preg_match('/^forgotten:[0-9a-f]{32}$/', (string) $row->subject));
        $this->assertSame('revoked', $row->state);
        $this->assertSame('system', $row->ended_by_id);
        $this->assertSame('system', $row->updated_by_id);
        $this->assertSame(1, (int) $row->lock_version);
        $this->assertSame('konto-1', $row->requested_by_id, 'andere Personen bleiben');

        $logged = DB::table('security_events')->where('action', 'access.references_forgotten')->first();
        $this->assertNotNull($logged);
        $this->assertNull($logged->actor_id);
        $this->assertStringNotContainsString('konto-17', (string) $logged->details);
        $this->assertStringNotContainsString('forgotten:', (string) $logged->details);
    }

    /** E104 (F57): Die Prüfregeln «zweite Person ist eine andere» lassen die Ersatzreferenz zu; je Konto eine eigene. */
    public function test_rules_for_the_second_person_still_hold(): void
    {
        $id = self::grant('konto-17', 'pedagogy.principal', ['site' => 'site-nord']);

        SecurityLog::forget('konto-1');
        SecurityLog::forget('konto-17');

        $this->assertSame([], self::remaining('konto-1'));
        $row = DB::table('access_assignments')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertTrue(AccountReferences::isForgotten((string) $row->requested_by_id));
        $this->assertTrue(AccountReferences::isForgotten((string) $row->subject));
        $this->assertNotSame($row->requested_by_id, $row->subject, 'verschiedene Personen bleiben verschieden');
        // der erste Organisations-Admin (konto-1); mehrere Zuweisungen tragen denselben Zeitpunkt, die Reihenfolge ist offen
        $admins = array_filter(DB::table('access_assignments')->where('function_role', 'org_admin')->pluck('subject')->all(), fn ($subject): bool => AccountReferences::isForgotten((string) $subject));
        $this->assertCount(1, $admins);
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** E104: Zwei Läufe für dasselbe Konto ergeben keine gemeinsame Referenz; die Ersatzreferenz ist nirgends abgelegt. */
    public function test_replacement_is_random_and_not_stored(): void
    {
        self::grant('konto-17', 'pedagogy.principal', ['site' => 'site-nord']);
        self::grant('konto-18', 'pedagogy.principal', ['site' => 'site-sued']);
        SecurityLog::forget('konto-17');
        SecurityLog::forget('konto-18');

        $subjects = DB::table('access_assignments')->where('function_role', 'pedagogy.principal')->pluck('subject')->all();
        $this->assertCount(2, array_unique($subjects));
        foreach ($subjects as $subject) {
            $this->assertStringNotContainsString(substr(hash('sha256', 'konto-17'), 0, 32), (string) $subject);
            $this->assertSame(0, DB::table('security_events')->whereRaw('cast(details as text) like ?', ['%'.$subject.'%'])->count());
        }
        $this->assertSame(0, AccountReferences::forget((string) $subjects[0]), 'eine Ersatzreferenz wird nicht nochmals ersetzt');
    }

    /** E102 b: Mit Ident zählt die Kennung zeichengenau. */
    public function test_ident_subject_is_exact(): void
    {
        self::grant('Sub-17', 'pedagogy.principal', ['site' => 'site-nord']);

        $this->assertSame(0, AccountReferences::forget('sub-17', true));
        $this->assertGreaterThan(0, AccountReferences::forget('Sub-17', true));
        $this->assertSame([], self::remaining('sub-17'));
    }

    /** #398 (F104 c): Archivangebote und Mail-Verbindungen erhalten die Ersatzreferenz, die UUID-Spalte der Einstellungen wird leer. */
    public function test_tables_outside_the_administration_of_rights(): void
    {
        foreach (['archive', 'mail-connections', 'settings'] as $folder) {
            $this->artisan('migrate', ['--path' => __DIR__.'/../../../database/migrations/'.$folder, '--realpath' => true])->assertSuccessful();
        }
        $person = '0193a1b2-0000-7000-8000-00000000d017';
        $other = '0193a1b2-0000-7000-8000-00000000d018';
        $now = '2026-12-18 08:00:00';
        DB::table('archive_offers')->insert(['id' => (string) Str::uuid7(), 'kind' => 'test', 'subject_type' => 'test', 'subject_ids' => '[]', 'status' => 'taken_over',
            'package_checksum' => str_repeat('a', 64), 'file_count' => 1, 'offered_at' => $now, 'decided_at' => $now, 'decided_by_id' => $person, 'created_at' => $now,
            'created_by_id' => $other, 'updated_at' => $now, 'updated_by_id' => $person]);
        DB::table('mail_connections')->insert(['id' => (string) Str::uuid7(), 'name' => 'Test', 'provider' => 'log', 'from_address' => 'info@schule.example', 'from_name' => 'Test',
            'created_at' => $now, 'created_by_id' => $person, 'updated_at' => $now, 'updated_by_id' => $other]);
        DB::table('settings')->insert([['key' => 'eins', 'value' => '1', 'updated_by_id' => $person, 'updated_at' => $now], ['key' => 'zwei', 'value' => '1', 'updated_by_id' => $other, 'updated_at' => $now]]);

        SecurityLog::forget($person);

        $offer = DB::table('archive_offers')->first();
        $mail = DB::table('mail_connections')->first();
        $this->assertTrue(AccountReferences::isForgotten($offer->decided_by_id));
        $this->assertSame($offer->decided_by_id, $offer->updated_by_id);
        $this->assertSame($offer->decided_by_id, $mail->created_by_id);
        $this->assertSame([$other, $other], [$offer->created_by_id, $mail->updated_by_id]);
        $this->assertSame([null, $other], DB::table('settings')->orderBy('key')->pluck('updated_by_id')->all());
        SecurityLog::forget('konto-ohne-uuid');   // passt nicht in die Spalte der Einstellungen, kein Fehler
        $this->assertSame(1, DB::table('settings')->whereNotNull('updated_by_id')->count());
    }
}
