<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Notfallzugriff des Plattformbetriebs im neuen Rollenmodell (docs/KONZEPT-ROLLEN.md R8, E42, E79, F90;
 * #316). Je Zeile ein Notfallzugriff eines Plattformkontos auf einzelne Rechte einer Organisation, höchstens 60 Minuten,
 * mit Sichtung durch ISV oder Datenschutz. Nur technische Referenzen, keine Namen, kein Freitext; die Auftragsreferenz
 * ist ein Verweis ohne Leerzeichen. Die Zeile bleibt bis zur Sichtung und danach 5 Jahre ab Ende (Kategorie
 * `emergency`), ausser ein Halt nennt sie.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_emergency_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('subject', 255);
            $t->json('abilities');
            $t->string('cause', 20);
            $t->string('reference', 100);
            $t->timestamp('started_at');
            $t->timestamp('ends_at');
            $t->timestamp('ended_at')->nullable();
            $t->string('end_kind', 10)->nullable();
            $t->date('review_due_on')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('reviewed_by_id', 255)->nullable();
            $t->string('review_result', 20)->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();

            $t->index(['organization_id', 'subject', 'ended_at'], 'access_emergency_grants_running_idx');
            $t->index(['review_due_on', 'reviewed_at'], 'access_emergency_grants_review_idx');
        });
        StrictSchema::harden('access_emergency_grants', [
            'access_emergency_grants_subject_check' => 'length("subject") between 1 and 255',
            'access_emergency_grants_cause_check' => "\"cause\" in ('incident', 'outage', 'data_recovery', 'support_request')",
            // Ende nach Beginn; die höchstens 60 Minuten setzt EmergencyGrants::start() durch (Q5)
            'access_emergency_grants_window_check' => '"ends_at" > "started_at"',
            'access_emergency_grants_end_check' => '("ended_at" is null) = ("end_kind" is null)',
            'access_emergency_grants_end_kind_check' => '"end_kind" is null or "end_kind" in (\'ended\', \'expired\', \'revoked\')',
            'access_emergency_grants_due_check' => '("ended_at" is null) = ("review_due_on" is null)',
            'access_emergency_grants_review_check' => '("reviewed_at" is null) = ("review_result" is null) and ("reviewed_at" is null) = ("reviewed_by_id" is null)',
            'access_emergency_grants_result_check' => '"review_result" is null or "review_result" in (\'appropriate\', \'not_appropriate\', \'unclear\')',
            // nie durch das auslösende Konto gesichtet (Q1), nur nach dem Ende
            'access_emergency_grants_reviewer_check' => '"reviewed_by_id" is null or ("reviewed_by_id" <> "subject" and "ended_at" is not null)',
        ]);
        // je Konto und Organisation höchstens ein laufender Zugriff, auch bei gleichzeitigen Starts (Q5)
        DB::statement('create unique index "access_emergency_grants_running_unique" on "access_emergency_grants" ("organization_id", "subject") where "ended_at" is null');
        StrictSchema::comment('access_emergency_grants');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_emergency_grants');
    }
};
