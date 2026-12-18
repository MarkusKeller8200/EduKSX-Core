<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Plattformrollen im lokalen Betrieb und Vorschläge aus der Übernahme bestehender Rollen
 * (docs/KONZEPT-ROLLEN.md E82, E83; Architektur KONZEPT-ROLLEN RO9, RO10; #292).
 *
 * `access_platform_assignments`: je Zeile eine Plattformrolle (Modulrolle im Kontext der Plattform) für ein Konto oder
 * Servicekonto, ohne Organisation und ohne Geltungsbereich, immer befristet (höchstens 12 Monate, E41). Getrennt von
 * `access_assignments`: kein Weg aus dem einen Kontext in den anderen (R45).
 *
 * `access_role_proposals`: je Zeile ein Vorschlag aus einer bisherigen Rolle; wirksam wird nichts von selbst. Ohne
 * Organisation ist es ein Vorschlag für eine Plattformrolle.
 *
 * Konten ohne Fremdschlüssel – sie gehören dem Modul. Nur technische Referenzen, keine Namen.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_platform_assignments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('actor', 10);
            $t->string('subject', 255);
            $t->string('role', 100);
            $t->timestamp('valid_from');
            $t->timestamp('valid_until');
            $t->string('state', 12)->default('requested');
            $t->string('reference', 50)->nullable();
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
            $t->index(['subject', 'state'], 'access_platform_assignments_subject_index');
            $t->index(['role', 'state'], 'access_platform_assignments_role_index');
        });
        StrictSchema::harden('access_platform_assignments', [
            'access_platform_assignments_actor_check' => "\"actor\" in ('person', 'service')",
            'access_platform_assignments_state_check' => "\"state\" in ('requested', 'active', 'rejected', 'suspended', 'revoked')",
            'access_platform_assignments_validity_check' => '"valid_until" > "valid_from"',
            'access_platform_assignments_subject_check' => 'length("subject") between 1 and 255',
            // zweite Person: nie die antragstellende, nie die begünstigte (E41); der Installationsbefehl trägt die Auftragsreferenz
            'access_platform_assignments_decider_check' => '"decided_by_id" is null or "state" = \'rejected\' or ("decided_by_id" <> "requested_by_id" and "decided_by_id" <> "subject")',
            'access_platform_assignments_decided_check' => '("decided_by_id" is null) = ("decided_at" is null)',
            'access_platform_assignments_second_check' => '"state" in (\'requested\', \'rejected\') or "decided_by_id" is not null or ("requested_by_id" = \'system\' and "reference" is not null)',
            'access_platform_assignments_ended_check' => '("state" = \'revoked\') = ("ended_at" is not null)',
        ]);
        StrictSchema::comment('access_platform_assignments');

        Schema::create('access_role_proposals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable();
            $t->string('subject', 255);
            $t->string('previous_role', 100)->nullable();
            $t->string('role', 100);
            $t->string('state', 12)->default('open');
            $t->string('reference', 50);
            $t->uuid('assignment_id')->nullable();
            $t->string('decided_by_id', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('created_at');
            $t->string('created_by_id', 255)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 255)->nullable();
            $t->index(['organization_id', 'state'], 'access_role_proposals_state_index');
            $t->index(['subject', 'role'], 'access_role_proposals_subject_index');
        });
        StrictSchema::harden('access_role_proposals', [
            'access_role_proposals_state_check' => "\"state\" in ('open', 'confirmed', 'rejected', 'expired')",
            'access_role_proposals_subject_check' => 'length("subject") between 1 and 255',
            'access_role_proposals_decided_check' => '("state" in (\'confirmed\', \'rejected\')) = ("decided_by_id" is not null)',
            'access_role_proposals_decided_at_check' => '("state" = \'open\') = ("decided_at" is null)',
            'access_role_proposals_assignment_check' => '("state" = \'confirmed\') = ("assignment_id" is not null)',
            // die bisherige Rolle bleibt nur, solange der Vorschlag offen ist (Datenminimierung)
            'access_role_proposals_previous_check' => '("state" = \'open\') = ("previous_role" is not null)',
            // niemand bestätigt den Vorschlag für sich selbst
            'access_role_proposals_own_check' => '"state" <> \'confirmed\' or "decided_by_id" <> "subject"',
        ]);
        StrictSchema::comment('access_role_proposals');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_role_proposals');
        Schema::dropIfExists('access_platform_assignments');
    }
};
