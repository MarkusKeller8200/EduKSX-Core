<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: lokaler Sperr- und Sicherheitsversionsstand (docs/KONZEPT-ROLLEN.md «Claim und Entzug», R18, R38, E52;
 * #148). Kopie des Stands, den Ident führt (bzw. im lokalen Betrieb der lokale Baustein schreibt): je Organisation die
 * Sicherheitsversion und der letzte Abgleich, je Eintrag eine Sperre oder ein Entzug. Hilfstabellen nach A3a; nur
 * technische IDs (Konto-ID, Zuweisungs-ID, Rollenschlüssel), keine Namen, keine Fachdaten.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-state-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_states', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->unique();
            $t->bigInteger('security_version')->default(0);
            $t->string('configuration_version', 100)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamp('gap_at')->nullable();
            $t->timestamp('purge_at')->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('access_states', [
            'access_states_version_check' => '"security_version" >= 0',
        ]);
        StrictSchema::comment('access_states');

        Schema::create('access_state_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->string('kind', 20);
            $t->string('entry_id', 255);
            $t->string('effect', 10);
            $t->bigInteger('security_version');
            $t->timestamp('effective_at')->nullable();
            $t->timestamp('purge_at')->nullable();
            $t->timestamps();
            $t->unique(['organization_id', 'kind', 'entry_id'], 'access_state_entries_unique');
        });
        StrictSchema::harden('access_state_entries', [
            'access_state_entries_kind_check' => "\"kind\" in ('account', 'assignment', 'role', 'guest_session', 'configuration', 'module')",
            'access_state_entries_effect_check' => "\"effect\" in ('locked', 'unlocked', 'revoked', 'replaced')",
            'access_state_entries_replaced_check' => '("kind" = \'configuration\') = ("effect" = \'replaced\')',
            'access_state_entries_version_check' => '"security_version" >= 1',
            'access_state_entries_id_check' => 'length("entry_id") between 1 and 255',
        ]);
        StrictSchema::comment('access_state_entries');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_state_entries');
        Schema::dropIfExists('access_states');
    }
};
