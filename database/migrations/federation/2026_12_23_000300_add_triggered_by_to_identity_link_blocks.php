<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Wer eine Änderung am Konto ausgelöst hat, gibt das neue Verknüpfen nicht selbst frei (KONZEPT-ANMELDUNG §4a, VK14;
 * #477). `triggered_by_ids` nennt dafür die internen IDs dieser Personen als Liste; leer nach dem Lösen als eigenem Schritt.
 * Die Angabe entfällt mit der Zeile (neue Verknüpfung, Löschung des Kontos) oder mit dem Konto dieser Person.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-federation-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        StrictSchema::addColumns('identity_link_blocks', function (Blueprint $t) {
            $t->json('triggered_by_ids')->nullable();
        });
        StrictSchema::comment('identity_link_blocks');
    }

    public function down(): void
    {
        if (Schema::hasColumn('identity_link_blocks', 'triggered_by_ids')) {
            Schema::table('identity_link_blocks', fn (Blueprint $t) => $t->dropColumn('triggered_by_ids'));
        }
    }
};
