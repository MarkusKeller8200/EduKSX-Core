<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Grund eines Rollenantrags aus fester Auswahl (#679, KONZEPT-ADMINSEITEN E2-2). Nur solange der Antrag offen ist; der
 * Entscheid oder Verfall löscht ihn. Hat das Modul schon eine solche Spalte, bleibt sie unverändert.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-role-request-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('eduksx.role_requests.table', 'role_requests');
        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'reason')) {
            return;
        }
        StrictSchema::addColumns($table, function (Blueprint $t): void {
            $t->string('reason', 20)->nullable();
        }, checks: ['reason' => ['role_requests_reason_check', '"reason" is null or ("status" = \'pending\' and "reason" in (\'deputy\', \'new_function\', \'entry\', \'handover\', \'temporary\'))']]);
        StrictSchema::comment($table);
    }

    public function down(): void
    {
        $table = (string) config('eduksx.role_requests.table', 'role_requests');
        if (Schema::hasColumn($table, 'reason')) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('reason'));
        }
    }
};
