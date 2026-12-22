<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: gesperrte Verknüpfungen je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, VK4, VK8 und VK10; #453).
 * `released_until`: Hat die Kontoverwaltung eine Verknüpfung gelöst, verknüpft die Person erst nach deren befristeter Freigabe
 * neu. `unclear_since`: Der Aussteller hat eine von mehreren Identitäten gelöscht, bevor geklärt war, wem das Konto gehört; es
 * ruht, bis die Kontoverwaltung das geklärt hat. Eigene Migration vor dem eindeutigen Index, weil dieser abbricht, solange
 * Konten mehrere Verknüpfungen haben, und der Vermerk gerade dann nötig ist.
 *
 * Hilfstabelle nach A3a wie `identity_links`, ohne Kennung der Identität; die Zeile entfällt mit der Klärung, mit der neuen
 * Verknüpfung oder mit dem Konto.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_link_blocks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->string('issuer', 255);
            $t->timestamp('blocked_at');
            $t->timestamp('released_until')->nullable();
            $t->timestamp('unclear_since')->nullable();
            $t->unique(['account_id', 'issuer'], 'identity_link_blocks_account_issuer_unique');
        });
        StrictSchema::harden('identity_link_blocks', [
            'identity_link_blocks_issuer_check' => '"issuer" like \'https://%\'',
            'identity_link_blocks_account_check' => 'length("account_id") between 1 and 64',
            'identity_link_blocks_unclear_check' => '"unclear_since" is null or "released_until" is null',
        ]);
        StrictSchema::comment('identity_link_blocks');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_link_blocks');
    }
};
