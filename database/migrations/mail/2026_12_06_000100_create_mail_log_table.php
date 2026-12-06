<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Mail-Protokoll mail_log ohne Inhalt (#53, KONZEPT-ADMIN AD11; Aufbau wie Glossary #463) – Zeitpunkt,
 * Art, maskierte Adresse, Ergebnis, Versandweg, Art des Fehlers. Frist 90 Tage.
 * Besteht die Tabelle schon (Glossary), bleibt sie unverändert.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-mail-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mail_log')) {
            return;
        }
        Schema::create('mail_log', function (Blueprint $t) {
            $t->id();
            $t->timestamp('created_at')->index();
            $t->string('kind', 80);
            $t->string('recipient', 255);
            $t->string('status', 10);
            $t->string('mailer', 20);
            $t->string('error', 120)->nullable();
        });
        StrictSchema::harden('mail_log', [
            'mail_log_status_check' => "\"status\" in ('sent', 'failed')",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_log');
    }
};
