<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: leichte Stufe der Vergabe für fachliche Plattformrollen (docs/KONZEPT-ROLLEN.md E87, E88; Architektur
 * KONZEPT-ROLLEN RO13; #326). Bestehende Zeilen bleiben in der Stufe `standard` (E41, zweite Person).
 *
 * - `tier`: `standard` (E41) oder `light` (fachliche Plattformrolle: eine Person mit dem Plattformrecht der
 *   Rechteverwaltung vergibt, ohne zweite Person; nur an Personen, nie an sich selbst).
 * - `sighted_at`, `sighted_by_id`: Der Plattformbetrieb hat die Vergabe nachträglich gesichtet (FP6); nie die Person,
 *   die vergeben hat, und nie die begünstigte.
 *
 * Die Regel der zweiten Person (`decider_check`) gilt weiter für `standard`; für `light` verlangt sie nur, dass
 * niemand sich selbst vergibt. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_platform_assignments') || Schema::hasColumn('access_platform_assignments', 'tier')) {
            return;
        }
        StrictSchema::addColumns('access_platform_assignments', function (Blueprint $t) {
            $t->string('tier', 10)->default('standard');
            $t->timestamp('sighted_at')->nullable();
            $t->string('sighted_by_id', 255)->nullable();
        }, [
            'tier' => ['access_platform_assignments_tier_check', "\"tier\" in ('standard', 'light')"],
            'sighted_by_id' => ['access_platform_assignments_sighted_check', '("sighted_at" is null) = ("sighted_by_id" is null)'],
        ]);
        StrictSchema::replaceChecks('access_platform_assignments', [
            // zweite Person (E41): nie die antragstellende, nie die begünstigte; leichte Stufe (E88): nie die begünstigte
            'access_platform_assignments_decider_check' => '"decided_by_id" is null or "state" = \'rejected\' or ("decided_by_id" <> "subject" and ("decided_by_id" <> "requested_by_id" or "tier" = \'light\'))',
            // leichte Stufe: nur Personen, nie durch das System, nie an sich selbst (FP3, FP8)
            'access_platform_assignments_light_check' => '"tier" <> \'light\' or ("actor" = \'person\' and "requested_by_id" <> \'system\' and "requested_by_id" <> "subject")',
            // gesichtet nie von der Person, die vergeben hat, und nie von der begünstigten (FP6)
            'access_platform_assignments_sighter_check' => '"sighted_by_id" is null or ("tier" = \'light\' and "sighted_by_id" <> "requested_by_id" and "sighted_by_id" <> "subject")',
        ]);
        StrictSchema::comment('access_platform_assignments');
    }

    public function down(): void
    {
        // Die Spalten tragen den Stand der Vergaben und bleiben.
    }
};
