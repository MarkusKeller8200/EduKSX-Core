<?php

namespace EduKSX\Core\Access;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\AlertCounter;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Protokollpflicht der Zugriffsprüfung (docs/KONZEPT-ROLLEN.md «Sicherheitsprotokoll», E33, E68; #148, #157):
 * sagt, welche Entscheide ins Sicherheitsprotokoll gehören, und reicht sie an das angeschlossene Protokoll weiter.
 *
 *     AccessAudit::required($manifest, 'pupils.export', 'person', allowed: true);   // true: Recht verlangt `audit`
 *     AccessAudit::toSecurityLog();                                                 // Sicherheitsprotokoll anschliessen (R43)
 *     AccessAudit::using(fn (array $entry) => …);                                   // oder ein eigenes Protokoll
 *
 * Protokollpflichtig sind (E33): jede Ablehnung; erlaubte Zugriffe mit privilegierten oder besonders
 * schützenswerten Rechten, mit Rechten der Rechteverwaltung (`access.*`), mit Rechten, die im Manifest `audit`
 * verlangen, im Plattformkontext, und alle erlaubten Zugriffe von Gästen und Servicekonten.
 *
 * Gleiche erlaubte Zugriffe einer Person mit einem fachlichen Plattformrecht stehen je Zeitfenster als ein Eintrag mit
 * Anzahl im Sicherheitsprotokoll ({@see AllowedRepeats}, E105); alle übrigen einzeln.
 *
 * Solange kein Protokoll angeschlossen ist oder das Schreiben misslingt, wird ein protokollpflichtiger Zugriff
 * verweigert (E68, R34): kein solcher Zugriff ohne Nachweis. Das Protokoll selbst ist das Sicherheitsprotokoll
 * ({@see toSecurityLog()}; Aufbewahrung 12 Monate nach E40, erlaubte Zugriffe mit `sensitive`-Rechten und Exporte mit
 * erhöhtem Schutz 5 Jahre nach E77 l und E81); der Eintrag hier ist {@see AccessDecision::forLog()} mit Art des Akteurs und Kontext – ohne
 * Namen, Rollen und Geltungsbereiche.
 *
 * @experimental
 */
final class AccessAudit
{
    /** @var (Closure(array<string, mixed>): void)|null */
    private static ?Closure $writer = null;

    private static bool $warned = false;

    /**
     * Protokoll anschliessen; null trennt es wieder. Der Schreiber wirft, wenn er den Eintrag nicht sichern kann.
     *
     * @param  (Closure(array<string, mixed>): void)|null  $writer
     */
    public static function using(?Closure $writer): void
    {
        self::$writer = $writer;
    }

    /**
     * Sicherheitsprotokoll anschliessen (R43, #188): Jeder protokollpflichtige Entscheid wird ein Eintrag
     * `access.decision.allowed` bzw. `access.decision.denied` (Export mit erhöhtem Schutz: `access.decision.exported`,
     * E77 l; erlaubter Zugriff mit einem besonders schützenswerten Recht: `access.decision.sensitive`, E81) mit Recht, Grund, Zuweisungen, Konfigurationsversion und
     * Kontext. Ist das Protokoll nicht eingerichtet, wirft der Schreiber, und der Zugriff wird verweigert (E68).
     * Aufruf im ServiceProvider des Moduls.
     */
    public static function toSecurityLog(): void
    {
        self::using(static function (array $entry): void {
            if (! SecurityLog::installed()) {
                throw new RuntimeException('Sicherheitsprotokoll nicht eingerichtet.');
            }
            $allowed = ($entry['allowed'] ?? null) === true;
            $subject = is_string($entry['subject'] ?? null) ? $entry['subject'] : null;
            $kind = is_string($entry['actor'] ?? null) ? $entry['actor'] : null;
            $organization = is_string($entry['organization_id'] ?? null) && Str::isUuid($entry['organization_id']) ? $entry['organization_id'] : null;
            // nur bekannte Angaben: Was ein Aufrufer sonst mitgibt, gelangt nicht ins Protokoll
            // Anzeige eines geschützten Werts (#556): Feld und Zweck als Codes, nie der Wert
            // erhöhter Schutz (E77 k): Merkmal, Zweckkategorie und Referenzen der Datensätze, nie Feldinhalte
            $details = array_intersect_key($entry, array_flip(['ability', 'reason', 'assignments', 'configuration_version', 'context', 'query', 'elevated', 'category', 'records', 'source', 'field', 'purpose', 'display']));
            $uuid = $subject !== null && Str::isUuid($subject);
            if ($subject !== null && ! $uuid) {
                // Kennung ohne UUID (lokales Konto, Sitzung): als Angabe; eine UUID steht als handelnde Stelle im Eintrag
                $details[$kind === RoleClaim::GUEST ? 'session' : 'by'] = $subject;
            }
            // abgelehnt ohne gültige Organisation (Architektur RO16 PP8, #343): bleibt im Protokoll der Plattform, mit Merkmal;
            // der ungültige Wert selbst wird nie gespeichert
            if (! $allowed && $organization === null && is_string($entry['organization_id'] ?? null) && $entry['organization_id'] !== '') {
                $details['organization_invalid'] = true;
            }
            $details = array_filter($details, fn (mixed $value): bool => $value !== null && $value !== []);
            $actor = [match ($kind) {
                RoleClaim::PERSON => 'user',
                RoleClaim::SERVICE => 'service',
                RoleClaim::GUEST => 'guest',
                default => 'unknown',
            }, $uuid ? $subject : null];
            $key = $allowed ? null : self::deniedKey($organization, $actor, $details);
            if ($key !== null && self::repeated($key, $organization, $actor, $details)) {
                return;   // gleiche Ablehnung im laufenden Zeitfenster: nur gezählt (F81 d)
            }
            // gleicher erlaubter Zugriff mit einem fachlichen Plattformrecht (E105): im Fenster nur gezählt
            $combine = $allowed && ($entry['combine'] ?? false) === true ? AllowedRepeats::key($organization, $actor, $details) : null;
            if ($combine !== null && AllowedRepeats::counted($combine)) {
                return;
            }
            try {
                // ein erlaubter Export von Feldern mit erhöhtem Schutz gehört zu den Bekanntgaben (5 Jahre, E77 l),
                // ein erlaubter Zugriff mit einem besonders schützenswerten Recht ebenso (5 Jahre, E81)
                $action = match (true) {
                    ! $allowed => 'denied',
                    ($entry['export'] ?? false) === true && ($entry['elevated'] ?? false) === true => 'exported',
                    ($entry['sensitive'] ?? false) === true => 'sensitive',
                    default => 'allowed',
                };
                SecurityLog::step('access.decision.'.$action, null, $allowed ? 'ok' : 'denied', $organization, $details, null, new Actor(...$actor));
            } catch (Throwable $e) {
                if ($key !== null) {
                    Cache::forget($key);   // ohne ersten Eintrag kein Fenster: die nächste Ablehnung wird wieder geschrieben
                }
                throw $e;
            }
            if ($combine !== null) {
                AllowedRepeats::open($combine, $organization, $actor, $details);   // erst nach dem gesicherten Eintrag (E68)
            }
        });
        // wird ein Konto vergessen, verfallen seine offenen Zähler, bevor sie einen neuen Eintrag erzeugen
        SecurityLog::forgetting(self::dropCounters(...), 'denied');
    }

    /** Zeitfenster in Minuten, in dem gleiche Ablehnungen desselben Kontos ein Eintrag sind (F81 d); 0 = jede einzeln. */
    public static function deniedWindow(): int
    {
        $minutes = config('eduksx.security_log.denied_window_minutes', 60);

        return is_int($minutes) ? max(0, min(1440, $minutes)) : 60;
    }

    /**
     * Zusammengefasste Ablehnungen abschliessen, deren Zeitfenster vorbei ist: je Fenster mit Wiederholungen ein
     * Eintrag unter der Aktion der ersten Ablehnung (`access.decision.denied` oder die Aktion aus {@see deniedOnce()}) mit der Anzahl (`repeated`) und dem Beginn (`window_from`). Für den täglichen
     * Befehl; ein neues Fenster desselben Kontos schliesst das alte auch von selbst ab.
     *
     * @return int Anzahl der geschriebenen Einträge
     */
    public static function flushDenied(): int
    {
        if (! SecurityLog::installed()) {
            return 0;
        }
        $written = 0;
        foreach (self::openDenied() as $key) {
            self::locked($key, function () use ($key, &$written): void {
                $state = Cache::get($key);
                if (is_array($state) && is_int($state['from'] ?? null) && now()->getTimestamp() - $state['from'] < self::deniedWindow() * 60) {
                    return;   // Fenster läuft noch
                }
                $written += self::close($key, is_array($state) ? $state : null);
                self::index($key, false);
            });
        }

        return $written;
    }

    /**
     * Für Seiten und Bausteine des Core, die abgewiesene Versuche selbst protokollieren: Dieselbe Ablehnung (Aktion,
     * Organisation, Akteur, Grund) steht je Zeitfenster einmal im Protokoll; Wiederholungen werden nur gezählt, die
     * Anzahl folgt beim Abschluss des Fensters unter derselben Aktion (F81 d, E91). `$write` schreibt den Eintrag der
     * ersten Ablehnung; scheitert es, verfällt das Fenster, damit die nächste Ablehnung wieder geschrieben wird.
     *
     * @internal
     *
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details  nur Grund und stabile Referenz, keine Eingaben
     * @param  Closure(): mixed  $write
     */
    public static function deniedOnce(string $action, ?string $organization, array $actor, array $details, Closure $write): void
    {
        $key = SecurityLog::installed() ? self::deniedKey($organization, $actor, $details, $action) : null;
        if ($key !== null && self::repeated($key, $organization, $actor, $details, $action)) {
            return;
        }
        try {
            $write();
        } catch (Throwable $e) {
            if ($key !== null) {
                Cache::forget($key);   // ohne ersten Eintrag kein Fenster
            }
            throw $e;
        }
    }

    /**
     * Alle offenen Zähler eines Kontos verwerfen, Ablehnungen und erlaubte Zugriffe, ohne Eintrag (Kontolöschung;
     * `SecurityLog::forget()` ruft das auf, für Kennungen aus Ident `IdentAccountEvents::forgetSubject()`).
     *
     * @param  bool  $exact  Kennung aus Ident: nur in genau dieser Schreibweise
     * @return int Anzahl der verworfenen Zähler
     */
    public static function dropCounters(string $accountId, bool $exact = false): int
    {
        return self::dropDenied($accountId, $exact) + AllowedRepeats::drop($accountId, $exact)
            + array_sum(array_map(AlertCounter::forget(...), array_unique([$accountId, strtolower($accountId)])));   // Zähler der Meldungen (#385)
    }

    /**
     * Offene Zähler der Ablehnungen eines Kontos verwerfen, ohne Eintrag.
     *
     * @return int Anzahl der verworfenen Zähler
     */
    public static function dropDenied(string $accountId, bool $exact = false): int
    {
        $id = $exact ? $accountId : strtolower($accountId);
        $dropped = 0;
        foreach ($id === '' ? [] : self::openDenied() as $key) {
            $state = Cache::get($key);
            $actor = is_array($state) && is_array($state['actor'] ?? null) ? $state['actor'] : [];
            $details = is_array($state) && is_array($state['details'] ?? null) ? $state['details'] : [];
            foreach ([$actor[1] ?? null, $details['by'] ?? null, $details['session'] ?? null] as $value) {
                if (is_string($value) && ($exact ? $value : strtolower($value)) === $id) {
                    Cache::forget($key);
                    self::index($key, false);
                    $dropped++;
                    break;
                }
            }
        }

        return $dropped;
    }

    private const DENIED_INDEX = 'eduksx.access.denied.open';

    private const DENIED = 'access.decision.denied';

    /** Sekunden, die ein Zähler höchstens im Cache liegt: länger als jedes Fenster und als der Abstand des Befehls. */
    private const DENIED_TTL = 172800;

    /** Höchstzahl verschiedener Datensätze, die ein Zähler unterscheidet; ab dann nennt der Eintrag diese Zahl. */
    private const DENIED_RECORDS = 1000;

    /** Höchstzahl offener Zähler; darüber steht jede Ablehnung einzeln im Protokoll, bis der Befehl aufgeräumt hat. */
    private const DENIED_MAX = 5000;

    /**
     * Schlüssel des Zählers: Organisation, Akteur, Recht, Grund, Kontext, Ressource, Einschränkung (Core #373) und Feld (#556). Nur ein
     * Hash, keine Kennung im Klartext.
     * Null: keine Zusammenfassung (Fenster 0).
     *
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details
     */
    private static function deniedKey(?string $organization, array $actor, array $details, string $action = self::DENIED): ?string
    {
        if (self::deniedWindow() === 0) {
            return null;
        }
        $same = array_intersect_key($details, array_flip(['ability', 'reason', 'context', 'by', 'session', 'resource', 'restriction', 'field']));
        ksort($same);

        return 'eduksx.access.denied.'.hash('sha256', (string) json_encode($action === self::DENIED ? [$organization, $actor, $same] : [$organization, $actor, $same, $action],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Gleiche Ablehnung im laufenden Zeitfenster? Dann wird sie nur gezählt. Die erste Ablehnung eines Fensters steht
     * sofort im Protokoll (mit ihren Angaben; die Zusammenfassung trägt dieselben); die Anzahl der Wiederholungen
     * folgt beim Abschluss des Fensters. Der Zähler liegt im Cache: Geht er verloren, fehlt die Anzahl, nie die erste
     * Ablehnung.
     *
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details
     */
    private static function repeated(string $key, ?string $organization, array $actor, array $details, string $action = self::DENIED): bool
    {
        $window = self::deniedWindow() * 60;
        $repeated = false;
        $opened = false;
        self::locked($key, function () use ($key, $window, $organization, $actor, $details, $action, &$repeated, &$opened): void {
            $state = Cache::get($key);
            $now = now()->getTimestamp();
            if (is_array($state) && is_int($state['from'] ?? null) && $now - $state['from'] < $window) {
                $state['count'] = (is_int($state['count'] ?? null) ? $state['count'] : 0) + 1;
                $state['records'] = self::refs($state, $details);
                Cache::put($key, $state, self::DENIED_TTL);
                $repeated = true;

                return;
            }
            self::close($key, is_array($state) ? $state : null);
            if ($state === null && count(self::openDenied()) >= self::DENIED_MAX) {
                return;   // zu viele offene Zähler: einzeln schreiben
            }
            Cache::put($key, ['from' => $now, 'count' => 0, 'organization' => $organization, 'actor' => $actor, 'details' => $details, 'action' => $action], self::DENIED_TTL);
            $opened = true;
        });
        if ($opened) {
            self::index($key, true);
        }

        return $repeated;
    }

    /**
     * Verschiedene Referenzen eines Zeitfensters mit jenen einer weiteren Ablehnung, höchstens {@see DENIED_RECORDS}.
     *
     * @param  array<array-key, mixed>  $state
     * @param  array<string, mixed>  $details
     * @return list<string>
     */
    private static function refs(array $state, array $details): array
    {
        $first = is_array($state['details'] ?? null) ? ($state['details']['records'] ?? null) : null;
        $all = array_filter([...(is_array($first) ? $first : []), ...(is_array($state['records'] ?? null) ? $state['records'] : []), ...(is_array($details['records'] ?? null) ? $details['records'] : [])], is_string(...));

        return array_slice(array_values(array_unique($all)), 0, self::DENIED_RECORDS);
    }

    /** @return list<string> */
    private static function openDenied(): array
    {
        $open = Cache::get(self::DENIED_INDEX, []);

        return array_map(strval(...), array_keys(is_array($open) ? $open : []));
    }

    private static function index(string $key, bool $open): void
    {
        self::locked(self::DENIED_INDEX, function () use ($key, $open): void {
            $list = Cache::get(self::DENIED_INDEX, []);
            $list = is_array($list) ? $list : [];
            if ($open) {
                $list[$key] = true;
            } else {
                unset($list[$key]);
            }
            Cache::put(self::DENIED_INDEX, $list, self::DENIED_TTL);
        });
    }

    /**
     * Fenster abschliessen: Wiederholungen als ein Eintrag festhalten, Zähler entfernen.
     *
     * @param  array<array-key, mixed>|null  $state
     */
    private static function close(string $key, ?array $state): int
    {
        Cache::forget($key);
        $count = is_int($state['count'] ?? null) ? $state['count'] : 0;
        $actor = $state['actor'] ?? null;
        if ($state === null || $count < 1 || ! is_array($actor) || ! is_string($actor[0] ?? null) || ! is_array($state['details'] ?? null)) {
            return 0;
        }
        $organization = is_string($state['organization'] ?? null) ? $state['organization'] : null;
        $from = is_int($state['from'] ?? null) ? gmdate('Y-m-d\TH:i:s\Z', $state['from']) : null;
        $details = [];
        foreach ($state['details'] as $name => $value) {
            $details[(string) $name] = $value;
        }
        // erhöhter Schutz: wie viele verschiedene Datensätze betroffen waren und höchstens 100 Referenzen (#298)
        $records = self::refs($state, []);
        if ($records !== []) {
            $details = [...$details, 'records' => array_slice($records, 0, AccessCheck::MAX_RECORDS), 'records_distinct' => count($records)];
        }
        SecurityLog::step(is_string($state['action'] ?? null) ? $state['action'] : self::DENIED, null, 'denied', $organization, [...$details, 'repeated' => $count, 'window_from' => $from], null,
            new Actor($actor[0], is_string($actor[1] ?? null) ? $actor[1] : null));

        return 1;
    }

    /** Unter einer Sperre ausführen, wenn der Cache Sperren kennt; sonst ohne (die Zählung ist dann ungefähr). */
    private static function locked(string $name, Closure $step): void
    {
        if (! Cache::getStore() instanceof LockProvider) {
            $step();

            return;
        }
        try {
            Cache::lock($name.'.lock', 5)->block(2, $step);
        } catch (LockTimeoutException) {
            $step();
        }
    }

    public static function connected(): bool
    {
        return self::$writer !== null;
    }

    /**
     * Gehört dieser Entscheid ins Protokoll (E33)? Bei unlesbarem Manifest oder unbekanntem Recht: ja.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function required(array $manifest, string $ability, string $actor, bool $allowed): bool
    {
        if (! $allowed || $actor !== RoleClaim::PERSON || str_starts_with($ability, 'access.')) {
            return true;
        }
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
        if (! is_array($definition) || AccessManifest::context($manifest, $ability) !== 'organization') {
            return true;
        }

        return ($definition['protection'] ?? null) !== 'normal' || ($definition['sensitive'] ?? null) !== false || ($definition['audit'] ?? null) !== false;
    }

    /**
     * Entscheid mit den technischen Referenzen des Akteurs an das Protokoll geben (ohne Namen, Rollen und
     * Geltungsbereiche): Art und Referenz des Akteurs (`sub`, bei Gästen die Gastsitzung), Organisation,
     * Konfigurationsversion und Kontext. Zeitpunkt, Modul und Korrelations-ID ergänzt das Protokoll (Etappe 2c).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function record(AccessDecision $decision, RoleClaim|PlatformClaim|null $claim, string $context, array $extra = []): bool
    {
        return self::write([
            ...$decision->forLog(),
            'actor' => $claim?->actor,
            'subject' => $claim === null ? null : ($claim->actor === RoleClaim::GUEST ? $claim->sessionId : $claim->subject),
            'organization_id' => $claim instanceof RoleClaim ? $claim->organizationId : null,
            'configuration_version' => $claim?->version,
            'context' => $context,
            ...($claim !== null && AccessState::connected() ? ['source' => $claim->source] : []),   // Quelle der Rollen (MX16)
            ...$extra,
        ]);
    }

    /**
     * Eintrag an das angeschlossene Protokoll geben; false, wenn keines angeschlossen ist oder es nicht schreiben
     * konnte.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function write(array $entry): bool
    {
        if (self::$writer === null) {
            if (! self::$warned) {
                self::$warned = true;   // einmal je Prozess, nicht je Zugriff
                Log::warning('eduksx.access_audit.not_connected');
            }

            return false;
        }
        try {
            (self::$writer)($entry);
        } catch (Throwable $e) {
            Log::error('eduksx.access_audit.failed', ['exception' => $e::class]);

            return false;
        }
        AccessAlerts::decided($entry);   // auffällige Zugriffe melden (#298, #385); hält nie auf

        return true;
    }
}
