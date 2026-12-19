<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Schreiber des Sicherheitsprotokolls: Art des Akteurs, Aktion, Angaben, Fehlerwege (Core #377, Mutationstests). Nur erfundene Referenzen. */
final class AccessAuditWriterTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function entry(array $override = []): array
    {
        return [...[
            'ability' => 'pupils.read', 'allowed' => true, 'reason' => 'granted', 'assignments' => ['a-1'], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => self::ORG, 'configuration_version' => 3, 'context' => 'organization',
        ], ...$override];
    }

    private function lastEvent(): object
    {
        return DB::table('security_events')->orderByDesc('occurred_at')->orderByDesc('event_id')->firstOrFail();
    }

    public function test_actor_kind_maps_to_the_actor_type_of_the_log(): void
    {
        AccessAudit::toSecurityLog();

        $this->assertTrue(AccessAudit::write(self::entry()));
        $this->assertTrue(AccessAudit::write(self::entry(['actor' => 'service'])));
        $this->assertTrue(AccessAudit::write(self::entry(['actor' => 'guest', 'subject' => 'Gastsitzung-1'])));
        $this->assertTrue(AccessAudit::write(self::entry(['actor' => null, 'subject' => null])));
        $this->assertTrue(AccessAudit::write(self::entry(['actor' => 'robot', 'subject' => null])));

        $rows = DB::table('security_events')->get();
        $this->assertSame(
            ['guest' => 1, 'service' => 1, 'unknown' => 2, 'user' => 1],
            collect($rows->pluck('actor_type')->countBy()->all())->sortKeys()->all(),
        );
        $this->assertSame(1, $rows->where('actor_type', 'user')->where('actor_id', self::PERSON)->count());
        $this->assertSame(1, $rows->where('actor_type', 'service')->where('actor_id', self::PERSON)->count());
        $guest = $rows->firstWhere('actor_type', 'guest');
        $this->assertNull($guest->actor_id);
        $this->assertSame('Gastsitzung-1', json_decode((string) $guest->details, true)['session']);
    }

    public function test_reference_without_uuid_is_kept_as_by_or_session_and_never_as_actor(): void
    {
        AccessAudit::toSecurityLog();

        AccessAudit::write(self::entry(['subject' => 'lokales-konto-17']));

        $row = $this->lastEvent();
        $this->assertNull($row->actor_id);
        $details = json_decode((string) $row->details, true);
        $this->assertSame('lokales-konto-17', $details['by']);
        $this->assertArrayNotHasKey('session', $details);
    }

    public function test_only_known_details_reach_the_log_and_empty_ones_are_dropped(): void
    {
        AccessAudit::toSecurityLog();

        AccessAudit::write(self::entry(['assignments' => [], 'query' => null, 'name' => 'Lea Muster', 'rolle' => 'teacher', 'category' => 'health', 'records' => ['r-1']]));

        $details = json_decode((string) $this->lastEvent()->details, true);
        ksort($details);
        $this->assertSame(['ability' => 'pupils.read', 'category' => 'health', 'configuration_version' => 3, 'context' => 'organization', 'reason' => 'granted', 'records' => ['r-1']], $details);
    }

    public function test_action_follows_export_elevation_and_sensitivity(): void
    {
        AccessAudit::toSecurityLog();
        $actions = static fn (): array => DB::table('security_events')->orderBy('occurred_at')->orderBy('event_id')->pluck('action')->all();

        AccessAudit::write(self::entry(['export' => true, 'elevated' => true]));
        AccessAudit::write(self::entry(['export' => true]));
        AccessAudit::write(self::entry(['elevated' => true]));
        AccessAudit::write(self::entry(['export' => true, 'elevated' => true, 'sensitive' => true]));
        AccessAudit::write(self::entry(['sensitive' => true]));
        AccessAudit::write(self::entry());

        $counts = array_count_values($actions());
        ksort($counts);
        $this->assertSame(['access.decision.allowed' => 3, 'access.decision.exported' => 2, 'access.decision.sensitive' => 1], $counts);
        $this->assertSame(['ok'], DB::table('security_events')->distinct()->pluck('result')->all());
    }

    public function test_denial_with_an_invalid_organisation_is_logged_without_it_but_marked(): void
    {
        AccessAudit::toSecurityLog();

        AccessAudit::write(self::entry(['allowed' => false, 'reason' => 'no_path', 'organization_id' => 'keine-uuid']));

        $row = $this->lastEvent();
        $this->assertSame('access.decision.denied', $row->action);
        $this->assertNull($row->organization_id);
        $this->assertSame('denied', $row->result);
        $details = json_decode((string) $row->details, true);
        $this->assertTrue($details['organization_invalid']);
        $this->assertStringNotContainsString('keine-uuid', (string) $row->details);
    }

    public function test_allowed_access_with_an_invalid_organisation_has_no_marker(): void
    {
        AccessAudit::toSecurityLog();

        AccessAudit::write(self::entry(['organization_id' => 'keine-uuid']));

        $this->assertArrayNotHasKey('organization_invalid', json_decode((string) $this->lastEvent()->details, true));
    }

    public function test_without_log_table_the_writer_fails_and_write_reports_false(): void
    {
        AccessAudit::toSecurityLog();
        Schema::drop('security_events');
        Log::spy();

        $this->assertFalse(AccessAudit::write(self::entry()));

        Log::shouldHaveReceived('error')->with('eduksx.access_audit.failed', ['exception' => \RuntimeException::class]);
    }

    public function test_write_without_a_connected_log_warns_once_per_process(): void
    {
        (new \ReflectionProperty(AccessAudit::class, 'warned'))->setValue(null, false);
        AccessAudit::using(null);
        Log::spy();

        $this->assertFalse(AccessAudit::connected());
        $this->assertFalse(AccessAudit::write(self::entry()));
        $this->assertFalse(AccessAudit::write(self::entry()));

        Log::shouldHaveReceived('warning')->with('eduksx.access_audit.not_connected')->once();

        AccessAudit::using(static function (array $entry): void {});
        $this->assertTrue(AccessAudit::connected());
    }

    public function test_a_failing_custom_writer_is_logged_by_class_only(): void
    {
        AccessAudit::using(static function (array $entry): void {
            throw new \LogicException('Konto 17 nicht erreichbar');
        });
        Log::spy();

        $this->assertFalse(AccessAudit::write(self::entry()));

        Log::shouldHaveReceived('error')->with('eduksx.access_audit.failed', ['exception' => \LogicException::class]);
    }
}
