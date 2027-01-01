<?php

namespace EduKSX\Core\Tests\Feature\Events;

use EduKSX\Core\Events\EventOutbox;
use EduKSX\Core\Events\EventRecipient;
use EduKSX\Core\Events\Signer;
use EduKSX\Core\Fetch\SafeFetch;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Ausgehende Ereignisse (#591). Ohne RefreshDatabase: Dessen Transaktion verdeckte, ob das Ablegen selbst eine verlangt. Alle Daten erfunden. */
final class EventOutboxTest extends TestCase
{
    private const ORGANIZATION = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const LEA = '0f1e2d3c-0000-4000-8000-000000000001';

    private const TIM = '0f1e2d3c-0000-4000-8000-000000000002';

    private const KEY = 'nur-fuer-tests-0123456789-0123456789';

    private const URL = 'https://connect.schule.example/api/v1/platform-events';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('app.url', 'https://registry.schule.example/');
        $app['config']->set('eduksx.outbox.enabled', true);
        $app['config']->set('eduksx.outbox.recipients', ['connect' => ['url' => self::URL, 'keys' => [self::KEY], 'types' => ['registry.*']]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clean();
        foreach (['security', 'outbox'] as $folder) {
            $this->artisan('migrate', ['--path' => dirname(__DIR__, 3).'/database/migrations/'.$folder, '--realpath' => true])->run();
        }
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    protected function tearDown(): void
    {
        EventOutbox::recipientsUsing(null);
        SafeFetch::resolveUsing(null);
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        Schema::dropAllTables();
    }

    private function change(string $subject = self::LEA, string $verb = 'updated'): string
    {
        return (string) DB::transaction(fn (): ?string => EventOutbox::record("registry.learner.{$verb}", $subject, ['learner_id' => $subject, 'organization_id' => self::ORGANIZATION]));
    }

    /** @return list<string> Arten und Datensätze in der Reihenfolge der Zustellung */
    private function sent(): array
    {
        return array_values(Http::recorded()->map(fn (array $pair): string => substr($pair[0]->data()['type'], 17).' '.substr($pair[0]->data()['subject'], -1))->all());
    }

    public function test_a_failed_change_leaves_no_event(): void
    {
        try {
            DB::transaction(function (): void {
                EventOutbox::record('registry.learner.updated', self::LEA, ['learner_id' => self::LEA]);
                throw new RuntimeException('Änderung scheitert');
            });
        } catch (RuntimeException) {
            $this->assertSame(0, DB::table('event_outbox')->count());
        }
        $this->expectException(LogicException::class);
        EventOutbox::record('registry.learner.updated', self::LEA, ['learner_id' => self::LEA]);
    }

    public function test_delivered_as_a_signed_cloud_event(): void
    {
        Http::fake([self::URL => Http::response('', 204)]);
        $id = $this->change();

        $this->artisan('eduksx:ereignisse-senden')->expectsOutputToContain('Zugestellt: 1')->assertSuccessful();

        Http::assertSent(function (Request $request) use ($id): bool {
            Signer::verify($request->header(Signer::HEADER)[0], $request->body(), [self::KEY]);
            $event = json_decode($request->body(), true);

            return Schemas::errors('event', json_decode($request->body())) === [] && $event['id'] === $id && $event['source'] === 'https://registry.schule.example'
                && $event['data'] === ['learner_id' => self::LEA, 'organization_id' => self::ORGANIZATION] && $request->header('Content-Type')[0] === 'application/cloudevents+json';
        });
        $this->assertSame(['delivered' => 0, 'retried' => 0, 'failed' => 0], EventOutbox::deliver(), 'nicht zweimal');
        $this->assertSame(1, (int) DB::table('event_outbox')->value('attempts'));
    }

    public function test_unreachable_recipient_gets_everything_later_in_order(): void
    {
        $this->change(self::LEA, 'enrolled');
        $this->change(self::LEA, 'updated');
        $this->change(self::TIM, 'enrolled');
        Http::fake([self::URL => Http::sequence()->pushFailedConnection()->push('', 503)->whenEmpty(Http::response('', 204))]);

        $this->assertSame(['delivered' => 0, 'retried' => 1, 'failed' => 0], EventOutbox::deliver());   // nicht erreichbar: die übrigen verbrauchen keinen Versuch
        $this->assertSame([1, 0, 0], DB::table('event_outbox')->orderBy('id')->pluck('attempts')->map(fn ($n): int => (int) $n)->all());
        $this->assertSame(['delivered' => 0, 'retried' => 1, 'failed' => 0], EventOutbox::deliver());   // Lea wartet, Tim bekommt 503
        $this->travel(61)->seconds();
        $this->assertSame(['delivered' => 3, 'retried' => 0, 'failed' => 0], EventOutbox::deliver());
        $this->assertSame(['enrolled 1', 'enrolled 2', 'enrolled 1', 'updated 1', 'enrolled 2'], $this->sent());
    }

    public function test_one_waiting_record_does_not_hold_up_others(): void
    {
        Http::fake([self::URL => Http::sequence()->push('', 422)->whenEmpty(Http::response('', 204))]);
        $this->change(self::LEA, 'enrolled');
        $this->change(self::LEA, 'updated');
        $this->change(self::TIM, 'enrolled');

        $this->assertSame(['delivered' => 1, 'retried' => 1, 'failed' => 0], EventOutbox::deliver());
        $this->assertSame(['enrolled 1', 'enrolled 2'], $this->sent());
        $this->assertSame(['delivered' => 0, 'retried' => 0, 'failed' => 0], EventOutbox::deliver());
    }

    public function test_gives_up_after_twelve_attempts_and_logs_only_codes(): void
    {
        $logged = '';
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged .= $message->message.json_encode($message->context);
        });
        $status = 500;
        Http::fake([self::URL => function () use (&$status) {
            return Http::response(['detail' => 'Lea Muster unbekannt'], $status);
        }]);
        $id = $this->change();
        $this->change(self::LEA, 'deleted');
        $waits = [];
        for ($i = 0; $i < 12; $i++) {
            EventOutbox::deliver();
            $row = DB::table('event_outbox')->where('event_id', $id)->first();
            $waits[] = (int) round(now()->diffInMinutes($row->next_attempt_at));
            $this->travel(361)->minutes();
        }

        $this->assertSame([1, 2, 4, 8, 16, 32, 64, 128, 256, 360, 360], array_slice($waits, 0, 11));
        $this->assertSame(['waiting' => 1, 'failed' => 1, 'oldest_minutes' => 12 * 361], EventOutbox::status());
        $entry = DB::table('security_events')->where('action', 'events.delivery_failed')->sole();
        $this->assertSame(self::ORGANIZATION, $entry->organization_id);
        $all = $logged.json_encode(DB::table('security_events')->get());
        $this->assertStringContainsString($id, $all);
        $this->assertStringContainsString('http_5xx', $all);
        foreach (['Lea', self::LEA, 'connect.schule', self::KEY] as $content) {
            $this->assertStringNotContainsString($content, $all);
        }

        $status = 200;
        $this->artisan('eduksx:ereignisse-senden', ['--stand' => true])->expectsOutputToContain('aufgegeben: 1');
        $this->artisan('eduksx:ereignisse-senden', ['--erneut' => true])->expectsOutputToContain('Zugestellt: 2');
        $this->assertSame(['updated 1', 'deleted 1'], array_slice($this->sent(), -2));
    }

    /** @return array<string, array{mixed, string}> */
    public static function answers(): array
    {
        return ['Zeit abgelaufen' => [new ConnectionException('cURL error 28: Operation timed out'), 'timeout'], 'nicht erreichbar' => [new ConnectionException('Could not resolve'), 'connection'],
            'Weiterleitung' => [302, 'redirect'], 'abgewiesen' => [401, 'http_4xx'], 'gestört' => [502, 'http_5xx']];
    }

    #[DataProvider('answers')]
    public function test_fixed_error_codes(mixed $answer, string $code): void
    {
        $this->change();
        Http::fake([self::URL => fn () => is_int($answer) ? Http::response('', $answer, ['Location' => 'https://fremd.example']) : throw $answer]);

        $this->assertSame(1, EventOutbox::deliver()['retried']);
        $this->assertSame($code, DB::table('event_outbox')->value('last_error'));
        Http::assertSentCount(is_int($answer) ? 1 : 0);
    }

    public function test_wrong_setup_sends_nothing(): void
    {
        $this->change();
        $broken = [new EventRecipient('connect', 'http://connect.schule.example', [self::KEY], ['registry.*']), new EventRecipient('connect', self::URL, [], ['registry.*']),
            new EventRecipient('connect', self::URL, ['kurz'], ['registry.*']), new EventRecipient('connect', 'https://name:wort@connect.schule.example', [self::KEY], ['registry.*']), new EventRecipient('andere', self::URL, [self::KEY], ['registry.*'])];
        foreach ($broken as $recipient) {
            EventOutbox::recipientsUsing(fn (): array => [$recipient]);
            EventOutbox::deliver();
            $this->assertSame('config', DB::table('event_outbox')->value('last_error'));
            $this->travel(1)->days();
        }
        $this->assertStringNotContainsString(self::KEY, print_r($broken[0], true));
        $local = new EventRecipient('lokal', 'http://127.0.0.1:8000/ereignisse', [self::KEY], []);
        $this->assertTrue($local->reachable(false));
        $this->assertFalse($local->reachable(true));
    }

    public function test_an_entered_address_never_reaches_the_internal_network(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        foreach (['10.0.0.5' => 'config', '' => 'connection', '93.184.216.34' => null] as $ip => $error) {
            SafeFetch::resolveUsing(fn (): array => $ip === '' ? [] : [$ip]);
            EventOutbox::recipientsUsing(fn (): array => [new EventRecipient('connect', self::URL, [self::KEY], ['registry.*'], entered: true)]);
            $this->change();
            EventOutbox::deliver();
            $this->assertSame($error, DB::table('event_outbox')->value('last_error'));
            Http::assertSentCount($error === null ? 1 : 0);
            DB::table('event_outbox')->delete();
        }
    }

    public function test_only_identifiers_are_accepted(): void
    {
        $refused = [
            ['registry.learner.updated', self::LEA, ['name' => 'Lea Muster']], ['registry.learner.updated', self::LEA, ['name_id' => 'Lea']],
            ['registry.learner.updated', self::LEA, ['subject' => 'lea@schule.example']], ['registry.learner.updated', self::LEA, ['subject' => '756.1234.5678.97']], ['registry.learner.updated', self::LEA, ['subject' => '7561234567897']],
            ['registry.learner.updated', 'Muster.Anna', []], ['registry.learner.updated', 'AnnaMuster', []], ['registry.learner.updated', 'lea@schule.example', []],
            ['registry.learner.updated', '', []], ['glossary.term.updated', self::LEA, []], ['registry.learner', self::LEA, []],
        ];
        foreach ($refused as [$type, $subject, $data]) {
            try {
                DB::transaction(fn () => EventOutbox::record($type, $subject, $data));
                $this->fail('angenommen: '.$type);
            } catch (InvalidArgumentException|RuntimeException $e) {
                $this->assertStringNotContainsStringIgnoringCase('lea', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('event_outbox')->count());
        $this->assertNotNull(DB::transaction(fn () => EventOutbox::record('registry.learner.updated', self::LEA, ['subject' => '287112345678901234'])));
    }

    public function test_module_decides_who_gets_what(): void
    {
        EventOutbox::recipientsUsing(fn (): array => [
            new EventRecipient('alle', 'https://a.example', [self::KEY], ['registry.*']), new EventRecipient('eine', 'https://b.example', [self::KEY], ['registry.learner.deleted']),
            new EventRecipient('keine', 'https://c.example', [self::KEY], []), new EventRecipient('fremd', 'https://d.example', [self::KEY], ['regis.*']),
        ]);
        $this->change(verb: 'updated');
        $this->change(verb: 'deleted');
        $this->assertSame(['alle', 'alle', 'eine'], DB::table('event_outbox')->orderBy('recipient')->pluck('recipient')->all());

        Http::fake(['https://a.example' => Http::response('', 500), 'https://b.example' => Http::response('', 200)]);
        $this->assertSame(['delivered' => 1, 'retried' => 1, 'failed' => 0], EventOutbox::deliver(), 'ein gestörter Empfänger hält die andern nicht auf');

        EventOutbox::recipientsUsing(fn (): array => []);
        $this->assertSame('', $this->change(), 'ohne Empfänger entsteht nichts');
    }

    public function test_an_interrupted_or_parallel_run_sends_nothing_twice(): void
    {
        $this->change(verb: 'enrolled');
        $this->change(verb: 'updated');
        $inner = null;
        Http::fake([self::URL => function () use (&$inner) {
            $inner ??= EventOutbox::deliver();   // ein zweiter Lauf, während der erste zustellt

            return Http::response('', 204);
        }]);

        $this->assertSame(2, EventOutbox::deliver()['delivered']);
        $this->assertSame(['delivered' => 0, 'retried' => 0, 'failed' => 0], $inner);
        $this->assertSame(['enrolled 1', 'updated 1'], $this->sent());
    }

    public function test_prune_deletes_by_deadline(): void
    {
        foreach (range(1, 5) as $n) {
            $this->change();
        }
        $ids = DB::table('event_outbox')->orderBy('id')->pluck('id')->all();
        DB::table('event_outbox')->where('id', $ids[0])->update(['delivered_at' => now()->subDays(31)]);
        DB::table('event_outbox')->where('id', $ids[1])->update(['delivered_at' => now()->subDays(29)]);
        DB::table('event_outbox')->where('id', $ids[2])->update(['failed_at' => now()->subDays(91)]);
        DB::table('event_outbox')->where('id', $ids[3])->update(['failed_at' => now()->subDays(89)]);
        DB::table('event_outbox')->where('id', $ids[4])->update(['occurred_at' => now()->subDays(400)]);

        $this->artisan('eduksx:ereignisse-senden', ['--prune' => true])->expectsOutputToContain('Gelöscht: 3')->assertSuccessful();
        $this->assertSame([$ids[1], $ids[3]], DB::table('event_outbox')->orderBy('id')->pluck('id')->all());
    }

    public function test_off_records_nothing_and_an_overtaken_event_stays_given_up(): void
    {
        $this->change();
        $this->change();
        [$first, $second] = DB::table('event_outbox')->orderBy('id')->pluck('id')->all();
        DB::table('event_outbox')->where('id', $first)->update(['failed_at' => now()]);
        $this->assertSame(1, EventOutbox::reopen());
        DB::table('event_outbox')->where('id', $first)->update(['failed_at' => now()]);
        DB::table('event_outbox')->where('id', $second)->update(['delivered_at' => now()]);
        $this->assertSame(0, EventOutbox::reopen(), 'Der Empfänger kennt schon den neueren Stand.');

        config(['eduksx.outbox.enabled' => false]);
        $this->assertNull(DB::transaction(fn () => EventOutbox::record('registry.learner.updated', self::LEA, [])));
        $this->assertSame(2, DB::table('event_outbox')->count());
    }

    public function test_system_page_shows_only_counts(): void
    {
        config(['eduksx.system.checks' => ['outbox']]);
        $state = fn (): string => ($check = SystemChecks::run()[0])->status.': '.$check->hint;
        $this->assertSame('ok: 0 warten.', $state());
        $this->change();
        $this->travel(61)->minutes();
        $this->assertStringContainsString('warning: 1 warten seit mehr als einer Stunde', $state());
        DB::table('event_outbox')->update(['failed_at' => now()]);
        $this->assertStringContainsString('warning: 1 aufgegeben', $state());
        Schema::drop('event_outbox');
        $this->assertStringStartsWith('error: Tabelle event_outbox fehlt', $state());
        config(['eduksx.outbox.enabled' => false]);
        $this->assertSame([], SystemChecks::run());
    }

    public function test_schedule_table_and_checks(): void
    {
        $names = array_map(fn ($event): string => (string) $event->description, app(Schedule::class)->events());
        $this->assertContains('eduksx-outbox', $names);
        $this->assertContains('eduksx-outbox-prune', $names);

        $this->change();
        foreach ([['last_error' => 'Lea Muster'], ['attempts' => 13], ['delivered_at' => now(), 'failed_at' => now()]] as $invalid) {
            try {
                DB::table('event_outbox')->update($invalid);
                $this->fail('Regel der Tabelle fehlt.');
            } catch (QueryException) {
                $this->assertSame(0, (int) DB::table('event_outbox')->value('attempts'));
            }
        }
        Schema::drop('event_outbox');
        $this->artisan('eduksx:ereignisse-senden')->expectsOutputToContain('eduksx-outbox-migrations')->assertFailed();
    }
}
