<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Beobachtung der Konfiguration für die Sperrfrist des Schulpräsidiums (docs/KONZEPT-ROLLEN.md E101,
 * F100 c; #340). Der Schalter `eduksx.access_mappings.enabled` und das Manifest des Moduls sind Konfiguration ohne
 * Zeitstempel; ein Wechsel kann das Recht `<ressource>.restrict_processing` entziehen. Der tägliche Lauf und jede
 * Bestätigung durch das Schulpräsidium halten hier den Stand und den Zeitpunkt des letzten Wechsels fest. Eine Zeile
 * für das ganze Modul; keine Personendaten, keine Organisation.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-processing-restriction-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('processing_restriction_watch')) {
            return;
        }
        Schema::create('processing_restriction_watch', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->boolean('mappings_enabled');
            $t->timestamp('mappings_switched_at')->nullable();
            $t->string('restrict_fingerprint', 64);
            $t->timestamp('restrict_changed_at')->nullable();
            $t->timestamp('observed_at');
        });
        StrictSchema::harden('processing_restriction_watch', [
            'processing_restriction_watch_key_check' => '"key" = \'module\'',
            'processing_restriction_watch_enabled_check' => '"mappings_enabled" in (0, 1)',
            'processing_restriction_watch_fingerprint_check' => 'length("restrict_fingerprint") = 64',
        ]);
        StrictSchema::comment('processing_restriction_watch');
    }

    public function down(): void
    {
        Schema::dropIfExists('processing_restriction_watch');
    }
};
