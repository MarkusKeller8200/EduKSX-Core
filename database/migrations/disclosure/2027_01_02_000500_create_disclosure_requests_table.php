<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Gesuche um Auskunft auf der Seite «Auskunft» (#681, KONZEPT-ADMINSEITEN E4-1 bis E4-5). Nur der Ablauf mit
 * Geschäftsnummer, nie Inhalt, Name oder Datei. Konten ohne Fremdschlüssel: Sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-disclosure-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disclosure_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->index();
            $t->string('account_id', 64)->index();
            $t->string('case_reference', 50);
            $t->string('identity_check', 20);
            $t->boolean('represented')->default(false);
            $t->string('status', 10);
            $t->string('requested_by_id', 64)->nullable()->index();
            $t->string('confirmed_by_id', 64)->nullable()->index();
            $t->string('decision', 20)->nullable();
            $t->string('handover', 20)->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['status', 'expires_at'], 'disclosure_requests_status_index');
        });
        StrictSchema::harden('disclosure_requests', [
            'disclosure_requests_status_check' => '"status" in (\'pending\', \'ready\', \'exported\', \'closed\', \'rejected\', \'expired\')',
            'disclosure_requests_check_check' => '"identity_check" in (\'in_person\', \'call_back\')',
            'disclosure_requests_decision_check' => '("decision" is null or "decision" in (\'open\', \'complete\', \'refused\')) and ("status" = \'closed\') = ("decision" is not null)',
            'disclosure_requests_handover_check' => '"handover" is null or "handover" in (\'in_person\', \'registered\', \'encrypted\')',
            // zweite Person: weder die erste noch die betroffene (E4-3)
            'disclosure_requests_person_check' => '("confirmed_by_id" is null or "requested_by_id" is null or "confirmed_by_id" <> "requested_by_id")'
                .' and ("requested_by_id" is null or "requested_by_id" <> "account_id") and ("confirmed_by_id" is null or "confirmed_by_id" <> "account_id")',
        ]);
        StrictSchema::comment('disclosure_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('disclosure_requests');
    }
};
