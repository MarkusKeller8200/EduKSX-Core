<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Geänderte Namen und Adressen aus Ident nachführen (#686, KONZEPT-ANMELDUNG FA9). Je Konto das Merkmal «Angaben prüfen»,
 * die Versuche, die Herkunft von Name und Adresse und bis 7 Tage danach der Zeitpunkt, an dem eine neue Adresse übernommen wurde.
 * Nie ein Name, eine Adresse oder die Kennung aus Ident. Ohne Fremdschlüssel: Konten gehören dem Modul.
 *
 * Herkunft: `ident`, `self` (im Modul gepflegt) und nur bei der Adresse `withdrawn` (aus Ident, dort nicht mehr bestätigt).
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_profile_refreshes', function (Blueprint $t) {
            $t->string('account_id', 64)->primary();
            $t->timestamp('marked_at')->nullable();
            $t->integer('attempts')->default(0);
            $t->timestamp('last_attempt_at')->nullable();
            $t->string('name_origin', 16)->nullable();
            $t->string('email_origin', 16)->nullable();
            $t->timestamp('address_changed_at')->nullable()->index('identity_profile_refreshes_address_index');
        });
        StrictSchema::harden('identity_profile_refreshes', [
            'identity_profile_refreshes_attempts_check' => '"attempts" between 0 and 3',
            'identity_profile_refreshes_name_check' => '"name_origin" is null or "name_origin" in (\'ident\', \'self\')',
            'identity_profile_refreshes_email_check' => '"email_origin" is null or "email_origin" in (\'ident\', \'self\', \'withdrawn\')',
        ]);
        StrictSchema::comment('identity_profile_refreshes');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_profile_refreshes');
    }
};
