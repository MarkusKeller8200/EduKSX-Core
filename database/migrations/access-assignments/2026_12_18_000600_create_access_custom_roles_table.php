<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: eigene Rollen einer Schule (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule», R4, S10;
 * Etappe 2c, #157) für Module ohne Ident. Je Zeile eine Rolle `org.<bereich>.<rolle>` mit genau einer Elternrolle
 * und einem Anzeigenamen. Archivierte Rollen bleiben stehen: Der Schlüssel wird nie neu vergeben, damit ältere
 * Zuweisungen und Protokolleinträge nachvollziehbar bleiben. Keine Personendaten ausser den Konten, die den Schritt
 * taten. Hauptobjekt mit Geltungsbereich Organisation (A3a).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_custom_roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('key', 120);
            $t->string('parent', 120);
            $t->string('name', 100);
            $t->timestamp('archived_at')->nullable();
            $t->string('archived_by_id', 255)->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();
            $t->integer('lock_version')->default(0);
            $t->unique(['organization_id', 'key'], 'access_custom_roles_key_unique');
            $t->index(['organization_id', 'parent'], 'access_custom_roles_parent_index');
        });
        StrictSchema::harden('access_custom_roles', [
            'access_custom_roles_key_check' => "\"key\" like 'org.%'",
            'access_custom_roles_parent_check' => '"parent" <> "key"',
            'access_custom_roles_name_check' => 'length("name") >= 1',
            'access_custom_roles_archived_check' => '("archived_at" is null) = ("archived_by_id" is null)',
        ]);
        StrictSchema::comment('access_custom_roles');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_custom_roles');
    }
};
