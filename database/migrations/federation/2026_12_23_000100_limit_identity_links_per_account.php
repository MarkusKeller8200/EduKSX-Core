<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: höchstens eine Verknüpfung je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, AN16; #453). Bricht ab, solange
 * ein Konto mehrere hat (VK8): Welche gilt, entscheidet nie der Core. Der Index `identity_links_account_index` entfällt,
 * der neue beginnt mit derselben Spalte.
 *
 * `identity_link_blocks`: Hat die Kontoverwaltung eine Verknüpfung gelöst, verknüpft die Person erst nach deren befristeter
 * Freigabe neu (VK4). Hilfstabelle nach A3a wie `identity_links`, ohne Kennung der Identität; die Zeile entfällt mit der neuen
 * Verknüpfung oder mit dem Konto.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = DB::query()->fromSub(DB::table('identity_links')->select('account_id')->groupBy('account_id', 'issuer')->havingRaw('count(*) > 1'), 'mehrfach')->distinct()->count('account_id');
        if ($accounts > 0) {
            throw new RuntimeException($accounts.' Konto/Konten haben mehrere Verknüpfungen mit demselben Anbieter. Zuerst klären: php artisan eduksx:verknuepfungen-pruefen. Danach die Migration nochmals starten.');
        }
        Schema::table('identity_links', function (Blueprint $t) {
            $t->unique(['account_id', 'issuer'], 'identity_links_account_issuer_unique');
            $t->dropIndex('identity_links_account_index');
        });
        Schema::create('identity_link_blocks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->string('issuer', 255);
            $t->timestamp('blocked_at');
            $t->timestamp('released_until')->nullable();
            $t->unique(['account_id', 'issuer'], 'identity_link_blocks_account_issuer_unique');
        });
        StrictSchema::harden('identity_link_blocks', [
            'identity_link_blocks_issuer_check' => '"issuer" like \'https://%\'',
            'identity_link_blocks_account_check' => 'length("account_id") between 1 and 64',
        ]);
        StrictSchema::comment('identity_link_blocks');
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_link_blocks');
        Schema::table('identity_links', function (Blueprint $t) {
            $t->index('account_id', 'identity_links_account_index');
            $t->dropUnique('identity_links_account_issuer_unique');
        });
    }
};
