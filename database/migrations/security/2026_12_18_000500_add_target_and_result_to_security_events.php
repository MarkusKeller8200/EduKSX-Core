<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Ziel und Ergebnis im Sicherheitsprotokoll (#188, K1, K2). Nur neue, leere Spalten: Bestehende Einträge
 * und ihre Kette bleiben unverändert gültig. `target_ref` ist wie `actor_ref` ein Pseudonym des Ziels und geht in
 * den Hash ein; `target_id` darf bei einer Kontolöschung entfernt werden. `hash_version` nennt die Feldliste des
 * Hashs (leer = bisherige Liste, 2 = mit Ziel und Ergebnis).
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-security-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('security_events') || Schema::hasColumn('security_events', 'hash_version')) {
            return;
        }
        // andere Reihenfolge (#404): was spätere Migrationen nur bei vorhandenem Ziel anlegen, hier nachholen
        $salted = Schema::hasColumn('security_events', 'actor_salt');
        $retention = Schema::hasColumn('security_events', 'erased_at');
        StrictSchema::addColumns('security_events', function (Blueprint $t) use ($salted, $retention) {
            $t->string('target_type', 40)->nullable();
            $t->string('target_id', 255)->nullable();
            $t->string('target_ref', 64)->nullable();
            $t->string('result', 10)->nullable();
            $t->integer('hash_version')->nullable();
            if ($salted) {
                $t->string('target_salt', 64)->nullable();
            }
            if ($retention) {
                $t->index(['target_type', 'target_id'], 'security_events_target_index');
            }
        }, [
            'result' => ['security_events_result_check', "\"result\" is null or \"result\" in ('ok', 'denied', 'failed')"],
            ...($salted ? ['target_salt' => ['security_events_target_salt_check', '"target_salt" is null or "target_id" is not null']] : []),
        ]);
    }

    public function down(): void
    {
        // Die Spalten gehören zur Kette neuer Einträge und bleiben.
    }
};
