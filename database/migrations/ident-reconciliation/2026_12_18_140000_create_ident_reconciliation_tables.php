<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Bestandsabgleich mit Ident (EduKSX-Architektur docs/KONZEPT-BESTANDSABGLEICH.md, #310).
 *
 * - `ident_reconciliation_marks`: Vermerk aus Schritt 1 je Konto (Organisation = Null-UUID, Status `unknown`) bzw. je
 *   Zugehörigkeit (`removed`, `unassigned`). Abschliessende Feldliste: Konto-ID, Organisation, Status, Stand-Kennung von
 *   Ident, Lauf, erster Lauf mit dieser Abweichung, Merker «neu zählen» (Verwerfen, BA16). Kein Subjekt, kein Name.
 *   Gelöscht beim Aufheben, mit Schritt 2, mit dem Konto und wenn die Verknüpfung fehlt (Auflage C1).
 * - `ident_reconciliation_runs`: je Lauf Zeitpunkte, Ergebnis, Stand-Kennung und Zahlen; bei gehaltener Notbremse die
 *   Zahlen je Organisation und Status (BA16, Auflage C5), nie Konten. Gelöscht nach 1 Jahr.
 * - `ident_reconciliation_settings`: eine Zeile mit den Schwellen der Notbremse (BA7) und dem offenen Pflichtlauf nach
 *   dem Zurückspielen (§4.2).
 *
 * Hilfstabellen nach A3a ohne Fremdschlüssel (Kontomodell im Modul, Entscheid D). Sie kommen nie aus einer Sicherung
 * (BackupRestore::KEEP). Veröffentlicht mit php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ident_reconciliation_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->uuid('organization_id');
            $t->string('status', 12);
            $t->uuid('state_id');
            $t->uuid('run_id');
            $t->timestamp('first_seen_at');
            $t->boolean('recount')->default(false);
            $t->timestamps();
            $t->unique(['account_id', 'organization_id'], 'ident_reconciliation_marks_scope_unique');
            $t->index('first_seen_at', 'ident_reconciliation_marks_seen_index');
        });
        StrictSchema::harden('ident_reconciliation_marks', [
            'ident_reconciliation_marks_account_check' => 'length("account_id") between 1 and 64',
            'ident_reconciliation_marks_status_check' => '"status" in (\'unknown\', \'removed\', \'unassigned\')',
        ]);
        StrictSchema::comment('ident_reconciliation_marks');

        Schema::create('ident_reconciliation_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->boolean('mandatory')->default(false);
            $t->string('result', 16);
            $t->string('reason', 20)->nullable();
            $t->uuid('state_id')->nullable();
            $t->unsignedInteger('pairs')->default(0);
            $t->unsignedInteger('active')->default(0);
            $t->unsignedInteger('unassigned')->default(0);
            $t->unsignedInteger('removed')->default(0);
            $t->unsignedInteger('unknown')->default(0);
            $t->unsignedInteger('new_unknown')->default(0);
            $t->unsignedInteger('new_removed')->default(0);
            $t->unsignedInteger('suspended')->default(0);
            $t->unsignedInteger('released')->default(0);
            $t->unsignedInteger('executed')->default(0);
            $t->unsignedInteger('failed')->default(0);
            $t->unsignedInteger('without_membership')->default(0);
            $t->json('held_counts')->nullable();
            $t->string('decision', 12)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->index('started_at', 'ident_reconciliation_runs_started_index');
        });
        StrictSchema::harden('ident_reconciliation_runs', [
            'ident_reconciliation_runs_result_check' => '"result" in (\'running\', \'ok\', \'held\', \'state_changed\', \'failed\')',
            'ident_reconciliation_runs_decision_check' => '"decision" is null or "decision" in (\'released\', \'discarded\', \'superseded\')',
        ]);
        StrictSchema::comment('ident_reconciliation_runs');

        Schema::create('ident_reconciliation_settings', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->unsignedInteger('unknown_count');
            $t->decimal('unknown_percent', 5, 2);
            $t->unsignedInteger('removed_count');
            $t->decimal('removed_percent', 5, 2);
            $t->timestamp('restore_pending_at')->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('ident_reconciliation_settings', [
            'ident_reconciliation_settings_single_check' => '"id" = 1',
        ]);
        StrictSchema::comment('ident_reconciliation_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('ident_reconciliation_settings');
        Schema::dropIfExists('ident_reconciliation_runs');
        Schema::dropIfExists('ident_reconciliation_marks');
    }
};
