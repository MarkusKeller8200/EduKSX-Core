<?php

namespace EduKSX\Core\Http;

use Carbon\CarbonImmutable;
use EduKSX\Core\Http\Middleware\HandleIdempotency;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Service\ServiceAccessLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Speicher zu {@see HandleIdempotency} (#655, API-Standard B3). Je Schlüssel eine Zeile, höchstens 24 Stunden: Wer, wo und was stehen nur
 * als Prüfwert mit dem App-Schlüssel darin; die Antwort ist verschlüsselt (Entscheid vom 02.01.2027), weil sie Personendaten enthalten kann.
 * Abgelaufene Zeilen wirken nicht mehr und verschwinden mit {@see prune()}, alle zehn Minuten im Zeitplan.
 *
 * @experimental
 */
final class IdempotencyKeys
{
    public const TABLE = 'idempotency_keys';

    /** Aufbewahrung nach API-Standard C9. */
    public const HOURS = 24;

    private const WITHOUT_ANSWER = 'eduksx.idempotency_without_answer';

    private const PURPOSE = 'eduksx-idempotency';

    /** Kopfzeilen, die zur Antwort gehören; nie Cookies. */
    private const HEADERS = ['Content-Type', 'Content-Language', 'Location', 'ETag', 'Last-Modified', 'Link'];

    /**
     * Antwort dieser Anfrage nie aufbewahren, nur dass sie ausgeführt ist: Die Wiederholung erhält 409 `idempotent_response_unavailable`.
     * Aufruf im Controller, sobald die Antwort ein Geheimnis enthält (neues Token, Einladungslink) oder besonders schützenswerte Daten.
     * Bei Servicekonten mit besonders schützenswertem Scope gilt das von selbst.
     */
    public static function withoutAnswer(Request $request): void
    {
        $request->attributes->set(self::WITHOUT_ANSWER, true);
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Schlüssel belegen: eine Kennung für {@see complete()} und {@see release()}, sonst was schon da ist.
     *
     * @internal für {@see HandleIdempotency}
     *
     * @return string|array{state: 'reused'|'running'|'unavailable'|'replay', retry?: int, response?: Response}
     */
    public static function claim(string $scope, string $content, ?string $organizationId): string|array
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $claim = Str::random(32);
        $fresh = [
            'organization_id' => Str::isUuid($organizationId) ? $organizationId : null, 'fingerprint' => PseudonymousKey::of(self::PURPOSE, $content), 'claim' => $claim, 'status' => 'running',
            'locked_until' => self::time($now->addSeconds(self::lockSeconds())), 'response_status' => null, 'response' => null, 'created_at' => self::time($now), 'expires_at' => self::time($now->addHours(self::HOURS)),
        ];
        $scopes = PseudonymousKey::all(self::PURPOSE, $scope);   // auch nach einem Wechsel des App-Schlüssels läuft nichts doppelt
        for ($try = 0; $try < 3; $try++) {
            $row = DB::table(self::TABLE)->whereIn('scope_key', $scopes)->orderByDesc('id')->first();
            if (! $row instanceof stdClass) {
                if (DB::table(self::TABLE)->insertOrIgnore(['scope_key' => $scopes[0]] + $fresh) === 1) {
                    return $claim;
                }

                continue;   // eine gleichzeitige Anfrage war schneller
            }
            $free = CarbonImmutable::parse((string) $row->expires_at, 'UTC') <= $now
                || ($row->status === 'running' && CarbonImmutable::parse((string) $row->locked_until, 'UTC') <= $now);
            if (! $free) {
                return self::found($row, PseudonymousKey::all(self::PURPOSE, $content), $now);
            }
            if (DB::table(self::TABLE)->where('id', $row->id)->where('claim', $row->claim)->where('status', $row->status)->update($fresh) === 1) {
                return $claim;
            }
        }

        return ['state' => 'running', 'retry' => 1];
    }

    /**
     * Antwort ablegen. Lässt oder soll sie sich nicht aufbewahren (Datenstrom, zu gross, {@see withoutAnswer()}), bleibt nur, dass die Anfrage ausgeführt ist.
     *
     * @internal für {@see HandleIdempotency}
     */
    public static function complete(string $claim, Request $request, Response $response): void
    {
        try {
            $keep = ! $request->attributes->has(self::WITHOUT_ANSWER) && ! ServiceAccessLog::sensitiveAccess($request);
            $body = $keep ? $response->getContent() : false;
            $stored = $body === false || strlen($body) > self::maxBytes() ? null : Crypt::encryptString(json_encode([
                'headers' => array_filter(array_combine(self::HEADERS, array_map(fn (string $name): ?string => $response->headers->get($name), self::HEADERS)), is_string(...)),
                'body' => base64_encode($body),
            ], JSON_THROW_ON_ERROR));
            DB::table(self::TABLE)->where('claim', $claim)->where('status', 'running')->update(['status' => 'done', 'response_status' => $response->getStatusCode(), 'response' => $stored]);
        } catch (Throwable $e) {
            self::failed($e);   // die Anfrage ist ausgeführt und wird beantwortet
        }
    }

    /** @internal für {@see HandleIdempotency} */
    public static function release(string $claim): void
    {
        try {
            DB::table(self::TABLE)->where('claim', $claim)->where('status', 'running')->delete();
        } catch (Throwable $e) {
            self::failed($e);   // frei, sobald die Sperre abläuft
        }
    }

    /** Abgelaufene Zeilen löschen. */
    public static function prune(): int
    {
        return DB::table(self::TABLE)->where('expires_at', '<=', self::time(CarbonImmutable::now('UTC')))->delete();
    }

    /** Alle Zeilen einer gelöschten Organisation entfernen. */
    public static function forgetOrganization(string $organizationId): int
    {
        return DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->delete();
    }

    /**
     * @param  list<string>  $fingerprints
     * @return array{state: 'reused'|'running'|'unavailable'|'replay', retry?: int, response?: Response}
     */
    private static function found(stdClass $row, array $fingerprints, CarbonImmutable $now): array
    {
        if (! in_array($row->fingerprint, $fingerprints, true)) {
            return ['state' => 'reused'];
        }
        if ($row->status === 'running') {
            return ['state' => 'running', 'retry' => max(1, min(5, (int) $now->diffInSeconds(CarbonImmutable::parse((string) $row->locked_until, 'UTC'))))];
        }
        try {
            $stored = is_string($row->response) ? json_decode(Crypt::decryptString($row->response), true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $stored = null;   // App-Schlüssel gewechselt
        }
        if (! is_array($stored) || ! is_array($stored['headers'] ?? null) || ! is_string($stored['body'] ?? null)) {
            return ['state' => 'unavailable'];
        }

        return ['state' => 'replay', 'response' => new Response((string) base64_decode($stored['body'], true), (int) $row->response_status, ['Cache-Control' => 'no-store, private'] + $stored['headers'])];
    }

    private static function lockSeconds(): int
    {
        return max(10, min(3600, (int) config('eduksx.idempotency.lock_seconds', 120)));
    }

    private static function maxBytes(): int
    {
        return max(0, (int) config('eduksx.idempotency.max_bytes', 1048576));
    }

    private static function time(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }

    private static function failed(Throwable $e): void
    {
        rescue(fn () => Log::error('eduksx.idempotency.not_stored', ['exception' => $e::class]), report: false);   // nie der Text: er kann Werte nennen
    }
}
