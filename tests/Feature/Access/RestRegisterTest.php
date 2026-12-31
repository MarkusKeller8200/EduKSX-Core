<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\System\SystemChecks;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;

/** Ruheregister und Sperre bis zum Pflichtlauf (Architektur MX6; F108 n, #442). Nur erfundene Konten. */
final class RestRegisterTest extends BesideIdentTestCase
{
    private const TABLES = ['access_assignments', 'access_platform_assignments', 'access_rest_register', 'access_ident_transitions', 'identity_links', 'access_states', 'access_state_entries'];

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->root = sys_get_temp_dir().'/eduksx-ruhe-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.rest_register', ['key' => ErasureRegister::generateKey(), 'previous_keys' => [], 'path' => $this->root.'/ruhe']);
        $app['config']->set('eduksx.erasure.key', ErasureRegister::generateKey());
        $app['config']->set('eduksx.erasure.path', $this->root.'/loesch');
    }

    protected function setUp(): void
    {
        parent::setUp();
        RestRegister::initialize();
    }

    protected function tearDown(): void
    {
        if (app()->maintenanceMode()->active()) {
            app()->maintenanceMode()->deactivate();
        }
        $root = $this->root;
        parent::tearDown();
        File::deleteDirectory($root);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = array_map(fn (object $row): array => (array) $row, DB::table($table)->get()->all());
        }

        return $rows;
    }

    /** Datenbank ohne den Befehl des Core zurückspielen. */
    private function putBack(array $rows): void
    {
        foreach ($rows as $table => $content) {
            DB::table($table)->delete();
            DB::table($table)->insert($content);
        }
        $this->aged();
    }

    /** Die letzte Zeile liegt länger zurück als die Toleranz für laufende Transaktionen. */
    private function aged(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(31));
        RestRegister::forget();
    }

    private static function aborted(\Closure $step): void
    {
        try {
            DB::transaction(function () use ($step): void {
                $step();
                throw new \RuntimeException('Abbruch');
            });
        } catch (\RuntimeException) {
        }
    }

    public function test_restored_database_wakes_nothing(): void
    {
        $linked = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $other = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        $led = self::insert(self::LED, self::ADMIN, 'org_admin');
        $emergency = EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $backup = self::snapshot();

        $at = CarbonImmutable::now();
        IdentTransitions::connect();
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentTransitions::lead(self::LED, null, 1);
        CarbonImmutable::setTestNow($at->addDays(20));
        self::synced(self::LED);
        $this->assertFalse(RestRegister::paused());
        $this->putBack($backup);

        // sofort: nur das Notfallkonto wirkt, niemand vergibt oder entsperrt
        $this->assertTrue(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::ADMIN));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        self::refused(fn () => Assignments::installFirstAdmin(self::LED, self::ADMIN2));

        RestRegister::restored();
        $this->assertFalse(RestRegister::behind());
        $row = DB::table('access_assignments')->where('id', $linked)->first();
        $this->assertSame('register', $row->dormant_reason);
        $this->assertSame($at->format('Y-m-d H:i:s'), substr((string) $row->dormant_at, 0, 19));   // die Frist läuft weiter
        $this->assertNotNull(DB::table('access_assignments')->where('id', $led)->value('dormant_at'));
        $this->assertSame($at->getTimestamp(), IdentTransitions::ledSince(self::LED)?->getTimestamp());
        $this->assertSame($at->getTimestamp(), IdentTransitions::startedAt(AccessState::PLATFORM)?->getTimestamp());   // die 30 Tage beginnen nicht neu (#563)
        $this->assertTrue(RestRegister::paused());   // bis zum Pflichtlauf

        $this->assertTrue(RestRegister::release());
        $this->assertFalse(RestRegister::paused());
        $this->assertArrayHasKey($other, Assignments::effective(self::ORG, self::ADMIN));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        $this->assertSame($emergency, PlatformAssignments::effective(self::EMERGENCY)[0]['id']);
        $this->assertSame(1, self::logged('access.rest_register.applied'));
    }

    /** Eine Sicherung von vor dem Rückweg auf die lokale Anmeldung schaltet nicht still auf Ident zurück (AU4, #632). */
    public function test_restore_keeps_the_way_back_from_ident(): void
    {
        $ident = '0193a1b2-0000-7000-8000-00000000b00b';
        IdentTransitions::lead(self::LED, $ident);
        $led = self::snapshot();
        IdentTransitions::giveBack(self::LED);
        $this->assertTrue(IdentTransitions::reconciled(self::LED));
        $reconciled = self::snapshot();
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        EmergencyRole::remove(self::EMERGENCY, 'GS-2026-18');

        $this->putBack($led);
        RestRegister::restored();
        $this->assertTrue(IdentTransitions::returned(self::LED));
        $this->assertTrue(IdentTransitions::returned($ident));
        $this->assertTrue(IdentTransitions::awaitsReconciliation(self::LED), 'die Kontosperren fehlen: der Rückweg ist zu wiederholen');
        IdentTransitions::seen($ident);
        $this->assertSame([], IdentTransitions::led());

        $this->putBack($reconciled);   // kannte den Rückweg und den Abgleich
        RestRegister::restored();
        $this->assertTrue(IdentTransitions::returned(self::LED));
        $this->assertFalse(IdentTransitions::awaitsReconciliation(self::LED));

        IdentTransitions::lead(self::LED, $ident);   // später wieder zugeordnet
        $this->putBack($reconciled);
        RestRegister::restored();
        $this->assertSame([self::LED], IdentTransitions::led());
        $this->assertFalse(IdentTransitions::returned(self::LED));
    }

    public function test_unlinked_account_is_not_linked_again(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        $backup = self::snapshot();
        IdentityLinks::unlink(self::identity());
        $new = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
        $this->assertTrue(IdentityLinks::isLinked(self::ADMIN));
        $this->assertNull(Assignments::state($new));

        // wer gelöst hat, ist nicht bekannt: neu verknüpfen erst nach der Freigabe durch die Kontoverwaltung (VK4)
        try {
            IdentityLinks::link(self::identity(), self::PERSON);
            $this->fail('Erwartet: noch nicht freigegeben.');
        } catch (FederationFailed $e) {
            $this->assertSame('relink_not_released', $e->reason);
        }
    }

    /** Lösen über die Kontoverwaltung bzw. den Betrieb zählt gleich; bleibt eine zweite Verknüpfung, ist das Konto weiter verknüpft (#453). */
    public function test_unlink_by_management(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        Schema::table('identity_links', fn (Blueprint $t) => $t->dropUnique('identity_links_account_issuer_unique'));   // Bestand von vor #453
        DB::table('identity_links')->insert(['id' => $second = (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-2', 'account_id' => self::PERSON, 'linked_at' => CarbonImmutable::now()]);
        $entries = RestRegister::status()['entries'];
        $this->assertTrue(LinkManagement::clear($second, true));
        $this->assertSame($entries, RestRegister::status()['entries']);
        RestRegister::restored();
        $this->assertTrue(IdentityLinks::isLinked(self::PERSON));

        $backup = self::snapshot();
        Auth::setUser(new GenericUser(['id' => self::PERSON]));
        $request = $this->signedIn(self::PERSON);
        StepUp::confirmed($request);
        LinkManagement::unlinkOwn($request, 'ident');
        $this->assertSame($entries + 1, RestRegister::status()['entries']);
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
    }

    public function test_removed_emergency_role_stays_removed(): void
    {
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $backup = self::snapshot();
        EmergencyRole::remove(self::EMERGENCY, 'GS-2026-18');
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
    }

    /** Rücknahme der Transaktion: Ein lockernder Eintrag entsteht gar nicht, ein schützender gilt danach nicht. */
    public function test_rollback_never_loosens(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        IdentityLinks::link(self::identity(), self::PERSON);
        $entries = RestRegister::status()['entries'];
        self::aborted(fn () => IdentityLinks::unlink(self::identity()));
        $this->assertSame($entries, RestRegister::status()['entries']);
        $this->aged();
        $this->assertFalse(RestRegister::behind());

        $other = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        self::aborted(fn () => IdentityLinks::link(self::identity('sub-2'), self::ADMIN));
        self::aborted(fn () => self::aborted(fn () => IdentityLinks::link(self::identity('sub-2'), self::ADMIN)));   // verschachtelt
        $this->aged();
        $this->assertFalse(RestRegister::behind());
        $this->assertNull(DB::table('access_assignments')->where('id', $other)->value('dormant_at'));

        // auch nach dem Anwenden bleibt der abgebrochene Schritt ohne Wirkung
        RestRegister::restored();
        $this->assertNull(DB::table('access_assignments')->where('id', $other)->value('dormant_at'));
        $this->assertNotNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
    }

    /** Ein abgebrochener Schritt nach dem Zurückspielen verdeckt den Rückstand nicht; auch neue Einträge tun es nicht. */
    public function test_later_steps_do_not_hide_a_restore(): void
    {
        $backup = self::snapshot();
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->putBack($backup);
        $this->assertTrue(RestRegister::behind());
        self::aborted(fn () => IdentityLinks::link(self::identity('sub-2'), self::ADMIN));
        $this->assertTrue(RestRegister::behind());
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        $this->assertTrue(RestRegister::behind());
    }

    /** Das Ruhen überdauert das Ausschalten von Ident (MX6). */
    public function test_restore_without_ident(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $other = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        $backup = self::snapshot();
        IdentityLinks::link(self::identity(), self::PERSON);
        config(['eduksx.access_state.ident_url' => null]);
        $this->putBack($backup);
        $this->assertFalse(AccessState::connected());
        $this->assertTrue(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::ADMIN));
        $this->artisan('eduksx:ruheregister', ['--anwenden' => true])->assertSuccessful();
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertTrue(RestRegister::paused());
        $this->twoPeople('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-21'])->assertSuccessful();
        $this->assertArrayHasKey($other, Assignments::effective(self::ORG, self::ADMIN));
    }

    /** Bevor das Register begonnen ist, geschieht nichts still; ready() ist die Bedingung für die Produktion. */
    public function test_nothing_starts_by_itself(): void
    {
        $this->assertTrue(RestRegister::ready());
        DB::table('access_rest_register')->delete();
        File::deleteDirectory($this->root.'/ruhe');
        RestRegister::forget();
        $this->assertFalse(RestRegister::ready());
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertDirectoryDoesNotExist($this->root.'/ruhe');
        $this->assertFalse(RestRegister::paused());
        RestRegister::initialize();
        $this->assertSame(1, RestRegister::status()['entries']);

        config(['eduksx.erasure.key' => config('eduksx.rest_register.key')]);
        $this->assertFalse(RestRegister::separate());
        config(['eduksx.erasure.key' => null, 'eduksx.rest_register.path' => $this->root.'/../'.basename(storage_path())]);
        $this->assertFalse(RestRegister::separate());
        config(['eduksx.rest_register.path' => storage_path('ruhe')]);
        $this->assertFalse(RestRegister::separate());
    }

    /** Unlesbares Register: neu beginnen, das alte aufbewahren; unklare Notfallrollen enden. */
    public function test_everything_rests_with_a_broken_register(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity(), self::ADMIN);
        File::append((glob($this->root.'/ruhe/register-*.jsonl') ?: [''])[0], "kaputt\n");
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->twoPeople('eduksx:ruheregister', ['--alles-ruhen' => true, '--auftrag' => 'GS-2026-20'])->expectsOutputToContain('nicht ganz ab')->assertSuccessful();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $this->assertNotSame([], glob($this->root.'/ruhe/alt-*/register-*.jsonl'));
        $this->aged();
        $this->assertFalse(RestRegister::behind());
        $this->assertNull(RestRegister::status()['problem']);
    }

    /** Verlorenes Register oder dieselbe alte Datenbank zum zweiten Mal: Entzogenes und Gelöstes kommt nicht still zurück. */
    public function test_everything_rests_covers_lost_and_repeated_restores(): void
    {
        $role = EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity(), self::PERSON);
        DB::table('access_rest_register')->update(['position' => null]);   // Sicherung aus der Zeit vor dem Register
        RestRegister::forget();
        $backup = self::snapshot();
        RestRegister::restEverything('GS-2026-20');   // Register gehört nicht zu dieser Datenbank
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        IdentityLinks::unlink(self::identity());

        $this->putBack($backup);
        $this->assertTrue(RestRegister::paused());
        $this->assertFalse(RestRegister::restEverything('GS-2026-21')['complete']);
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));

        $this->putBack($backup);
        File::deleteDirectory($this->root.'/ruhe');
        $this->assertFalse(RestRegister::restEverything('GS-2026-22')['complete']);
        $this->assertSame(PlatformAssignments::REVOKED, DB::table('access_platform_assignments')->where('id', $role)->value('state'));
    }

    /** Ident und Schlüssel entfernt: Die Datenbank kennt ein Register, also gilt es als nicht lesbar. */
    public function test_missing_key_locks(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $key = config('eduksx.rest_register.key');
        config(['eduksx.access_state.ident_url' => null, 'eduksx.rest_register.key' => null]);
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->assertNotNull(RestRegister::refusal(CarbonImmutable::now()));
        foreach ([fn () => IdentityLinks::link(self::identity(), self::PERSON), fn () => IdentityLinks::link(self::identity('sub-2'), self::PERSON)] as $step) {
            try {
                config(['eduksx.access_state.ident_url' => self::ISSUER]);
                $step();
                $this->fail('Ohne Schlüssel keine Verknüpfung: Der Schritt fehlte im Register.');
            } catch (FederationFailed) {
            }
        }
        config(['eduksx.access_state.ident_url' => null]);
        // auch wenn die Datenbank aus der Zeit vor dem Register stammt
        $row = (array) DB::table('access_rest_register')->first();
        DB::table('access_rest_register')->delete();
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->assertNotNull(RestRegister::refusal(CarbonImmutable::now()));
        DB::table('access_rest_register')->insert($row);
        RestRegister::forget();
        $this->artisan('eduksx:ruheregister')->assertFailed();
        $this->artisan('eduksx:ruheregister', ['--anwenden' => true])->assertFailed();
        config(['eduksx.rest_register.key' => $key]);
        RestRegister::forget();
        $this->assertFalse(RestRegister::paused());

        // bewusst aufgeben: alles ruht, danach gilt das Register nicht mehr
        config(['eduksx.rest_register.key' => null]);
        RestRegister::restEverything('GS-2026-20');
        $this->assertTrue(RestRegister::release('GS-2026-21'));
        $this->assertFalse(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
    }

    /** Fehlt nur der Kopf, sperrt der Core, und `--einrichten` legt keinen neuen an. */
    public function test_missing_header_is_not_replaced(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        File::delete($this->root.'/ruhe/register.json');
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->artisan('eduksx:ruheregister', ['--einrichten' => true])->assertFailed();
        $this->assertFileDoesNotExist($this->root.'/ruhe/register.json');
    }

    /** Auch ohne eingetragenen Anbieter kommt eine gelöste Verknüpfung nicht zurück (A3). */
    public function test_unlinked_without_provider(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $backup = self::snapshot();
        IdentityLinks::unlink(self::identity());
        config(['eduksx.access_state.ident_url' => null, 'eduksx.federation.providers' => [], 'eduksx.federation.ident_provider' => null]);
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    /** Der Befehl zeigt jeden Zustand und nennt nie IDs. */
    public function test_command(): void
    {
        $this->artisan('eduksx:ruheregister', ['--schluessel' => true])->expectsOutputToContain('EDUKSX_REST_REGISTER_KEY=')->assertSuccessful();
        $this->artisan('eduksx:ruheregister', ['--einrichten' => true])->expectsOutputToContain('Bereits eingerichtet')->assertSuccessful();
        $this->twoPeople('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-21'])->expectsOutputToContain('nichts gesperrt')->assertSuccessful();
        $this->artisan('eduksx:ruheregister', ['--freigeben' => true])->assertFailed();   // ohne Auftrag
        RestRegister::restored();
        $this->artisan('eduksx:ruheregister')->expectsOutputToContain('Pflichtlauf nach dem Zurückspielen offen')->assertFailed();
        config(['eduksx.ident_reconciliation.enabled' => true]);
        $this->twoPeople('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-21'])->expectsOutputToContain('Bestandsabgleich ist eingeschaltet')->assertFailed();
        config(['eduksx.rest_register.path' => null]);
        DB::table('access_rest_register')->delete();
        RestRegister::forget();
        $this->artisan('eduksx:ruheregister')->expectsOutputToContain('Noch nicht begonnen')->assertSuccessful();
        config(['eduksx.rest_register.key' => null]);
        $this->artisan('eduksx:ruheregister')->expectsOutputToContain('Nicht eingerichtet')->assertSuccessful();
    }

    /** Falsch verknüpft, gelöst, richtig verknüpft: Die Sicherung bringt die falsche Identität auf keinem Weg zurück. */
    #[TestWith(['UTC'])]
    #[TestWith(['Europe/Zurich'])]
    public function test_relinked_account_does_not_get_the_old_identity_back(string $timezone): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set($timezone);   // `linked_at` steht in der Zeitzone des Moduls
        try {
            $this->relink();
        } finally {
            date_default_timezone_set($before);
        }
    }

    private function relink(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->setTimezone(date_default_timezone_get()));
        foreach (['anwenden', 'ruhen', 'zweimal ruhen'] as $way) {
            DB::table('identity_links')->delete();
            DB::table('identity_link_blocks')->delete();
            IdentityLinks::link(self::identity('sub-falsch'), self::PERSON);
            $backup = self::snapshot();
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
            IdentityLinks::unlink(self::identity('sub-falsch'));
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
            IdentityLinks::link(self::identity('sub-richtig'), self::PERSON);
            RestRegister::restored();
            $this->assertSame(self::PERSON, IdentityLinks::accountFor(self::identity('sub-richtig')), $way);   // ohne Zurückspielen bleibt die gültige

            $this->putBack($backup);
            if ($way === 'anwenden') {
                RestRegister::restored();
            } else {
                $this->assertTrue(RestRegister::restEverything('GS-2026-20')['complete']);
                if ($way === 'zweimal ruhen') {
                    $this->putBack($backup);
                    RestRegister::restEverything('GS-2026-21');
                }
            }
            RestRegister::release('GS-2026-22');
            $this->assertNull(IdentityLinks::accountFor(self::identity('sub-falsch')), $way);
        }
    }

    /** Eine Sperre aus Ident überdauert auch dieses Lösen; und gesperrt ist, wer nach der Sicherung verknüpft und gelöst wurde. */
    public function test_unlinking_after_a_restore_keeps_locks_and_blocks(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 1, 'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-1']]]);
        $backup = self::snapshot();
        IdentityLinks::unlink(self::identity());
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        IdentityLinks::unlink(self::identity('sub-2'));
        $this->putBack($backup);
        RestRegister::restored();
        RestRegister::release('GS-2026-22');
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
        $this->assertSame('blocked', IdentityLinks::identityBlock(self::identity()), 'auch kein neues Konto (#497)');
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->expectExceptionMessage('relink_not_released');
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
    }

    /** Gesperrt wird nur, wer nach der Sicherung gelöst wurde und noch besteht, auch nach einem abgebrochenen Schritt. */
    public function test_blocks_only_later_and_existing_accounts(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::unlink(self::identity());
        self::aborted(fn () => IdentityLinks::link(self::identity('sub-9'), self::ADMIN));   // die Datenbank kennt nun eine ungültige Zeile
        $backup = self::snapshot();
        foreach ([self::ADMIN, '0f1e2d3c-0000-4000-8000-0000000000ff'] as $account) {
            RestRegister::record(RestRegister::LINKED, $account);
            RestRegister::record(RestRegister::UNLINKED, $account);
        }
        $this->putBack($backup);
        RestRegister::restored();
        $this->assertSame([self::ADMIN], DB::table('identity_link_blocks')->pluck('account_id')->all());
    }

    /** Ohne Ident ist das Lösen eines eingetragenen anderen Anbieters kein Lösen von Ident. */
    public function test_other_provider_is_not_ident(): void
    {
        $issuer = (string) Federation::provider('google')?->issuer;
        IdentityLinks::link(new Identity(provider: 'google', issuer: $issuer, subject: 'g-1'), self::PERSON);
        config(['eduksx.access_state.ident_url' => null, 'eduksx.federation.ident_provider' => null, 'eduksx.federation.providers.ident' => null]);
        config(['eduksx.federation.providers' => array_filter(config('eduksx.federation.providers'))]);
        $entries = RestRegister::status()['entries'];
        IdentityLinks::unlink(new Identity(provider: 'google', issuer: $issuer, subject: 'g-1'));
        $this->assertSame($entries, RestRegister::status()['entries']);
    }

    /** Entziehen geht immer, auch wenn sich das Register nicht schreiben lässt. */
    public function test_emergency_role_ends_without_register(): void
    {
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        File::delete($this->root.'/ruhe/register.json');
        $this->artisan('eduksx:notfallkonto-rolle', ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-18', '--kuerzel' => 'ab', '--entfernen' => true])
            ->expectsOutputToContain('nicht auf dem Stand')->assertSuccessful();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
    }

    /** Fällt das Register aus, wirkt nur das Notfallkonto, und nichts Schützendes geschieht ohne Eintrag. */
    public function test_unavailable_register(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity('sub-2'), self::STAFF);
        File::move($this->root.'/ruhe/register.json', $this->root.'/weg.json');
        File::delete(glob($this->root.'/ruhe/register-*.jsonl') ?: []);
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        try {
            IdentityLinks::link(self::identity(), self::PERSON);
            $this->fail('Ohne Register keine Verknüpfung.');
        } catch (FederationFailed $e) {
            $this->assertSame('not_configured', $e->reason);
        }
        $this->assertFalse(IdentityLinks::isLinked(self::PERSON));
        $this->assertFileDoesNotExist($this->root.'/ruhe/register.json');
        $this->artisan('eduksx:ruheregister')->assertFailed();
    }

    /** Kennt die Datenbank das Register nicht, hilft nur der ausdrückliche Auftrag. */
    public function test_everything_rests_only_by_order(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity(), self::ADMIN);
        DB::table('access_rest_register')->delete();
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        $this->artisan('eduksx:ruheregister', ['--anwenden' => true])->assertFailed();
        $this->assertNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
        $this->artisan('eduksx:ruheregister', ['--alles-ruhen' => true])->assertFailed();   // ohne Auftrag
        $this->twoPeople('eduksx:ruheregister', ['--alles-ruhen' => true, '--auftrag' => 'GS-2026-20'])->assertSuccessful();
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));   // vielleicht entzogen: neu setzen
        $this->aged();
        $this->assertFalse(RestRegister::behind());
        $this->twoPeople('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-21'])->assertSuccessful();
        $this->artisan('eduksx:ruheregister')->assertSuccessful();
        $this->assertFalse(RestRegister::paused());
    }

    /** Der Lauf jede Minute erkennt eine ohne den Befehl zurückgespielte Datenbank. */
    public function test_minutely_run_applies_the_register(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $backup = self::snapshot();
        DormantAssignments::restAccount(self::PERSON);
        $this->putBack($backup);
        $this->artisan('eduksx:zugriffsstand');
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertTrue(RestRegister::status()['pending']);
    }

    /** Ganzer Weg mit dem Zurückspielen des Core: prüfen, anwenden, sperren. */
    public function test_core_restore_applies_the_register(): void
    {
        $keys = BackupCipher::generateKeypair();
        config(['eduksx.backups.path' => $this->root.'/core', 'eduksx.backups.work_path' => $this->root.'/arbeit', 'eduksx.backups.public_key' => $keys['public_key'],
            'eduksx.backups.features.restore_command' => true]);
        ErasureRegister::initialize();
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $manifest = BackupWriter::create('manual', new Actor('user', self::ADMIN));
        IdentityLinks::link(self::identity(), self::PERSON);
        BackupRestore::run($manifest['id'], $keys['keypair'], false, Actor::console());
        $this->assertSame('register', DB::table('access_assignments')->where('id', $id)->value('dormant_reason'));
        $this->assertTrue(RestRegister::paused());

        File::append((glob($this->root.'/ruhe/register-*.jsonl') ?: [''])[0], "kaputt\n");
        $this->expectException(BackupRefused::class);
        BackupRestore::run($manifest['id'], $keys['keypair'], true, Actor::console());
    }

    /** Eine Zeile nennt nur Art, ID und Zeitpunkt, verschlüsselt. */
    public function test_register_content_is_sealed(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $raw = (string) file_get_contents((glob($this->root.'/ruhe/register-*.jsonl') ?: [''])[0]);
        $this->assertStringNotContainsString(self::PERSON, $raw);
        $this->assertStringNotContainsString('sub-1', $raw);
        $this->assertSame(1, substr_count($raw, "\n"));
    }

    /** #559: Was gilt, bleibt; der Rest geht nach der Frist, und jede Sicherung aus dieser Zeit lässt sich noch zurückspielen. */
    public function test_shortens_after_the_oldest_backup(): void
    {
        config(['eduksx.rest_register.backup_days' => 60]);
        $start = CarbonImmutable::now();
        $resting = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        IdentityLinks::link(self::identity(), self::PERSON);   // bleibt verknüpft, die Zuweisung ruht
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        IdentityLinks::unlink(self::identity('sub-2'));
        self::aborted(fn () => RestRegister::record(RestRegister::LINKED, 'abgebrochen'));
        $entries = RestRegister::status()['entries'];
        $quiet = self::snapshot();   // danach geschieht lange nichts

        CarbonImmutable::setTestNow($start->addDays(60));
        $this->assertSame(0, RestRegister::shorten());
        $this->assertSame($entries, RestRegister::status()['entries']);

        CarbonImmutable::setTestNow($start->addDays(62));
        $this->assertSame(3, RestRegister::shorten());   // ADMIN verknüpft und gelöst, abgebrochener Schritt
        $this->assertStringNotContainsString(self::ADMIN, self::plain());
        $this->assertStringNotContainsString('abgebrochen', self::plain());
        $this->assertStringContainsString(self::PERSON, self::plain());
        $this->assertStringContainsString($resting, self::plain());
        $this->assertSame([], glob($this->root.'/ruhe/{alt,neu}-*', GLOB_BRACE));
        $this->assertFalse(RestRegister::paused());
        $this->assertSame(0, RestRegister::shorten());   // nichts mehr zu tun

        // seither gelöst, dann eine Sicherung von vor dem Kürzen: erkannt und angewendet
        IdentityLinks::unlink(self::identity());
        $this->putBack($quiet);
        $this->assertTrue(RestRegister::behind());
        $this->assertSame(0, RestRegister::shorten());   // Rückstand: nichts anrühren
        RestRegister::restored();
        $this->assertFalse(RestRegister::behind());
        $this->assertFalse(IdentityLinks::linkedTo(self::ISSUER, self::PERSON));
        $this->assertNotNull(RestRegister::refusal($start));
        $this->assertNull(RestRegister::refusal($start->addDays(5)));
    }

    /** Nach dem zweiten Kürzen passt auch eine Sicherung, die zwischen beiden entstand. */
    public function test_shortening_twice_keeps_backups_usable(): void
    {
        config(['eduksx.rest_register.backup_days' => 30]);
        $start = CarbonImmutable::now();
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::unlink(self::identity());
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        CarbonImmutable::setTestNow($start->addDays(35));
        $this->assertSame(2, RestRegister::shorten());
        CarbonImmutable::setTestNow($start->addDays(50));
        $between = self::snapshot();   // kennt die letzte Zeile des ersten Kürzens
        DB::table(Federation::TABLE)->where('account_id', self::ADMIN)->delete();   // Konto im Modul gelöscht
        CarbonImmutable::setTestNow($start->addDays(70));
        $this->assertSame(1, RestRegister::shorten());
        $this->assertStringNotContainsString(self::ADMIN, self::plain());
        IdentityLinks::link(self::identity('sub-3'), self::STAFF);
        $this->putBack($between);
        $this->assertTrue(RestRegister::behind());
        RestRegister::restored();   // bricht ab, wenn der Stand der Datenbank nicht vorkommt
        $this->assertFalse(RestRegister::behind());
    }

    /** Eine Datenbank von vor der Frist kennt nur eine Zeile, nach der Einträge fehlen: gesperrt, nicht still angewendet. */
    public function test_older_database_stays_locked(): void
    {
        config(['eduksx.rest_register.backup_days' => 30]);
        $start = CarbonImmutable::now();
        EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        IdentityLinks::link(self::identity(), self::PERSON);
        $old = self::snapshot();
        EmergencyRole::remove(self::EMERGENCY, 'GS-2026-18');
        CarbonImmutable::setTestNow($start->addDays(40));
        $this->assertGreaterThan(0, RestRegister::shorten());
        $this->putBack($old);
        $this->assertTrue(RestRegister::paused());
        try {
            RestRegister::restored();
            $this->fail('Angewendet, obwohl Einträge fehlen.');
        } catch (ErasureRegisterUnavailable) {
        }
        $this->assertTrue(RestRegister::paused());
        $this->assertFalse(RestRegister::restEverything('GS-2026-19')['complete']);
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
    }

    /** Endet der Prozess mitten im Ersetzen, sperrt es zuerst; der nächste Lauf holt das bisherige Register zurück. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_hard_stop_is_repaired(bool $complete): void
    {
        config(['eduksx.rest_register.backup_days' => 30]);
        IdentityLinks::link(self::identity(), self::PERSON);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMonth());
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN);
        $before = self::plain();
        $archive = $this->root.'/ruhe/alt-20270123-080000-ab12';
        $draft = $this->root.'/ruhe/neu-0123abcd';
        File::makeDirectory($archive);
        File::makeDirectory($draft);
        File::put($draft.'/register.json', 'Entwurf');
        $files = glob($this->root.'/ruhe/register-*.jsonl') ?: [];
        $this->assertCount(2, $files);
        foreach ([$this->root.'/ruhe/register.json', ...($complete ? $files : [$files[0]])] as $file) {
            File::move($file, $archive.'/'.basename($file));
        }
        if ($complete) {
            File::put($files[1], "neu\n");   // schon ein Teil des neuen Registers
        }
        RestRegister::forget();
        $this->assertTrue(RestRegister::paused());
        RestRegister::shorten();
        $this->assertFalse(RestRegister::paused());
        $this->assertSame($before, self::plain());
        $this->assertDirectoryDoesNotExist($draft);
        $this->assertDirectoryDoesNotExist($archive);
    }

    /** Einträge innerhalb der Frist behalten ihren Vorgänger: Eine Sicherung kann den Stand dazwischen enthalten. */
    public function test_recent_steps_keep_their_predecessor(): void
    {
        config(['eduksx.rest_register.backup_days' => 30]);
        $start = CarbonImmutable::now();
        IdentityLinks::link(self::identity(), self::PERSON);
        CarbonImmutable::setTestNow($start->addDays(40));
        IdentityLinks::unlink(self::identity());
        $this->assertSame(0, RestRegister::shorten());
        $this->assertSame(2, RestRegister::status()['entries']);
    }

    public function test_without_the_retention_nothing_is_shortened(): void
    {
        Log::spy();
        config(['eduksx.system.checks' => ['rest_register']]);
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::unlink(self::identity());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addYears(3));
        foreach ([null, '', 'abc', 0, -5] as $days) {
            config(['eduksx.rest_register.backup_days' => $days]);
            $this->assertSame(0, RestRegister::shorten());
            $this->assertNull(RestRegister::backupDays());
        }
        $this->assertSame(2, RestRegister::status()['entries']);
        Log::shouldHaveReceived('warning')->with('eduksx.rest_register.backup_days_missing')->times(5);
        $this->assertStringContainsString('EDUKSX_REST_REGISTER_BACKUP_DAYS', SystemChecks::run()[0]->hint ?? '');
        $this->assertSame('warning', RestRegister::health()[0][0]);
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertSame('error', RestRegister::health()[0][0]);

        config(['eduksx.rest_register.backup_days' => 3]);   // nie unter 30 Tagen
        $this->assertSame('ok', RestRegister::health()[0][0]);
        IdentityLinks::link(self::identity(), self::STAFF);
        IdentityLinks::unlink(self::identity());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(20));
        $this->assertSame(2, RestRegister::shorten());
        $this->assertStringContainsString(self::STAFF, self::plain());
        File::deleteDirectory($this->root.'/ruhe');
        RestRegister::forget();
        $this->assertSame('error', RestRegister::health()[0][0]);
    }

    /** Bricht das Kürzen ab, gilt das bisherige Register weiter. */
    public function test_failed_shortening_changes_nothing(): void
    {
        config(['eduksx.rest_register.backup_days' => 30]);
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::unlink(self::identity());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(40));
        $before = self::plain();
        $pgsql = DB::connection()->getDriverName() === 'pgsql';
        DB::unprepared($pgsql
            ? "CREATE FUNCTION kaputt() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'kaputt'; END $$; CREATE TRIGGER kaputt BEFORE UPDATE OF position ON access_rest_register FOR EACH ROW EXECUTE FUNCTION kaputt()"
            : "CREATE TRIGGER kaputt BEFORE UPDATE OF position ON access_rest_register BEGIN SELECT RAISE(ABORT, 'kaputt'); END");
        try {
            RestRegister::shorten();
            $this->fail('Nicht abgebrochen.');
        } catch (QueryException) {
        }
        DB::unprepared($pgsql ? 'DROP TRIGGER kaputt ON access_rest_register; DROP FUNCTION kaputt()' : 'DROP TRIGGER kaputt');
        $this->assertSame($before, self::plain());
        $this->assertFalse(RestRegister::behind());
        $this->assertSame(2, RestRegister::shorten());
    }

    /** Abgelöste Register gehen nach derselben Frist; danach setzt der Befehl für die erste Admin-Person die Rechteverwaltung neu ein (MX6 b). */
    public function test_after_everything_rests(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $start = CarbonImmutable::now();
        RestRegister::restEverything('GS-2026-20');
        RestRegister::release('GS-2026-21');
        $this->assertCount(1, glob($this->root.'/ruhe/alt-*') ?: []);
        $this->artisan('eduksx:erster-admin', ['organisation' => self::ORG, 'konto' => self::ADMIN2, '--auftrag' => 'GS-2026-22', '--kuerzel' => 'ab'])->assertSuccessful();

        config(['eduksx.rest_register.backup_days' => 30]);
        CarbonImmutable::setTestNow($start->addDays(30));
        RestRegister::shorten();
        $this->assertCount(1, glob($this->root.'/ruhe/alt-*') ?: []);
        CarbonImmutable::setTestNow($start->addDays(32));
        RestRegister::shorten();
        $this->assertSame([], glob($this->root.'/ruhe/alt-*'));
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.rest_register.shortened')->count());
    }

    /** Inhalt des Registers im Klartext. */
    private static function plain(): string
    {
        $out = '';
        $file = (new \ReflectionMethod(RestRegister::class, 'file'))->invoke(null);
        foreach ($file->read() as $entry) {
            unset($entry['h']);
            $out .= json_encode($entry)."\n";
        }

        return $out;
    }
}
