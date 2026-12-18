<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Einladung und Selbstregistrierung account_requests (#354, KONZEPT-ANMELDUNG §3b, RG1–RG10). Das Konto
 * entsteht erst mit der Annahme; bis dahin liegt hier nur, was die Anfrage braucht (RG5): Adresse und Name
 * verschlüsselt, Schlüssel-Hash der Adresse für «höchstens eine offene Anfrage je Adresse und Organisation», Hash des
 * Links. Mit Annahme, Ablehnung, Widerruf oder Verfall werden Adresse, Name und beide Hashes geleert (RG6, CHECK).
 * Keine Adresse des Geräts, keine Browserkennung. Konten ohne Fremdschlüssel – sie gehören dem Modul.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-account-request-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id')->nullable()->index();
            $t->string('kind', 12);
            $t->string('status', 16);
            $t->text('email')->nullable();
            $t->string('email_hash', 64)->nullable();
            $t->text('display_name')->nullable();
            $t->string('role', 40)->nullable();
            $t->json('scopes')->nullable();
            $t->string('token_hash', 64)->nullable()->unique();
            $t->string('requested_by_id', 64)->nullable()->index();
            $t->string('decided_by_id', 64)->nullable()->index();
            $t->timestamp('decided_at')->nullable();
            $t->string('privacy_notice_version', 20)->nullable();
            $t->timestamp('expires_at');
            $t->integer('lock_version')->default(0);
            $t->timestamps();
            $t->index(['status', 'expires_at'], 'account_requests_status_index');
        });
        StrictSchema::harden('account_requests', [
            'account_requests_kind_check' => '"kind" in (\'invitation\', \'registration\')',
            'account_requests_status_check' => '"status" in (\'unconfirmed\', \'pending_approval\', \'invited\', \'accepted\', \'rejected\', \'revoked\', \'expired\')',
            // offene Anfragen tragen Adresse und Hash, abgeschlossene nichts davon (RG6)
            'account_requests_open_check' => '("status" in (\'unconfirmed\', \'pending_approval\', \'invited\')) = ("email" is not null and "email_hash" is not null)',
            'account_requests_closed_check' => '"status" in (\'unconfirmed\', \'pending_approval\', \'invited\') or ("display_name" is null and "token_hash" is null)',
            // nur die Selbstregistrierung kennt den Namen (RG5)
            'account_requests_name_check' => '"display_name" is null or "kind" = \'registration\'',
            // eine Einladung legt die Rolle fest, eine Registrierung erst bei der Freigabe (RG1, RG3)
            'account_requests_role_check' => '"kind" = \'registration\' or "role" is not null',
            'account_requests_decider_check' => '"decided_by_id" is null or "requested_by_id" is null or "decided_by_id" <> "requested_by_id"',
        ]);
        // höchstens eine offene Anfrage je Adresse und Organisation; ohne Organisation zählt die Plattform (R10)
        DB::statement('create unique index "account_requests_open_unique" on "account_requests" (coalesce("organization_id", \'00000000-0000-0000-0000-000000000000\'), "email_hash") where "email_hash" is not null');
        StrictSchema::comment('account_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_requests');
    }
};
