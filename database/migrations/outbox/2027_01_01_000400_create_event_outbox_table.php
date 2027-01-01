<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: ausgehende S4-Ereignisse (#591), eine Zeile je Ereignis und Empfänger, nur Kennungen. Veröffentlicht mit
 * php artisan vendor:publish --tag=eduksx-outbox-migrations
 *
 * Ohne Fremdschlüssel: Ein Ereignis «gelöscht» überdauert den Datensatz, den es nennt. Die fortlaufende `id` gibt die Reihenfolge.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_outbox')) {
            return;
        }
        Schema::create('event_outbox', function (Blueprint $t) {
            $t->id();
            $t->uuid('event_id');
            $t->string('recipient', 60);
            $t->uuid('organization_id')->nullable();
            $t->string('type', 80);
            $t->string('subject', 200);
            $t->text('data');
            $t->timestamp('occurred_at');
            $t->integer('attempts')->default(0);
            $t->timestamp('next_attempt_at');
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('failed_at')->nullable();
            $t->string('last_error', 20)->nullable();
            $t->unique(['event_id', 'recipient'], 'event_outbox_event_unique');
            $t->index(['recipient', 'subject', 'id'], 'event_outbox_order_index');
            $t->index(['delivered_at', 'failed_at', 'next_attempt_at'], 'event_outbox_due_index');
        });
        StrictSchema::harden('event_outbox', [
            'event_outbox_type_check' => 'length("type") between 5 and 80',
            'event_outbox_attempts_check' => '"attempts" between 0 and 12',
            'event_outbox_error_check' => '"last_error" is null or "last_error" in (\'config\', \'timeout\', \'connection\', \'redirect\', \'http_4xx\', \'http_5xx\')',
            'event_outbox_final_check' => 'not ("delivered_at" is not null and "failed_at" is not null)',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('event_outbox');
    }
};
