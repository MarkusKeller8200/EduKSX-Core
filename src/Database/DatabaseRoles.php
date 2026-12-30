<?php

namespace EduKSX\Core\Database;

use InvalidArgumentException;

/**
 * Datenbankzugänge nach DB-Standard B5 für PostgreSQL mit Row-Level Security (#566): Anwendung, Migration und Auswertung unterliegen
 * den Richtlinien; für Sicherung, Datenmigration und Plattform-Administration je ein eigener Zugang mit `BYPASSRLS`. Der Core führt
 * nichts davon aus: Zugänge anlegen darf nur die Verwaltung des Datenbankservers (`eduksx:datenbank-zugaenge` gibt sie aus).
 *
 * Der Suchpfad hängt an der Rolle. Setzt ihn Laravel je Verbindung, trifft das hinter PgBouncer eine fremde Verbindung; die
 * Anwendung lässt darum `search_path` in `config/database.php` weg.
 *
 * @experimental
 */
final class DatabaseRoles
{
    /** Endung → Eigenschaften: umgeht Richtlinien, nur lesend, Rechte an Tabellen. `null`: Eigentümerin des Schemas. */
    public const ROLES = [
        'runtime' => ['bypass' => false, 'read_only' => false, 'tables' => 'select, insert, update, delete'],
        'migrate' => ['bypass' => false, 'read_only' => false, 'tables' => null],
        'readonly' => ['bypass' => false, 'read_only' => true, 'tables' => 'select'],
        'platform_backup' => ['bypass' => true, 'read_only' => true, 'tables' => 'select'],
        'platform_migrate' => ['bypass' => true, 'read_only' => false, 'tables' => 'select, insert, update, delete, truncate'],
        'platform_admin' => ['bypass' => true, 'read_only' => false, 'tables' => 'select, insert, update, delete'],
    ];

    /**
     * Anweisungen in der richtigen Reihenfolge, ohne Kennwörter.
     *
     * @param  string  $prefix  Schlüssel des Moduls, z. B. `registry`
     * @return list<string>
     *
     * @throws InvalidArgumentException bei Namen, die nicht aus Kleinbuchstaben, Ziffern und _ bestehen
     */
    public static function statements(string $prefix, string $database, string $schema): array
    {
        foreach ([$prefix, $database, $schema] as $name) {
            if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) !== 1) {
                throw new InvalidArgumentException('Namen von Modul, Datenbank und Schema: Kleinbuchstaben, Ziffern und _.');
            }
        }
        $all = implode(', ', array_map(fn (string $suffix): string => $prefix.'_'.$suffix, array_keys(self::ROLES)));
        $owner = $prefix.'_migrate';
        $sql = [];
        foreach (self::ROLES as $suffix => $role) {
            $sql[] = "create role {$prefix}_{$suffix} login nosuperuser nocreatedb nocreaterole noreplication ".($role['bypass'] ? 'bypassrls' : 'nobypassrls');
        }
        $sql[] = "revoke all on database {$database} from public";
        $sql[] = "grant connect on database {$database} to {$all}";
        $sql[] = "create schema if not exists {$schema}";
        $sql[] = "alter schema {$schema} owner to {$owner}";
        // bestehende Tabellen übergeben; Sequenzen einer Spalte gehen mit
        $sql[] = "do \$\$ declare t record; begin for t in select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = '{$schema}' and c.relkind in ('r', 'p', 'v', 'm') "
            ."loop execute format('alter table {$schema}.%I owner to {$owner}', t.relname); end loop; end \$\$";
        $sql[] = "revoke all on schema {$schema} from public";
        $sql[] = "grant usage on schema {$schema} to {$all}";
        foreach (self::ROLES as $suffix => $role) {
            $name = $prefix.'_'.$suffix;
            $sql[] = "alter role {$name} in database {$database} set search_path = {$schema}";
            if ($role['read_only']) {
                $sql[] = "alter role {$name} in database {$database} set default_transaction_read_only = on";
            }
            if ($role['tables'] !== null) {
                $sql[] = "grant {$role['tables']} on all tables in schema {$schema} to {$name}";
                $sql[] = "alter default privileges for role {$owner} in schema {$schema} grant {$role['tables']} on tables to {$name}";
                $sequences = $role['read_only'] ? 'select' : 'usage, select, update';
                $sql[] = "grant {$sequences} on all sequences in schema {$schema} to {$name}";
                $sql[] = "alter default privileges for role {$owner} in schema {$schema} grant {$sequences} on sequences to {$name}";
            }
        }

        return $sql;
    }
}
