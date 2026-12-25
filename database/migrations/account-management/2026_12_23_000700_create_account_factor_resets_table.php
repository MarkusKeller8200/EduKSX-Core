<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Zurücksetzen des zweiten Faktors account_factor_resets (#95, KONZEPT-ANMELDUNG §3c ZF1–ZF7, §3d PP6).
 * Kein Name, keine Adresse, kein Grund. Link und Code nur als Hash; mit dem Abschluss werden beide geleert (CHECK).
 * Konten ohne Fremdschlüssel – sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-account-management-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_factor_resets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->index();
            $t->string('status', 10);
            $t->string('requested_by_id', 64)->nullable()->index();
            $t->string('confirmed_by_id', 64)->nullable()->index();
            $t->string('token_hash', 64)->nullable()->unique();
            $t->string('code_hash', 255)->nullable();
            $t->integer('attempts')->default(0);
            $t->timestamp('reset_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['status', 'expires_at'], 'account_factor_resets_status_index');
        });
        StrictSchema::harden('account_factor_resets', [
            'account_factor_resets_status_check' => '"status" in (\'pending\', \'issued\', \'used\', \'rejected\', \'expired\')',
            'account_factor_resets_link_check' => '("status" = \'issued\') = ("token_hash" is not null)',
            'account_factor_resets_code_check' => '"status" = \'issued\' or "code_hash" is null',
            'account_factor_resets_reset_check' => '"status" not in (\'issued\', \'used\') or "reset_at" is not null',
            // zweite Person: weder die erste noch die betroffene (PP6)
            'account_factor_resets_person_check' => '("confirmed_by_id" is null or "requested_by_id" is null or "confirmed_by_id" <> "requested_by_id")'
                .' and ("requested_by_id" is null or "requested_by_id" <> "account_id") and ("confirmed_by_id" is null or "confirmed_by_id" <> "account_id")',
            'account_factor_resets_attempts_check' => '"attempts" >= 0',
        ]);
        // höchstens ein offener Vorgang je Konto
        DB::statement('create unique index "account_factor_resets_open_unique" on "account_factor_resets" ("account_id") where "status" in (\'pending\', \'issued\')');
        StrictSchema::comment('account_factor_resets');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_factor_resets');
    }
};
