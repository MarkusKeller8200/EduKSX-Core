<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: `service_account_audit_holds` auf SQLite als STRICT-Tabelle (DB-Standard A4; #666). Die Tabelle entstand bis 0.20.0 ohne STRICT;
 * Einträge unter einem Halt bleiben. Auf PostgreSQL und bei neuen Installationen geschieht nichts.
 *
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-service-account-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_account_audit_holds')) {
            StrictSchema::makeStrict('service_account_audit_holds');
        }
    }

    /** STRICT bleibt: Die Tabelle nimmt dieselben Werte an wie vorher. */
    public function down(): void {}
};
