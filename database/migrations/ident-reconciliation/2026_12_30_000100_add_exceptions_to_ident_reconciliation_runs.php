<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zahlen je Lauf zu den Ausnahmen des Bestandsabgleichs (EduKSX-Architektur docs/KONZEPT-BESTANDSABGLEICH.md BA19, BA20;
 * #484, #496): Konten, für die nur `unknown` zählt, und Konten, die das Modul absichtlich nicht sperrt. Nie Konten oder Kennungen.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('ident_reconciliation_runs', function (Blueprint $t) {
            $t->unsignedInteger('only_unknown')->default(0);
            $t->unsignedInteger('declined')->default(0);
        });
        StrictSchema::comment('ident_reconciliation_runs');
    }

    public function down(): void
    {
        foreach (['only_unknown', 'declined'] as $column) {
            if (Schema::hasColumn('ident_reconciliation_runs', $column)) {
                Schema::table('ident_reconciliation_runs', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
