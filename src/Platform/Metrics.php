<?php

namespace EduKSX\Core\Platform;

use Closure;
use EduKSX\Core\Module;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Messwerte des Moduls `GET /metrics` im Textformat von Prometheus (Plattform S5, API D6, Qualität § 5; Core #161).
 * Herkunft: Glossary #192. Ausgeliefert wird nur mit dem Token aus `EDUKSX_METRICS_TOKEN` (mindestens 32 Zeichen);
 * ohne Token gibt es den Pfad nicht (404) und es wird nichts gezählt.
 *
 * Feste Namen für alle Module, das Modul steht im Label `module`:
 *
 * - `eduksx_build_info{module,version,core}` 1
 * - `eduksx_http_requests_total{module,class,status}` – class: read_public, read, write, export; status: 2xx …
 * - `eduksx_http_request_duration_seconds` (Histogramm je class)
 * - `eduksx_logins_total{module,result}` – ok, failed
 * - `eduksx_queue_jobs{module,state}` – pending, failed (nur mit den Tabellen `jobs` bzw. `failed_jobs`)
 *
 * Zähler liegen im Cache (braucht einen Speicher mit atomarem `increment`, also nicht `array` im Betrieb);
 * Bestandszahlen werden beim Abruf gezählt. Eigene Bestandszahl des Moduls, z. B. im AppServiceProvider:
 *
 *     Metrics::gauge('terms_published', 'Veröffentlichte Begriffe', fn () => Term::published()->count());
 *
 * Sie erscheint als `eduksx_<modul>_terms_published`. Labels und Werte enthalten nie Personendaten: nur feste Wörter
 * und Zahlen. Für eigene Bestandszahlen gelten die Regeln im README «/metrics (S5)» (keine Zahlen je Person, Klasse
 * oder Organisation, nichts über besondere Personendaten, keine kleinen Bestände).
 *
 * @experimental
 */
final class Metrics
{
    /** Grenzen der Antwortzeit in Sekunden (Histogramm) */
    public const BUCKETS = [0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0];

    /** Arten von Anfragen (Qualität § 5) */
    public const CLASSES = ['read_public', 'read', 'write', 'export'];

    public const MIN_TOKEN_LENGTH = 32;

    private const PREFIX = 'eduksx:metrics:';

    /** @var array<string, array{help: string, value: Closure(): (int|float)}> */
    private static array $gauges = [];

    public static function enabled(): bool
    {
        return self::token() !== '';
    }

    /** Eigene Bestandszahl des Moduls; Name nur Kleinbuchstaben, Ziffern und Unterstrich. */
    public static function gauge(string $name, string $help, Closure $value): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,60}$/', $name) !== 1) {
            throw new InvalidArgumentException("Messwert «{$name}»: nur Kleinbuchstaben, Ziffern und Unterstrich.");
        }
        self::$gauges[$name] = ['help' => $help, 'value' => $value];
    }

    public static function forget(): void
    {
        self::$gauges = [];
    }

    /** Eine Anfrage zählen: Art (CLASSES), HTTP-Status und Dauer in Sekunden. */
    public static function request(string $class, int $status, float $seconds): void
    {
        if (! in_array($class, self::CLASSES, true)) {
            $class = 'read';
        }
        $group = intdiv($status, 100).'xx';
        self::increment("http_requests_total|{$class}|{$group}");
        // nur die kleinste passende Grenze erhöhen; die Ausgabe zählt die Grenzen zusammen
        foreach (self::BUCKETS as $le) {
            if ($seconds <= $le) {
                self::increment("http_duration_bucket|{$class}|{$le}");
                break;
            }
        }
        self::increment("http_duration_count|{$class}");
        self::increment("http_duration_sum_ms|{$class}", (int) round($seconds * 1000));
    }

    /** Anmeldung zählen: ok oder failed. */
    public static function login(string $result): void
    {
        self::increment('logins_total|'.($result === 'ok' ? 'ok' : 'failed'));
    }

    public static function increment(string $key, int $by = 1): void
    {
        if (! self::enabled()) {
            return;
        }
        try {
            $store = Cache::store();
            $store->add(self::PREFIX.$key, 0, now()->addYear());
            $store->increment(self::PREFIX.$key, $by);
        } catch (Throwable) {
            // Messwerte dürfen nie eine Anfrage scheitern lassen
        }
    }

    /** Antwort auf `GET /metrics`: 404 ohne Token in der Einstellung, 401 ohne oder mit falschem Token. */
    public static function response(Request $request): Response
    {
        abort_unless(self::enabled(), 404);
        $token = (string) $request->bearerToken();
        if ($token === '' || ! hash_equals(self::token(), $token)) {
            Log::warning('eduksx.metrics.unauthorized');

            return new Response('Unauthorized', 401, ['WWW-Authenticate' => 'Bearer', 'Content-Type' => 'text/plain; charset=utf-8']);
        }

        return new Response(self::render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Ausgabe im Textformat 0.0.4 */
    public static function render(): string
    {
        $module = Module::key();
        $out = [];
        /** @param  list<array{0: array<string, string>, 1: int|float}>  $samples */
        $line = function (string $name, string $help, string $type, array $samples) use (&$out, $module): void {
            $out[] = "# HELP eduksx_{$name} {$help}";
            $out[] = "# TYPE eduksx_{$name} {$type}";
            foreach ($samples as [$labels, $value]) {
                $out[] = "eduksx_{$name}".self::labels(['module' => $module] + $labels).' '.$value;
            }
        };

        $line('build_info', 'Version des Moduls und von eduksx/core', 'gauge', [[['version' => Module::version(), 'core' => (string) Module::coreVersion()], 1]]);

        $requests = [];
        $buckets = [];
        $counts = [];
        $sums = [];
        $logins = [];
        foreach (self::counters() as $key => $value) {
            $p = explode('|', $key);
            match ($p[0]) {
                'http_requests_total' => $requests[] = [['class' => $p[1] ?? '', 'status' => $p[2] ?? ''], $value],
                'http_duration_bucket' => $buckets[$p[1] ?? ''][$p[2] ?? ''] = $value,
                'http_duration_count' => $counts[$p[1] ?? ''] = $value,
                'http_duration_sum_ms' => $sums[$p[1] ?? ''] = $value,
                'logins_total' => $logins[] = [['result' => $p[1] ?? ''], $value],
                default => null,
            };
        }
        $line('http_requests_total', 'HTTP-Anfragen nach Art und Statusklasse', 'counter', $requests);
        $out[] = '# HELP eduksx_http_request_duration_seconds Antwortzeit nach Art der Anfrage';
        $out[] = '# TYPE eduksx_http_request_duration_seconds histogram';
        foreach ($counts as $class => $count) {
            $cumulated = 0;
            foreach (self::BUCKETS as $le) {
                $cumulated += $buckets[$class][(string) $le] ?? 0;
                $out[] = 'eduksx_http_request_duration_seconds_bucket'.self::labels(['module' => $module, 'class' => (string) $class, 'le' => (string) $le]).' '.$cumulated;
            }
            $out[] = 'eduksx_http_request_duration_seconds_bucket'.self::labels(['module' => $module, 'class' => (string) $class, 'le' => '+Inf']).' '.$count;
            $out[] = 'eduksx_http_request_duration_seconds_sum'.self::labels(['module' => $module, 'class' => (string) $class]).' '.round(($sums[$class] ?? 0) / 1000, 3);
            $out[] = 'eduksx_http_request_duration_seconds_count'.self::labels(['module' => $module, 'class' => (string) $class]).' '.$count;
        }
        $line('logins_total', 'Anmeldungen nach Ergebnis', 'counter', $logins);

        $jobs = [];
        foreach (['pending' => 'jobs', 'failed' => 'failed_jobs'] as $state => $table) {
            $count = self::measured($table, fn (): ?int => Schema::hasTable($table) ? DB::table($table)->count() : null);
            if ($count !== null) {
                $jobs[] = [['state' => $state], $count];
            }
        }
        if ($jobs !== []) {
            $line('queue_jobs', 'Aufträge in der Warteschlange', 'gauge', $jobs);
        }

        foreach (self::$gauges as $name => $gauge) {
            $value = self::measured($name, $gauge['value']);
            if ($value !== null) {
                $out[] = "# HELP eduksx_{$module}_{$name} ".str_replace(['\\', "\n"], ['\\\\', ' '], $gauge['help']);
                $out[] = "# TYPE eduksx_{$module}_{$name} gauge";
                $out[] = "eduksx_{$module}_{$name}".self::labels(['module' => $module]).' '.$value;
            }
        }

        return implode("\n", $out)."\n";
    }

    private static function token(): string
    {
        $token = config('eduksx.metrics.token');
        $module = config('eduksx.module');

        // ohne Modulschlüssel oder mit zu kurzem Token ist /metrics aus (Geheimnis: mindestens MIN_TOKEN_LENGTH Zeichen)
        return is_string($token) && strlen($token) >= self::MIN_TOKEN_LENGTH && is_string($module) && $module !== '' ? $token : '';
    }

    /**
     * Ein Messwert, der nicht ermittelt werden kann, fehlt in der Ausgabe; der Abruf scheitert daran nicht.
     *
     * @param  Closure(): (int|float|null)  $value
     */
    private static function measured(string $name, Closure $value): int|float|null
    {
        try {
            return $value();
        } catch (Throwable $e) {
            Log::warning('eduksx.metrics.gauge_failed', ['metric' => $name, 'exception' => $e::class]);

            return null;
        }
    }

    /** @param  array<string, string>  $labels */
    private static function labels(array $labels): string
    {
        return '{'.implode(',', array_map(fn (string $k, string $v): string => $k.'="'.addcslashes($v, "\"\\\n").'"', array_keys($labels), $labels)).'}';
    }

    /**
     * Die Schlüssel sind endlich (Arten × Statusklassen bzw. Grenzen, Anmeldungen) und werden beim Abruf aufgezählt;
     * ein Verzeichnis im Cache braucht es nicht. Nur Zähler über 0 erscheinen.
     *
     * @return array<string, int>
     */
    private static function counters(): array
    {
        $keys = ['logins_total|ok', 'logins_total|failed'];
        foreach (self::CLASSES as $class) {
            foreach (['1xx', '2xx', '3xx', '4xx', '5xx'] as $status) {
                $keys[] = "http_requests_total|{$class}|{$status}";
            }
            foreach (self::BUCKETS as $le) {
                $keys[] = "http_duration_bucket|{$class}|{$le}";
            }
            $keys[] = "http_duration_count|{$class}";
            $keys[] = "http_duration_sum_ms|{$class}";
        }
        $out = [];
        try {
            $store = Cache::store();
            foreach ($keys as $key) {
                $value = $store->get(self::PREFIX.$key);
                if (is_numeric($value) && (int) $value > 0) {
                    $out[$key] = (int) $value;
                }
            }
        } catch (Throwable) {
            // ohne Cache nur Bestandszahlen
        }

        return $out;
    }
}
