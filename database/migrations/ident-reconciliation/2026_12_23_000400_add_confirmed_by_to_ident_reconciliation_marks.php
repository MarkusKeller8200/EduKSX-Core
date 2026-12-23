<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Wer einen gehaltenen Lauf und damit Schritt 2 freigegeben hat, gibt das neue Verknüpfen eines dabei gelösten
 * Kontos nicht selbst frei (KONZEPT-ANMELDUNG §4a, VK14 d; #497). Interne IDs als Liste, nur bei angekündigtem Lösen der
 * Verknüpfung; leer ohne gehaltenen Lauf. Die Angabe entfällt mit dem Vermerk oder mit dem Konto dieser Person.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('ident_reconciliation_marks', function (Blueprint $t) {
            $t->json('confirmed_by_ids')->nullable();
        });
        StrictSchema::comment('ident_reconciliation_marks');
    }

    public function down(): void
    {
        if (Schema::hasColumn('ident_reconciliation_marks', 'confirmed_by_ids')) {
            Schema::table('ident_reconciliation_marks', fn (Blueprint $t) => $t->dropColumn('confirmed_by_ids'));
        }
    }
};
