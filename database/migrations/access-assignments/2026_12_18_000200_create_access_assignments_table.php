<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: lokale Zuweisungen (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», Etappe 2b, #156) für Module ohne
 * Ident. Je Zeile eine Zuweisung an ein Konto oder Servicekonto in genau einer Organisation, mit Geltungsbereichen,
 * Gültigkeit (UTC, Ende exklusiv), Grundlage und Zustand (beantragt, aktiv, abgelehnt, gesperrt, entzogen). Konten
 * ohne Fremdschlüssel – sie gehören dem Modul. Nur technische Referenzen, keine Namen. Hauptobjekt mit
 * Geltungsbereich Organisation (A3a).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('actor', 10);
            $t->string('subject', 255);
            $t->string('function_role', 100)->nullable();
            $t->json('module_roles')->nullable();
            $t->json('scopes');
            $t->timestamp('valid_from');
            $t->timestamp('valid_until')->nullable();
            $t->string('basis', 200)->nullable();
            $t->string('substitute_for', 255)->nullable();
            $t->uuid('delegated_from')->nullable();
            $t->string('state', 12)->default('requested');
            $t->boolean('sensitive')->default(false);
            $t->string('requested_by_id', 255);
            $t->string('decided_by_id', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('ended_by_id', 255)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('review_reported_at')->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();
            $t->integer('lock_version')->default(0);
            $t->index(['organization_id', 'subject', 'state'], 'access_assignments_subject_index');
            $t->index(['organization_id', 'function_role', 'state'], 'access_assignments_role_index');
        });
        StrictSchema::harden('access_assignments', [
            'access_assignments_actor_check' => "\"actor\" in ('person', 'service')",
            'access_assignments_state_check' => "\"state\" in ('requested', 'active', 'rejected', 'suspended', 'revoked')",
            'access_assignments_role_check' => '("actor" = \'person\') = ("function_role" is not null)',
            'access_assignments_module_roles_check' => '("actor" = \'service\') = ("module_roles" is not null)',
            'access_assignments_validity_check' => '"valid_until" is null or "valid_until" > "valid_from"',
            'access_assignments_subject_check' => 'length("subject") between 1 and 255',
            'access_assignments_decider_check' => '"decided_by_id" is null or "state" = \'rejected\' or ("decided_by_id" <> "requested_by_id" and "decided_by_id" <> "subject")',
            'access_assignments_decided_check' => '("decided_by_id" is null) = ("decided_at" is null)',
            'access_assignments_own_check' => '"state" in (\'requested\', \'rejected\') or "requested_by_id" <> "subject" or "decided_by_id" is not null',
            'access_assignments_sensitive_flag_check' => '"sensitive" in (0, 1)',
            'access_assignments_sensitive_check' => '"state" in (\'requested\', \'rejected\') or not "sensitive" or "decided_by_id" is not null',
            'access_assignments_ended_check' => '("state" = \'revoked\') = ("ended_at" is not null)',
        ]);
        StrictSchema::comment('access_assignments');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_assignments');
    }
};
