<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Abmeldungen, die der Anbieter gemeldet hat (Back-Channel-Logout, KONZEPT-ANMELDUNG §4; #415).
 * Hilfstabelle: `key_hash` ist ein HMAC von `sid`, `sub` oder `jti`, nie der Wert selbst; keine Konto-ID, keine
 * Sitzungs-ID. Marken gelten 24 Stunden, `jti` bis zum Ablauf des Tokens; gelöscht
 * wird stündlich und bei jeder Meldung.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('federation_logout_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 12);
            $t->string('key_hash', 64);
            $t->timestamp('logged_out_at');
            $t->timestamp('expires_at')->index('federation_logout_marks_expires_index');
            $t->unique(['key_hash', 'kind'], 'federation_logout_marks_key_unique');
        });
        StrictSchema::harden('federation_logout_marks', [
            'federation_logout_marks_kind_check' => '"kind" in (\'sid\', \'subject\', \'subject_sid\', \'jti\')',
            'federation_logout_marks_hash_check' => 'length("key_hash") = 64',
        ]);
        StrictSchema::comment('federation_logout_marks');
    }

    public function down(): void
    {
        Schema::dropIfExists('federation_logout_marks');
    }
};
