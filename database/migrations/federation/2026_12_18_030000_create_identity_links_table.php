<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Verknüpfung einer Identität beim OIDC-Anbieter mit dem Konto des Moduls (docs/PLAN-OIDC-CLIENT-2026-12.md
 * §2; KONZEPT-ANMELDUNG §4; #216). Abschliessende Feldliste (Auflage P1): Aussteller und Subjekt als Schlüssel, Verweis
 * auf das Konto, bei Entra `tid` und `oid`, Zeitpunkt der Verknüpfung. Kein Name, keine E-Mail-Adresse, keine Tokens,
 * kein Zeitpunkt der letzten Anmeldung. Hilfstabelle nach A3a: Core kennt das Kontomodell nicht (Entscheid D), deshalb
 * kein Fremdschlüssel; das Modul löscht die Verknüpfung mit dem Konto (Auflage P5).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('issuer', 255);
            $t->string('subject', 255);
            $t->string('account_id', 64);
            $t->uuid('tenant_id')->nullable();
            $t->uuid('object_id')->nullable();
            $t->timestamp('linked_at');
            $t->unique(['issuer', 'subject'], 'identity_links_identity_unique');
            $t->index('account_id', 'identity_links_account_index');
        });
        StrictSchema::harden('identity_links', [
            'identity_links_issuer_check' => '"issuer" like \'https://%\'',
            'identity_links_subject_check' => 'length("subject") between 1 and 255',
            'identity_links_account_check' => 'length("account_id") between 1 and 64',
            'identity_links_entra_check' => '("tenant_id" is null) = ("object_id" is null)',
            'identity_links_entra_issuer_check' => '"tenant_id" is null or "issuer" like \'https://login.microsoftonline.com/%\'',
        ]);
        StrictSchema::comment('identity_links');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_links');
    }
};
