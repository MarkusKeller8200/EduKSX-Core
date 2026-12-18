<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zeitpunkt der Ablösung als eigenes Feld (docs/KONZEPT-ROLLEN.md F100 d, #340). `superseded_at` hält fest,
 * wann eine Version der Zuordnung bzw. ein freigegebener Stand des Manifests abgelöst wurde; `updated_at` ändert sich
 * auch bei späteren Schreibvorgängen. Bestehende abgelöste Zeilen erhalten `updated_at` (nie früher als die Ablösung).
 * Die Sperrfrist des Schulpräsidiums (E84 h) liest daraus, was in den letzten 30 Tagen galt.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_mappings', 'access_manifest_releases'] as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'superseded_at')) {
                continue;
            }
            StrictSchema::addColumns($table, function (Blueprint $t) {
                $t->timestamp('superseded_at')->nullable();
            }, [
                'superseded_at' => [$table.'_superseded_check', '"superseded_at" is null or "state" = \'superseded\''],
            ]);
            DB::table($table)->where('state', 'superseded')->whereNull('superseded_at')->update(['superseded_at' => DB::raw('updated_at')]);
            StrictSchema::comment($table);
        }
    }

    public function down(): void
    {
        // Die Spalte trägt den Verlauf der Ablösungen und bleibt.
    }
};
