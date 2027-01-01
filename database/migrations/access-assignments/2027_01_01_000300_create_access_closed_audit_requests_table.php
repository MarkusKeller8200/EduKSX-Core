<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Auskunft und Herausgabe aus dem Protokoll einer gelöschten Organisation ohne Weisung, zu zweit (#437, KONZEPT-ROLLEN
 * §8g AI8). Höchstens 24 Stunden bis zur Bestätigung, danach gelöscht.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_closed_audit_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('kind', 10);
            $t->string('account', 255)->nullable();
            $t->string('case_number', 50);
            $t->string('requested_by', 255);
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->index();
        });
        StrictSchema::harden('access_closed_audit_requests', [
            'access_closed_audit_requests_kind_check' => '"kind" in (\'disclosure\', \'handover\')',
            'access_closed_audit_requests_account_check' => '("kind" = \'disclosure\') = ("account" is not null)',
            'access_closed_audit_requests_expiry_check' => '"expires_at" > "created_at"',
        ]);
        StrictSchema::comment('access_closed_audit_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_closed_audit_requests');
    }
};
