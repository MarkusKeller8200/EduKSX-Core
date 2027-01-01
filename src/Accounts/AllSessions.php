<?php

namespace EduKSX\Core\Accounts;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SessionStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Notfall: alle Sitzungen und alle offenen Wege hinein beenden, damit sich alle neu anmelden (#596), ausgeführt mit
 * `eduksx:sitzungen-beenden`. Ausgabe und Protokoll nennen nur Anzahlen.
 *
 * Der Core beendet: Sitzungen, «Angemeldet bleiben», Sitzungen und offene Codes des Zugangs ohne Konto, offene Links und Codes zum
 * Einladen, Zurücksetzen und Einrichten eines Passkeys. Weitere Zugänge meldet das Modul in `boot()` an:
 *
 *     AllSessions::alsoEnd('calendar_subscriptions', 'Kalenderabos', fn () => CalendarSubscription::query()->count(), fn () => CalendarSubscription::query()->delete());
 *
 * Nicht beendet werden Tokens von Servicekonten: Sie gehören andern Systemen und haben eine eigene Sperre.
 *
 * @experimental
 */
final class AllSessions
{
    /** @var array<string, array{string, Closure(): int, Closure(): int}> */
    private static array $more = [];

    /**
     * @param  string  $name  fester Name fürs Protokoll, z. B. `calendar_subscriptions`
     * @param  string  $label  Bezeichnung in der Ausgabe
     * @param  Closure(): int  $count  zählt nur
     * @param  Closure(): int  $end  beendet und gibt die Anzahl zurück
     */
    public static function alsoEnd(string $name, string $label, Closure $count, Closure $end): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $name) !== 1 || in_array($name, ['failed', 'sessions'], true)) {
            throw new InvalidArgumentException('Sitzungen beenden: ungültiger Name eines Zugangs (Kleinbuchstaben, Ziffern und _).');
        }
        self::$more[$name] = [$label, $count, $end];
    }

    /** @internal Tests */
    public static function reset(): void
    {
        self::$more = [];
    }

    /** @return list<array{name: string, label: string, count: int|null}> null: lässt sich nicht zählen */
    public static function preview(): array
    {
        $rows = [['name' => 'sessions', 'label' => 'Sitzungen', 'count' => SessionStore::count()]];
        foreach (self::ways() as $name => [$label, $count]) {
            try {
                $rows[] = ['name' => $name, 'label' => $label, 'count' => $count()];
            } catch (Throwable) {
                $rows[] = ['name' => $name, 'label' => $label, 'count' => null];
            }
        }

        return $rows;
    }

    /**
     * Zuerst die Sitzungen, dann die Wege hinein, dann nochmals die Sitzungen: Wer inzwischen mit einem offenen Link hereinkam, hat eine neue.
     *
     * @return list<array{name: string, label: string, count: int|null}> null: gescheitert, bitte wiederholen
     */
    public static function end(): array
    {
        $first = rescue(fn (): ?int => SessionStore::end(), report: false);
        $rows = [];
        foreach (self::ways() as $name => [$label, , $end]) {
            try {
                // eigener Sicherungspunkt: PostgreSQL bräche sonst in einer äusseren Transaktion auch die übrigen Schritte ab
                $rows[] = ['name' => $name, 'label' => $label, 'count' => DB::transaction(fn (): int => $end())];
            } catch (Throwable) {
                $rows[] = ['name' => $name, 'label' => $label, 'count' => null];
            }
        }
        $second = rescue(fn (): ?int => SessionStore::end(), report: false);
        $rows = [['name' => 'sessions', 'label' => 'Sitzungen', 'count' => $first === null || $second === null ? null : $first + $second], ...$rows];
        $failed = array_column(array_filter($rows, fn (array $row): bool => $row['count'] === null), 'name');
        rescue(fn () => SecurityLog::installed() ? SecurityLog::step('system.sessions_ended', null, $failed === [] ? 'ok' : 'failed', null,
            array_filter(array_column($rows, 'count', 'name')) + ($failed === [] ? [] : ['failed' => $failed]), null, Actor::system()) : null);

        return $rows;
    }

    /** @return array<string, array{string, Closure(): int, Closure(): int}> */
    private static function ways(): array
    {
        $ways = [];
        foreach (self::rememberingModels() as $i => $model) {
            $query = fn (): Builder => $model->newQueryWithoutScopes()->whereNotNull(self::tokenColumn($model));   // alle Organisationen, auch gelöschte Konten
            $ways['remember_tokens'.($i === 0 ? '' : '_'.($i + 1))] = ['Angemeldet bleiben', fn (): int => $query()->count(), fn (): int => $query()->toBase()->update([self::tokenColumn($model) => null])];
        }
        $now = now();
        $tables = [
            'guest_sessions' => ['Sitzungen ohne Konto', 'guest_access_sessions', fn ($q) => $q->whereNull('ended_at')->where('expires_at', '>', $now), ['ended_at' => $now]],
            'guest_codes' => ['offene Codes ohne Konto', 'guest_access_codes', fn ($q) => $q->whereNull('consumed_at')->where('expires_at', '>', $now), ['consumed_at' => $now]],
            // verfallen statt gelöscht: Der tägliche Lauf schliesst sie ab und hält es fest
            'account_links' => ['offene Einladungen und Registrierungen', 'account_requests', fn ($q) => $q->whereIn('status', AccountRequest::OPEN)->whereNotNull('token_hash')->where('expires_at', '>', $now), ['expires_at' => $now]],
            'factor_resets' => ['offene Links zum Zurücksetzen', 'account_factor_resets', fn ($q) => $q->whereIn('status', FactorReset::OPEN)->whereNotNull('token_hash')->where('expires_at', '>', $now), ['expires_at' => $now]],
            'passkey_links' => ['offene Links für einen Passkey', 'account_passkey_links', fn ($q) => $q, null],
            'student_passkey_requests' => ['offene Anfragen von Lernenden', 'account_student_passkey_requests', fn ($q) => $q, null],
        ];
        foreach (self::resetTables() as $i => $table) {
            $tables['password_resets'.($i === 0 ? '' : '_'.($i + 1))] = ['offene Links für ein neues Passwort', $table, fn ($q) => $q, null];
        }
        foreach ($tables as $name => [$label, $table, $open, $values]) {
            if (Schema::hasTable($table)) {
                $query = fn () => $open(DB::table($table));
                $ways[$name] = [$label, fn (): int => $query()->count(), fn (): int => $values === null ? $query()->delete() : $query()->update($values)];
            }
        }

        return [...$ways, ...self::$more];
    }

    /** @return list<Model> Kontomodelle mit «Angemeldet bleiben» */
    private static function rememberingModels(): array
    {
        $models = [];
        foreach ((array) config('auth.providers', []) as $provider) {
            $class = is_array($provider) ? $provider['model'] ?? null : null;
            if (is_string($class) && is_subclass_of($class, Model::class) && is_subclass_of($class, Authenticatable::class)) {
                $model = new $class;
                if (self::tokenColumn($model) !== '' && $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), self::tokenColumn($model))) {
                    $models[$class] = $model;
                }
            }
        }

        return array_values($models);
    }

    private static function tokenColumn(Model $model): string
    {
        return $model instanceof Authenticatable ? (string) $model->getRememberTokenName() : '';
    }

    /** @return list<string> */
    private static function resetTables(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (mixed $broker): string => is_array($broker) && is_string($broker['table'] ?? null) ? $broker['table'] : '', (array) config('auth.passwords', [])))));
    }
}
