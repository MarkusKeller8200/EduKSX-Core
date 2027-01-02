<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: wiederholte API-Anfragen erkennen (#655, API-Standard B3). Eine Zeile je Schlüssel, höchstens 24 Stunden: Bereich und
 * Inhalt nur als Prüfwert, die Antwort verschlüsselt. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-idempotency-migrations
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('idempotency_keys')) {
            return;
        }
        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->string('scope_key', 64)->unique('idempotency_keys_scope_unique');
            $t->uuid('organization_id')->nullable()->index('idempotency_keys_organization_index');
            $t->string('fingerprint', 64);
            $t->string('claim', 32);
            $t->string('status', 10);
            $t->timestamp('locked_until');
            $t->integer('response_status')->nullable();
            $t->text('response')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->index('idempotency_keys_expires_index');
        });
        StrictSchema::harden('idempotency_keys', [
            'idempotency_keys_scope_check' => 'length("scope_key") = 64 and length("fingerprint") = 64',
            'idempotency_keys_status_check' => '"status" in (\'running\', \'done\')',
            'idempotency_keys_response_check' => '("status" = \'done\') = ("response_status" is not null) and ("status" = \'done\' or "response" is null)',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
