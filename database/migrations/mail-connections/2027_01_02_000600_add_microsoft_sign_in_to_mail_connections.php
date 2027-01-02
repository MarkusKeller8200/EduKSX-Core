<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Anmeldung des Versandkontos bei Microsoft 365 (#695). «auth_method» leer oder «app»: App-Registrierung mit
 * Client-Secret wie bisher; «account»: angemeldetes Konto. «sign_in_required_at»: Microsoft nimmt die Anmeldung nicht mehr an.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-mail-connection-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('mail_connections', 'auth_method')) {
            return;
        }
        StrictSchema::addColumns('mail_connections', function (Blueprint $t) {
            $t->string('auth_method', 10)->nullable();
            $t->timestamp('sign_in_required_at')->nullable();
        }, ['auth_method' => ['mail_connections_auth_method_check', "\"auth_method\" is null or \"auth_method\" in ('app', 'account')"]]);
        StrictSchema::comment('mail_connections');
    }

    public function down(): void
    {
        if (Schema::hasColumn('mail_connections', 'auth_method')) {
            DB::table('mail_connections')->where('auth_method', 'account')->update(['credentials' => null]);   // kein Refresh-Token zurücklassen
            Schema::table('mail_connections', fn (Blueprint $t) => $t->dropColumn(['auth_method', 'sign_in_required_at']));
        }
    }
};
