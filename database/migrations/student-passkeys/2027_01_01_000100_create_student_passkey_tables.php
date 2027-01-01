<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Passkey-Pflicht für Lernende (#424, KONZEPT-ANMELDUNG §3e PL1, PL9).
 * - auth_student_passkey_changes: Stand je Organisation oder Gruppe, nur anhängen, ohne Konto-ID; je Geltung zählt die letzte Zeile.
 * - account_student_passkey_requests: offene Anfragen am Gerät der lernenden Person, 15 Minuten; Kennzahl und Sitzung nur als Hash.
 * - account_student_passkey_resets: «zurückgesetzt am», bleibt mit dem Konto; die Lehrperson nur bis zur täglichen Zusammenfassung.
 * Konten und Gruppen ohne Fremdschlüssel – sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-student-passkey-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_student_passkey_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable();
            $t->string('group_id', 64)->nullable();
            $t->string('stage', 3);
            $t->timestamp('changed_at');
            $t->index(['organization_id', 'group_id', 'changed_at'], 'auth_student_passkey_changes_scope_index');
        });
        StrictSchema::harden('auth_student_passkey_changes', [
            'auth_student_passkey_changes_stage_check' => '"stage" in (\'off\', \'on\')',
        ]);
        StrictSchema::comment('auth_student_passkey_changes');

        Schema::create('account_student_passkey_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->index();
            $t->string('kind', 5);
            $t->string('number_hash', 64);
            $t->string('token_hash', 64)->unique();
            $t->integer('attempts')->default(0);
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('created_at');
        });
        StrictSchema::harden('account_student_passkey_requests', [
            'account_student_passkey_requests_kind_check' => '"kind" in (\'first\', \'reset\')',
            'account_student_passkey_requests_attempts_check' => '"attempts" >= 0',
        ]);
        StrictSchema::comment('account_student_passkey_requests');

        Schema::create('account_student_passkey_resets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->index();
            $t->string('kind', 5);
            $t->string('confirmed_by_id', 64)->nullable()->index();
            $t->timestamp('confirmed_at');
            $t->timestamp('reported_at')->nullable()->index();
        });
        StrictSchema::harden('account_student_passkey_resets', [
            'account_student_passkey_resets_kind_check' => '"kind" in (\'first\', \'reset\')',
            'account_student_passkey_resets_person_check' => '"confirmed_by_id" is null or "confirmed_by_id" <> "account_id"',
        ]);
        StrictSchema::comment('account_student_passkey_resets');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_student_passkey_resets');
        Schema::dropIfExists('account_student_passkey_requests');
        Schema::dropIfExists('auth_student_passkey_changes');
    }
};
