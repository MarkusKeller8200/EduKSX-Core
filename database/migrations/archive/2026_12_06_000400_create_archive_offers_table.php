<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Archivangebote «anbieten, dann löschen» (DB-Standard B3, DB-E20; KONZEPT-DATENSCHUTZ-ZH §5, #62).
 * Hauptobjekt nach A3a; keine Personendaten ausser Konto-IDs, die Unterlagen selbst liegen nur im Paket.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-archive-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archive_offers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('kind', 60);
            $t->string('subject_type', 120);
            $t->json('subject_ids');
            $t->string('status', 20)->default('offered');
            $t->string('package_path', 255)->nullable();
            $t->string('package_checksum', 64);
            $t->integer('file_count');
            $t->timestamp('offered_at');
            $t->timestamp('reminded_at')->nullable();
            $t->integer('reminder_count')->default(0);
            $t->string('decided_by_id', 64)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 200)->nullable();
            $t->timestamp('deleted_records_at')->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 64)->nullable();
            $t->integer('lock_version')->default(0);
            $t->index(['status', 'offered_at'], 'archive_offers_status_index');
        });
        StrictSchema::harden('archive_offers', [
            'archive_offers_status_check' => "\"status\" in ('offered', 'taken_over', 'not_archival')",
            'archive_offers_decided_check' => '("status" = \'offered\') = ("decided_at" is null)',
            'archive_offers_checksum_check' => 'length("package_checksum") = 64',
        ]);
        StrictSchema::comment('archive_offers');
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_offers');
    }
};
