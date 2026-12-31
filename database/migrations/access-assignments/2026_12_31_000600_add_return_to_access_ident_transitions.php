<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: geordneter Rückweg einer Organisation von Ident auf die lokale Anmeldung (EduKSX-Architektur
 * docs/KONZEPT-ANMELDUNG.md AU4; #632). `returned_at`: seit wann; bis zur nächsten Zuordnung von Hand übernimmt kein Token von
 * Ident die Organisation wieder. `reconciled_at`: Die Schule hat ihre Konten abgeglichen; vorher bleibt jedes gesperrt.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_ident_transitions') || Schema::hasColumn('access_ident_transitions', 'returned_at')) {
            return;
        }
        StrictSchema::addColumns('access_ident_transitions', function (Blueprint $t) {
            $t->timestamp('returned_at')->nullable();
            $t->timestamp('reconciled_at')->nullable();
        }, [
            'reconciled_at' => ['access_ident_transitions_return_check', '("returned_at" is null or "ended_at" is not null) and ("reconciled_at" is null or "returned_at" is not null)'],
        ]);
        StrictSchema::comment('access_ident_transitions');
    }

    public function down(): void
    {
        // Ein Rückbau darf keine Organisation still an Ident zurückgeben: Die Spalten bleiben.
    }
};
