<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Http\IdempotencyKeys;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceCaller;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Wiederholte API-Anfragen (#655, API-Standard B3). */
final class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private int $runs = 0;

    /** @var (callable(Request): mixed)|null */
    private $action = null;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/idempotency');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $handler = function (Request $request): mixed {
            $this->runs++;

            return $this->action !== null ? ($this->action)($request)
                : response()->json(['id' => $this->runs, 'name' => $request->input('name')], 201, ['Location' => '/api/orders/'.$this->runs, 'ETag' => '"1"', 'Set-Cookie' => 'sitzung=geheim']);
        };
        Route::match(['post', 'patch', 'put'], 'api/orders', $handler)->middleware('eduksx.idempotency');
        Route::post('api/orders/{id}/items', $handler)->middleware('eduksx.idempotency:required');
        Route::post('api/falsch', $handler)->middleware('eduksx.idempotency:immer');
        $this->actingAs(new GenericUser(['id' => 'konto-1']));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function order(array $body = ['name' => 'Muster'], string $key = self::KEY, string $path = 'api/orders', string $method = 'POST'): TestResponse
    {
        return $this->json($method, $path, $body, ['Idempotency-Key' => $key]);
    }

    public function test_wiederholung_erhaelt_dieselbe_antwort_ohne_zweite_ausfuehrung(): void
    {
        $first = $this->order(['name' => 'Muster', 'teile' => ['b' => 1, 'a' => 2]])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $second = $this->order(['teile' => ['a' => 2, 'b' => 1], 'name' => 'Muster'], '"'.strtoupper(self::KEY).'"')->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')->assertHeader('Location', '/api/orders/1')->assertHeader('ETag', '"1"')->assertHeaderMissing('Set-Cookie');
        $this->assertStringContainsString('no-store', (string) $second->headers->get('Cache-Control'));
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame($first->headers->get('Content-Type'), $second->headers->get('Content-Type'));
        $this->assertSame(1, $this->runs);
    }

    /** Personendaten liegen nie im Klartext: weder Antwort noch Person noch Schlüssel. */
    public function test_gespeichert_ist_nichts_im_klartext(): void
    {
        $this->order();
        $row = (array) DB::table(IdempotencyKeys::TABLE)->sole();
        foreach (['Muster', 'konto-1', self::KEY, 'orders', base64_encode('{"id"')] as $plain) {
            $this->assertStringNotContainsString($plain, (string) json_encode($row));
        }
        $this->assertSame('done', $row['status']);
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('otherContent')]
    public function test_gleicher_schluessel_mit_anderem_inhalt_wird_abgewiesen(array $body): void
    {
        $this->order(['name' => 'Muster', 'liste' => [1, 2]]);
        $this->order($body)->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(1, $this->runs);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherContent(): iterable
    {
        yield 'anderer Wert' => [['name' => 'Beispiel', 'liste' => [1, 2]]];
        yield 'anderer Typ' => [['name' => 'Muster', 'liste' => ['1', 2]]];
        yield 'andere Reihenfolge der Liste' => [['name' => 'Muster', 'liste' => [2, 1]]];
        yield 'Feld fehlt' => [['name' => 'Muster']];
    }

    public function test_formular_und_datei_zaehlen_zum_inhalt(): void
    {
        $send = fn (string $content): TestResponse => $this->call('POST', 'api/orders', ['name' => 'Muster'], [], ['datei' => UploadedFile::fake()->createWithContent('a.txt', $content)], ['HTTP_IDEMPOTENCY_KEY' => self::KEY, 'HTTP_ACCEPT' => 'application/json']);
        $send('eins')->assertCreated();
        $send('eins')->assertCreated()->assertHeader('Idempotent-Replayed');
        $send('zwei')->assertStatus(422);
        $this->assertSame(1, $this->runs);
    }

    public function test_laufende_anfrage_ergibt_409_und_nach_einem_abbruch_ist_der_schluessel_frei(): void
    {
        $inner = null;
        $this->action = function () use (&$inner): array {
            $inner ??= $this->app->handle(Request::create('api/orders', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => self::KEY, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: '{"name":"Muster"}'));

            return ['ok' => true];
        };
        $this->order()->assertOk();
        $this->assertSame(409, $inner?->getStatusCode());
        $this->assertSame('idempotency_key_in_use', json_decode((string) $inner->getContent(), true)['code']);
        $this->assertSame('5', $inner->headers->get('Retry-After'));
        $this->assertSame(1, $this->runs);

        // Server mitten in der Ausführung abgebrochen
        DB::table(IdempotencyKeys::TABLE)->update(['status' => 'running', 'response_status' => null, 'response' => null]);
        $this->travel(119)->seconds();
        $this->order()->assertStatus(409)->assertHeader('Retry-After', '1');
        $this->travel(2)->seconds();
        $this->order()->assertOk()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(2, $this->runs);
        $this->assertSame(1, DB::table(IdempotencyKeys::TABLE)->count());
    }

    public function test_nach_einem_fehler_gelingt_die_wiederholung(): void
    {
        Exceptions::fake();
        foreach ([fn () => throw new RuntimeException('x'), fn () => throw ProblemException::common(422, 'validation_failed'), fn () => response()->json([], 503)] as $i => $this->action) {
            $this->assertGreaterThanOrEqual(400, $this->order()->getStatusCode());
            $this->assertSame($i + 1, $this->runs);
            $this->assertSame(0, DB::table(IdempotencyKeys::TABLE)->count());
        }
        $this->action = null;
        $this->order()->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $this->order()->assertCreated()->assertHeader('Idempotent-Replayed');
        $this->assertSame(4, $this->runs);
    }

    /** API-E22: Organisation, Person oder Dienst, Methode und Pfad-Vorlage trennen; ein neues Token nicht. */
    public function test_bereich_des_schluessels(): void
    {
        $this->order();
        $this->order(method: 'PATCH')->assertHeaderMissing('Idempotent-Replayed');
        $this->order(path: 'api/orders/1/items')->assertHeaderMissing('Idempotent-Replayed');
        $this->order(path: 'api/orders/2/items')->assertStatus(422);   // gleiche Vorlage, anderer Pfad: anderer Inhalt
        OrganizationContext::set(self::ORG);
        $this->order()->assertHeaderMissing('Idempotent-Replayed');
        $this->order()->assertHeader('Idempotent-Replayed');
        OrganizationContext::set(null);
        $this->actingAs(new GenericUser(['id' => 'konto-2']));
        $this->order()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(5, $this->runs);
        $this->assertSame(1, IdempotencyKeys::forgetOrganization(strtoupper(self::ORG)));
    }

    public function test_dienst_zaehlt_mit_seiner_kennung_und_organisation(): void
    {
        $caller = new ServiceCaller(ServiceCaller::ACCOUNT, 'konto-1', [], self::ORG);
        $this->app->make('router')->aliasMiddleware('dienst', function (Request $request, callable $next) use (&$caller): mixed {
            $request->attributes->set(ServiceCaller::ATTRIBUTE, $caller);

            return $next($request);
        });
        Route::post('api/dienst', fn (): array => ['n' => ++$this->runs])->middleware(['dienst', 'eduksx.idempotency']);
        $this->order(path: 'api/dienst')->assertJson(['n' => 1]);
        $this->order(path: 'api/dienst')->assertJson(['n' => 1]);
        $this->assertSame(self::ORG, DB::table(IdempotencyKeys::TABLE)->value('organization_id'));
        $caller = new ServiceCaller(ServiceCaller::IDENT, 'konto-1', [], self::ORG);
        $this->order(path: 'api/dienst')->assertJson(['n' => 2]);
    }

    public function test_kopfzeile_fehlt_oder_ist_ungueltig(): void
    {
        $this->postJson('api/orders', [])->assertCreated();
        $this->postJson('api/orders/1/items', [])->assertStatus(400)->assertJsonPath('code', 'idempotency_key_missing')->assertJsonPath('title', 'Idempotency-Key is missing.');
        $this->order(key: 'abc')->assertStatus(400)->assertJsonPath('code', 'idempotency_key_invalid');
        $this->order(method: 'PUT')->assertCreated();
        $this->order(method: 'PUT')->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(3, $this->runs);
    }

    public function test_falsch_eingebaut_ergibt_einen_fehler_statt_einer_luecke(): void
    {
        Exceptions::fake();
        $this->order(path: 'api/falsch')->assertStatus(500);
        $this->app['auth']->forgetGuards();
        $this->order()->assertStatus(500);
        $this->assertSame(0, $this->runs);
    }

    /** Ohne aufbewahrte Antwort läuft trotzdem nichts doppelt. */
    public function test_antwort_die_sich_nicht_aufbewahren_laesst(): void
    {
        $this->action = fn () => response()->stream(fn () => print 'viel');
        $this->order()->assertOk();
        $this->order()->assertStatus(409)->assertJsonPath('code', 'idempotent_response_unavailable');

        config(['eduksx.idempotency.max_bytes' => 5]);
        $this->action = fn () => response('123456');
        $this->order(path: 'api/orders/1/items')->assertOk();
        $this->order(path: 'api/orders/1/items')->assertStatus(409);
        $this->action = fn () => response('12345');
        $this->order(path: 'api/orders/1/items', key: '7c9e6679-7425-40de-944b-e07fc1f90ae8')->assertOk();
        $this->order(path: 'api/orders/1/items', key: '7c9e6679-7425-40de-944b-e07fc1f90ae8')->assertOk()->assertSeeText('12345');
        $this->assertSame(3, $this->runs);
    }

    /** Geheimes und besonders Schützenswertes liegt nie in der Tabelle, auch nicht verschlüsselt. */
    public function test_antwort_die_nicht_aufbewahrt_werden_soll(): void
    {
        $this->action = function (Request $request): array {
            IdempotencyKeys::withoutAnswer($request);

            return ['token' => 'geheim'];
        };
        $this->order()->assertOk();
        $this->order()->assertStatus(409)->assertJsonPath('code', 'idempotent_response_unavailable');
        $this->assertNull(DB::table(IdempotencyKeys::TABLE)->value('response'));
        $this->assertSame(1, $this->runs);
    }

    /** Das Recht auf den Datensatz an der Route gilt auch für die Wiederholung. */
    public function test_entzogenes_recht_gilt_auch_fuer_die_wiederholung(): void
    {
        $allowed = true;
        Gate::define('orders.write', function () use (&$allowed): bool {
            return $allowed;
        });
        Route::post('api/recht', fn (): array => ['n' => ++$this->runs])->middleware(['can:orders.write', 'eduksx.idempotency']);
        $this->order(path: 'api/recht')->assertOk();
        $this->order(path: 'api/recht')->assertOk()->assertHeader('Idempotent-Replayed');
        $allowed = false;
        $this->order(path: 'api/recht')->assertForbidden();
    }

    public function test_neuer_app_schluessel_fuehrt_nicht_zu_doppelter_ausfuehrung(): void
    {
        $this->order();
        $old = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32)), 'app.previous_keys' => [$old]]);
        $this->order()->assertCreated()->assertHeader('Idempotent-Replayed');
        $this->assertSame(1, $this->runs);
    }

    public function test_nach_24_stunden_ist_die_antwort_weg(): void
    {
        $this->order();
        $this->travel(24 * 60 - 1)->minutes();
        $this->order()->assertHeader('Idempotent-Replayed');
        $this->assertSame(0, IdempotencyKeys::prune());
        $this->travel(2)->minutes();
        $this->order()->assertHeaderMissing('Idempotent-Replayed');   // auch ohne Aufräumen
        $this->assertSame(2, $this->runs);
        $this->travel(25)->hours();
        $this->assertSame(1, IdempotencyKeys::prune());
    }
}
