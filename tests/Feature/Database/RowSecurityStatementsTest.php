<?php

namespace EduKSX\Core\Tests\Feature\Database;

use Closure;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Anweisungen und Befunde der Trennung ohne PostgreSQL (#566): Eine nachgestellte Verbindung hält fest, was der Core sendet, und
 * antwortet mit vorgegebenen Zeilen aus dem Katalog. Ob PostgreSQL damit wirklich trennt, prüft {@see RowSecurityTest}.
 */
final class RowSecurityStatementsTest extends TestCase
{
    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    /** So gibt PostgreSQL 18 den Ausdruck der Richtlinie zurück. */
    private const RULE = "(organization_id = (NULLIF(current_setting('app.organization_id'::text, true), ''::text))::uuid)";

    /** @var list<string> gesendete Anweisungen, Werte in eckigen Klammern */
    public array $sent = [];

    /** @var array<string, list<array<string, mixed>>> Teil der Abfrage → Zeilen */
    public array $rows = [];

    private string $before;

    protected function setUp(): void
    {
        parent::setUp();
        $record = function (string $query, array $bindings): array {
            $this->sent[] = trim($query.($bindings === [] ? '' : ' ['.implode(', ', $bindings).']'));
            foreach ($this->rows as $part => $rows) {
                if (str_contains($query, $part)) {
                    return array_map(fn (array $row): object => (object) $row, $rows);
                }
            }

            return [];
        };
        DB::extend('nachgestellt', fn (array $config, string $name) => new class($config + ['name' => $name], $record) extends PostgresConnection
        {
            /**
             * @param  array<string, mixed>  $config
             * @param  Closure(string, array<mixed>): list<object>  $record
             */
            public function __construct(array $config, private Closure $record)
            {
                parent::__construct(new PDO('sqlite::memory:'), '', '', $config);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                return ($this->record)($query, $bindings);
            }

            public function statement($query, $bindings = [])
            {
                ($this->record)($query, $bindings);

                return true;
            }
        });
        $this->before = DB::getDefaultConnection();
        config(['database.connections.nachgestellt' => ['driver' => 'pgsql', 'search_path' => 'public']]);
        DB::setDefaultConnection('nachgestellt');
        TableKinds::define(['notes' => TableKind::Organization]);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->before);
        TableKinds::reset();
        RowSecurity::reset();
        parent::tearDown();
    }

    public function test_protect_and_unprotect(): void
    {
        $column = ['name' => 'organization_id', 'type_name' => 'uuid', 'type' => 'uuid', 'collation' => null, 'nullable' => false, 'default' => null, 'generated' => '', 'comment' => null];
        foreach ([[], [['nullable' => true] + $column], [['type_name' => 'varchar'] + $column]] as $unfit) {
            $this->rows = ['pg_attribute' => $unfit];
            $this->sent = [];
            try {
                RowSecurity::protect('notes');
                $this->fail('ohne passende Spalte');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('«notes» braucht organization_id als UUID', $e->getMessage());
            }
            $this->assertCount(1, $this->sent, 'nur gelesen');
        }

        $this->rows = ['pg_attribute' => [$column]];
        $this->sent = [];
        RowSecurity::protect('notes');
        $rule = "organization_id = nullif(current_setting('app.organization_id', true), '')::uuid";
        $this->assertSame(['drop policy if exists organization_isolation on "notes"',
            "create policy organization_isolation on \"notes\" using ({$rule}) with check ({$rule})",
            'alter table "notes" enable row level security', 'alter table "notes" force row level security'], array_slice($this->sent, 1));

        $this->sent = [];
        RowSecurity::unprotect('notes');
        $this->assertSame(['alter table "notes" no force row level security', 'alter table "notes" disable row level security',
            'drop policy if exists organization_isolation on "notes"'], $this->sent);
    }

    public function test_context_ends_before_the_commit(): void
    {
        $set = "select set_config('app.organization_id', ?, true)";
        $this->assertSame('fertig', RowSecurity::run(self::A, function (): string {
            $this->assertSame(1, DB::transactionLevel(), 'gilt nur in der Transaktion');
            DB::statement('select 1');

            return 'fertig';
        }));
        $this->assertSame([$set.' ['.self::A.']', 'select 1', $set.' []'], $this->sent);
    }

    public function test_unfiltered_restores_the_setting(): void
    {
        $this->rows = ['current_setting' => [['current_setting' => 'on']]];
        $this->assertSame(3, RowSecurity::unfiltered(fn (): int => 3));
        $this->assertSame(["select current_setting('row_security')", "select set_config('row_security', 'off', true)", "select set_config('row_security', ?, true) [on]"], $this->sent);

        try {
            RowSecurity::unfiltered(fn () => throw new RuntimeException('gescheitert'));
            $this->fail('Fehler verschluckt');
        } catch (RuntimeException $e) {
            $this->assertSame('gescheitert', $e->getMessage());
        }
        $this->assertSame(0, DB::transactionLevel(), 'zurückgerollt, damit gilt die Einstellung nicht weiter');
    }

    public function test_findings_per_table(): void
    {
        $this->assertSame(['Tabelle «notes» fehlt.'], RowSecurity::problems('notes'));

        $policy = ['polname' => 'organization_isolation', 'polpermissive' => true, 'polcmd' => '*', 'everyone' => true, 'visible' => self::RULE, 'writable' => self::RULE];
        $this->table([$policy]);
        $this->assertSame([], RowSecurity::problems('notes'));
        $this->table([['writable' => null] + $policy]);
        $this->assertSame([], RowSecurity::problems('notes'), 'ohne WITH CHECK gilt USING');

        foreach ([['polpermissive' => false], ['polcmd' => 'r'], ['everyone' => false], ['visible' => 'true'], ['writable' => 'true'], ['visible' => null]] as $change) {
            $this->table([$change + $policy]);
            $this->assertSame(['Tabelle «notes»: Richtlinie organization_isolation fehlt oder weicht ab (RowSecurity::protect, B1 Regel 4).'], RowSecurity::problems('notes'), (string) json_encode($change));
        }

        $this->table([$policy, ['polname' => 'alle'] + $policy, ['polname' => 'enger', 'polpermissive' => false] + $policy], false, false);
        $this->assertSame(['Tabelle «notes»: Row-Level Security ist nicht eingeschaltet (ENABLE).', 'Tabelle «notes»: gilt nicht für die Eigentümerin (FORCE).',
            'Tabelle «notes»: Richtlinie «alle» öffnet zusätzliche Zeilen (nur «as restrictive» ist erlaubt).'], RowSecurity::problems('notes'));
    }

    public function test_access_of_the_application(): void
    {
        $owner = 'Dem Zugang der Anwendung gehören geschützte Tabellen; er könnte die Richtlinien abschalten.';
        $this->access(false, false, false);
        $this->assertSame([], RowSecurity::accessProblems());
        $this->access(true, true, false);
        $this->assertSame(['Der Zugang der Anwendung umgeht jede Richtlinie (Superuser oder BYPASSRLS).'], RowSecurity::accessProblems());
        $this->access(false, true, true);
        $this->assertSame(['Der Zugang der Anwendung kann in eine Rolle wechseln, die jede Richtlinie umgeht (SET ROLE).', $owner], RowSecurity::accessProblems());

        // Sicherung und Zurückspielen: falsch ist ein Zugang, für den eine Richtlinie gilt
        foreach ([[false, true, true], [false, false, false], [true, true, false]] as [$bypass, $protected, $expected]) {
            $this->rows = ['select rolsuper' => [['bypass' => $bypass]], 'c.relrowsecurity)' => [['exists' => $protected]]];
            $this->assertSame($expected, RowSecurity::restricted());
        }
    }

    public function test_command_on_the_server(): void
    {
        $tables = ['pg_total_relation_size' => array_map(fn (string $name): array => ['name' => $name, 'schema' => 'public'], ['notes', 'access_mappings', 'jobs'])];
        $this->access(false, false, false);
        $this->table([['polname' => 'organization_isolation', 'polpermissive' => true, 'polcmd' => '*', 'everyone' => true, 'visible' => self::RULE, 'writable' => self::RULE]]);
        $this->rows += $tables + ['and not c.relrowsecurity' => [['relname' => 'notes_archiv']]];
        $code = Artisan::call('eduksx:trennung-pruefen');
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Ausgenommen: access_mappings', $output);
        $this->assertStringContainsString('Ohne Richtlinie, aber mit organization_id: notes_archiv', $output);
        $this->assertStringContainsString('In Ordnung: 1 Tabellen getrennt', $output);

        $this->table([]);
        $this->assertSame(1, Artisan::call('eduksx:trennung-pruefen'));
        $this->assertStringContainsString('Tabelle «notes»: Richtlinie organization_isolation fehlt', Artisan::output());
    }

    /** @param  list<array<string, mixed>>  $policies */
    private function table(array $policies, bool $enabled = true, bool $forced = true): void
    {
        $this->rows = ['to_regclass' => [['oid' => 1, 'relrowsecurity' => $enabled, 'relforcerowsecurity' => $forced]], 'from pg_policy' => $policies] + $this->rows;
    }

    private function access(bool $bypass, bool $member, bool $owner): void
    {
        $this->rows = ['select rolsuper' => [['bypass' => $bypass]], 'r.rolsuper or' => [['exists' => $member]], 'c.relowner' => [['exists' => $owner]]];
    }
}
