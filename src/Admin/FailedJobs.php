<?php

namespace EduKSX\Core\Admin;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Disclosure\DisclosureNoticeMail;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fehlgeschlagene Aufträge für die Seite «Warteschlange» (KONZEPT-ADMINSEITEN S5, E3-6, E3-7; #680). Das Modul sagt in `boot()`, was sich
 * wiederholen lässt und was nie verworfen werden darf:
 *
 *     FailedJobs::repeatable(SendInvitation::class, fn (SendInvitation $job): bool => Invitation::open()->whereKey($job->invitation)->exists());
 *     FailedJobs::protect([DeleteAccount::class, LockAccount::class]);   // leere Liste: Das Modul hat keine solchen Aufträge
 *
 * - Sichtbar sind nur Zeitpunkt, Art (Klassenname) und Klasse des Fehlers, nie Inhalt oder Meldung.
 * - **Wiederholen** nur für gemeldete Arten. Die Prüfung des Moduls erhält den Auftrag und sagt, ob Konto und Datensatz noch bestehen und
 *   nicht gesperrt sind. Der Auftrag läuft unverändert.
 * - **Verwerfen** nie für Lösch- und Sperraufträge. Solange das Modul {@see protect()} nicht aufgerufen hat, lässt sich gar nichts verwerfen;
 *   als zweites Netz auch nicht, was nach seinem Namen löscht oder sperrt.
 * - Beides steht mit Art und Konto im Sicherheitsprotokoll; ohne Protokoll geht es nicht.
 *
 * @experimental
 */
final class FailedJobs
{
    public const LIMIT = 100;

    /** Was nach dem Namen löscht oder sperrt, auch wenn das Modul es nicht gemeldet hat. */
    private const PROTECTED_NAMES = '/delet|erase|erasure|purge|prune|forget|anonymi|revoke|lock|suspend|disable|restrict|loesch|lösch|sperr/i';

    /** @var array<string, Closure> Art → darf dieser Auftrag nochmals laufen? */
    private static array $repeatable = [];

    /** @var list<string>|null null: Das Modul hat sich nicht geäussert */
    private static ?array $protected = null;

    /**
     * @param  class-string  $job  Klasse des Auftrags; bei Mails und Benachrichtigungen deren Klasse
     * @param  Closure(object): bool  $valid  bestehen Konto und Datensatz noch, und sind sie nicht gesperrt?
     */
    public static function repeatable(string $job, Closure $valid): void
    {
        self::$repeatable[$job] = $valid;
    }

    /** @param  list<class-string>  $jobs  Lösch- und Sperraufträge des Moduls */
    public static function protect(array $jobs): void
    {
        self::$protected = array_values(array_unique([...(self::$protected ?? []), ...$jobs]));
    }

    public static function reset(): void
    {
        self::$repeatable = [];
        self::$protected = null;
    }

    /**
     * @return list<array{id: string, kind: string, failed_at: string, error: string|null, can_retry: bool, can_discard: bool}> neueste zuerst
     */
    public static function all(): array
    {
        $out = [];
        foreach (array_slice(self::provider()->all(), 0, self::LIMIT) as $job) {
            $kind = self::kind($job);
            $out[] = [
                'id' => (string) ($job->id ?? ''),
                'kind' => $kind === '' ? '–' : class_basename($kind),
                'failed_at' => (string) ($job->failed_at ?? ''),
                'error' => self::error($job),
                'can_retry' => self::check($kind) !== null,
                'can_discard' => self::discardable($kind),
            ];
        }

        return $out;
    }

    /** @throws ValidationException */
    public static function retry(string $id, string $accountId): void
    {
        self::once($id, function (object $job, string $kind) use ($id, $accountId): void {
            $check = self::check($kind);
            if ($check === null || ! self::valid($job, $check)) {
                self::log('queue.job_retried', $kind, $accountId, 'denied');
                self::deny('job_not_repeatable');
            }
            self::log('queue.job_retried', $kind, $accountId, 'ok');
            Artisan::call('queue:retry', ['id' => [$id]]);
        });
    }

    /** @throws ValidationException */
    public static function discard(string $id, string $accountId): void
    {
        self::once($id, function (object $job, string $kind) use ($id, $accountId): void {
            if (! self::discardable($kind)) {
                self::log('queue.job_discarded', $kind, $accountId, 'denied');
                self::deny('job_protected');
            }
            self::log('queue.job_discarded', $kind, $accountId, 'ok');
            self::provider()->forget($id);
        });
    }

    /** Die Meldung einer Auskunft (E4-3) lässt sich immer wiederholen und nie verwerfen: Sonst ginge die Kontrolle verloren. */
    private static function check(string $kind): ?Closure
    {
        return $kind === DisclosureNoticeMail::class ? fn (): bool => true : (self::$repeatable[$kind] ?? null);
    }

    private static function discardable(string $kind): bool
    {
        return $kind !== DisclosureNoticeMail::class && self::$protected !== null && $kind !== '' && ! in_array($kind, self::$protected, true) && preg_match(self::PROTECTED_NAMES, class_basename($kind)) !== 1;
    }

    /**
     * Ein Auftrag aufs Mal, damit er nicht doppelt läuft.
     *
     * @param  Closure(object, string): void  $step
     */
    private static function once(string $id, Closure $step): void
    {
        abort_unless(SecurityLog::installed(), 503);
        $lock = Cache::lock('eduksx.failed-job.'.hash('sha256', $id), 30);
        if (! $lock->get()) {
            self::deny('job_gone');
        }
        try {
            $job = self::provider()->find($id);
            if (! is_object($job)) {
                self::deny('job_gone');
            }
            $step($job, self::kind($job));
        } finally {
            $lock->release();
        }
    }

    /** Auftrag lesen wie die Warteschlange und das Modul fragen; fehlt ein Datensatz oder geht etwas schief, heisst es nein. */
    private static function valid(object $job, Closure $valid): bool
    {
        try {
            $payload = json_decode((string) ($job->payload ?? ''), true);
            $command = is_array($payload) ? $payload['data']['command'] ?? null : null;
            if (! is_string($command)) {
                return false;
            }
            $object = unserialize(str_starts_with($command, 'O:') ? $command : (string) Crypt::decrypt($command));
            $object = is_object($object) ? $object->mailable ?? $object->notification ?? $object : null;

            return is_object($object) && $valid($object) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function kind(object $job): string
    {
        $payload = json_decode((string) ($job->payload ?? ''), true);
        $name = is_array($payload) ? $payload['displayName'] ?? '' : '';

        return is_string($name) && preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,250}$/D', $name) === 1 ? $name : '';
    }

    /** Nur die Klasse des Fehlers (ADS6, MV3): Sie steht vor dem ersten Doppelpunkt. */
    private static function error(object $job): ?string
    {
        return preg_match('/^([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?::| in |\s*$)/', strtok((string) ($job->exception ?? ''), "\n") ?: '', $m) === 1 ? class_basename($m[1]) : null;
    }

    private static function log(string $action, string $kind, string $accountId, string $result): void
    {
        SecurityLog::step($action, null, $result, null, ['kind' => $kind === '' ? 'unknown' : class_basename($kind), ...(Str::isUuid($accountId) ? [] : ['by' => $accountId])], null,
            new Actor('user', Str::isUuid($accountId) ? $accountId : null));
    }

    private static function provider(): FailedJobProviderInterface
    {
        return app('queue.failer');
    }

    private static function deny(string $message): never
    {
        throw ValidationException::withMessages(['id' => (string) __('eduksx::admin.'.$message)]);
    }
}
