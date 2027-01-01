<?php

namespace EduKSX\Core\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;

/** Erfundenes Konto für die Tests zur Passkey-Pflicht (#424). */
final class PrUser extends User
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'pr_users';

    protected $casts = ['privileged' => 'boolean', 'emergency' => 'boolean', 'self_registered' => 'boolean', 'duty_since' => 'immutable_datetime', 'code_since' => 'immutable_datetime', 'own_address_at' => 'immutable_datetime', 'unlocked_at' => 'immutable_datetime', 'privileged_since' => 'immutable_datetime',
        'password_link_at' => 'immutable_datetime', 'address_changed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];

    public static function table(): void
    {
        Schema::create('pr_users', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('email');
            $t->string('role', 20);
            $t->uuid('organization_id')->nullable();
            $t->string('password')->default('ein recht langes Passwort');
            $t->boolean('privileged')->default(false);
            $t->boolean('emergency')->default(false);
            $t->string('groups')->default('staff');
            $t->boolean('self_registered')->default(false);
            $t->string('lock_reason')->nullable();
            $t->string('totp')->nullable();
            $t->text('codes')->nullable();
            $t->integer('sessions')->default(1);
            foreach (['duty_since', 'code_since', 'own_address_at', 'unlocked_at'] as $column) {
                $t->timestamp($column)->nullable();
            }
            $t->timestamp('privileged_since')->nullable();
            $t->timestamp('password_link_at')->nullable();
            $t->timestamp('address_changed_at')->nullable();
            $t->timestamp('created_at');
        });
    }
}
