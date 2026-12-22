<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * eduksx/core: Sperrstand je Quelle (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8h MX13; docs/KONZEPT-ROLLEN.md E108;
 * #442). `source` = `local` (dieses Modul) oder `ident`; je Quelle eigene Version, eigener Abgleich, eigene Einträge.
 *
 * Bestehende Zeilen erhalten die Quelle, die beim Migrieren gilt: mit Adresse von Ident `ident`, sonst im lokalen Betrieb
 * `local`. Sperren unklarer Herkunft (Ident angeschlossen, aber es gibt lokale Zuweisungen) gelten danach in beiden
 * Quellen, damit der nächste vollständige Abgleich keine früher lokal gesetzte Sperre löscht.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-state-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_states') || Schema::hasColumn('access_states', 'source')) {
            return;
        }
        $ident = is_string(config('eduksx.access_state.ident_url')) || ! (bool) config('eduksx.access_state.local', false);
        foreach (['access_states', 'access_state_entries'] as $table) {
            StrictSchema::addColumns($table, function (Blueprint $t) {
                $t->string('source', 10)->default('ident');
            }, ['source' => [$table.'_source_check', "\"source\" in ('local', 'ident')"]]);
            if (! $ident) {
                DB::table($table)->update(['source' => 'local']);
            }
        }
        // Kopie einer Sperre aus Ident: Kennung, unter der Ident sie führt; hebt Ident sie auf, fällt auch die Kopie weg
        StrictSchema::addColumns('access_state_entries', function (Blueprint $t) {
            $t->string('kept_from')->nullable();
        }, []);
        Schema::table('access_states', function (Blueprint $t) {
            $t->dropUnique('access_states_organization_id_unique');
            $t->unique(['organization_id', 'source'], 'access_states_source_unique');
        });
        Schema::table('access_state_entries', function (Blueprint $t) {
            $t->dropUnique('access_state_entries_unique');
            $t->unique(['organization_id', 'source', 'kind', 'entry_id'], 'access_state_entries_source_unique');
        });
        if ($ident && $this->hasLocalAssignments()) {
            $this->keepForBoth();
        }
        StrictSchema::comment('access_states');
        StrictSchema::comment('access_state_entries');
    }

    public function down(): void
    {
        // Die Spalte trennt die Sperren der beiden Quellen und bleibt.
    }

    private function hasLocalAssignments(): bool
    {
        foreach (['access_assignments', 'access_platform_assignments'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function keepForBoth(): void
    {
        DB::table('access_state_entries')->whereIn('effect', ['locked', 'revoked'])->orderBy('id')->get()->each(function (object $row): void {
            DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), 'source' => 'local', 'kept_from' => $row->entry_id] + (array) $row);
        });
        $versions = DB::table('access_state_entries')->where('source', 'local')->selectRaw('organization_id, max(security_version) as version')->groupBy('organization_id')->get();
        foreach ($versions as $row) {
            $now = now('UTC')->startOfSecond();
            DB::table('access_states')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $row->organization_id, 'source' => 'local',
                'security_version' => (int) $row->version, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
};
