<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: gelöste Identitäten zu einer Sperre in `identity_link_blocks` (KONZEPT-ANMELDUNG §4a, VK4; KONZEPT-ROLLEN GR5; #497).
 * Bis zur Freigabe entsteht für sie kein neues Konto. `identity_key` ist ein HMAC mit einem eigenen, vom App-Schlüssel
 * abgeleiteten Schlüssel, nie Aussteller und Subjekt selbst; er steht in keinem Protokoll.
 *
 * Hilfstabelle nach A3a; die Zeile entfällt mit der Sperre, mit dem Konto oder nach `expires_at` (täglicher Lauf).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_link_block_identities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->string('issuer', 255);
            $t->char('identity_key', 64);
            $t->timestamp('expires_at')->index('identity_link_block_identities_expires_index');
            $t->unique(['account_id', 'issuer', 'identity_key'], 'identity_link_block_identities_unique');
            $t->index('identity_key', 'identity_link_block_identities_key_index');
        });
        StrictSchema::harden('identity_link_block_identities', [
            'identity_link_block_identities_issuer_check' => '"issuer" like \'https://%\'',
            'identity_link_block_identities_account_check' => 'length("account_id") between 1 and 64',
            'identity_link_block_identities_key_check' => 'length("identity_key") = 64',
        ]);
        StrictSchema::comment('identity_link_block_identities');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_link_block_identities');
    }
};
