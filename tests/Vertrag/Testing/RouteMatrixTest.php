<?php

namespace EduKSX\Core\Tests\Vertrag\Testing;

use EduKSX\Core\Testing\AssertsRouteMatrix;
use EduKSX\Core\Testing\RouteMatrix;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;

/** Testmatrix für jede Route (API-GUIDELINE C10 Nr. 5, #631), geprüft an einem kleinen erfundenen Modul. */
class RouteMatrixTest extends TestCase
{
    use AssertsRouteMatrix;

    /** @var array<int, string> Eintrag → Organisation */
    private array $terms = [];

    /** Fehler, den eine Route absichtlich macht. */
    private string $flaw = '';

    protected function defineRoutes($router): void
    {
        $router->setRoutes(new RouteCollection);   // nur die Routen dieses Tests
        $router->middleware('web')->group(function (Router $router): void {
            $router->get('/', fn () => 'Start');
            $router->get('/profil', fn (Request $request) => $request->user() === null ? redirect('/anmelden') : 'Profil');
            $router->match(['PUT', 'DELETE'], '/begriffe/{term}', fn (Request $request, int $term) => $this->change($request, $term));
            $router->post('/begriffe/{term}/antwort', fn (Request $request, int $term) => $this->answer($request, $term));
        });
        $router->domain('api.example.test')->post('/begriffe', function (Request $request) {
            abort_if($request->user() === null, 401);
            abort_unless($request->user()->role === 'admin' && $request->input('school') === $request->user()->school, 403);

            return response()->json([], 201);
        });
    }

    private function change(Request $request, int $term): mixed
    {
        $user = $request->user();
        if ($user === null && $this->flaw !== 'guest') {
            return redirect('/anmelden');
        }
        if ($this->flaw === 'validates_first') {
            return response('', 422);
        }
        abort_if($user?->role !== 'admin' && ! in_array($this->flaw, ['low', 'guest'], true), 403);
        abort_if(! isset($this->terms[$term]) || ($this->terms[$term] !== $user?->school && ! in_array($this->flaw, ['foreign', 'guest'], true)), 404);
        unset($this->terms[$term]);

        return 'ok';
    }

    private function answer(Request $request, int $term): mixed
    {
        if ($request->user() === null) {
            return redirect('/anmelden');
        }
        if (($this->terms[$term] ?? null) !== $request->user()->school || $request->user()->role !== 'admin') {
            if ($this->flaw === 'changes') {
                $this->terms[$term] = 'geändert';
            }

            return redirect('/')->withErrors(['antwort' => 'Nicht möglich.']);
        }

        return redirect('/');
    }

    private function matrix(bool $without = false): RouteMatrix
    {
        $term = function (): array {
            $this->terms[] = 'a';

            return ['term' => array_key_last($this->terms)];
        };
        $matrix = RouteMatrix::make(login: 'anmelden')
            ->actor('admin', fn () => $this->actingAs(self::person('admin', 'a')))
            ->actor('lesend', fn () => $this->actingAs(self::person('reader', 'a')))
            ->actor('andere Schule', fn () => $this->actingAs(self::person('admin', 'b')))
            ->public('GET /', 'Startseite ohne Personendaten')
            ->guarded('GET /profil', 'lesend', because: 'jedes angemeldete Konto sieht nur sich selbst')
            ->guarded('POST /begriffe/{term}/antwort', 'admin', 'lesend', 'andere Schule', parameters: $term, unchanged: fn () => $this->terms)
            ->guarded('POST api.example.test/begriffe', 'admin', 'lesend', 'andere Schule', data: fn () => ['school' => 'a'], json: true);

        return $without ? $matrix : $matrix->guarded('PUT|DELETE /begriffe/{term}', 'admin', 'lesend', ['andere Schule'], parameters: $term);
    }

    private static function person(string $role, string $school): Authenticatable
    {
        return new GenericUser(['id' => $role.$school, 'role' => $role, 'school' => $school, 'remember_token' => null]);
    }

    public function test_every_route_refuses_and_lets_the_right_account_through(): void
    {
        $this->assertRouteMatrix($this->matrix());
        $this->assertNull(Auth::user());
    }

    public function test_new_or_removed_route_fails(): void
    {
        $this->assertStringContainsString('Routen ohne Eintrag', $this->failure($this->matrix(without: true)));
        $this->assertStringContainsString('ohne Route', $this->failure($this->matrix()->public('GET /alt', 'gibt es nicht mehr')));
    }

    public function test_names_the_route_and_the_case(): void
    {
        foreach (['guest' => 'ohne Anmeldung', 'low' => 'zu tiefe Rolle, «lesend»', 'foreign' => 'fremde Kennung, «andere Schule»', 'validates_first' => 'Antwort 422'] as $flaw => $text) {
            $this->flaw = $flaw;
            $message = $this->failure($this->matrix());
            $this->assertStringContainsString('DELETE /begriffe/{term}: ', $message, $flaw);
            $this->assertStringContainsString($text, $message, $flaw);
        }
        $this->flaw = 'changes';
        $this->assertStringContainsString('Daten geändert', $this->failure($this->matrix()));
    }

    public function test_refusal_without_a_working_control_proves_nothing(): void
    {
        $matrix = $this->matrix(without: true)->guarded('PUT|DELETE /begriffe/{term}', 'admin', 'lesend', 'andere Schule', parameters: fn () => ['term' => 999]);
        $this->assertStringContainsString('zulässiges Konto «admin» abgewiesen, Antwort 404', $this->failure($matrix));
    }

    /** Meldet actor() niemanden an, weist schon die Anmeldung ab: kein Beleg für das Recht. */
    public function test_actor_who_is_not_signed_in_proves_nothing(): void
    {
        $matrix = $this->matrix()->actor('lesend', fn () => null)->actor('andere Schule', fn () => null);
        $message = $this->failure($matrix);
        $this->assertStringContainsString('DELETE /begriffe/{term}: zu tiefe Rolle, «lesend»: nicht angemeldet, Antwort 302 nach /anmelden', $message);
        $this->assertStringContainsString('POST api.example.test/begriffe: fremde Kennung, «andere Schule»: nicht angemeldet, Antwort 401', $message);
    }

    public function test_incomplete_entries_are_rejected(): void
    {
        $matrix = fn (): RouteMatrix => RouteMatrix::make()->actor('admin', fn () => null)->actor('lesend', fn () => null);
        foreach ([
            fn () => $matrix()->public('GET /', ' '),
            fn () => $matrix()->guarded('GET /liste', 'admin'),
            fn () => $matrix()->guarded('GET /liste/{id}', 'admin', 'lesend'),
            fn () => $matrix()->guarded('POST /liste', 'admin', 'lesend', data: fn () => []),
            fn () => $matrix()->guarded('GET /liste', 'admin', 'unbekannt'),
            fn () => $matrix()->public('GET /admin/*', 'Platzhalter'),
            fn () => $matrix()->public('/liste', 'ohne Methode'),
            fn () => $matrix()->public('GET /liste', 'einmal')->public('GET /liste', 'zweimal'),
        ] as $n => $case) {
            try {
                $case();
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Route', $e->getMessage());

                continue;
            }
            $this->fail("Fall {$n} wurde angenommen.");
        }
    }

    private function failure(RouteMatrix $matrix): string
    {
        try {
            $this->assertRouteMatrix($matrix);
        } catch (AssertionFailedError $e) {
            return $e->getMessage().' '.($e instanceof ExpectationFailedException ? (string) $e->getComparisonFailure()?->getActualAsString() : '');
        }
        $this->fail('Die Testmatrix hat nichts gemeldet.');
    }
}
