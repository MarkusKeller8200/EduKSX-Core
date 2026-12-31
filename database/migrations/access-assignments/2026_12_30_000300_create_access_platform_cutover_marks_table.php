<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Vermerke vor dem Wechsel zu Ident (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8p PE2, PE3 b; #563): wer die
 * Betriebsrolle aus Ident bestätigt hat und ob der Betrieb den Wechsel freigegeben hat. Je Zeile höchstens 7 Tage, mit dem Wechsel
 * gelöscht; der Nachweis steht im Sicherheitsprotokoll. Hilfstabelle ohne Fachdaten und ohne Kennung aus Ident. Veröffentlicht mit
 * php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('access_platform_cutover_marks')) {
            return;
        }
        Schema::create('access_platform_cutover_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 10);
            $t->string('account_id', 255)->nullable()->unique('access_platform_cutover_marks_account_unique');
            $t->string('mode', 10)->nullable();
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->index('access_platform_cutover_marks_expires_index');
        });
        StrictSchema::harden('access_platform_cutover_marks', [
            'access_platform_cutover_marks_kind_check' => "(\"kind\" = 'operator' and \"account_id\" is not null and \"mode\" is null) or (\"kind\" = 'release' and \"account_id\" is null and \"mode\" in ('mixed', 'federated'))",
            'access_platform_cutover_marks_expires_check' => '"expires_at" > "created_at"',
        ]);
        StrictSchema::comment('access_platform_cutover_marks');
    }

    public function down(): void
    {
        Schema::dropIfExists('access_platform_cutover_marks');
    }
};
