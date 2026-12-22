<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: höchstens eine Verknüpfung je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, AN16; #453). Bricht ab, solange
 * ein Konto mehrere hat (VK8): Welche gilt, entscheidet nie der Core. Der Index `identity_links_account_index` entfällt,
 * der neue beginnt mit derselben Spalte.
 *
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
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_links')) {
            return;
        }
        Schema::table('identity_links', function (Blueprint $t) {
            $t->index('account_id', 'identity_links_account_index');
            if (Schema::hasIndex('identity_links', 'identity_links_account_issuer_unique')) {
                $t->dropUnique('identity_links_account_issuer_unique');
            }
        });
    }
};
