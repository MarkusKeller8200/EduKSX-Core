<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CommandNoticeMail;
use EduKSX\Core\Access\CommandProof;
use EduKSX\Core\Access\CommandRun;
use EduKSX\Core\Access\EmergencyGrants;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Platform\Manifest;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use RuntimeException;

/**
 * Nachweis heikler Befehle auf dem Server und Plattformangaben im Manifest (Architektur KONZEPT-ROLLEN §8o SB2–SB5, SB7;
 * Rollenkonzept F136; #555). Nur erfundene Angaben.
 */
final class CommandProofTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private const CONTACT = 'betrieb@schule.example';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        foreach (['access_state.enabled' => true, 'access_state.local' => true, 'access_state.local_production' => true, 'access_state.ident_url' => null,
            'commands.contact' => self::CONTACT, 'access' => self::manifest()] as $key => $value) {
            $app['config']->set('eduksx.'.$key, $value);
        }
        $app['config']->set('app.url', 'https://modul.example.test/pfad');
        $app['config']->set('mail.default', 'smtp');   // sonst gibt der Versandweg nichts hinaus (#667)
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        $this->app?->detectEnvironment(fn (): string => 'testing');   // sonst fragt das Zurückrollen der Migrationen nach
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $ability = fn (string $category): array => ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => $category, 'actors' => ['person'], 'sensitive' => false,
            'approval' => false, 'step_up' => true, 'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'label' => 'Recht', 'context' => 'platform'];

        return ['schema' => 2, 'mode' => 'hybrid', 'operator_role' => 'platform_operator', 'grant_ability' => 'users.manage',
            'abilities' => ['platform.manage' => $ability('technical'), 'users.manage' => $ability('access'), 'proposals.moderate' => $ability('functional')],
            'roles' => ['platform_operator' => ['platform.manage'], 'user_admin' => ['users.manage'], 'moderation' => ['proposals.moderate']],
            'functional_platform_roles' => ['moderation']];
    }

    /** Wie im Betrieb: jede Umgebung ausserhalb von Entwicklung und Test. */
    private function production(): void
    {
        $this->app?->instance('env', 'production');
        config(['app.env' => 'production']);
    }

    /** @param  array<string, mixed>  $options */
    private function firstAdmin(array $options, string $account = 'konto-1'): PendingCommand
    {
        $command = $this->artisan('eduksx:erster-admin', ['organisation' => self::ORG, 'konto' => $account, ...$options]);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    /** @return list<array{string, string|null, string|null, string|null, array<string, mixed>}> Aktion, Ergebnis, Auftrag, Konto, Angaben */
    private static function runs(): array
    {
        return array_values(DB::table(SecurityLog::table())->where('action', 'like', '%.command.%')->orderBy('id')->get()
            ->map(fn (\stdClass $row): array => [(string) $row->action, $row->result, $row->reason, $row->target_id, (array) json_decode((string) $row->details, true)])->all());
    }

    /** SB2, SB5: Ohne Auftrag oder Kürzel geschieht nichts; der Lauf steht trotzdem im Protokoll, ohne die unzulässige Angabe. */
    public function test_without_order_or_mark_nothing_happens(): void
    {
        foreach ([[], ['--auftrag' => 'SP-2026/1'], ['--kuerzel' => 'ab'], ['--auftrag' => 'Auftrag von Frau Beispiel', '--kuerzel' => 'ab'], ['--auftrag' => 'SP-2026/1', '--kuerzel' => 'vorname.name'],
            ['--auftrag' => 'SP-2026/1', '--kuerzel' => 'a']] as $options) {
            $this->firstAdmin($options)->assertFailed()->run();
        }
        $this->assertSame(0, DB::table('access_assignments')->count());
        $runs = self::runs();
        $this->assertCount(6, $runs);
        $this->assertSame(['access.command.denied', 'denied', null, 'konto-1', ['command' => 'eduksx:erster-admin', 'step' => 'first_admin', 'mark' => 'ab']], $runs[3]);
        $this->assertStringNotContainsString('Beispiel', (string) json_encode($runs));
        $this->assertStringNotContainsString('vorname', (string) json_encode($runs));
        Mail::assertQueued(CommandNoticeMail::class, 6);
    }

    /** SB3: Ausserhalb von test beantragt eine Person, eine andere bestätigt; beide Läufe stehen im Protokoll und werden gemeldet. */
    public function test_two_people_in_two_runs(): void
    {
        $this->production();
        Event::fake([CommandRun::class]);
        $order = ['--auftrag' => 'SP-2026/1'];
        $this->firstAdmin([...$order, '--kuerzel' => 'cd', '--bestaetigen' => true])->expectsOutputToContain('keinen offenen Antrag')->assertFailed()->run();
        $this->firstAdmin([...$order, '--kuerzel' => 'ab'])->expectsOutputToContain('Beantragt, noch nichts geändert')->assertSuccessful()->run();
        $this->assertSame(0, DB::table('access_assignments')->count());
        $this->firstAdmin([...$order, '--kuerzel' => 'AB', '--bestaetigen' => true])->expectsOutputToContain('andere Person')->assertFailed()->run();
        $this->firstAdmin([...$order, '--kuerzel' => 'cd'])->expectsOutputToContain('schon von einer anderen Person')->assertFailed()->run();
        // andere Angaben, anderer Auftrag: kein Antrag
        $this->firstAdmin([...$order, '--kuerzel' => 'cd', '--bestaetigen' => true], 'konto-2')->assertFailed()->run();
        $this->firstAdmin(['--auftrag' => 'SP-2026/2', '--kuerzel' => 'cd', '--bestaetigen' => true])->assertFailed()->run();
        $this->assertSame(0, DB::table('access_assignments')->count());

        $this->firstAdmin([...$order, '--kuerzel' => 'cd', '--bestaetigen' => true])->assertSuccessful()->run();
        $this->assertSame(1, DB::table('access_assignments')->where('subject', 'konto-1')->count());
        $this->assertSame(0, DB::table(CommandProof::TABLE)->count());
        $this->firstAdmin([...$order, '--kuerzel' => 'cd', '--bestaetigen' => true])->assertFailed()->run();   // gilt einmal

        $runs = array_values(array_filter(self::runs(), fn (array $run): bool => $run[1] === 'ok'));
        $details = ['command' => 'eduksx:erster-admin', 'step' => 'first_admin', 'mark' => 'ab'];
        $this->assertSame([['access.command.requested', 'ok', 'SP-2026/1', 'konto-1', $details],
            ...array_map(fn (string $action): array => [$action, 'ok', 'SP-2026/1', 'konto-1', [...$details, 'mark' => 'cd', 'requested_by_mark' => 'ab']], ['access.command.confirmed', 'access.command.executed'])], $runs);
        $this->assertSame(self::ORG, DB::table(SecurityLog::table())->where('action', 'access.command.executed')->value('organization_id'));
        Event::assertDispatched(CommandRun::class, fn (CommandRun $run): bool => [$run->step, $run->outcome, $run->organizationId, $run->reference] === ['first_admin', 'executed', self::ORG, 'SP-2026/1']);
        Mail::assertQueued(CommandNoticeMail::class, 8);
    }

    /** SB3: Der Antrag verfällt nach 7 Tagen; dieselbe Person darf ihn vorher erneuern. */
    public function test_request_expires(): void
    {
        $this->production();
        $order = ['--auftrag' => 'SP-2026/1'];
        $this->firstAdmin([...$order, '--kuerzel' => 'ab'])->assertSuccessful()->run();
        $this->travel(6)->days();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-05T08:00:00Z'));
        $this->firstAdmin([...$order, '--kuerzel' => 'ab'])->assertSuccessful()->run();
        $this->assertSame(1, DB::table(CommandProof::TABLE)->count());
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-12T08:00:00Z'));
        $this->firstAdmin([...$order, '--kuerzel' => 'cd', '--bestaetigen' => true])->expectsOutputToContain('keinen offenen Antrag')->assertFailed()->run();
        $this->assertSame([0, 0], [DB::table(CommandProof::TABLE)->count(), DB::table('access_assignments')->count()]);
    }

    /** Weist der Befehl den bestätigten Schritt ab oder scheitert er, bleibt der Antrag offen. */
    public function test_refused_step_keeps_the_request(): void
    {
        $this->production();
        Assignments::installFirstAdmin(self::ORG, 'konto-9', 'SP-2026/0');
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->assertSuccessful()->run();
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'cd', '--bestaetigen' => true])->assertFailed()->run();
        $this->assertSame(1, DB::table(CommandProof::TABLE)->count());
        DB::table('access_assignments')->delete();
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "access_assignments"')) {
                throw new RuntimeException('gestört');
            }
        });
        try {
            $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'cd', '--bestaetigen' => true])->run();
            $this->fail('Hätte scheitern müssen.');
        } catch (RuntimeException $e) {
            $this->assertSame('gestört', $e->getMessage());
        }
        $this->assertSame([1, 0], [DB::table(CommandProof::TABLE)->count(), DB::table('access_assignments')->count()]);
        $this->assertSame(['access.command.requested', 'access.command.confirmed', 'access.command.denied', 'access.command.confirmed', 'access.command.failed'], array_column(self::runs(), 0));
    }

    /** Ein Fehler der Datenbank gilt als gescheitert; ihr Text mit Konto und Kürzel erscheint nirgends. */
    public function test_database_error_is_logged_without_values(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Der Auslöser ist für SQLite geschrieben.');
        }
        $this->production();
        DB::statement('create trigger gestoert before insert on command_requests begin select raise(abort, \'gestört\'); end');
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->expectsOutputToContain('Die Datenbank hat den Schritt abgewiesen')->doesntExpectOutputToContain('insert')->assertFailed()->run();
        $this->assertSame(['access.command.failed'], array_column(self::runs(), 0));
    }

    /** SB5: Ein Name statt einer Kennung steht weder im Antrag noch im Protokoll; bei gestörtem letztem Eintrag stehen beide Kürzel fest. */
    public function test_only_known_accounts_are_named(): void
    {
        $this->production();
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'], 'Muster-Anna')->assertSuccessful()->run();
        $this->assertSame([null], DB::table(CommandProof::TABLE)->pluck('account')->all());
        $this->assertStringNotContainsString('Muster', (string) json_encode(self::runs()));
    }

    /** SB3: Nur die erste Einrichtung in test geht allein, sonst nichts. */
    public function test_setup_alone_only_in_test(): void
    {
        $this->assertTrue(CommandProof::setupAlone());
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->assertSuccessful()->run();
        $this->assertSame(1, DB::table('access_assignments')->count());
        $this->artisan('eduksx:ruheregister', ['--freigeben' => true, '--auftrag' => 'GS-2026-1', '--kuerzel' => 'ab'])->expectsOutputToContain('Beantragt')->assertSuccessful();
        $this->production();
        $this->assertFalse(CommandProof::setupAlone());
    }

    /** SB5: Ohne Funktionsadresse gibt es im Betrieb keinen Schritt zu zweit; sonst nur eine Warnung. */
    public function test_contact_is_needed(): void
    {
        config(['eduksx.commands.contact' => null, 'eduksx.system.checks' => ['commands']]);   // die übrigen Prüfungen fragen Tabellen, die hier fehlen
        $this->assertStringContainsString('EDUKSX_COMMAND_CONTACT', (string) json_encode(array_map(fn ($check): array => $check->toArray(), SystemChecks::run())));
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->expectsOutputToContain('keine Meldung')->assertSuccessful()->run();
        $this->production();
        $this->firstAdmin(['--auftrag' => 'SP-2026/2', '--kuerzel' => 'ab'])->expectsOutputToContain('EDUKSX_COMMAND_CONTACT')->assertFailed()->run();
        $this->assertSame(0, DB::table(CommandProof::TABLE)->count());
        config(['eduksx.federation.emergency_contacts' => 'technik@schule.example, leitung@schule.example']);
        $this->assertSame(['technik@schule.example', 'leitung@schule.example'], CommandProof::contacts());
        config(['eduksx.account_management.contact' => 'Konten@schule.example']);
        $this->assertCount(2, CommandProof::contacts('breakglass'), 'NK5: Notfallkonten an beide Adressen');
        $this->assertSame(['konten@schule.example'], CommandProof::contacts());
    }

    /** #667: Gibt der Versandweg nichts hinaus, warnt der Befehl; im Betrieb gibt es dann keinen Schritt zu zweit. */
    public function test_undelivered_notice_is_named(): void
    {
        config(['eduksx.system.checks' => ['commands']]);
        $checks = fn (): string => (string) json_encode(array_map(fn ($check): array => $check->toArray(), SystemChecks::run()), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Heikle Befehle', $checks());
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->doesntExpectOutputToContain('keine Meldung')->assertSuccessful()->run();

        config(['mail.default' => 'array']);
        $this->assertStringContainsString('Der Mailversand ist nicht eingerichtet', $checks());
        $this->firstAdmin(['--auftrag' => 'SP-2026/2', '--kuerzel' => 'ab'], 'konto-2')->expectsOutputToContain('Der Mailversand ist nicht eingerichtet')->run();
        $this->production();
        $this->firstAdmin(['--auftrag' => 'SP-2026/3', '--kuerzel' => 'ab'], 'konto-3')->expectsOutputToContain('Der Mailversand ist nicht eingerichtet')->assertFailed()->run();
        $this->assertSame(0, DB::table(CommandProof::TABLE)->count());

        config(['mail.default' => 'smtp']);
        $this->firstAdmin(['--auftrag' => 'SP-2026/3', '--kuerzel' => 'ab'], 'konto-3')->assertSuccessful()->run();
        $this->assertSame(1, DB::table(CommandProof::TABLE)->count());
    }

    /** #667: Auf dev und test hält die Umleitung aus #648 eine Meldung auf, wenn sie kein Ziel hat. */
    public function test_redirect_without_target_drops_the_notice(): void
    {
        config(['eduksx.commands.contact' => 'betrieb@schule.ch', 'eduksx.mail_redirect.enabled' => true, 'eduksx.mail_redirect.to' => null]);
        $this->assertStringContainsString('EDUKSX_MAIL_REDIRECT_TO', (string) CommandProof::undelivered());
        config(['eduksx.mail_redirect.to' => 'test@schule.example']);
        $this->assertNull(CommandProof::undelivered());
    }

    public function test_without_table_or_log(): void
    {
        $this->production();
        Schema::drop(CommandProof::TABLE);
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->expectsOutputToContain('Tabelle der Anträge fehlt')->assertFailed()->run();
        $this->assertSame(0, CommandProof::prune());
        config(['eduksx.security_log.table' => 'gibt_es_nicht']);
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->assertFailed()->run();
        $this->assertSame(0, DB::table('access_assignments')->count());
    }

    /** Die Meldung nennt Befehl, Ergebnis, Zeit und Instanz, sonst nichts. */
    public function test_notice_names_no_person(): void
    {
        foreach (['requested' => 'beantragt', 'executed' => 'ausgeführt', 'denied' => 'abgewiesen', 'failed' => 'gescheitert'] as $outcome => $word) {
            $mail = new CommandNoticeMail('eduksx:erster-admin', 'first_admin', $outcome, '2026-12-30T08:00:00+00:00');
            $text = $mail->render();
            $this->assertStringContainsString($word, $text);
            $this->assertStringContainsString('30.12.2026, 09:00 Uhr', $text);
            $this->assertStringContainsString('modul.example.test', $text);
        }
    }

    /** Ein gelöschtes Konto verschwindet aus offenen Anträgen; der tägliche Lauf löscht verfallene. */
    public function test_requests_are_short_lived(): void
    {
        $this->production();
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'])->assertSuccessful()->run();
        AccountReferences::forget('konto-1');
        $this->assertSame(0, DB::table(CommandProof::TABLE)->count());
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'], 'konto-2')->assertSuccessful()->run();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-06T08:00:00Z'));
        $this->artisan('eduksx:sicherheitsprotokoll', ['--prune' => true])->assertSuccessful();
        $this->assertSame(0, DB::table(CommandProof::TABLE)->count());
        $this->firstAdmin(['--auftrag' => 'SP-2026/1', '--kuerzel' => 'ab'], 'person@schule.example')->run();
        $this->assertSame([null], DB::table(CommandProof::TABLE)->pluck('account')->all(), 'eine Adresse steht nie im Antrag');
        $this->assertStringNotContainsString('person@', (string) json_encode(self::runs()));
    }

    public function test_table_is_described_and_retention_follows_the_step(): void
    {
        $this->assertSame([], TableKinds::problems(CommandProof::TABLE));
        foreach (Schema::getColumnListing(CommandProof::TABLE) as $column) {
            $this->assertTrue(DataClasses::has(CommandProof::TABLE, $column), $column);
        }
        $this->assertArrayHasKey(CommandProof::TABLE, CoreDescriptions::TABLES);
        $this->assertSame(['sensitive', 'security', 'security', 'security'], [SecurityRetention::category('access.command.executed', 'ok'), SecurityRetention::category('access.command.denied', 'denied'),
            SecurityRetention::category('accounts.command.executed', 'ok'), SecurityRetention::category('breakglass.command.executed', 'ok')]);
    }

    /** SB7: Der Core liest Betriebsrolle und Vergaberecht aus dem Manifest, prüft sie und gibt sie im Steckbrief weiter. */
    public function test_platform_roles_from_the_manifest(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertSame(['platform_operator', 'users.manage', ['platform_operator']], [PlatformAssignments::operatorRole(), PlatformAssignments::grantAbility(), EmergencyGrants::startRoles()]);
        $this->assertSame([], Manifest::errors());
        $access = Manifest::build()['access'];
        $this->assertIsArray($access);
        $this->assertSame(['platform_operator', 'users.manage'], [$access['operator_role'], $access['grant_ability']]);

        // gleiche Angabe in der Konfiguration ist zulässig, eine andere nicht: dann gilt keine
        config(['eduksx.access_platform.operator_role' => 'platform_operator', 'eduksx.access_platform.grant_ability' => 'platform.manage']);
        $this->assertSame(['platform_operator', null], [PlatformAssignments::operatorRole(), PlatformAssignments::grantAbility()]);
        // ohne Angabe im Manifest gilt weiter die Konfiguration
        config(['eduksx.access' => array_diff_key(self::manifest(), ['operator_role' => 1, 'grant_ability' => 1]), 'eduksx.access_platform.grant_ability' => 'users.manage']);
        $this->assertSame(['platform_operator', 'users.manage'], [PlatformAssignments::operatorRole(), PlatformAssignments::grantAbility()]);
        config(['eduksx.access_platform.grant_ability' => null]);
        $this->assertNull(PlatformAssignments::grantAbility(), 'ohne Angabe vergibt niemand in der leichten Stufe');
    }

    public function test_manifest_rejects_wrong_platform_roles(): void
    {
        foreach ([['operator_role' => 'gibt_es_nicht'], ['operator_role' => ['platform_operator']], ['operator_role' => 'moderation'], ['grant_ability' => 'platform.manage'], ['grant_ability' => 'gibt.es_nicht'], ['grant_ability' => null]] as $wrong) {
            $manifest = [...self::manifest(), ...$wrong];
            $this->assertCount(1, AccessManifest::problems($manifest), (string) json_encode($wrong));
            config(['eduksx.access' => $manifest]);
            $this->assertNull(isset($wrong['operator_role']) ? PlatformAssignments::operatorRole() : PlatformAssignments::grantAbility());
        }
        $organization = ['schema' => 2, 'mode' => 'organization', 'abilities' => [], 'roles' => [], 'operator_role' => 'x', 'grant_ability' => 'x.y'];
        $this->assertCount(2, array_filter(AccessManifest::problems($organization), fn (string $problem): bool => str_contains($problem, 'nur im Modus platform')));
    }
}
