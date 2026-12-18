<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: eingeschränkte Bearbeitung (docs/KONZEPT-ROLLEN.md E84; Architektur DB-Standard B13 EB1–EB8; #318).
 * Je Zeile ein eingeschränkter Datensatz eines Moduls: Ressource, technische ID, Geschäftsnummer und Termin der
 * Überprüfung, dazu ein offener Antrag auf Aufheben. Mit dem Aufheben wird die Zeile gelöscht; der Nachweis steht im
 * Sicherheitsprotokoll. Hilfstabelle ohne Fachdaten und ohne Namen; Konten ohne Fremdschlüssel (sie gehören dem Modul).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-processing-restriction-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('processing_restrictions')) {
            return;
        }
        Schema::create('processing_restrictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('resource', 100);
            $t->string('record_id', 255);
            $t->string('case_ref', 100);
            $t->date('review_on');
            $t->timestamp('review_reported_at')->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->string('restricted_by_id', 255)->nullable();
            $t->string('lift_requested_by_id', 255)->nullable();
            $t->timestamp('lift_requested_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'resource', 'record_id'], 'processing_restrictions_record_unique');
            $t->index(['organization_id', 'lift_requested_at'], 'processing_restrictions_lift_index');
            $t->index(['review_on'], 'processing_restrictions_review_index');
        });
        StrictSchema::harden('processing_restrictions', [
            'processing_restrictions_resource_check' => 'length("resource") between 1 and 100',
            'processing_restrictions_record_check' => 'length("record_id") between 1 and 255',
            'processing_restrictions_case_check' => 'length("case_ref") between 1 and 100',
            'processing_restrictions_lift_check' => '"lift_requested_by_id" is null or "lift_requested_at" is not null',
            'processing_restrictions_escalated_check' => '"escalated_at" is null or "review_reported_at" is not null',
        ]);
        StrictSchema::comment('processing_restrictions');
    }

    public function down(): void
    {
        Schema::dropIfExists('processing_restrictions');
    }
};
