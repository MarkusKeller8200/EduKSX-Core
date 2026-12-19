<?php

namespace EduKSX\Core\Tests\Feature\Events;

use Carbon\Carbon;
use EduKSX\Core\Events\CloudEvent;
use EduKSX\Core\Events\ReceivedEvent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/** CloudEvent und Aufbewahrung der empfangenen Ereignisse: Werte, Typen, Grenzen (Core #377, Mutationstests). */
final class EventsMutationTest extends TestCase
{
    use RefreshDatabase;

    private const USER = '0193a1b2-0000-7000-8000-00000000b001';

    private const OLD = '0193a1b2-0000-7000-8000-00000000e001';

    private const EDGE = '0193a1b2-0000-7000-8000-00000000e002';

    private const NEW = '0193a1b2-0000-7000-8000-00000000e003';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/events');
    }

    public function test_make_fills_id_time_and_data_as_object(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 02:03:04', 'UTC'));

        $event = CloudEvent::make('https://ident.eduksx.ch', 'ident.user.deleted', ['user_id' => self::USER, 'subject' => 'sub-0001']);

        $this->assertIsString($event['id']);
        $this->assertTrue(Str::isUuid($event['id']));
        $this->assertSame('1.0', $event['specversion']);
        $this->assertSame('https://ident.eduksx.ch', $event['source']);
        $this->assertSame('ident.user.deleted', $event['type']);
        $this->assertSame('2026-12-18T02:03:04Z', $event['time']);
        $this->assertSame('application/json', $event['datacontenttype']);
        $this->assertInstanceOf(\stdClass::class, $event['data']);
        $this->assertSame(self::USER, $event['data']->user_id);
        $this->assertArrayNotHasKey('subject', $event, 'ohne Subjekt fehlt der Schlüssel');
    }

    public function test_make_with_empty_data_still_has_an_object(): void
    {
        $event = CloudEvent::make('https://ident.eduksx.ch', 'ident.x', []);

        $this->assertIsObject($event['data']);
        $this->assertSame('{}', json_encode($event['data']));
    }

    public function test_make_takes_explicit_id_subject_and_time_in_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-01-01 00:00:00', 'UTC'));
        $id = (string) Str::uuid7();
        $time = new \DateTimeImmutable('2026-12-18 10:30:15', new \DateTimeZone('+02:00'));

        $event = CloudEvent::make('https://ident.eduksx.ch', 'ident.user.deleted', ['user_id' => self::USER, 'subject' => 'sub-0001'], 'sub-0001', $id, $time);

        $this->assertSame($id, $event['id']);
        $this->assertSame('2026-12-18T08:30:15Z', $event['time'], 'ausdrückliche Zeit, nach UTC umgerechnet – nicht die aktuelle');
        $this->assertSame('sub-0001', $event['subject']);
    }

    public function test_encode_keeps_slashes_and_unicode_unescaped(): void
    {
        $event = CloudEvent::make('https://ident.eduksx.ch/a/b', 'ident.user.deleted', ['user_id' => self::USER, 'subject' => 'sub-0001']);

        $json = CloudEvent::encode($event);

        $this->assertStringContainsString('"source":"https://ident.eduksx.ch/a/b"', $json);
        $this->assertStringNotContainsString('\\/', $json);
        $this->assertSame($event['id'], json_decode($json, true)['id']);
        $this->assertIsString($json);
    }

    public function test_prunable_is_public_and_honours_retention_days_with_default_30(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'UTC'));
        $this->app['config']->set('eduksx.events', []);   // ohne Angabe: Vorgabe 30 Tage
        $this->insert(self::OLD, now()->subDays(30)->subHour());
        $this->insert(self::EDGE, now()->subDays(30)->addHour());
        $this->insert(self::NEW, now()->subDay());

        $ids = (new ReceivedEvent)->prunable()->pluck('event_id')->all();

        $this->assertSame([self::OLD], $ids);
    }

    public function test_prunable_follows_configured_retention(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'UTC'));
        config(['eduksx.events.retention_days' => 7]);
        $this->insert(self::OLD, now()->subDays(7)->subHour());
        $this->insert(self::EDGE, now()->subDays(7)->addHour());

        $this->assertSame([self::OLD], (new ReceivedEvent)->prunable()->pluck('event_id')->all());
    }

    private function insert(string $id, \DateTimeInterface $at): void
    {
        ReceivedEvent::query()->insert(['event_id' => $id, 'type' => 'ident.user.deleted', 'source' => 'x', 'received_at' => $at->format('Y-m-d H:i:s')]);
    }
}
