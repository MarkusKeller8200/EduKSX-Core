<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: lokale Zuweisungen neben Ident (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8h; docs/KONZEPT-ROLLEN.md E108;
 * #442).
 *
 * - `dormant_at`, `dormant_reason` an beiden Zuweisungstabellen: Die Zuweisung ruht und wirkt in keiner Sitzung (MX6).
 *   Zurück kommt sie nur als neue Vergabe durch eine andere Person (`Access\DormantAssignments`).
 * - Stufe `emergency` an der Plattformzuweisung: feste Rolle eines Notfallkontos, nur per Befehl (MX10).
 * - `access_rest_register`: eine Zeile, welche Zeile des Ruheregisters die Datenbank kennt und ob der Pflichtlauf nach
 *   dem Zurückspielen offen ist (MX6). Sie kommt mit der Sicherung zurück, daran erkennt der Core den Rückstand.
 * - `access_ident_transitions`: seit wann Ident eine Organisation führt (MX9) bzw. seit wann das Modul an Ident
 *   angeschlossen ist (Null-UUID, MX7). Der Beginn bleibt, damit eine Frist nie neu startet. Hilfstabelle nach A3a, ohne
 *   Personendaten.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_assignments', 'access_platform_assignments'] as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'dormant_at')) {
                continue;
            }
            StrictSchema::addColumns($table, function (Blueprint $t) {
                $t->timestamp('dormant_at')->nullable();
                $t->string('dormant_reason', 20)->nullable();
            }, [
                'dormant_reason' => [$table.'_dormant_check', "(\"dormant_at\" is null) = (\"dormant_reason\" is null) and (\"dormant_reason\" is null or \"dormant_reason\" in ('linked', 'organization', 'platform', 'mode', 'register'))"],
            ]);
            StrictSchema::comment($table);
        }
        if (Schema::hasColumn('access_platform_assignments', 'tier')) {
            StrictSchema::replaceChecks('access_platform_assignments', [
                // feste Rolle der Notfallkonten: nur Personen, nur durch den Befehl (MX10)
                'access_platform_assignments_tier_check' => "\"tier\" in ('standard', 'light', 'emergency')",
                'access_platform_assignments_emergency_check' => '"tier" <> \'emergency\' or ("actor" = \'person\' and "requested_by_id" = \'system\')',
            ]);
        }
        if (! Schema::hasTable('access_rest_register')) {
            Schema::create('access_rest_register', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                $t->string('position', 64)->nullable();
                $t->timestamp('pending_at')->nullable();
                $t->string('pending_reason', 10)->nullable();
                $t->timestamps();
            });
            StrictSchema::harden('access_rest_register', ['access_rest_register_single_check' => '"id" = 1',
                'access_rest_register_pending_check' => "(\"pending_at\" is null) = (\"pending_reason\" is null) and (\"pending_reason\" is null or \"pending_reason\" in ('restored', 'rested'))"]);
            StrictSchema::comment('access_rest_register');
        }
        if (Schema::hasTable('access_ident_transitions')) {
            return;
        }
        Schema::create('access_ident_transitions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->unique();
            $t->uuid('ident_organization_id')->nullable();
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('access_ident_transitions');
        StrictSchema::comment('access_ident_transitions');
    }

    public function down(): void
    {
        // Ruhende Zuweisungen dürfen mit einem Rückbau nicht wieder wirken: Spalten und Tabelle bleiben.
    }
};
