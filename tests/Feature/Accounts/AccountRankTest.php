<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Accounts\AccountRank;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Rang eines Kontos (KONZEPT-ANMELDUNG ZF8, #554). Nur erfundene Daten. */
final class AccountRankTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000aa';

    private const OTHER = '0193a1b2-0000-7000-8000-0000000000bb';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000000a';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'federation', 'role-requests'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'demo');
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => true, 'ident_url' => null]);
        $app['config']->set('eduksx.access', ['schema' => 2, 'abilities' => [
            'terms.read' => ['protection' => 'normal', 'scope_action' => 'read'],
            'terms.publish' => ['protection' => 'privileged', 'scope_action' => 'write'],
            'care.read' => ['protection' => 'normal', 'sensitive' => true],
            'ahv.read' => ['protection' => 'normal', 'elevated' => true],
            'accounts.lock' => ['protection' => 'privileged'],
        ], 'roles' => ['reader' => ['terms.read'], 'publisher' => ['terms.publish'], 'care' => ['care.read'], 'helpdesk' => ['accounts.lock']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.principal' => ['publisher'], 'pedagogy.special_needs_teacher' => ['care'], 'ict.support' => ['helpdesk']]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2026-12-30T08:00:00Z'));
        $this->travelTo($now);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $values */
    private function assign(string $role, array $values = []): void
    {
        DB::table('access_assignments')->insert([...['id' => (string) Str::uuid7(), 'organization_id' => self::ORG, 'actor' => 'person', 'subject' => self::PERSON, 'function_role' => $role, 'scopes' => '{}',
            'valid_from' => '2026-08-01 00:00:00', 'state' => 'active', 'requested_by_id' => 'x', 'created_at' => now(), 'updated_at' => now()], ...$values]);
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function rights(): iterable
    {
        yield 'keine' => [[], 1];
        yield 'normal' => [['terms.read'], 1];
        yield 'privilegiert' => [['terms.read', 'terms.publish'], 2];
        yield 'besonders schützenswert' => [['care.read'], 2];
        yield 'erhöht geschützt' => [['ahv.read'], 2];
        yield 'unbekannt' => [['gibt.es.nicht'], 2];
        yield 'Kontrollrecht' => [['access.audit.read'], 2];
        yield 'Kontoverwaltung' => [['accounts.lock'], 3];
        yield 'Rechteverwaltung' => [['access.assignments.create'], 3];
        yield 'genehmigen' => [['access.approvals.approve'], 3];
    }

    /** @param  list<string>  $rights */
    #[DataProvider('rights')]
    public function test_rang_aus_rechten(array $rights, int $rank): void
    {
        $this->assertSame($rank, AccountRank::ofRights($rights));
        $this->assertSame($rank, AccountRank::of(self::PERSON, $rights));
    }

    /** @return iterable<string, array{string, int}> */
    public static function roles(): iterable
    {
        yield 'Lehrperson' => ['pedagogy.teacher', 1];
        yield 'Schulleitung' => ['pedagogy.principal', 2];
        yield 'Kontrolle' => ['governance.auditor', 2];
        yield 'Support mit Kontoverwaltung' => ['ict.support', 3];
        yield 'Organisations-Admin' => ['org_admin', 3];
        yield 'genehmigende Stelle' => ['board.president', 3];
        yield 'Servicekonten' => ['ict.system_admin', 3];
    }

    #[DataProvider('roles')]
    public function test_rang_aus_zuweisungen(string $role, int $rank): void
    {
        $this->assign($role);
        $this->assertSame($rank, AccountRank::of(strtoupper(self::PERSON)));
    }

    /** Höchster Rang der letzten 7 Tage, über alle Organisationen; ruhend, gesperrt, beantragt und künftig zählt. */
    public function test_zeitraum_und_zustand(): void
    {
        $this->assertSame([], AccountRank::organizations(self::PERSON));
        $this->assign('org_admin', ['state' => 'revoked', 'ended_at' => '2026-12-22 08:00:00', 'ended_by_id' => 'x']);
        $this->assign('org_admin', ['valid_until' => '2026-12-22 08:00:00']);
        $this->assign('org_admin', ['state' => 'rejected', 'decided_by_id' => 'y', 'decided_at' => now()]);
        $this->assertSame([1, []], [AccountRank::of(self::PERSON), AccountRank::organizations(self::PERSON)]);
        foreach ([['state' => 'revoked', 'ended_at' => '2026-12-24 08:00:00', 'ended_by_id' => 'x'], ['valid_until' => '2026-12-24 08:00:00'], ['state' => 'requested'], ['state' => 'suspended'],
            ['valid_from' => '2027-08-01 00:00:00'], ['dormant_at' => '2026-12-01 00:00:00', 'dormant_reason' => 'mode'], ['organization_id' => self::OTHER]] as $values) {
            DB::table('access_assignments')->delete();
            $this->assign('org_admin', $values);
            $this->assertSame(3, AccountRank::of(self::PERSON), (string) json_encode($values));
            $this->assertSame([$values['organization_id'] ?? self::ORG], AccountRank::organizations(self::PERSON));
        }
        DB::table('access_assignments')->delete();
        $this->assign('pedagogy.teacher', ['sensitive' => true, 'state' => 'requested']);
        $this->assertSame(2, AccountRank::of(self::PERSON));
        DB::table('access_assignments')->delete();
        $this->assign('org.pedagogy.leitung_nord');   // archiviert: was sie geerbt hat, ist nicht mehr bekannt
        $this->assertSame(2, AccountRank::of(self::PERSON));
    }

    public function test_plattform_und_notfallzugriff(): void
    {
        $this->assertSame(4, AccountRank::of(''));
        $row = ['id' => (string) Str::uuid7(), 'actor' => 'person', 'subject' => self::PERSON, 'role' => 'platform_reader', 'valid_from' => '2026-01-01 00:00:00', 'valid_until' => '2026-12-22 00:00:00',
            'state' => 'requested', 'requested_by_id' => 'x', 'created_at' => now(), 'updated_at' => now()];
        DB::table('access_platform_assignments')->insert($row);
        $this->assertSame(1, AccountRank::of(self::PERSON));
        DB::table('access_platform_assignments')->update(['valid_until' => '2026-12-26 00:00:00']);
        $this->assertSame(4, AccountRank::of(self::PERSON));
        DB::table('access_platform_assignments')->delete();
        DB::table('access_emergency_grants')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::ORG, 'subject' => self::PERSON, 'abilities' => '[]', 'cause' => 'outage', 'reference' => 'V-1',
            'started_at' => '2026-12-30 07:30:00', 'ends_at' => '2026-12-30 08:30:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(4, AccountRank::of(self::PERSON));
    }

    /** Rollen, die das Modul über Anträge vergibt: offene Anträge und die bisherige Rolle eben entschiedener. */
    public function test_rollenantraege(): void
    {
        $insert = fn (array $values) => DB::table('role_requests')->insert([...['id' => (string) Str::uuid7(), 'target_user_id' => self::PERSON, 'requested_role' => 'reader', 'previous_role' => 'reader', 'mandate_reference' => 'V-1',
            'requested_by_id' => 'x', 'status' => 'pending', 'expires_at' => '2027-01-10 00:00:00', 'created_at' => now(), 'updated_at' => now()], ...$values]);
        $insert(['requested_role' => 'helpdesk']);
        $this->assertSame(3, AccountRank::of(self::PERSON));
        DB::table('role_requests')->delete();
        $insert(['previous_role' => 'publisher', 'status' => 'approved', 'decided_by_id' => 'y', 'decided_at' => '2026-12-25 00:00:00']);
        $this->assertSame(2, AccountRank::of(self::PERSON));
        DB::table('role_requests')->update(['decided_at' => '2026-12-20 00:00:00']);
        $this->assertSame(1, AccountRank::of(self::PERSON));
    }

    /** #616: Die Tabelle heisst wie eingestellt; eine eigene Tabelle des Moduls unter dem üblichen Namen stört nicht. */
    public function test_rollenantraege_und_eigene_tabelle_des_moduls(): void
    {
        Schema::rename('role_requests', 'core_role_requests');
        Schema::create('role_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('role');
            $t->string('status');
        });
        DB::table('role_requests')->insert(['id' => (string) Str::uuid7(), 'user_id' => self::PERSON, 'role' => 'helpdesk', 'status' => 'pending']);
        $this->assertSame(1, AccountRank::of(self::PERSON), 'Anträge des Moduls kennt der Core nicht');

        config(['eduksx.role_requests.table' => 'core_role_requests']);
        DB::table('core_role_requests')->insert(['id' => (string) Str::uuid7(), 'target_user_id' => self::PERSON, 'requested_role' => 'helpdesk', 'previous_role' => 'reader', 'mandate_reference' => 'V-1',
            'requested_by_id' => 'x', 'status' => 'pending', 'expires_at' => '2027-01-10 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(3, AccountRank::of(self::PERSON));
    }

    /** Registry führt das Konto als UUID mit Fremdschlüssel (#696); PostgreSQL kennt lower(uuid) nicht. */
    public function test_rollenantraege_mit_uuid_spalte(): void
    {
        $this->toUuid('role_requests', ['target_user_id']);
        DB::table('role_requests')->insert(['id' => (string) Str::uuid7(), 'target_user_id' => self::PERSON, 'requested_role' => 'helpdesk', 'previous_role' => 'reader', 'mandate_reference' => 'V-1',
            'requested_by_id' => 'x', 'status' => 'pending', 'expires_at' => '2027-01-10 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(3, AccountRank::of(strtoupper(self::PERSON)));
        $this->assertSame(1, AccountRank::of('konto-17'), 'eine Kennung ohne UUID bricht nicht ab');
    }

    /** @param  list<string>  $columns  Spalten, die ein Modul als UUID angelegt hat; SQLite kennt den Typ nicht */
    private function toUuid(string $table, array $columns): void
    {
        foreach (DB::connection()->getDriverName() === 'pgsql' ? $columns : [] as $column) {
            DB::statement("alter table {$table} alter column {$column} type uuid using {$column}::uuid");
        }
    }

    /** ZF8: Rechte aus Ident stehen nur im Token; darum gilt für verknüpfte Konten Rang 3, auch 7 Tage nach dem Lösen. */
    public function test_konto_aus_ident(): void
    {
        config(['eduksx.federation.ident_provider' => 'ident', 'eduksx.federation.providers' => ['ident' => ['kind' => 'generic', 'issuer' => 'https://ident.example', 'client_id' => 'demo']],
            'eduksx.access_state.ident_url' => 'https://ident.example']);
        $this->assertSame(1, AccountRank::of(self::PERSON));
        config(['eduksx.federation.providers.ident.issuer' => 'kein Aussteller']);
        $this->assertSame(3, AccountRank::of(self::PERSON), 'wer verknüpft ist, lässt sich nicht feststellen');
        config(['eduksx.federation.providers.ident.issuer' => 'https://ident.example']);
        DB::table(Federation::TABLE)->insert(['id' => (string) Str::uuid7(), 'issuer' => 'https://ident.example', 'subject' => 'sub-1', 'account_id' => self::PERSON, 'linked_at' => now()]);
        $this->assertSame(3, AccountRank::of(self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);   // nicht mehr angeschlossen
        $this->assertSame(1, AccountRank::of(self::PERSON));
        DB::table('access_states')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::ORG, 'source' => 'ident', 'synced_at' => '2026-12-28 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(3, AccountRank::of(self::PERSON));
        DB::table(Federation::TABLE)->delete();
        DB::table('identity_link_blocks')->insert(['id' => (string) Str::uuid7(), 'account_id' => self::PERSON, 'issuer' => 'https://ident.example', 'blocked_at' => '2026-12-29 00:00:00']);
        $this->assertSame(3, AccountRank::of(self::PERSON));
        config(['eduksx.federation.providers' => [], 'eduksx.federation.ident_provider' => null]);   // Anbieter ganz entfernt
        $this->assertSame(3, AccountRank::of(self::PERSON));
        DB::table('identity_link_blocks')->delete();
        $this->assertSame(1, AccountRank::of(self::PERSON));
        DB::table(Federation::TABLE)->insert(['id' => (string) Str::uuid7(), 'issuer' => 'https://ident.example', 'subject' => 'sub-1', 'account_id' => self::PERSON, 'linked_at' => now()]);
        $this->assertSame(3, AccountRank::of(self::PERSON));
        $this->travel(8)->days();
        $this->assertSame(1, AccountRank::of(self::PERSON));
    }
}
