<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Konten, die nach dem Notausgang `eduksx:anmeldemodus local` gesperrt sind, bis jedes einzeln freigegeben ist
 * (KONZEPT-ANMELDUNG AU4, Module ohne Rückweg; Core #645). Ohne Fremdschlüssel, weil das Kontomodell dem Modul gehört.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_local_holds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64)->unique('auth_local_holds_account_unique');
            $t->string('reason', 10);
            $t->timestamp('held_at');
            $t->timestamp('released_at')->nullable();
        });
        StrictSchema::harden('auth_local_holds', [
            'auth_local_holds_reason_check' => '"reason" in (\'linked\', \'privileged\')',
        ]);
        StrictSchema::comment('auth_local_holds');
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_local_holds');
    }
};
