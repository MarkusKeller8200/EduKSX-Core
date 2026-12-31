<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Passkey-Pflicht für lokale Konten (#424, KONZEPT-ANMELDUNG §3d PP3, PP7, PP10).
 * - auth_passkey_requirement_changes: Stand der Pflicht, nur anhängen, ohne Konto-ID; die letzte Zeile gilt.
 * - account_passkey_states: nur Konten mit Ausnahme, nach der Deaktivierung oder nach einem Zurücksetzen. Kein Grund und kein Freitext (PP7).
 * - account_passkey_links: offene Links zur Einrichtung, nur als Hash; gelöscht mit der Nutzung oder dem Verfall.
 * Konten ohne Fremdschlüssel – sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-account-passkey-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_passkey_requirement_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('stage', 3);
            $t->string('reason', 10);
            $t->timestamp('changed_at')->index('auth_passkey_requirement_changed_index');
        });
        StrictSchema::harden('auth_passkey_requirement_changes', [
            'auth_passkey_requirement_stage_check' => '"stage" in (\'off\', \'on\')',
            'auth_passkey_requirement_reason_check' => '"reason" in (\'admin\', \'default\', \'command\')',
        ]);
        StrictSchema::comment('auth_passkey_requirement_changes');

        Schema::create('account_passkey_states', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->unique();
            $t->timestamp('exception_until')->nullable();
            $t->string('exception_by_id', 64)->nullable()->index();
            $t->timestamp('exception_ended_at')->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamp('restored_at')->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('account_passkey_states', [
            'account_passkey_states_person_check' => '"exception_by_id" is null or "exception_by_id" <> "account_id"',
            'account_passkey_states_exception_check' => '"exception_until" is not null or ("exception_by_id" is null and "exception_ended_at" is null)',
            'account_passkey_states_use_check' => '"exception_until" is not null or "deactivated_at" is not null or "restored_at" is not null',
        ]);
        StrictSchema::comment('account_passkey_states');

        Schema::create('account_passkey_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->unique();
            $t->string('purpose', 10);
            $t->string('token_hash', 64)->unique();
            $t->integer('attempts')->default(0);
            $t->timestamp('expires_at')->index();
            $t->timestamp('created_at');
        });
        StrictSchema::harden('account_passkey_links', [
            'account_passkey_links_purpose_check' => '"purpose" in (\'setup\', \'recovery\')',
            'account_passkey_links_attempts_check' => '"attempts" >= 0',
        ]);
        StrictSchema::comment('account_passkey_links');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_passkey_links');
        Schema::dropIfExists('account_passkey_states');
        Schema::dropIfExists('auth_passkey_requirement_changes');
    }
};
