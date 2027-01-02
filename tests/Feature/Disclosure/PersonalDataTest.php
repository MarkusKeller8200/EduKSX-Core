<?php

namespace EduKSX\Core\Tests\Feature\Disclosure;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Disclosure\DisclosureSection;
use EduKSX\Core\Disclosure\DisclosureSubject;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\ExpectationFailedException;
use stdClass;

/** Auskunft «alle Daten einer Person» mit Abschnitten des Moduls (#658). Alle Daten erfunden. */
final class PersonalDataTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    private const ME = '0f1e2d3c-0000-4000-8000-0000000000c1';

    private const OTHER = '0f1e2d3c-0000-4000-8000-0000000000c2';

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/passkeys');
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['eduksx.disclosure.assessed_on' => '2026-12-31']);
        Schema::create('desk_loans', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('item');
            $t->string('approved_by_id')->nullable();
            $t->string('approved_by_name')->nullable();
            $t->string('pin')->nullable();
            $t->string('desk_note')->nullable();
            $t->string('import_key')->nullable();
            $t->boolean('guarded')->default(false);
            $t->dateTime('lent_at')->nullable();
        });
        DataClasses::define(['desk_loans' => [
            'id' => 'internal', 'organization_id' => 'internal', 'user_id' => 'internal', 'item' => 'internal', 'approved_by_id' => 'internal', 'approved_by_name' => 'personal',
            'pin' => 'secret', 'desk_note' => 'personal', 'import_key' => 'internal', 'guarded' => 'internal', 'lent_at' => 'internal',
        ]]);
        Descriptions::define(['desk_loans' => ['table' => ['Ausleihe am Schalter', 'Organisation', 'erfasst am Schalter'], 'columns' => [
            'item' => 'Gegenstand', 'approved_by_id' => 'Bewilligt von', 'approved_by_name' => 'Name der bewilligenden Person', 'desk_note' => 'Notiz am Schalter', 'import_key' => 'Importschlüssel', 'lent_at' => 'Ausgeliehen am',
        ]]]);
        PersonalData::register($this->section());
    }

    protected function tearDown(): void
    {
        PersonalData::reset();
        DataClasses::reset();
        Descriptions::reset();
        Schema::dropIfExists('desk_loans');
        parent::tearDown();
    }

    public function test_person_gets_reported_fields_without_secrets_and_others(): void
    {
        $this->loan(['item' => 'Laptop', 'approved_by_id' => self::OTHER, 'approved_by_name' => 'Petra Muster', 'pin' => '4711', 'desk_note' => 'Notiz', 'import_key' => 'k-1', 'lent_at' => '2027-01-01 08:00:00']);
        $this->loan(['item' => 'Kamera', 'approved_by_id' => self::ME, 'approved_by_name' => 'Ich Selbst']);
        $this->loan(['item' => 'Fremdes', 'user_id' => self::OTHER]);

        $export = PersonalData::forPerson($this->user(self::ME));
        $loans = $this->sectionOf($export, 'loans');

        $this->assertSame('eduksx.personal-data/1', $export['format']);
        $this->assertSame('person', $export['version']);
        $this->assertSame(PersonalData::NOTICE, $export['notice']);
        $this->assertArrayNotHasKey('review', $export);
        $this->assertArrayNotHasKey('withheld', $export);
        $this->assertSame('Ausleihe am Schalter', $loans['purpose']);
        $this->assertSame('Gegenstand', $loans['fields']['item']);
        $this->assertSame(['item' => 'Laptop', 'approved_by_id' => 'andere Person', 'approved_by_name' => 'andere Person', 'lent_at' => '2027-01-01T08:00:00Z'], $loans['rows'][0]);
        $this->assertSame([self::ME, 'Ich Selbst'], [$loans['rows'][1]['approved_by_id'], $loans['rows'][1]['approved_by_name']]);
        $this->assertCount(2, $loans['rows']);
        $this->assertSame([
            ['field' => 'desk_note', 'label' => 'Notiz am Schalter', 'reason' => 'nur in der Auskunft durch die Administration'],
            ['field' => 'import_key', 'label' => 'Importschlüssel', 'reason' => 'nur technisch'],
        ], $loans['omitted']);
        $json = (string) json_encode($export);
        foreach (['4711', 'Petra', 'Fremdes', 'k-1', self::OTHER] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_secret_field_never_appears_even_if_reported(): void
    {
        $this->loan(['item' => 'Laptop', 'pin' => '4711']);
        PersonalData::register(new DisclosureSection('loans', 'Ausleihen', 'desk_loans', ['user_id'], fields: ['item', 'pin']));

        $loans = $this->sectionOf(PersonalData::forPerson($this->user(self::ME)), 'loans');
        $this->assertSame([['item' => 'Laptop']], $loans['rows']);
        $this->assertArrayNotHasKey('pin', $loans['fields']);
        $this->assertContains('Abschnitt «loans»: «desk_loans.pin» ist geheim und erscheint nie.', PersonalData::problems(['desk_loans']));
    }

    /** B2b AS2, AS3, AS6: Die Auskunft mit und ohne Sperre lässt sich nicht unterscheiden. */
    public function test_protection_of_others_leaves_no_trace_for_the_person(): void
    {
        $this->loan(['item' => 'Laptop']);
        $before = PersonalData::forPerson($this->user(self::ME));
        $this->loan(['item' => 'Gesperrtes', 'guarded' => true]);
        $after = PersonalData::forPerson($this->user(self::ME));

        unset($before['created_at'], $after['created_at']);
        foreach ([&$before, &$after] as &$export) {
            $export['sections'] = array_values(array_filter($export['sections'], fn (array $section): bool => $section['key'] !== 'security_events'));   // der erste Abruf steht selbst im Protokoll
        }
        $this->assertSame($before, $after);
        $entries = DB::table(SecurityLog::table())->where('action', PersonalData::ACTION)->orderBy('id')->pluck('details')->map(fn ($details) => json_decode((string) $details, true))->all();
        $this->assertSame($entries[0]['sections'], $entries[1]['sections']);
        $this->assertSame($entries[0]['entries'] + 1, $entries[1]['entries']);   // nur der Protokolleintrag des ersten Abrufs
    }

    /** KONZEPT-ADMINSEITEN E4-5 (#681): Auch die API ist ohne gültiges Datum gesperrt. */
    public function test_administration_is_locked_without_a_valid_assessment_date(): void
    {
        PersonalData::authorizeUsing(fn (): bool => true);
        foreach ([null, '', 'ja', '2026-02-30', '31.12.2026', now()->addDays(2)->toDateString()] as $date) {
            config(['eduksx.disclosure.assessed_on' => $date]);
            try {
                PersonalData::forAdministration(self::A, self::ME, $this->user(self::OTHER), 'AUS-2027-0007');
                $this->fail('Trotz Sperre erstellt: '.var_export($date, true));
            } catch (LogicException $e) {
                $this->assertStringContainsString('assessed_on', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table(SecurityLog::table())->where('action', PersonalData::ACTION)->count());
        $this->assertSame('person', PersonalData::forPerson($this->user(self::ME))['version']);
    }

    public function test_administration_needs_right_case_and_sees_withheld_only_with_right(): void
    {
        $this->loan(['item' => 'Laptop', 'desk_note' => 'Notiz']);
        $this->loan(['item' => 'Gesperrtes', 'guarded' => true]);
        $this->loan(['item' => 'Andere Schule', 'organization_id' => self::B]);
        SecurityLog::step('auth.login', ['type' => 'account', 'id' => self::ME], 'ok', self::B, [], null, new Actor('user', self::ME));
        PersonalData::authorizeUsing(fn ($by, string $organizationId, string $account): bool => $organizationId === self::A && $account === self::ME);

        $export = PersonalData::forAdministration(self::A, self::ME, $this->user(self::OTHER), 'AUS-2027-0007');
        $loans = $this->sectionOf($export, 'loans');
        $this->assertSame(PersonalData::REVIEW, $export['review']);
        $this->assertSame(PersonalData::NOTICE, $export['notice']);
        $this->assertArrayNotHasKey('withheld', $export);
        $this->assertSame(['Laptop'], array_column($loans['rows'], 'item'));
        $this->assertSame('Notiz', $loans['rows'][0]['desk_note']);
        $this->assertSame([], $this->sectionOf($export, 'security_events')['rows']);
        $this->assertStringNotContainsString('Gesperrtes', (string) json_encode($export));

        PersonalData::withheldUsing(fn (): bool => true);
        $export = PersonalData::forAdministration(self::A, self::ME, $this->user(self::OTHER), 'AUS-2027-0007');
        $this->assertSame(['Gesperrtes'], array_column($export['withheld'][0]['rows'], 'item'));
        $this->assertSame(['Laptop'], array_column($this->sectionOf($export, 'loans')['rows'], 'item'));

        $entry = DB::table(SecurityLog::table())->where('action', PersonalData::ACTION)->orderByDesc('id')->first();
        $this->assertInstanceOf(stdClass::class, $entry);
        $this->assertSame([self::OTHER, self::ME, self::A, 'ok'], [$entry->actor_id, $entry->target_id, $entry->organization_id, $entry->result]);
        $details = json_decode((string) $entry->details, true);
        $this->assertSame(['subject_access', 'AUS-2027-0007', 'administration', true], [$details['purpose'], $details['case'], $details['version'], $details['protected']]);
        $this->assertStringNotContainsString('Laptop', (string) $entry->details);
    }

    /** AS2: Der zurückgehaltene Teil schützt andere gerade vor dieser Person. */
    public function test_nobody_discloses_about_themselves_as_administration(): void
    {
        PersonalData::authorizeUsing(fn (): bool => true);
        PersonalData::withheldUsing(fn (): bool => true);
        try {
            PersonalData::forAdministration(self::A, self::ME, $this->user(self::ME), 'AUS-2027-0007');
            $this->fail('Auskunft über sich selbst');
        } catch (AuthorizationException) {
            $this->assertSame('denied', DB::table(SecurityLog::table())->where('action', PersonalData::ACTION)->value('result'));
        }
    }

    public function test_log_entries_protecting_others_are_withheld_and_redirects_are_neutral(): void
    {
        foreach (['pupils.protection_set', 'identity.redirect_agreed', 'auth.login'] as $action) {
            SecurityLog::step($action, ['type' => 'account', 'id' => self::ME], 'ok', self::A);
        }
        PersonalData::withholdEvents(['pupils.protection_set']);
        $export = PersonalData::forPerson($this->user(self::ME));
        $this->assertSame(['auth.login', 'identity.request_decided'], array_column($this->sectionOf($export, 'security_events')['rows'], 'action'));
        $this->assertStringNotContainsString('protection', (string) json_encode($export));

        PersonalData::authorizeUsing(fn (): bool => true);
        PersonalData::withheldUsing(fn (): bool => true);
        $export = PersonalData::forAdministration(self::A, self::ME, $this->user(self::OTHER), 'AUS-2027-0007');
        $this->assertSame(['pupils.protection_set'], array_column($export['withheld'][0]['rows'], 'action'));
    }

    public function test_table_without_organization_stays_out_of_the_administration_version(): void
    {
        Schema::create('desk_items', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('teacher_id')->nullable();
            $t->string('contact_name')->nullable();
        });
        DB::table('desk_items')->insert(['id' => (string) Str::uuid7(), 'user_id' => self::ME, 'contact_name' => 'Petra Muster']);
        $section = fn (array $more = []): DisclosureSection => new DisclosureSection(...['key' => 'items', 'label' => 'Positionen', 'table' => 'desk_items', 'person' => ['user_id'],
            'fields' => ['teacher_id', 'contact_name'], 'terms' => ['teacher_id' => 'Lehrperson', 'contact_name' => 'Kontakt'], 'purpose' => 'Test', ...$more]);
        PersonalData::register($section());
        PersonalData::authorizeUsing(fn (): bool => true);
        $disclose = fn (): array => PersonalData::forAdministration(self::A, self::ME, $this->user(self::OTHER), 'AUS-2027-0007');

        $export = $disclose();
        $this->assertNotContains('items', array_column($export['sections'], 'key'));
        $this->assertContains('Positionen', array_column($export['not_included'], 'label'));
        $problems = implode("\n", PersonalData::problems(['desk_items']));
        foreach (['nennt keine Organisation', 'desk_items.teacher_id» kann eine andere Person nennen', 'desk_items.contact_name» kann eine andere Person nennen'] as $expected) {
            $this->assertStringContainsString($expected, $problems);
        }

        PersonalData::register($section(['accountWide' => true, 'others' => ['teacher_id'], 'checked' => ['contact_name']]));
        $this->assertSame([], PersonalData::problems(['desk_items']));
        $this->assertCount(1, $this->sectionOf($disclose(), 'items')['rows']);
        Schema::drop('desk_items');
    }

    public function test_administration_is_refused_and_logged_without_right(): void
    {
        $by = $this->user(self::OTHER);
        try {
            PersonalData::forAdministration(self::A, self::ME, $by, 'AUS-2027-0007');
            $this->fail('ohne authorizeUsing() keine Auskunft');
        } catch (LogicException $e) {
            $this->assertStringContainsString('authorizeUsing', $e->getMessage());
        }
        PersonalData::authorizeUsing(fn (): bool => false);
        try {
            PersonalData::forAdministration(self::A, self::ME, $by, 'AUS-2027-0007');
            $this->fail('ohne Recht keine Auskunft');
        } catch (AuthorizationException) {
            $this->assertSame(1, DB::table(SecurityLog::table())->where('action', PersonalData::ACTION)->where('result', 'denied')->count());
        }
        $this->expectException(InvalidArgumentException::class);
        PersonalData::forAdministration(self::A, 'petra.muster@schule.example', $by, 'AUS-2027-0007');
    }

    public function test_person_sees_own_log_of_all_organizations(): void
    {
        SecurityLog::step('auth.login', null, 'ok', self::A, [], null, new Actor('user', self::ME));
        SecurityLog::step('auth.login', null, 'ok', null, [], null, new Actor('user', self::ME));
        SecurityLog::step('auth.login', null, 'ok', self::B, ['note' => 'fremd'], null, new Actor('user', self::OTHER));

        $events = $this->sectionOf(PersonalData::forPerson($this->user(self::ME)), 'security_events');
        $this->assertSame(['auth.login', 'auth.login'], array_column($events['rows'], 'action'));
        $this->assertTrue($events['complete']);
    }

    public function test_conformance_reports_gaps(): void
    {
        PersonalData::reset();
        $this->assertStringContainsString('Tabelle «desk_loans» hat Personenbezug', PersonalData::problems(['desk_loans'])[0]);
        try {
            $this->assertPersonalDataComplete(['accounts', 'notes', 'folders']);
            $this->fail('Lücke nicht gemeldet');
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('desk_loans', $e->getMessage());
        }
        PersonalData::exempt('desk_loans', 'nur für den Test');
        $this->assertSame([], PersonalData::problems(['desk_loans']));
        PersonalData::register(new DisclosureSection('loans', 'Ausleihen', 'desk_loans', ['user_id'], fields: ['item', 'gone']));
        $problems = implode("\n", PersonalData::problems(['desk_loans']));
        $this->assertStringContainsString('Die Spalte «desk_loans.gone» gibt es nicht.', $problems);
        $this->assertStringContainsString('Spalte «desk_loans.desk_note»: Die Auskunft sagt nichts dazu', $problems);
        $this->assertStringNotContainsString('desk_loans.pin', $problems);
    }

    public function test_map_prepares_rows_but_adds_no_fields(): void
    {
        $this->loan(['item' => 'TGFwdG9w']);
        PersonalData::register(new DisclosureSection('loans', 'Ausleihen', 'desk_loans', fields: ['item'],
            select: fn ($q, DisclosureSubject $who) => $q->whereIn('user_id', $who->ids()),
            map: fn (array $row): array => ['item' => base64_decode((string) $row['item']), 'extra' => 'x'] + $row));

        $this->assertSame([['item' => 'Laptop']], $this->sectionOf(PersonalData::forPerson($this->user(self::ME)), 'loans')['rows']);
    }

    public function test_separated_tables_need_the_organizations_of_the_person(): void
    {
        $this->loan(['item' => 'Laptop']);
        $this->loan(['item' => 'Andere Schule', 'organization_id' => self::B]);
        if (! RowSecurity::supported()) {
            $this->assertCount(2, $this->sectionOf(PersonalData::forPerson($this->user(self::ME), [self::A, self::B]), 'loans')['rows']);

            return;
        }
        RowSecurity::protect('desk_loans');
        $both = PersonalData::forPerson($this->user(self::ME), [self::A, self::B]);
        $this->assertCount(2, $this->sectionOf($both, 'loans')['rows']);
        $this->expectException(LogicException::class);
        PersonalData::forPerson($this->user(self::ME));
    }

    public function test_invalid_sections_are_refused_and_file_is_not_stored(): void
    {
        $response = PersonalData::response(['notice' => 'für später'], 'Meine Daten');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('/^attachment; filename="meine-daten-\d{4}-\d{2}-\d{2}\.json"$/', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('für später', (string) $response->getContent());

        foreach ([
            fn () => new DisclosureSection('Loans', 'x', 'desk_loans', ['user_id']),
            fn () => new DisclosureSection('loans', 'x', 'desk_loans'),
            fn () => new DisclosureSection('loans', 'x', 'desk_loans', ['user_id'], fields: ['item'], omitted: ['item' => 'doppelt']),
            fn () => new DisclosureSection('loans', 'x', 'desk_loans', ['user_id'], omitted: ['item' => ' ']),
            fn () => PersonalData::exempt('desk_loans', ''),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('ungültige Angabe angenommen');
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith('Auskunft:', $e->getMessage());
            }
        }
    }

    private function section(): DisclosureSection
    {
        return new DisclosureSection('loans', 'Ausleihen', 'desk_loans', ['user_id'],
            fields: ['item', 'approved_by_id', 'approved_by_name', 'lent_at'],
            administrationOnly: ['desk_note'],
            omitted: ['import_key' => 'nur technisch'],
            concealed: ['organization_id' => 'für den Test', 'guarded' => 'Der Hinweis verriete die Sperre.'],
            names: ['approved_by_name' => 'approved_by_id'],
            withheld: fn (stdClass $row): bool => (bool) $row->guarded);
    }

    /** @param  array<string, mixed>  $values */
    private function loan(array $values): void
    {
        DB::table('desk_loans')->insert([...['id' => (string) Str::uuid7(), 'organization_id' => self::A, 'user_id' => self::ME, 'item' => 'Gegenstand'], ...$values]);
    }

    /**
     * @param  array<string, mixed>  $export
     * @return array<string, mixed>
     */
    private function sectionOf(array $export, string $key): array
    {
        return array_column($export['sections'], null, 'key')[$key];
    }

    private function user(string $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }
}
