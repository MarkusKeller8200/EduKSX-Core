<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Löschung wartet bei eingeschränkter Bearbeitung (EduKSX-Architektur DB-Standard B13 EB6 a–g, DB-E38; #523).
 *
 * - `processing_restrictions`: Ablauf der Löschfrist, sobald das Modul danach fragt, und der offene Antrag, die Überprüfung nach
 *   Fristablauf zu verschieben (zweite Person).
 * - `processing_restriction_graces`: je aufgehobener Einschränkung eines Datensatzes die einmalige Nachfrist von 30 Tagen. Ohne Konten,
 *   entfernt mit dem Datensatz oder durch den täglichen Lauf.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-processing-restriction-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('processing_restrictions') && ! Schema::hasColumn('processing_restrictions', 'deletion_due_on')) {
            StrictSchema::addColumns('processing_restrictions', function (Blueprint $t) {
                $t->date('deletion_due_on')->nullable();
                $t->date('extension_on')->nullable();
                $t->string('extension_reason', 40)->nullable();
                $t->string('extension_requested_by_id', 255)->nullable();
                $t->timestamp('extension_requested_at')->nullable();
            }, ['extension_reason' => ['processing_restrictions_extension_reason_check', '"extension_reason" is null or length("extension_reason") between 1 and 40']]);
        }
        if (! Schema::hasTable('processing_restriction_graces')) {
            Schema::create('processing_restriction_graces', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('organization_id');
                $t->string('resource', 100);
                $t->string('record_id', 255);
                $t->json('case_refs');
                $t->date('lifted_on');
                $t->date('deletion_due_on')->nullable();
                $t->smallInteger('remaining_days');
                $t->date('ends_on')->nullable();
                $t->timestamps();
                $t->unique(['organization_id', 'resource', 'record_id'], 'processing_restriction_graces_record_unique');
                $t->index(['lifted_on'], 'processing_restriction_graces_lifted_index');
            });
            StrictSchema::harden('processing_restriction_graces', [
                'processing_restriction_graces_resource_check' => 'length("resource") between 1 and 100',
                'processing_restriction_graces_record_check' => 'length("record_id") between 1 and 255',
                'processing_restriction_graces_days_check' => '"remaining_days" between -1 and 30',
                'processing_restriction_graces_end_check' => '"ends_on" is null or "deletion_due_on" is not null',
            ]);
            StrictSchema::comment('processing_restriction_graces');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('processing_restriction_graces');
        if (Schema::hasColumn('processing_restrictions', 'deletion_due_on')) {
            foreach (['deletion_due_on', 'extension_on', 'extension_reason', 'extension_requested_by_id', 'extension_requested_at'] as $column) {
                Schema::table('processing_restrictions', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
