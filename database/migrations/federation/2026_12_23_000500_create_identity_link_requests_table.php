<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Anfragen an die Kontoverwaltung, wenn eine Person ihr bisheriges Konto nicht selbst bestätigen kann (KONZEPT-ANMELDUNG
 * §4a, VK4 b; #500). Gespeichert sind nur HMAC-Werte der Identität und des Codes, nie Aussteller mit Subjekt, Name oder Adresse;
 * `account_id` und `decision` erst mit dem Entscheid. Die Zeile entfällt mit der nächsten Anmeldung, mit dem Konto oder nach
 * `expires_at` (höchstens 7 Tage, täglicher Lauf). `target_id`: anderes bestehendes Konto nach einer irrtümlichen Verknüpfung (VK4 d).
 *
 * `identity_link_blocks.involved_ids` nennt die internen IDs der Personen, die gelöst oder freigegeben haben: Sie bestätigen nicht
 * selbst. Leer (null) heisst unbekannt, dann bestätigt niemand. `released_to_id`: Die Freigabe gilt nur für dieses andere Konto (VK4 d).
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_link_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('issuer', 255);
            $t->char('identity_key', 64);
            $t->char('code_key', 64)->unique('identity_link_requests_code_unique');
            $t->string('account_id', 64)->nullable()->index('identity_link_requests_account_index');
            $t->string('target_id', 64)->nullable()->index('identity_link_requests_target_index');
            $t->string('decision', 16)->nullable();
            $t->timestamp('requested_at');
            $t->timestamp('expires_at')->index('identity_link_requests_expires_index');
            $t->unique(['identity_key', 'issuer'], 'identity_link_requests_identity_unique');
        });
        StrictSchema::harden('identity_link_requests', [
            'identity_link_requests_issuer_check' => '"issuer" like \'https://%\'',
            'identity_link_requests_keys_check' => 'length("identity_key") = 64 and length("code_key") = 64',
            'identity_link_requests_decision_check' => '("decision" is null and "account_id" is null) or ("decision" in (\'account\', \'new_account\', \'other_account\') and "account_id" is not null)',
            'identity_link_requests_target_check' => '("target_id" is not null) = ("decision" is not null and "decision" = \'other_account\')',
        ]);
        StrictSchema::comment('identity_link_requests');
        StrictSchema::addColumns('identity_link_blocks', function (Blueprint $t) {
            $t->json('involved_ids')->nullable();
            $t->string('released_to_id', 64)->nullable();
        });
        StrictSchema::comment('identity_link_blocks');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_link_requests');
        if (Schema::hasColumn('identity_link_blocks', 'involved_ids')) {
            Schema::table('identity_link_blocks', fn (Blueprint $t) => $t->dropColumn(['involved_ids', 'released_to_id']));
        }
    }
};
