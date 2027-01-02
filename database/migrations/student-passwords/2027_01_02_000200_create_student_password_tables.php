<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: vergessenes Passwort einer lernenden Person am Gerät freigeben (#677, KONZEPT-ANMELDUNG §3e PL-O4).
 * - auth_student_password_groups: Klassen, für die es eingeschaltet ist; ohne Zeile aus.
 * - account_student_password_requests: offene Anfragen, 15 Minuten; Kennzahl und Sitzung nur als Hash, nie ein Passwort.
 * - account_student_password_resets: «zurückgesetzt am», bleibt mit dem Konto; die Lehrperson nur bis zur täglichen Zusammenfassung.
 * Konten und Gruppen ohne Fremdschlüssel: Sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-student-password-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_student_password_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable();
            $t->string('group_id', 64);
            $t->timestamp('enabled_at');
            $t->unique(['organization_id', 'group_id']);
        });
        StrictSchema::harden('auth_student_password_groups');
        StrictSchema::comment('auth_student_password_groups');

        Schema::create('account_student_password_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->index();
            $t->string('number_hash', 64);
            $t->string('token_hash', 64)->unique();
            $t->integer('attempts')->default(0);
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('expires_at')->index();
            $t->timestamp('created_at');
        });
        StrictSchema::harden('account_student_password_requests', ['account_student_password_requests_attempts_check' => '"attempts" >= 0']);
        StrictSchema::comment('account_student_password_requests');

        Schema::create('account_student_password_resets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('account_id', 64)->index();
            $t->string('confirmed_by_id', 64)->nullable()->index();
            $t->timestamp('confirmed_at');
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('reported_at')->nullable()->index();
        });
        StrictSchema::harden('account_student_password_resets', [
            'account_student_password_resets_person_check' => '"confirmed_by_id" is null or "confirmed_by_id" <> "account_id"',
        ]);
        StrictSchema::comment('account_student_password_resets');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_student_password_resets');
        Schema::dropIfExists('account_student_password_requests');
        Schema::dropIfExists('auth_student_password_groups');
    }
};
