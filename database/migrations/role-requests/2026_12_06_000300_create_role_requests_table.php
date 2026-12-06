<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Vier-Augen-Vergabe role_requests (#49, Aufbau wie Registry #43). Antragsteller ≠ Bestätiger ≠ Zielperson
 * (CHECK), höchstens ein offener Antrag je Zielperson (teilweiser Index), Verfall nach 7 Tagen. Konten ohne
 * Fremdschlüssel – sie gehören dem Modul (das Modul kann eigene ergänzen). Keine Personendaten ausser Konto-IDs.
 * Besteht die Tabelle schon (Registry), bleibt sie unverändert.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-role-request-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('role_requests')) {
            return;
        }
        Schema::create('role_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('target_user_id', 64);
            $t->string('requested_role', 40);
            $t->string('previous_role', 40);
            $t->string('mandate_reference', 50);
            $t->string('requested_by_id', 64)->nullable()->index();
            $t->string('status', 10)->default('pending');
            $t->string('decided_by_id', 64)->nullable()->index();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('expires_at');
            $t->integer('lock_version')->default(0);
            $t->timestamps();
            $t->index(['target_user_id', 'status'], 'role_requests_target_index');
        });
        StrictSchema::harden('role_requests', [
            'role_requests_status_check' => '"status" in (\'pending\', \'approved\', \'rejected\', \'expired\')',
            'role_requests_reference_check' => 'length("mandate_reference") between 1 and 50',
            'role_requests_requester_check' => '"requested_by_id" <> "target_user_id"',
            'role_requests_decider_check' => '"decided_by_id" is null or ("decided_by_id" <> "requested_by_id" and "decided_by_id" <> "target_user_id")',
            'role_requests_decided_check' => '("status" = \'pending\') = ("decided_at" is null)',
            'role_requests_approved_check' => '"status" <> \'approved\' or "decided_by_id" is not null',
            'role_requests_expires_check' => '"created_at" is null or "expires_at" > "created_at"',
        ]);
        // höchstens ein offener Antrag je Zielperson (gleiche Schreibweise in SQLite und PostgreSQL)
        DB::statement('create unique index "role_requests_pending_unique" on "role_requests" ("target_user_id") where "status" = \'pending\'');
    }

    public function down(): void
    {
        Schema::dropIfExists('role_requests');
    }
};
