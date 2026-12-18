<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Passkeys der Konten (KONZEPT-ANMELDUNG §3a, PK2; #351). Abschliessende Feldliste (Auflage R2): Konto,
 * zufällige Benutzerkennung (nie die Konto-ID), Kennung und öffentlicher Schlüssel, Zähler, Transportwege, Merkmal
 * «synchronisierbar», Bezeichnung der Person, Einrichtung und letzte Nutzung (nur Datum). Kein AAGUID, keine
 * Attestation, kein User-Agent, kein Sicherungsstatus. Hilfstabelle nach A3a: Core kennt das Kontomodell nicht, deshalb
 * kein Fremdschlüssel; das Modul löscht die Passkeys mit dem Konto (Passkeys::forgetAccount, PK7).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-passkey-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_passkeys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->string('user_handle', 64);
            $t->string('credential_id', 1400);   // höchstens 1023 Bytes (WebAuthn), base64url
            $t->text('public_key');
            $t->unsignedBigInteger('sign_count')->default(0);
            $t->string('transports', 64)->nullable();
            $t->boolean('backup_eligible');
            $t->string('label', 40);
            $t->timestamp('created_at');
            $t->date('last_used_on')->nullable();
            $t->unique('credential_id', 'auth_passkeys_credential_unique');
            $t->index('account_id', 'auth_passkeys_account_index');
        });
        StrictSchema::harden('auth_passkeys', [
            'auth_passkeys_account_check' => 'length("account_id") between 1 and 64',
            'auth_passkeys_user_handle_check' => 'length("user_handle") between 16 and 64',
            'auth_passkeys_credential_check' => 'length("credential_id") between 16 and 1400',
            'auth_passkeys_label_check' => 'length("label") between 1 and 40',
            'auth_passkeys_sign_count_check' => '"sign_count" >= 0',
            'auth_passkeys_backup_check' => '"backup_eligible" in (0, 1)',
        ]);
        StrictSchema::comment('auth_passkeys');
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_passkeys');
    }
};
