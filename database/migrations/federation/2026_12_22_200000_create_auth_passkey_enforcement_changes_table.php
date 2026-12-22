<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Stand der Passkey-Durchsetzung für Konten aus Ident (KONZEPT-ANMELDUNG §3d PM6, PD3; #396, #413). Nur
 * anhängen; die letzte Zeile gilt, ohne Zeile gilt `off`. Keine Konto-ID: wer geschaltet hat, steht nur im
 * Sicherheitsprotokoll. Aufbewahrung 1 Jahr, die geltende Zeile bleibt.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_passkey_enforcement_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('stage', 5);
            $t->string('reason', 15);
            $t->timestamp('changed_at', 6)->index('auth_passkey_enforcement_changed_index');
        });
        StrictSchema::harden('auth_passkey_enforcement_changes', [
            'auth_passkey_enforcement_stage_check' => '"stage" in (\'off\', \'ready\', \'on\')',
            'auth_passkey_enforcement_reason_check' => '"reason" in (\'admin\', \'command\', \'ready_expired\', \'mode_local\')',
        ]);
        StrictSchema::comment('auth_passkey_enforcement_changes');
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_passkey_enforcement_changes');
    }
};
