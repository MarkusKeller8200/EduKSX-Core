<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Wird eine Zuweisung gesperrt und wieder entsperrt, beginnt die Wartefrist der zweiten Person neu
 * (EduKSX-Architektur docs/KONZEPT-ROLLEN.md §8h MX22; #485). `resumed_at` nennt den Zeitpunkt des letzten Entsperrens an beiden
 * Zuweisungstabellen; leer, solange die Zuweisung nie entsperrt wurde.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    private const TABLES = ['access_assignments', 'access_platform_assignments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'resumed_at')) {
                continue;
            }
            StrictSchema::addColumns($table, function (Blueprint $t) {
                $t->timestamp('resumed_at')->nullable();
            });
            StrictSchema::comment($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'resumed_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('resumed_at'));
            }
        }
    }
};
