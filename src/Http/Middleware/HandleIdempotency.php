<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Http\IdempotencyKeys;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Service\ServiceCaller;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Wiederholte Anfragen erkennen (#655, API-Standard B3): Eine Anfrage mit der Kopfzeile `Idempotency-Key` läuft höchstens einmal. Die
 * Wiederholung mit gleichem Inhalt erhält 24 Stunden lang dieselbe Antwort mit `Idempotent-Replayed: true`.
 *
 *     Route::post('orders', …)->middleware(['eduksx.service-token:orders.write', 'eduksx.idempotency:required']);   // Kopfzeile ist Pflicht
 *     Route::post('notes', …)->middleware(['auth:sanctum', 'eduksx.idempotency']);                                  // Kopfzeile ist freiwillig
 *
 * - Immer nach Anmeldung, Organisation und Rechten der Route einreihen, auch dem Recht auf den einzelnen Datensatz (`can:update,order`):
 *   Die Wiederholung ruft den Controller nicht mehr auf, darum prüft und protokolliert dort auch nichts mehr. Geht das nicht oder enthält
 *   die Antwort Geheimes, merkt sich der Core mit {@see IdempotencyKeys::withoutAnswer()} nur, dass die Anfrage ausgeführt ist.
 * - Der Schlüssel (UUID) gilt je Organisation, Person oder Dienst, Methode und Pfad-Vorlage; ein neues Token ändert nichts.
 * - Codes: 400 `idempotency_key_missing` und `idempotency_key_invalid`, 422 `idempotency_key_reused` (anderer Inhalt), 409
 *   `idempotency_key_in_use` mit `Retry-After` (läuft noch), 409 `idempotent_response_unavailable` (ausgeführt, Antwort nicht aufbewahrt).
 * - Scheitert die Anfrage (Status ab 400 oder Ausnahme), ist der Schlüssel wieder frei.
 * - Grenze: Bricht der Server zwischen dem Speichern der Daten und dem Ablegen der Antwort ab, ist der Schlüssel nach
 *   `eduksx.idempotency.lock_seconds` wieder frei. Wo das nicht genügt, hält eine Regel der Datenbank doppelte Datensätze auf.
 *
 * Wirkt nur auf POST und PATCH; die übrigen Methoden sind von sich aus wiederholbar. Tabelle und Aufräumen: {@see IdempotencyKeys}.
 *
 * @experimental
 */
final class HandleIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAYED = 'Idempotent-Replayed';

    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        if (! in_array($mode, ['optional', 'required'], true)) {
            throw new InvalidArgumentException('eduksx.idempotency kennt nur «required» oder keine Angabe.');
        }
        if (! in_array($request->getMethod(), ['POST', 'PATCH'], true)) {
            return $next($request);
        }
        $header = $request->headers->get(self::HEADER);
        if ($header === null || trim($header) === '') {
            if ($mode === 'required') {
                throw self::problem(400, 'idempotency_key_missing', 'Diese Anfrage braucht die Kopfzeile Idempotency-Key mit einer UUID.');
            }

            return $next($request);
        }
        $key = strtolower(trim($header));
        if (preg_match('/^"(.*)"$/D', $key, $m) === 1) {
            $key = $m[1];   // Schreibweise des IETF-Entwurfs: als Zeichenkette in Anführungszeichen
        }
        if (! Str::isUuid($key)) {
            throw self::problem(400, 'idempotency_key_invalid', 'Idempotency-Key muss eine UUID sein.');
        }

        $organization = self::organization($request);
        $claim = IdempotencyKeys::claim(self::scope($request, $organization, $key), self::content($request), $organization);
        if (! is_string($claim)) {
            return self::answer($claim);
        }
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            IdempotencyKeys::release($claim);

            throw $e;
        }
        $response->getStatusCode() < 400 ? IdempotencyKeys::complete($claim, $request, $response) : IdempotencyKeys::release($claim);

        return $response;
    }

    /** @param  array{state: 'reused'|'running'|'unavailable'|'replay', retry?: int, response?: Response}  $found */
    private static function answer(array $found): Response
    {
        if ($found['state'] === 'replay' && isset($found['response'])) {
            $found['response']->headers->set(self::REPLAYED, 'true');

            return $found['response'];
        }

        throw match ($found['state']) {
            'reused' => self::problem(422, 'idempotency_key_reused', 'Dieser Idempotency-Key gehört zu einer Anfrage mit anderem Inhalt.'),
            'running' => self::problem(409, 'idempotency_key_in_use', 'Die erste Anfrage mit diesem Idempotency-Key läuft noch.', ['Retry-After' => (string) ($found['retry'] ?? 1)]),
            default => self::problem(409, 'idempotent_response_unavailable', 'Die Anfrage ist schon ausgeführt; ihre Antwort ist nicht mehr abrufbar. Bitte den Stand neu laden.'),
        };
    }

    /** @param  array<string, string>  $headers */
    private static function problem(int $status, string $code, string $detail, array $headers = []): ProblemException
    {
        return ProblemException::common($status, $code, $detail, ['Cache-Control' => 'no-store'] + $headers);
    }

    private static function organization(Request $request): ?string
    {
        $caller = $request->attributes->get(ServiceCaller::ATTRIBUTE);
        $id = OrganizationContext::current() ?? ($caller instanceof ServiceCaller ? $caller->organizationId : null);

        return $id === null ? null : strtolower($id);
    }

    /** Organisation, Person oder Dienst, Methode und Pfad-Vorlage (API-E22); nie das Token. */
    private static function scope(Request $request, ?string $organization, string $key): string
    {
        $caller = $request->attributes->get(ServiceCaller::ATTRIBUTE);
        $user = $caller instanceof ServiceCaller ? null : $request->user();
        $who = match (true) {
            $caller instanceof ServiceCaller => ['service', $caller->kind, $caller->id],
            $user instanceof Authenticatable => ['user', $user::class, (string) $user->getAuthIdentifier()],
            default => throw new LogicException('eduksx.idempotency braucht eine angemeldete Person oder einen Dienst und steht nach deren Prüfung.'),
        };

        return (string) json_encode([$organization, $who, $request->getMethod(), $request->route()?->uri() ?? $request->path(), $key], JSON_THROW_ON_ERROR);
    }

    /** Methode, Pfad und Inhalt in fester Form: JSON mit sortierten Schlüsseln, Formulare samt Prüfwert der Dateien. */
    private static function content(Request $request): string
    {
        $query = $request->query->all();
        $raw = (string) $request->getContent();
        $json = $request->isJson() ? json_decode($raw, flags: JSON_BIGINT_AS_STRING) : null;
        $body = match (true) {
            $json !== null => ['json', self::sorted($json)],
            $raw !== '' && ! str_contains((string) $request->headers->get('Content-Type'), 'form') => ['raw', hash('sha256', $raw)],
            default => ['form', self::sorted($request->request->all()), self::sorted(self::files($request->allFiles()))],
        };

        return (string) json_encode([$request->getMethod(), $request->path(), self::sorted($query), $body], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value) && ! is_object($value)) {
            return $value;
        }
        $items = array_map(self::sorted(...), (array) $value);
        if (is_array($value) && array_is_list($value)) {
            return $items;
        }
        ksort($items, SORT_STRING);

        return (object) $items;
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<array-key, mixed>
     */
    private static function files(array $files): array
    {
        return array_map(fn (mixed $file): mixed => match (true) {
            is_array($file) => self::files($file),
            $file instanceof UploadedFile => [$file->getClientOriginalName(), $file->isValid() ? hash_file('sha256', $file->getPathname()) : null],
            default => null,
        }, $files);
    }
}
