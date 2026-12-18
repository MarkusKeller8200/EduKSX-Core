<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: freigegebener Stand des Berechtigungsmanifests je Organisation (docs/KONZEPT-ROLLEN.md «Lebenszyklus
 * eines Moduls», R28, R29, E39, E46; Etappe 2c, #157) für Module ohne Ident. Je Zeile ein Stand: Modulrolle → Rechte
 * mit Fingerabdruck, die Einstellung «normale Rechte von selbst freigeben» und der Zustand (beantragt, aktiv,
 * abgelehnt, abgelöst). Höchstens ein aktiver Stand je Organisation. Keine Personendaten ausser den Konten, die
 * den Schritt taten. Hauptobjekt mit Geltungsbereich Organisation (A3a).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_manifest_releases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->json('snapshot');
            $t->boolean('auto_release')->default(false);
            $t->string('state', 12)->default('requested');
            $t->string('requested_by_id', 255);
            $t->string('decided_by_id', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('reference', 50)->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();
            $t->integer('lock_version')->default(0);
            $t->index(['organization_id', 'state'], 'access_manifest_releases_state_index');
        });
        StrictSchema::harden('access_manifest_releases', [
            'access_manifest_releases_state_check' => "\"state\" in ('requested', 'active', 'rejected', 'superseded')",
            'access_manifest_releases_auto_flag_check' => '"auto_release" in (0, 1)',
            'access_manifest_releases_decided_check' => '("decided_by_id" is null) = ("decided_at" is null)',
            'access_manifest_releases_decider_check' => '"decided_by_id" is null or "decided_by_id" <> "requested_by_id"',
        ]);
        StrictSchema::comment('access_manifest_releases');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_manifest_releases');
    }
};
