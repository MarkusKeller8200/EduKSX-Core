<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: letzte Zeile des Löschregisters, die diese Datenbank kennt (#653, Erasure\ErasureGuard). Eine Zeile, keine
 * Personendaten. Veröffentlicht mit php artisan vendor:publish --tag=eduksx-erasure-migrations
 *
 * Hat das Register schon Einträge, hält der Wächter das Modul nach dieser Migration an, bis `eduksx:loeschregister --anwenden`
 * gelaufen ist: Ob die Datenbank aus einer Sicherung stammt, lässt sich erst danach sagen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('erasure_register_state')) {
            return;
        }
        Schema::create('erasure_register_state', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->string('position', 64)->nullable();
            $t->timestamps();
        });
        StrictSchema::harden('erasure_register_state', ['erasure_register_state_single_check' => '"id" = 1',
            'erasure_register_state_position_check' => '"position" is null or length("position") = 64']);
        StrictSchema::comment('erasure_register_state');
        // gleich angelegt: Die erste Löschung sperrt diese Zeile, und daran erkennt der Wächter, dass sie noch läuft
        DB::table('erasure_register_state')->insert(['id' => 1, 'position' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('erasure_register_state');
    }
};
