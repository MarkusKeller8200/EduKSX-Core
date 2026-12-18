<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Auskunft zu zweit aus dem Sicherheitsprotokoll der Plattform (Architektur KONZEPT-ROLLEN §8d, RO16 PP6;
 * #343). Fehlt eine dritte Person mit der Rolle «Informationssicherheit der Plattform», stellt eine Person des
 * Plattformbetriebs die Auskunft an, eine zweite bestätigt. Die Zeile lebt nur bis zur Bestätigung, Ablehnung oder
 * höchstens 24 Stunden (dann gelöscht, Auflage G3). Kein freier Text, nur technische Referenzen.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_platform_audit_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account', 255);
            $t->string('case_number', 50);
            $t->string('requested_by', 255);
            $t->timestamp('created_at');
            $t->timestamp('expires_at');
            $t->index('expires_at', 'access_platform_audit_requests_expires_index');
        });
        StrictSchema::harden('access_platform_audit_requests', [
            'access_platform_audit_requests_account_check' => 'length("account") between 1 and 255',
            'access_platform_audit_requests_expiry_check' => '"expires_at" > "created_at"',
        ]);
        StrictSchema::comment('access_platform_audit_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_platform_audit_requests');
    }
};
