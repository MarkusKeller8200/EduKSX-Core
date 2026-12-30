<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: vorübergehende Sperre der verantwortlichen Person und Stellvertretung (EduKSX-Architektur
 * docs/KONZEPT-ROLLEN.md §8h MX15 b bis d; #560).
 *
 * - `responsible_locked_since`: Beginn der laufenden vorübergehenden Sperre, `responsible_lock_ended_at` Ende der letzten
 *   (höchstens 7 Tage aufbewahrt), `rests_since`: Das Servicekonto ruht seither.
 * - `deputy_user_id`: zweite verantwortliche Person; `responsible_proposed_as_deputy`: Der offene Vorschlag gilt der Stellvertretung.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    private const COLUMNS = ['responsible_locked_since', 'responsible_lock_ended_at', 'rests_since', 'deputy_user_id', 'responsible_proposed_as_deputy'];

    public function up(): void
    {
        if (! Schema::hasTable('service_accounts') || Schema::hasColumn('service_accounts', 'responsible_locked_since')) {
            return;
        }
        StrictSchema::addColumns('service_accounts', function (Blueprint $t) {
            $t->timestamp('responsible_locked_since')->nullable();
            $t->timestamp('responsible_lock_ended_at')->nullable();
            $t->timestamp('rests_since')->nullable();
            $t->string('deputy_user_id', 64)->nullable();
            $t->boolean('responsible_proposed_as_deputy')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('service_accounts', 'responsible_locked_since')) {
            Schema::table('service_accounts', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
        }
    }
};
