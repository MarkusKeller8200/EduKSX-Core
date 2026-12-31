<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: bekannte Umgebungen eines Kontos (#385, docs/KONZEPT-ROLLEN.md F140 i). Abschliessende Feldliste: Konto, Art, Prüfwert
 * (HMAC je Konto über eine Zufallszahl aus dem Cookie, oder der Ländercode) und Monat der letzten Anmeldung. Nie IP-Adresse,
 * Browserkennung, Standort oder genauer Zeitpunkt. Hilfstabelle nach A3a ohne Fremdschlüssel: Core kennt das Kontomodell nicht;
 * `SecurityLog::forget()` löscht die Zeilen mit dem Konto.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-sign-in-environment-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_sign_in_marks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('account_id', 64);
            $t->string('kind', 10);
            $t->string('mark', 64);
            $t->string('last_seen_month', 7)->index('auth_sign_in_marks_month_index');
            $t->unique(['account_id', 'kind', 'mark'], 'auth_sign_in_marks_mark_unique');
        });
        StrictSchema::harden('auth_sign_in_marks', [
            'auth_sign_in_marks_account_check' => 'length("account_id") between 1 and 64',
            'auth_sign_in_marks_kind_check' => '"kind" in (\'browser\', \'country\')',
            'auth_sign_in_marks_mark_check' => '("kind" = \'browser\' and length("mark") = 64) or ("kind" = \'country\' and length("mark") = 2)',
            'auth_sign_in_marks_month_check' => 'length("last_seen_month") = 7',
        ]);
        StrictSchema::comment('auth_sign_in_marks');
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_sign_in_marks');
    }
};
