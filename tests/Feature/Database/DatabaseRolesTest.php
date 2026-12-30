<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\DatabaseRoles;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Database\TableKind;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Datenbankzugänge nach B5 als SQL und Prüfung auf dem Server (#566). Ob die Zugänge wirken, prüft tests/Integration/Database. */
final class DatabaseRolesTest extends TestCase
{
    public function test_statements(): void
    {
        $sql = DatabaseRoles::statements('registry', 'registry_db', 'registry');
        $bypass = array_values(array_filter($sql, fn (string $line): bool => str_contains($line, ' bypassrls')));
        $this->assertSame(['registry_platform_backup', 'registry_platform_migrate', 'registry_platform_admin'], array_map(fn (string $line): string => explode(' ', $line)[2], $bypass));
        $this->assertContains('alter role registry_runtime in database registry_db set search_path = registry', $sql);
        $this->assertContains('alter role registry_platform_backup in database registry_db set default_transaction_read_only = on', $sql);
        $this->assertContains('grant select on all tables in schema registry to registry_platform_backup', $sql);
        $this->assertStringNotContainsString('password', implode("\n", $sql));
        foreach (['Registry', 'a; drop role x', '', '1a', "a'b"] as $name) {
            try {
                DatabaseRoles::statements($name, 'db', 'db');
                $this->fail($name);
            } catch (InvalidArgumentException) {
                $this->assertNotSame('registry', $name);
            }
        }
    }

    public function test_commands(): void
    {
        $this->assertSame(0, Artisan::call('eduksx:datenbank-zugaenge', ['datenbank' => 'demo_db']));
        $this->assertStringContainsString('create role demo_runtime login nosuperuser nocreatedb nocreaterole noreplication nobypassrls;', Artisan::output());
        $this->assertSame(2, Artisan::call('eduksx:datenbank-zugaenge', ['datenbank' => 'demo db']));
        if (! RowSecurity::supported()) {
            $this->artisan('eduksx:trennung-pruefen')->expectsOutputToContain('trennt nur der Code')->assertSuccessful();

            return;
        }
        Schema::create('rls_befehl', fn (Blueprint $t) => $t->uuid('organization_id'));
        TableKinds::define(['rls_befehl' => TableKind::Organization]);
        try {
            $this->assertSame(1, Artisan::call('eduksx:trennung-pruefen'));
            $output = Artisan::output();
            $this->assertStringContainsString('umgeht jede Richtlinie', $output);   // die Tests laufen als Superuser
            $this->assertStringContainsString('«rls_befehl»', $output);
        } finally {
            TableKinds::reset();
            Schema::drop('rls_befehl');
        }
    }
}
