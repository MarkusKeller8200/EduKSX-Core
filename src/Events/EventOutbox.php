<?php

namespace EduKSX\Core\Events;

use Closure;
use EduKSX\Core\Fetch\FetchRefused;
use EduKSX\Core\Fetch\SafeFetch;
use EduKSX\Core\Module;
use EduKSX\Core\OrganizationContext;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Ausgehende S4-Ereignisse (#591, Plattform S4, SP7; Herkunft: Registry `App\Outbox`): in derselben Transaktion abgelegt wie die Änderung,
 * danach als CloudEvent mit Signatur zugestellt. Welche Arten es gibt und wer sie erhält, bleibt im Modul.
 *
 *     DB::transaction(function () use ($learner): void {
 *         $learner->save();
 *         EventOutbox::record('registry.learner.updated', $learner->id, ['learner_id' => $learner->id, 'organization_id' => $learner->organization_id]);
 *     });
 *
 * - **Nur Kennungen:** Schlüssel in `data` enden auf `_id`, die Werte sind UUIDs; erlaubt ist auch `subject`, das Pseudonym aus dem ID-Token.
 *   Wer mehr braucht, holt es mit seinem Recht über die Schnittstelle. Für `ident.*` gilt das Schema der Plattform.
 * - **Reihenfolge** je Empfänger und Datensatz: Wartet ein Ereignis auf den nächsten Versuch, warten die späteren mit. Gibt der Core eines
 *   nach {@see MAX_ATTEMPTS} Versuchen (rund ein Tag) auf, gehen die späteren weiter.
 * - **Mindestens einmal:** Ein Empfänger kann dasselbe Ereignis zweimal erhalten und erkennt es an der ID.
 * - **Protokoll:** nur Kennungen, Anzahlen und feste Fehlercodes, nie Inhalt, Adresse oder Antwort.
 *
 * Einschalten mit `eduksx.outbox.enabled`; der Befehl `eduksx:ereignisse-senden` läuft dann jede Minute.
 *
 * @experimental
 */
final class EventOutbox
{
    public const TABLE = 'event_outbox';

    public const MAX_ATTEMPTS = 12;

    /** Feste Fehlercodes: falsche Einrichtung, Zeit abgelaufen, nicht erreichbar, Weiterleitung, Antwort 4xx oder 5xx. */
    public const ERRORS = ['config', 'timeout', 'connection', 'redirect', 'http_4xx', 'http_5xx'];

    /** Minuten: längster Abstand zwischen zwei Versuchen und Frist, in der ein abgebrochener Lauf ein Ereignis freigibt. */
    private const MAX_BACKOFF = 360;

    private const LEASE = 5;

    /** Pseudonym aus dem ID-Token oder andere technische Kennung: mit Ziffer, ohne Punkt und Leerzeichen, keine AHV-Nummer. */
    private const SUBJECT = '/^(?!756\d{10}$)(?=.*\d)[A-Za-z0-9_-]{8,128}$/D';

    /** @var (Closure(): list<EventRecipient>)|null */
    private static ?Closure $recipients = null;

    /**
     * Empfänger aus dem Modul, z. B. aus einer Tabelle, statt aus `eduksx.outbox.recipients`.
     *
     * @param  (Closure(): list<EventRecipient>)|null  $recipients
     */
    public static function recipientsUsing(?Closure $recipients): void
    {
        self::$recipients = $recipients;
    }

    public static function enabled(): bool
    {
        return config('eduksx.outbox.enabled') === true;
    }

    /**
     * Ereignis für jeden Empfänger ablegen, der diese Art erhält.
     *
     * @param  string  $subject  Kennung des Datensatzes; nach ihr richtet sich die Reihenfolge. Eine UUID oder eine andere technische Kennung
     * @param  array<string, string>  $data
     * @return string|null ID des Ereignisses; null: niemand erhält diese Art, oder der Postausgang ist aus
     *
     * @throws LogicException ausserhalb einer Transaktion
     * @throws InvalidArgumentException Art oder Inhalt nicht erlaubt; dann scheitert auch die Änderung
     */
    public static function record(string $type, string $subject, array $data): ?string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Ereignisse nur in der Transaktion der Änderung ablegen: DB::transaction().');
        }
        if (! str_starts_with($type, Module::key().'.')) {
            throw new InvalidArgumentException('Ereignis: Die Art beginnt mit dem Schlüssel des Moduls.');
        }
        self::assertData($type, $subject, $data);
        if (! self::enabled()) {
            return null;   // sonst lägen die Angaben ohne Zustellung und ohne Frist da
        }
        $now = now();
        $id = (string) Str::uuid7();
        CloudEvent::encode(CloudEvent::make(self::source(), $type, $data, $subject, $id, $now));   // gegen das Schema geprüft, bevor es in der Tabelle steht
        $organization = $data['organization_id'] ?? OrganizationContext::current();
        $rows = [];
        foreach (self::recipients() as $recipient) {
            if ($recipient->accepts($type)) {
                $rows[] = [
                    'event_id' => $id, 'recipient' => $recipient->name, 'organization_id' => Str::isUuid($organization) ? $organization : null,
                    'type' => $type, 'subject' => $subject, 'data' => json_encode((object) $data, JSON_THROW_ON_ERROR),
                    'occurred_at' => $now, 'next_attempt_at' => $now,
                ];
            }
        }
        DB::table(self::TABLE)->insert($rows);

        return $rows === [] ? null : $id;
    }

    /**
     * Fällige Ereignisse zustellen. Mehrere Läufe gleichzeitig stören sich nicht.
     *
     * @return array{delivered: int, retried: int, failed: int}
     */
    public static function deliver(): array
    {
        $result = ['delivered' => 0, 'retried' => 0, 'failed' => 0];
        $recipients = [];
        foreach (self::recipients() as $recipient) {
            $recipients[$recipient->name] = $recipient;
        }
        $until = now()->addSeconds(50);   // der nächste Lauf kommt in einer Minute
        $names = self::open()->where('next_attempt_at', '<=', now())->distinct()->orderBy('recipient')->pluck('recipient');
        foreach ($names as $name) {
            $blocked = [];
            foreach (self::due((string) $name) as $row) {
                $row = (array) $row;
                if (now() >= $until) {
                    break 2;
                }
                if (isset($blocked[$row['subject']])) {
                    continue;
                }
                if (! self::claim((int) $row['id'])) {
                    $blocked[$row['subject']] = true;   // ein anderer Lauf ist daran

                    continue;
                }
                $error = self::send($row, $recipients[$name] ?? null);
                if ($error === null) {
                    DB::table(self::TABLE)->where('id', $row['id'])->update(['delivered_at' => now(), 'attempts' => min(self::MAX_ATTEMPTS, (int) $row['attempts'] + 1), 'last_error' => null]);
                    $result['delivered']++;

                    continue;
                }
                $blocked[$row['subject']] = true;
                $result[self::postpone($row, $error) ? 'retried' : 'failed']++;
                if ($error === 'timeout' || $error === 'connection') {
                    break;   // nicht erreichbar: Die übrigen warten auf den nächsten Lauf, ohne einen Versuch zu verbrauchen
                }
            }
        }
        if (array_sum($result) > 0) {
            Log::info('eduksx.events.outbox', $result);
        }

        return $result;
    }

    /**
     * Zahl der wartenden und der aufgegebenen Ereignisse und das Alter des ältesten wartenden in Minuten.
     *
     * @return array{waiting: int, failed: int, oldest_minutes: int}
     */
    public static function status(): array
    {
        $oldest = self::open()->min('occurred_at');

        return [
            'waiting' => self::open()->count(),
            'failed' => DB::table(self::TABLE)->whereNotNull('failed_at')->count(),
            'oldest_minutes' => is_string($oldest) ? (int) max(0, Carbon::parse($oldest)->diffInMinutes(now())) : 0,
        ];
    }

    /**
     * Aufgegebene Ereignisse noch einmal zustellen, z. B. nach einer Korrektur der Einrichtung. Hat der Empfänger zum selben Datensatz
     * schon ein späteres erhalten, bleibt das ältere aufgegeben: Es brächte einen überholten Stand.
     */
    public static function reopen(): int
    {
        $overtaken = DB::table(self::TABLE.' as old')->join(self::TABLE.' as later', fn (JoinClause $join) => $join->on('later.recipient', 'old.recipient')->on('later.subject', 'old.subject')->on('later.id', '>', 'old.id'))
            ->whereNotNull('old.failed_at')->whereNotNull('later.delivered_at')->distinct()->pluck('old.id')->all();

        return DB::table(self::TABLE)->whereNotNull('failed_at')->whereIntegerNotInRaw('id', $overtaken)->update(['failed_at' => null, 'attempts' => 0, 'next_attempt_at' => now()]);
    }

    /** Zugestellte Ereignisse nach `eduksx.outbox.retention_days` löschen, aufgegebene und liegen gebliebene (Postausgang aus) nach 90 Tagen. */
    public static function prune(): int
    {
        $days = max(1, (int) config('eduksx.outbox.retention_days', 30));

        return DB::table(self::TABLE)->where('delivered_at', '<', now()->subDays($days))->delete()
            + DB::table(self::TABLE)->where('failed_at', '<', now()->subDays(max(90, $days)))->delete()
            + self::open()->where('occurred_at', '<', now()->subDays(max(90, $days)))->delete();
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** @return list<EventRecipient> */
    public static function recipients(): array
    {
        if (self::$recipients !== null) {
            return (self::$recipients)();
        }
        $recipients = [];
        foreach ((array) config('eduksx.outbox.recipients', []) as $name => $entry) {
            if (is_array($entry)) {
                $strings = fn (string $key): array => array_values(array_filter((array) ($entry[$key] ?? []), fn (mixed $value): bool => is_string($value) && $value !== ''));
                $recipients[] = new EventRecipient((string) $name, is_string($entry['url'] ?? null) ? $entry['url'] : '', $strings('keys'), $strings('types'));
            }
        }

        return $recipients;
    }

    /** @param  array<string, mixed>  $data */
    private static function assertData(string $type, string $subject, array $data): void
    {
        if (preg_match(self::SUBJECT, $subject) !== 1) {
            throw new InvalidArgumentException('Ereignis: Der Datensatz braucht eine technische Kennung, z. B. eine UUID.');
        }
        if (str_starts_with($type, 'ident.')) {
            return;   // das Schema der Plattform legt den Inhalt fest
        }
        foreach ($data as $key => $value) {
            $allowed = is_string($value) && ($key === 'subject' ? preg_match(self::SUBJECT, $value) === 1 : preg_match('/^[a-z][a-z0-9_]*_id$/D', (string) $key) === 1 && Str::isUuid($value));
            if (! $allowed) {
                throw new InvalidArgumentException('Ereignis: «data» trägt nur Kennungen (Schlüssel auf «_id» mit einer UUID oder «subject»).');   // nie den Wert nennen
            }
        }
    }

    private static function source(): string
    {
        $source = config('eduksx.outbox.source');

        return rtrim(is_string($source) && $source !== '' ? $source : (string) config('app.url'), '/');
    }

    private static function open(): Builder
    {
        return DB::table(self::TABLE)->whereNull('delivered_at')->whereNull('failed_at');
    }

    /** @return list<object> fällige Ereignisse, deren Vorgänger nicht auf einen Versuch wartet */
    private static function due(string $recipient): array
    {
        $now = now();

        return array_values(self::open()->where('recipient', $recipient)->where('next_attempt_at', '<=', $now)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from(self::TABLE.' as earlier')
                ->whereColumn('earlier.recipient', self::TABLE.'.recipient')->whereColumn('earlier.subject', self::TABLE.'.subject')
                ->whereColumn('earlier.id', '<', self::TABLE.'.id')
                ->whereNull('earlier.delivered_at')->whereNull('earlier.failed_at')->where('earlier.next_attempt_at', '>', $now))
            ->orderBy('id')->limit(max(1, (int) config('eduksx.outbox.batch', 200)))->get()->all());
    }

    private static function claim(int $id): bool
    {
        return self::open()->where('id', $id)->where('next_attempt_at', '<=', now())->update(['next_attempt_at' => now()->addMinutes(self::LEASE)]) === 1;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return bool später noch einmal; false: aufgegeben
     */
    private static function postpone(array $row, string $error): bool
    {
        $attempts = (int) $row['attempts'] + 1;
        if ($attempts < self::MAX_ATTEMPTS) {
            DB::table(self::TABLE)->where('id', $row['id'])->update([
                'attempts' => $attempts, 'last_error' => $error, 'next_attempt_at' => now()->addMinutes(min(self::MAX_BACKOFF, 2 ** ($attempts - 1))),
            ]);

            return true;
        }
        DB::table(self::TABLE)->where('id', $row['id'])->update(['attempts' => self::MAX_ATTEMPTS, 'last_error' => $error, 'failed_at' => now()]);
        if (SecurityLog::installed()) {
            SecurityLog::step('events.delivery_failed', null, 'failed', is_string($row['organization_id']) ? $row['organization_id'] : null,
                ['event_id' => $row['event_id'], 'type' => $row['type'], 'recipient' => $row['recipient'], 'error' => $error, 'attempts' => self::MAX_ATTEMPTS]);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return string|null einer aus {@see ERRORS}; null bei Erfolg
     */
    private static function send(array $row, ?EventRecipient $recipient): ?string
    {
        try {
            if ($recipient === null || ! $recipient->reachable(Module::isProduction()) || $recipient->keys === []) {
                return 'config';
            }
            $data = json_decode((string) $row['data'], true, 8, JSON_THROW_ON_ERROR);
            $body = CloudEvent::encode(CloudEvent::make(self::source(), (string) $row['type'], (array) $data, (string) $row['subject'], (string) $row['event_id'], Carbon::parse((string) $row['occurred_at'])));
            $signature = Signer::header($body, $recipient->keys);
            $options = $recipient->entered ? SafeFetch::options($recipient->url) : [];
        } catch (FetchRefused $e) {
            return $e->reason === FetchRefused::UNKNOWN ? 'connection' : 'config';
        } catch (Throwable) {
            return 'config';
        }
        try {
            $response = Http::timeout(max(1, min(30, (int) config('eduksx.outbox.timeout', 10))))->connectTimeout(5)->withoutRedirecting()->acceptJson()->withOptions($options)
                ->withHeaders([Signer::HEADER => $signature])->withBody($body, 'application/cloudevents+json')->post($recipient->url);
        } catch (Throwable $e) {
            return $e instanceof ConnectionException && str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection';
        }

        return match (true) {
            $response->successful() => null,
            $response->redirect() => 'redirect',
            $response->serverError() => 'http_5xx',
            default => 'http_4xx',
        };
    }
}
