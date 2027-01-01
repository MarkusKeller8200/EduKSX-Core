<?php

namespace EduKSX\Core\Database;

use Closure;
use EduKSX\Core\OrganizationContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PDOException;

/**
 * Trennung der Organisationen in der Datenbank mit Row-Level Security (DB-Standard B1 Regel 4, DB-E5; EduKSX-Architektur
 * PRUEFAUFTRAG-RLS §3.2; #566): zweite Schicht hinter dem Scope im Modell. Vergisst der Code einen Filter, liefert PostgreSQL
 * trotzdem nur Zeilen der eigenen Organisation, ohne Kontext gar keine.
 *
 *     RowSecurity::protect('terms');                                     // Migration, nach Schema::create
 *     RowSecurity::run($organizationId, fn () => Term::query()->get());  // Befehl oder Hintergrundlauf
 *
 * Für Anfragen `eduksx.organization` (Middleware), für Aufträge {@see OrganizationJob}. Der Kontext gilt nur in der laufenden
 * Transaktion (`set_config(…, true)`), nie für die Sitzung: PgBouncer gibt die Verbindung danach einer anderen Organisation.
 * Aufrufe an fremde Dienste gehören nicht hinein. SQLite kennt kein RLS; dort prüft {@see run()} nur die Organisation, der Ablauf
 * mit Transaktion bleibt derselbe.
 *
 * Ersetzt weder den Scope im Code noch die Prüfung der Rechte.
 *
 * @experimental
 */
final class RowSecurity
{
    /** Einstellung der Transaktion in PostgreSQL. */
    public const SETTING = 'app.organization_id';

    public const POLICY = 'organization_isolation';

    /**
     * Tabellen «Organisation» des Core ohne Richtlinie. Zuweisungen, Zuordnung, eigene Rollen und freigegebener Stand ergeben zusammen
     * erst, was ein Konto in welcher Organisation darf; der Core liest sie also, bevor es einen geprüften Kontext gibt. Dazu gehen das
     * Löschen eines Kontos und die täglichen Läufe über alle Organisationen. Der Konformitätstest nimmt sie aus.
     */
    public const CORE_EXEMPT = ['access_assignments', 'access_mappings', 'access_custom_roles', 'access_manifest_releases'];

    /** @var (Closure(Request): ?string)|null */
    private static ?Closure $selected = null;

    /** @var (Closure(Authenticatable, string): bool)|null */
    private static ?Closure $member = null;

    /** @var array<string, string> Name der Verbindung → Organisation der laufenden {@see run()} */
    private static array $active = [];

