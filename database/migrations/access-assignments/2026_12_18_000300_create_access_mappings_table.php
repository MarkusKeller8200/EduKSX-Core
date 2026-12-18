<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Versionen der anpassbaren Zuordnung Funktionsrolle → Modulrollen je Organisation
 * (docs/KONZEPT-ROLLEN.md «Veröffentlichung von Berechtigungskonfigurationen», R39, R40; Etappe 2c, #157) für Module
 * ohne Ident. Je Zeile eine Version: Inhalt (nur die Abweichung von der Vorlage), Basisversion, Fingerabdruck und
 * Zustand (Entwurf, validiert, zur Freigabe, genehmigt, veröffentlicht, abgelehnt, abgelöst). Höchstens eine
 * veröffentlichte Version je Organisation. Keine Personendaten ausser den Konten, die den Schritt taten.
 * Hauptobjekt mit Geltungsbereich Organisation (A3a).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_mappings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->integer('version');
            $t->integer('base_version');
            $t->json('content');
            $t->char('fingerprint', 64);
            $t->char('manifest', 64)->nullable();
            $t->string('state', 12)->default('draft');
            $t->boolean('needs_approval')->default(true);
            $t->string('approved_by_id', 255)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();
            $t->integer('lock_version')->default(0);
            $t->unique(['organization_id', 'version'], 'access_mappings_version_unique');
            $t->index(['organization_id', 'state'], 'access_mappings_state_index');
        });
        StrictSchema::harden('access_mappings', [
            'access_mappings_state_check' => "\"state\" in ('draft', 'validated', 'submitted', 'approved', 'published', 'rejected', 'superseded')",
            'access_mappings_version_check' => '"version" >= 1 and "base_version" >= 0 and "base_version" < "version"',
            'access_mappings_fingerprint_check' => 'length("fingerprint") = 64',
            'access_mappings_approval_flag_check' => '"needs_approval" in (0, 1)',
            'access_mappings_approved_check' => '("approved_by_id" is null) = ("approved_at" is null)',
            'access_mappings_approver_check' => '"approved_by_id" is null or "approved_by_id" <> "created_by_id"',
            'access_mappings_published_check' => '("state" in (\'published\', \'superseded\')) = ("published_at" is not null)',
            'access_mappings_release_check' => '"state" not in (\'approved\', \'published\', \'superseded\') or "manifest" is not null',
        ]);
        StrictSchema::comment('access_mappings');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_mappings');
    }
};
