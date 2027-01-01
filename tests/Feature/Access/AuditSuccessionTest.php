<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Access\AuditSuccession;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformAuditReported;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Security\AuditClosed;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\ClosedAudits;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\ServiceAuditReader;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/** Protokoll gelöschter Organisationen (#437, KONZEPT-ROLLEN §8g AI8). Nur erfundene Referenzen und Geschäftsnummern. */
final class AuditSuccessionTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-0000000000b1';

    private const CASE = 'ISV-2027-0007';

    private string $folder = '';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $platform = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'technical', 'actors' => ['person'], 'sensitive' => false, 'approval' => false,
            'step_up' => true, 'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'context' => 'platform'];
        $app['config']->set('eduksx.module', 'glossary');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', ['schema' => 2, 'mode' => 'hybrid', 'function_roles' => ['pedagogy.teacher' => ['reader']],
            'roles' => ['reader' => ['terms.read'], 'platform_admin' => ['platform.manage']],
            'abilities' => ['terms.read' => [...$platform, 'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'step_up' => false, 'expiry_required' => false,
                'scope_types' => ['organization'], 'label' => 'Begriffe lesen', 'context' => 'organization'], 'platform.manage' => [...$platform, 'label' => 'Plattform verwalten']]]);
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
        $app['config']->set('eduksx.access_platform.audit_enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        ServiceAuditReader::flush();   // ein anderer Test kann die Tabelle gehabt haben
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2027-01-04T08:00:00Z'));
        $this->travelTo($now);
        AccessAudit::using(function (array $entry): void {});
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        foreach (['pruefer-1', 'pruefer-2'] as $person) {
            PlatformAssignments::approve(PlatformAssignments::request(Assignment::PERSON, $person, PlatformAudit::ROLE, CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-1', true), 'betrieb-2', true);
        }
        SecurityLog::step('access.assignment.granted', ['type' => 'account', 'id' => self::PERSON], 'ok', self::ORG, ['role' => 'reader'], null, new Actor('user', '0193a1b2-0000-7000-8000-0000000000b2'));
        SecurityLog::step('login.failed', null, 'denied', self::ORG, [], null, new Actor('user', self::PERSON));
        $this->folder = sys_get_temp_dir().'/schulprotokoll-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder.'/*') ?: []);
        rmdir($this->folder);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function claim(string $subject, bool $fresh = true): PlatformClaim
    {
        return LocalClaim::forPlatform($subject, $fresh ? CarbonImmutable::now()->getTimestamp() - 30 : null);
    }

    private static function purpose(): AuditPurpose
    {
        return new AuditPurpose(AuditPurpose::INCIDENT, self::CASE);
    }

    private function assertRefused(string $message, callable $step): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (AssignmentRefused $e) {
            $this->assertStringContainsString($message, implode(' ', $e->problems));
        }
    }

    private function deleted(): void
    {
        event('eduksx:ident.organization.deleted', new PlatformEventReceived('e-1', 'ident.organization.deleted', 'https://ident.example', now()->toIso8601String(), null, ['organization_id' => self::ORG]));
    }

    public function test_ohne_weisung_keine_liste_und_kein_export(): void
    {
        $this->assertCount(2, SecurityLogReader::page(self::ORG, self::purpose())['entries']);
        $this->assertRefused('nicht gelöscht', fn () => AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, self::CASE));
        ClosedAudits::close(self::ORG);
        ClosedAudits::close(self::ORG);
        foreach ([fn () => SecurityLogReader::page(self::ORG, self::purpose()), fn () => SecurityLogReader::all(self::ORG, self::purpose()), fn () => SecurityLogReader::subject(self::ORG, self::purpose(), self::PERSON)] as $read) {
            try {
                $read();
                $this->fail('lesbar');
            } catch (AuditClosed) {
            }
        }
        $this->assertRefused('geschlossen', fn () => AuditLog::entries(self::ORG, 'person-1', self::purpose()));
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'access.audit.organization_closed')->whereNull('organization_id')->count());
        $this->assertSame(2, DB::table(SecurityLog::table())->where('organization_id', self::ORG)->whereNull('erased_at')->count(), 'bleiben bis zum Ablauf der Frist');
        $this->assertStringContainsString('ohne Weisung gelöscht', implode(' ', ClosedAudits::problems(self::ORG)));
    }

    public function test_auskunft_und_herausgabe_nur_zu_zweit(): void
    {
        Event::fake([PlatformAuditReported::class]);
        ClosedAudits::close(self::ORG);
        $this->assertRefused('fehlt das Recht', fn () => AuditSuccession::requestHandover(self::claim('pruefer-1', fresh: false), self::ORG, self::CASE));
        $this->assertRefused('Betriebsrolle', fn () => AuditSuccession::requestHandover(self::claim('betrieb-1'), self::ORG, self::CASE));
        $this->assertRefused('Geschäftsnummer', fn () => AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, 'ohne Nummer'));
        $id = AuditSuccession::requestDisclosure(self::claim('pruefer-1'), self::ORG, self::PERSON, self::CASE);
        $this->assertRefused('andere sein', fn () => AuditSuccession::confirm(self::claim('pruefer-1'), $id));
        $result = AuditSuccession::confirm(self::claim('pruefer-2'), $id);
        $this->assertSame('disclosure', $result['kind']);
        $this->assertSame([['login.failed', 'actor'], ['access.assignment.granted', 'target']], array_map(fn (array $e): array => [$e['action'], $e['role']], $result['entries'] ?? []));
        $this->assertRefused('erledigt', fn () => AuditSuccession::confirm(self::claim('pruefer-2'), $id));

        $result = AuditSuccession::confirm(self::claim('pruefer-2'), AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, self::CASE));
        $this->assertSame(['access.assignment.granted', 'login.failed'], array_column($result['rows'] ?? [], 1));
        $entry = DB::table(SecurityLog::table())->where('action', 'access.audit.handed_over')->where('result', 'ok')->first();
        $this->assertNotNull($entry);
        $this->assertNull($entry->organization_id);
        $this->assertStringContainsString('"purpose":"succession"', (string) $entry->details);
        Event::assertDispatchedTimes(PlatformAuditReported::class, 2);
        try {
            SecurityLogReader::page(self::ORG, self::purpose());
            $this->fail('offen geblieben');
        } catch (AuditClosed) {
        }

        $id = AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, self::CASE);
        AuditSuccession::reject(self::claim('pruefer-2'), $id);
        AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, self::CASE);
        $this->travel(25)->hours();
        $this->assertSame(1, AuditSuccession::prune());
    }

    public function test_weisung_loeschen(): void
    {
        $command = fn (string $step, array $more = []) => $this->twoPeople('eduksx:schulprotokoll', ['organisation' => self::ORG, 'schritt' => $step, '--auftrag' => 'GS-2027-3', ...$more]);
        $refused = fn (string $step, string $text) => $this->artisan('eduksx:schulprotokoll', ['organisation' => self::ORG, 'schritt' => $step, '--auftrag' => 'GS-2027-3', '--kuerzel' => 'ab'])
            ->expectsOutputToContain($text)->assertFailed()->run();
        $refused('schliessen', 'Zuerst die Weisung');
        SecurityHolds::place(self::ORG, 'V-2027-1', SecurityHolds::INCIDENT, ['actor_id' => self::PERSON], now()->addMonth());
        $refused('weisung-loeschen', '1 Halt(e)');
        SecurityHolds::release(self::ORG, (string) DB::table(SecurityHolds::TABLE)->value('id'));
        $command('weisung-loeschen')->assertSuccessful()->run();
        $this->assertSame(['instruction' => 'delete', 'case_ref' => 'GS-2027-3', 'closed' => false, 'settled' => false], ClosedAudits::status(self::ORG));
        $refused('loeschen', 'gelöscht bzw. geschlossen');
        $command('schliessen')->assertSuccessful()->run();
        $this->assertRefused('Weisung der Schule', fn () => AuditSuccession::requestHandover(self::claim('pruefer-1'), self::ORG, self::CASE));
        $refused('weisung-herausgabe', 'steht fest');
        $command('loeschen')->expectsOutputToContain('Einträge geleert')->assertSuccessful()->run();
        $this->assertSame(0, DB::table(SecurityLog::table())->where('organization_id', self::ORG)->whereNull('erased_at')->count());
        $this->assertTrue(SecurityLog::verify()['valid'], 'Kette bleibt prüfbar');
        $this->artisan('eduksx:schulprotokoll', ['organisation' => self::ORG])->expectsOutputToContain('löschen (ausgeführt)')->assertSuccessful()->run();
    }

    public function test_weisung_herausgabe(): void
    {
        $command = fn (string $step, array $more = []) => $this->twoPeople('eduksx:schulprotokoll', ['organisation' => self::ORG, 'schritt' => $step, '--auftrag' => 'GS-2027-3', ...$more]);
        $refused = fn (string $text, string $folder) => $this->artisan('eduksx:schulprotokoll', ['organisation' => self::ORG, 'schritt' => 'herausgeben', '--ordner' => $folder, '--auftrag' => 'GS-2027-3', '--kuerzel' => 'ab'])
            ->expectsOutputToContain($text)->assertFailed()->run();
        $command('weisung-herausgabe')->assertSuccessful()->run();
        $refused('gelöscht bzw. geschlossen', $this->folder);
        $command('schliessen')->assertSuccessful()->run();
        config(['filesystems.links' => [public_path('storage') => $this->folder]]);
        $refused('öffentlichen Dateien', $this->folder);
        config(['filesystems.links' => []]);
        $this->artisan('eduksx:schulprotokoll', ['organisation' => self::ORG, 'schritt' => 'herausgeben', '--auftrag' => 'GS-2027-3', '--kuerzel' => 'ab'])->expectsOutputToContain('--ordner')->assertFailed()->run();
        $broken = true;
        $this->app['db']->connection()->beforeExecuting(function (string $query, array $bindings) use (&$broken): void {
            if ($broken && in_array('access.audit.handed_over', $bindings, true)) {
                throw new RuntimeException('Protokoll voll');
            }
        });
        try {
            $command('herausgeben', ['--ordner' => $this->folder])->run();
            $this->fail('ohne Nachweis herausgegeben');
        } catch (RuntimeException) {
            $this->assertSame([], glob($this->folder.'/*') ?: [], 'keine Personendaten als Rest');
        }
        $broken = false;
        $command('herausgeben', ['--ordner' => $this->folder])->expectsOutputToContain('2 Einträge')->assertSuccessful()->run();
        $this->assertStringContainsString('login.failed', (string) file_get_contents($this->folder.'/protokoll.csv'));
        $this->assertSame('0600', substr(sprintf('%o', (int) fileperms($this->folder.'/protokoll.csv')), -4));
        $this->assertTrue(ClosedAudits::status(self::ORG)['settled'] ?? false);
    }

    public function test_geloescht_durch_ident(): void
    {
        $this->deleted();
        $this->assertTrue(ClosedAudits::isClosed(self::ORG));
    }
}
