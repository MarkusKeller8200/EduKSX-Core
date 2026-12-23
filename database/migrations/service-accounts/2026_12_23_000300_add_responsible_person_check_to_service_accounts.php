<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: verantwortliche Person eines Servicekontos (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8h MX15; #442).
 *
 * - `responsible_lost_at`: Beginn der Frist, seit die verantwortliche Person keinen wirksamen Zugang mehr hat.
 * - `responsible_proposed_id`, `responsible_proposed_at`: vorgeschlagene neue verantwortliche Person, bis sie annimmt
 *   (höchstens 14 Tage).
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_accounts') || Schema::hasColumn('service_accounts', 'responsible_lost_at')) {
            return;
        }
        StrictSchema::addColumns('service_accounts', function (Blueprint $t) {
            $t->timestamp('responsible_lost_at')->nullable();
            $t->string('responsible_proposed_id', 64)->nullable();
            $t->timestamp('responsible_proposed_at')->nullable();
        }, [
            'responsible_proposed_at' => ['service_accounts_proposed_check', '("responsible_proposed_id" is null) = ("responsible_proposed_at" is null)'],
        ]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('service_accounts', 'responsible_lost_at')) {
            Schema::table('service_accounts', fn (Blueprint $t) => $t->dropColumn(['responsible_lost_at', 'responsible_proposed_id', 'responsible_proposed_at']));
        }
    }
};