    /**
     * Arbeit für genau eine Organisation, in einer Transaktion mit Kontext; {@see OrganizationContext} nennt dabei dieselbe. In derselben Organisation verschachtelt: ohne Wirkung.
     *
     * @template T
     *
     * @param  Closure(): T  $task
     * @return T
     *
     * @throws InvalidArgumentException ohne gültige Organisation
     * @throws LogicException in einer Transaktion einer anderen Organisation
     * @throws PDOException wenn PostgreSQL die Transaktion aufgegeben hat
     */
    public static function run(string $organizationId, Closure $task, ?string $connection = null): mixed
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Datenbankkontext: ohne gültige Organisation (UUID).');
        }
        $organizationId = strtolower($organizationId);
        $work = fn (): mixed => OrganizationContext::run($organizationId, $task);   // Scope im Modell und Datenbank meinen immer dieselbe (#592)
        $db = DB::connection($connection);
        $name = (string) $db->getName();
        $outer = self::$active[$name] ?? null;
        if ($outer === $organizationId) {
            return $work();
        }
        if ($outer !== null) {
            throw new LogicException('Datenbankkontext: In dieser Transaktion gilt schon eine andere Organisation.');
        }
        self::$active[$name] = $organizationId;
        try {
            return $db->transaction(function () use ($db, $name, $organizationId, $work): mixed {
                self::set($db, $organizationId);
                $result = $work();
                // in einer äusseren Transaktion gälte der Kontext sonst weiter; scheitert auch, wenn PostgreSQL die Transaktion schon
                // aufgegeben hat, denn COMMIT meldete dann keinen Fehler und verwürfe alles
                self::set($db, '');
                unset(self::$active[$name]);   // vor dem COMMIT: Schritte aus DB::afterCommit() brauchen einen eigenen Kontext

                return $result;
            });
        } finally {
            unset(self::$active[$name]);
        }
    }

    /** Organisation des laufenden Kontexts; null: keiner. */
    public static function current(?string $connection = null): ?string
    {
        return self::$active[(string) DB::connection($connection)->getName()] ?? null;
    }

    /**
     * Woher die Middleware `eduksx.organization` die Organisation nimmt, in `boot()` des ServiceProviders im Modul. Beides ist nötig: Die
     * gewählte Organisation darf aus der Sitzung oder der Adresse kommen, gilt aber erst, wenn `$member` die Mitgliedschaft bestätigt.
     * `$member` läuft ohne Kontext, liest also den Claim von Ident, die Zuweisungen des Core oder eine Tabelle ohne Richtlinie.
     *
     * @param  (Closure(Request): ?string)|null  $selected
     * @param  (Closure(Authenticatable, string): bool)|null  $member
     */
    public static function organizationUsing(?Closure $selected, ?Closure $member): void
    {
        self::$selected = $selected;
        self::$member = $member;
    }

    /** @internal für den CoreServiceProvider: Nur dann ändert sich die Reihenfolge der Middleware. */
    public static function configured(): bool
    {
        return self::$selected !== null && self::$member !== null;
    }

    /**
     * Geprüfte Organisation der Anfrage; null: nicht angemeldet, keine gewählt oder kein Mitglied.
     *
     * @internal für die Middleware
     *
     * @throws LogicException wenn das Modul {@see organizationUsing()} nicht gesetzt hat
     */
    public static function organizationOf(Request $request): ?string
    {
        $selected = self::$selected;
        $member = self::$member;
        if ($selected === null || $member === null) {
            throw new LogicException('Datenbankkontext: RowSecurity::organizationUsing() fehlt im Modul.');
        }
        $account = $request->user();
        $id = $account instanceof Authenticatable ? $selected($request) : null;

        return $account instanceof Authenticatable && is_string($id) && Str::isUuid($id) && $member($account, strtolower($id)) ? strtolower($id) : null;
    }

    /**
     * Richtlinie, `ENABLE` und `FORCE` für eine Tabelle «Organisation»; in der Migration nach dem Anlegen, auch wiederholbar.
     * Spätere Datenmigrationen brauchen {@see unfiltered()}: Mit `FORCE` änderte die Eigentümerin sonst still 0 Zeilen.
     */
    public static function protect(string $table): void
    {
        $db = self::schema();
        if (! self::supported($db)) {
            return;
        }
        $column = array_values(array_filter(Schema::getColumns($table), fn (array $column): bool => $column['name'] === 'organization_id'))[0] ?? null;
        if ($column === null || $column['type_name'] !== 'uuid' || $column['nullable']) {
            throw new InvalidArgumentException("Row-Level Security: «{$table}» braucht organization_id als UUID, NOT NULL (B1).");
        }
        $db->transaction(function () use ($db, $table): void {
            $wrapped = $db->getQueryGrammar()->wrapTable($table);
            $rule = "organization_id = nullif(current_setting('".self::SETTING."', true), '')::uuid";
            $db->statement('drop policy if exists '.self::POLICY.' on '.$wrapped);
            $db->statement('create policy '.self::POLICY." on {$wrapped} using ({$rule}) with check ({$rule})");
            $db->statement("alter table {$wrapped} enable row level security");
            $db->statement("alter table {$wrapped} force row level security");
        });
    }

    /** Für `down()`: Richtlinie wieder entfernen. */
    public static function unprotect(string $table): void
    {
        $db = self::schema();
        if (self::supported($db)) {
            $db->transaction(function () use ($db, $table): void {
                $wrapped = $db->getQueryGrammar()->wrapTable($table);
                $db->statement("alter table {$wrapped} no force row level security");
                $db->statement("alter table {$wrapped} disable row level security");
                $db->statement('drop policy if exists '.self::POLICY.' on '.$wrapped);
            });
        }
    }

    /**
     * Arbeit über alle Organisationen, etwa eine Datenmigration: Würde eine Richtlinie Zeilen ausblenden, bricht PostgreSQL ab statt still
     * weniger zu lesen oder zu ändern. Hebt nichts auf; dafür braucht es einen eigenen Zugang mit `BYPASSRLS` (B5). Nicht in derselben
     * Migration wie eine Änderung an der Tabelle: Der zweite Zugang wartete auf deren Sperre.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function unfiltered(Closure $work, ?string $connection = null): mixed
    {
        $db = DB::connection($connection);
        if (! self::supported($db)) {
            return $work();
        }

        return $db->transaction(function () use ($db, $work): mixed {
            $before = $db->scalar("select current_setting('row_security')");
            $db->select("select set_config('row_security', 'off', true)");
            $result = $work();
            $db->select("select set_config('row_security', ?, true)", [$before]);

            return $result;
        });
    }

    /**
     * Was der Trennung einer Tabelle fehlt (leer = in Ordnung); nur PostgreSQL.
     *
     * @return list<string>
     */
    public static function problems(string $table): array
    {
        $db = self::schema();
        if (! self::supported($db)) {
            return [];
        }
        $row = (array) $db->selectOne('select c.oid, c.relrowsecurity, c.relforcerowsecurity from pg_class c where c.oid = to_regclass(?)', [$db->getQueryGrammar()->wrapTable($table)]);
        if (! isset($row['oid'])) {
            return ["Tabelle «{$table}» fehlt."];
        }
        $policies = $db->select("select polname, polpermissive, polcmd, polroles = '{0}' as everyone, pg_get_expr(polqual, polrelid) as visible, pg_get_expr(polwithcheck, polrelid) as writable
            from pg_policy where polrelid = ?", [$row['oid']]);
        $own = false;
        $problems = [];
        foreach ($policies as $policy) {
            $policy = (array) $policy;
            if ($policy['polname'] === self::POLICY) {
                $own = $policy['polpermissive'] === true && $policy['polcmd'] === '*' && $policy['everyone'] === true
                    && self::isRule($policy['visible']) && self::isRule($policy['writable'] ?? $policy['visible']);
            } elseif ($policy['polpermissive'] === true) {
                $name = is_string($policy['polname']) ? $policy['polname'] : '';
                $problems[] = "Tabelle «{$table}»: Richtlinie «{$name}» öffnet zusätzliche Zeilen (nur «as restrictive» ist erlaubt).";
            }
        }

        return [
            ...($own ? [] : ["Tabelle «{$table}»: Richtlinie ".self::POLICY.' fehlt oder weicht ab (RowSecurity::protect, B1 Regel 4).']),
            ...($row['relrowsecurity'] === true ? [] : ["Tabelle «{$table}»: Row-Level Security ist nicht eingeschaltet (ENABLE)."]),
            ...($row['relforcerowsecurity'] === true ? [] : ["Tabelle «{$table}»: gilt nicht für die Eigentümerin (FORCE)."]),
            ...$problems,
        ];
    }

    /**
     * Tabellen mit `organization_id`, die ohne Richtlinie sind, samt einzelnen Partitionen (für sie gilt die Richtlinie der
     * Elterntabelle nicht, wenn eine Abfrage sie direkt nennt).
     *
     * @return list<string>
     */
    public static function open(): array
    {
        $db = self::schema();
        if (! self::supported($db)) {
            return [];
        }

        return array_values(array_map(fn (mixed $row): string => (string) ((array) $row)['relname'], $db->select("select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'organization_id' and not a.attisdropped
            where n.nspname = current_schema() and c.relkind in ('r', 'p') and not c.relrowsecurity order by c.relname")));
    }

    /**
     * Was am Zugang der Anwendung die Trennung aufhebt (B5): Sonderrechte, auch über eine andere Rolle, oder Eigentum an einer
     * geschützten Tabelle, denn die Eigentümerin kann die Richtlinie abschalten.
     *
     * @return list<string>
     */
    public static function accessProblems(?string $connection = null): array
    {
        $db = DB::connection($connection);
        if (! self::supported($db)) {
            return [];
        }
        $problems = [];
        if (self::bypassed($connection)) {
            $problems[] = 'Der Zugang der Anwendung umgeht jede Richtlinie (Superuser oder BYPASSRLS).';
        } elseif ($db->scalar("select exists (select 1 from pg_roles r where (r.rolsuper or r.rolbypassrls) and pg_has_role(current_user, r.oid, 'member'))") === true) {
            $problems[] = 'Der Zugang der Anwendung kann in eine Rolle wechseln, die jede Richtlinie umgeht (SET ROLE).';
        }
        if ($db->scalar("select exists (select 1 from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p') and c.relrowsecurity and pg_has_role(current_user, c.relowner, 'member'))") === true) {
            $problems[] = 'Dem Zugang der Anwendung gehören geschützte Tabellen; er könnte die Richtlinien abschalten.';
        }

        return $problems;
    }

    /** Umgeht der Zugang dieser Verbindung jede Richtlinie (Superuser oder `BYPASSRLS`)? Für die Anwendung ein Fehler (B5). */
    public static function bypassed(?string $connection = null): bool
    {
        $db = DB::connection($connection);

        return self::supported($db) && $db->scalar('select rolsuper or rolbypassrls from pg_roles where rolname = current_user') === true;
    }

    /**
     * Bekäme dieser Zugang nur einen Teil der Zeilen (eine Tabelle hat Row-Level Security, und er unterliegt ihr)? Dann ist er für
     * Sicherung und Zurückspielen der falsche.
     */
    public static function restricted(?string $connection = null): bool
    {
        $db = DB::connection($connection);

        return self::supported($db) && ! self::bypassed($connection)
            && $db->scalar("select exists (select 1 from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p') and c.relrowsecurity)") === true;
    }

    /** Kennt die Verbindung Row-Level Security? */
    public static function supported(?Connection $db = null): bool
    {
        return ($db ?? DB::connection())->getDriverName() === 'pgsql';
    }

    /** Nur für Tests. */
    public static function reset(): void
    {
        self::$selected = self::$member = null;
        self::$active = [];
    }

    private static function set(Connection $db, string $value): void
    {
        if (self::supported($db)) {
            $db->select("select set_config('".self::SETTING."', ?, true)", [$value]);
        }
    }

    /** Vergleicht den Ausdruck, wie ihn PostgreSQL zurückgibt, ohne Klammern, Leerzeichen und Typen der Texte. */
    private static function isRule(mixed $expression): bool
    {
        return is_string($expression)
            && strtolower((string) preg_replace('/::text|[\s()]/', '', $expression)) === "organization_id=nullifcurrent_setting'".self::SETTING."',true,''::uuid";
    }

    private static function schema(): Connection
    {
        /** @var Connection $db */
        $db = Schema::getConnection();

        return $db;
    }
}
