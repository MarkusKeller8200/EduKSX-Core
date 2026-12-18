<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Lebenszyklus eigener Rollen (docs/KONZEPT-ROLLEN.md «Lebenszyklus einer Rolle»; R23, R24; Etappe 9,
 * #153). Nur neue Spalten: Bestehende Rollen bleiben aktiv. `draft` kennzeichnet den Entwurf (nicht zuweisbar),
 * `retired_at` die abgelöste Rolle (bestehende Zuweisungen wirken weiter, keine neuen), `successor` nennt die Rolle,
 * die sie ablöst.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-access-assignment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_custom_roles') || Schema::hasColumn('access_custom_roles', 'retired_at')) {
            return;
        }
        StrictSchema::addColumns('access_custom_roles', function (Blueprint $t) {
            $t->boolean('draft')->default(false);
            $t->timestamp('retired_at')->nullable();
            $t->string('retired_by_id', 255)->nullable();
            $t->string('successor', 120)->nullable();
        }, [
            'retired_at' => ['access_custom_roles_draft_check', 'not ("draft" and "retired_at" is not null)'],
            'retired_by_id' => ['access_custom_roles_retired_check', '("retired_at" is null) = ("retired_by_id" is null)'],
            'successor' => ['access_custom_roles_successor_check', '"successor" is null or ("retired_at" is not null and "successor" <> "key")'],
        ]);
    }

    public function down(): void
    {
        // Die Spalten tragen den Stand der Rollen und bleiben.
    }
};
