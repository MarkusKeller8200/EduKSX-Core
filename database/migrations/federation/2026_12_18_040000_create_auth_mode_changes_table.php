<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Wechsel des Anmeldemodus `auth.mode` (KONZEPT-ANMELDUNG §2; Core #189). Nur anhängen; die letzte Zeile ist
 * der geltende Modus, ohne Zeile gilt `local`. Keine Konto-ID (Auflage 8 der Datenschutzprüfung): wer umgeschaltet hat,
 * steht nur im Sicherheitsprotokoll. Aufbewahrung 1 Jahr, die Zeilen des laufenden Modus bleiben (Entscheid 18.12.2026).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_mode_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('mode', 10);
            $t->string('provider', 40)->nullable();
            $t->string('reason', 10);
            $t->timestamp('changed_at', 6)->index('auth_mode_changes_changed_index');
        });
        StrictSchema::harden('auth_mode_changes', [
            'auth_mode_changes_mode_check' => '"mode" in (\'local\', \'federated\', \'mixed\')',
            'auth_mode_changes_reason_check' => '"reason" in (\'probe\', \'step_up\', \'command\')',
            'auth_mode_changes_provider_check' => '("mode" = \'local\') = ("provider" is null)',
        ]);
        StrictSchema::comment('auth_mode_changes');
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_mode_changes');
    }
};
