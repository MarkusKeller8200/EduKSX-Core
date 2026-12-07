<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Verbindungen für den E-Mail-Versand (#85, #88). Hauptobjekt nach A3a (Plattform). Zugangsdaten
 * (Passwort, Client-Secret, Schlüssel) nur verschlüsselt mit APP_KEY in «credentials». Genau eine Verbindung ist
 * Standard (eindeutiger Teilindex), die Standard-Verbindung ist immer aktiv.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-mail-connection-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_connections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 100);
            $t->string('provider', 20);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->string('host', 190)->nullable();
            $t->integer('port')->nullable();
            $t->string('encryption', 10)->nullable();
            $t->string('username', 190)->nullable();
            $t->string('tenant_id', 100)->nullable();
            $t->string('client_id', 190)->nullable();
            $t->text('credentials')->nullable();
            $t->string('from_address', 190);
            $t->string('from_name', 100)->nullable();
            $t->string('reply_to', 190)->nullable();
            $t->text('signature')->nullable();
            $t->string('signature_format', 4)->default('text');
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('created_at');
            $t->string('created_by_id', 64)->nullable();
            $t->timestamp('updated_at');
            $t->string('updated_by_id', 64)->nullable();
            $t->integer('lock_version')->default(0);
        });
        DB::statement('create unique index "mail_connections_default_unique" on "mail_connections" ("is_default") where "is_default"');
        StrictSchema::harden('mail_connections', [
            'mail_connections_provider_check' => "\"provider\" in ('smtp', 'microsoft', 'google', 'log')",
            'mail_connections_encryption_check' => "\"encryption\" is null or \"encryption\" in ('none', 'starttls', 'tls')",
            'mail_connections_signature_format_check' => "\"signature_format\" in ('text', 'html')",
            'mail_connections_is_default_check' => '"is_default" in (0, 1)',
            'mail_connections_is_active_check' => '"is_active" in (0, 1)',
            'mail_connections_default_active_check' => 'not "is_default" or "is_active"',
            'mail_connections_port_check' => '"port" is null or "port" between 1 and 65535',
        ]);
        StrictSchema::comment('mail_connections');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_connections');
    }
};
