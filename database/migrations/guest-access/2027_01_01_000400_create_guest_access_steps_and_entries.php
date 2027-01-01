<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: zusätzlicher Code in einer laufenden Sitzung ohne Konto und Freigabe für abgebende Lehrpersonen
 * (docs/KONZEPT-ROLLEN.md F145; EduKSX-Architektur KONZEPT-IDENT UT9; Core #570). `guest_access_steps`: je Code eine
 * Zeile, nur Hash, mit der Sitzung, in der er eingegeben wurde. `guest_access_entries`: je Zugang die Rechte, die eine
 * Person einschaltet und eine zweite bestätigt. Hilfstabellen nach A3a; gelöscht mit dem Zugang.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-guest-access-migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_access_steps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('guest_access_id');
            $t->uuid('session_id')->nullable();
            $t->char('code_hash', 64);
            $t->string('channel', 20);
            $t->timestamp('expires_at');
            $t->integer('attempts')->default(0);
            $t->timestamp('consumed_at')->nullable();
            $t->timestamp('confirmed_until')->nullable();
            $t->timestamps();
            $t->index(['guest_access_id', 'created_at'], 'guest_access_steps_access_index');
            $t->index('session_id', 'guest_access_steps_session_index');
        });
        StrictSchema::harden('guest_access_steps', [
            'guest_access_steps_channel_check' => "\"channel\" in ('mail', 'sms', 'in_person', 'phone')",
            'guest_access_steps_attempts_check' => '"attempts" >= 0',
            'guest_access_steps_confirmed_check' => '("confirmed_until" is null) = ("consumed_at" is null) and ("consumed_at" is null or "session_id" is not null)',
        ]);
        StrictSchema::comment('guest_access_steps');

        Schema::create('guest_access_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('guest_access_id');
            $t->uuid('batch_id');
            $t->text('abilities');
            $t->string('state', 20);
            $t->string('requested_by_id', 255);
            $t->timestamp('requested_at');
            $t->string('decided_by_id', 255)->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('ended_by_id', 255)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index('guest_access_id', 'guest_access_entries_access_index');
            $t->index(['organization_id', 'batch_id'], 'guest_access_entries_batch_index');
        });
        StrictSchema::harden('guest_access_entries', [
            'guest_access_entries_state_check' => "\"state\" in ('requested', 'active', 'declined', 'ended')",
            'guest_access_entries_decided_check' => '("decided_by_id" is null) = ("decided_at" is null) and ("state" = \'requested\') = ("decided_at" is null)',
            'guest_access_entries_second_person_check' => '"state" not in (\'active\', \'ended\') or "decided_by_id" <> "requested_by_id"',
            'guest_access_entries_ended_check' => '("state" = \'ended\') = ("ended_at" is not null)',
        ]);
        StrictSchema::comment('guest_access_entries');
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_access_entries');
        Schema::dropIfExists('guest_access_steps');
    }
};
