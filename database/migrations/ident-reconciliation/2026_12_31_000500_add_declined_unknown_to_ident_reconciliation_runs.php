<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zahl je Lauf der Konten, die das Modul nicht sperrt, obwohl Ident sie nicht mehr kennt (EduKSX-Architektur
 * docs/KONZEPT-BESTANDSABGLEICH.md BA20; #623). Nie Konten oder Kennungen.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('ident_reconciliation_runs', function (Blueprint $t) {
            $t->unsignedInteger('declined_unknown')->default(0);
        });
        StrictSchema::comment('ident_reconciliation_runs');
    }

    public function down(): void
    {
        if (Schema::hasColumn('ident_reconciliation_runs', 'declined_unknown')) {
            Schema::table('ident_reconciliation_runs', fn (Blueprint $t) => $t->dropColumn('declined_unknown'));
        }
    }
};
