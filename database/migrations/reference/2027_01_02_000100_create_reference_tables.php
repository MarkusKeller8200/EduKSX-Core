<?php

use EduKSX\Core\Database\StrictSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eduksx/core: Referenzlisten (#676, DB-Standard E4a): Länder, Sprachen, Kantone, Gemeinden und Ortschaften, dazu die
 * Aktivierung je Organisation und der Stand je Liste. Keine Personendaten. Mitgelieferte Einträge sind global und tragen
 * keine Organisation; eigene gehören genau einer Organisation und haben einen Code mit Präfix `x-`.
 * Veröffentlicht mit php artisan vendor:publish --tag=eduksx-reference-migrations; Inhalt mit eduksx:referenzdaten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $t) {
            $t->id();
            $t->string('iso_code', 64)->unique();
            $t->string('name', 200);
            $t->string('nationality_name', 200)->nullable();
            $this->shared($t, 'countries');
        });
        Schema::create('languages', function (Blueprint $t) {
            $t->id();
            $t->string('iso_code', 64)->unique();
            $t->string('name', 200);
            $this->shared($t, 'languages');
        });
        Schema::create('cantons', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->string('name', 200);
            $t->foreignId('country_id')->index()->constrained('countries');
            $this->shared($t, 'cantons');
        });
        Schema::create('municipalities', function (Blueprint $t) {
            $t->id();
            $t->string('bfs_number', 64)->unique();
            $t->string('name', 200);
            $t->foreignId('canton_id')->index()->constrained('cantons');
            $this->shared($t, 'municipalities');
        });
        Schema::create('localities', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->string('postal_code', 20)->index();
            $t->string('name', 200);
            $t->foreignId('country_id')->index()->constrained('countries');
            $t->foreignId('municipality_id')->nullable()->index()->constrained('municipalities');
            $this->shared($t, 'localities');
        });
        foreach (['countries' => 'iso_code', 'languages' => 'iso_code', 'cantons' => 'code', 'municipalities' => 'bfs_number', 'localities' => 'code'] as $table => $code) {
            StrictSchema::harden($table, [
                "{$table}_entry_source_check" => '"entry_source" in (\'delivered\', \'own\')',
                // mitgeliefert: global, amtlicher Code; eigen: mit Organisation, Code mit Präfix «x-» (E4a)
                "{$table}_own_check" => "(\"entry_source\" = 'own' and \"organization_id\" is not null and \"{$code}\" like 'x-%') or (\"entry_source\" = 'delivered' and \"organization_id\" is null and \"{$code}\" not like 'x-%')",
                "{$table}_is_active_check" => '"is_active" in (0, 1)',
                "{$table}_validity_check" => '"valid_from" is null or "valid_until" is null or "valid_from" <= "valid_until"',
                "{$table}_successor_check" => '"successor_id" is null or "successor_id" <> "id"',
            ]);
            StrictSchema::comment($table);
        }

        Schema::create('reference_entry_states', function (Blueprint $t) {
            $t->id();
            $t->uuid('organization_id');
            $t->string('list_key', 40);
            $t->unsignedBigInteger('entry_id');
            $t->boolean('is_active');
            $t->timestamps();
            $t->unique(['organization_id', 'list_key', 'entry_id']);
        });
        StrictSchema::harden('reference_entry_states', ['reference_entry_states_is_active_check' => '"is_active" in (0, 1)']);
        StrictSchema::comment('reference_entry_states');

        Schema::create('reference_releases', function (Blueprint $t) {
            $t->id();
            $t->string('list_key', 40);
            $t->string('source', 200);
            $t->string('version', 100);
            $t->date('published_on');
            $t->string('package_version', 7);
            $t->string('package_hash', 64);
            $t->text('report');
            $t->timestamp('imported_at');
            $t->index(['list_key', 'package_version']);
        });
        StrictSchema::harden('reference_releases', ['reference_releases_package_hash_check' => 'length("package_hash") = 64']);
        StrictSchema::comment('reference_releases');
    }

    public function down(): void
    {
        foreach (['reference_releases', 'reference_entry_states', 'localities', 'municipalities', 'cantons', 'languages', 'countries'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function shared(Blueprint $t, string $table): void
    {
        $t->string('entry_source', 9);
        $t->uuid('organization_id')->nullable()->index();
        $t->boolean('is_active')->default(true);
        $t->date('valid_from')->nullable();
        $t->date('valid_until')->nullable();
        $t->foreignId('successor_id')->nullable()->index()->constrained($table);
        $t->timestamps();
    }
};
