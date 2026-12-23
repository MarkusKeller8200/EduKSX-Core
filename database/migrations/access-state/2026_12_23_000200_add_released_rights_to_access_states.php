<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: freigegebener Stand der Rechte aus Ident (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8k FS1 bis FS5;
 * docs/KONZEPT-ROLLEN.md E113; #468). `released` = Modulrolle → Recht → Fingerabdruck als JSON, `released_version` = die
 * Konfigurationsversion, zu der dieser Stand gehört. Nur Schlüssel und Fingerabdrücke, keine Personendaten. Nur in Zeilen
 * der Quelle `ident`. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-state-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_states') || Schema::hasColumn('access_states', 'released')) {
            return;
        }
        StrictSchema::addColumns('access_states', function (Blueprint $t) {
            $t->text('released')->nullable();
            $t->string('released_version', 100)->nullable();
        });
        StrictSchema::comment('access_states');
    }

    public function down(): void
    {
        // Ohne die Spalten gäbe keine Rolle aus Ident ein Recht; sie bleiben.
    }
};
