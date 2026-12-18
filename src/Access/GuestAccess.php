<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Zugang ohne Konto per Link und Einmalcode (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», R13, E38, E44, E54;
 * #149). Für abgebende Lehrpersonen, Eltern, Lernende und die bestätigende Stelle beim ersten Organisations-Admin.
 *
 *     ['id' => $id, 'token' => $token] = GuestAccess::issue($org, 'transition.teacher', 'transition.teacher',
 *         ['transition' => $t, 'sending_organization' => $s, 'transition_class' => $c], $until, 'Übertritt 2027',
 *         GuestAccess::MAIL);                                   // Link verschicken (Kanal 1)
 *     $code = GuestAccess::code($id, GuestAccess::SMS);          // Code verschicken (Kanal 2, nie derselbe)
 *     $session = GuestAccess::redeem($token, $code);            // null bei jedem Fehler, ohne Unterschied
 *     $session = GuestAccess::session($sid);                    // bei jeder Anfrage: null = Sitzung gilt nicht mehr
 *
 * Regeln:
 *
 * - Der Baustein verschickt nichts und kennt keine Adresse: Das Modul stellt Link und Code zu. Den Klartext gibt es
 *   genau einmal als Rückgabewert; gespeichert sind nur Hashes (Link: SHA-256 über 256 Bit Zufall, Code: HMAC mit
 *   `eduksx.guest_access.hash_key`).
 * - Link und Code gehen über verschiedene Kanäle (E44): `code()` weist den Kanal des Links ab.
 * - Ein Code gilt einmal und kurz; er wird atomar verbraucht. Jede neue Sitzung braucht einen neuen Code.
 * - Fehlversuche zählen atomar; nach `lock_after` ist der Zugang gesperrt, bis ihn die Verwaltung entsperrt.
 * - Ein Zugang gilt höchstens 90 Tage (die Organisation kann kürzen, nie verlängern) und trägt mit einer
 *   Funktionsrolle immer Geltungsbereiche und Grundlage (E38, E49).
 * - Sperre, Widerruf und Ablauf wirken auf laufende Sitzungen: `session()` prüft bei jeder Anfrage.
 * - Rechte entstehen hier keine: Der Zugang liefert Funktionsrolle, Geltungsbereiche und Sitzungs-ID; die Kette bis
 *   zum Recht und die Prüfung laufen wie bei jeder Zuweisung (`AccessCheck`, Akteur `guest`).
 *
 * Einschalten mit `eduksx.guest_access.enabled`; Tabellen:
 * `php artisan vendor:publish --tag=eduksx-guest-access-migrations`.
 *
 * @experimental
 */
final class GuestAccess
{
    /** Obergrenze der Laufzeit in Tagen (E44); die Einstellung `max_days` kann nur kürzen. */
    public const MAX_DAYS = 90;

    public const MAIL = 'mail';

    public const SMS = 'sms';

    public const LETTER = 'letter';

    public const IN_PERSON = 'in_person';

    public const PHONE = 'phone';

    public const CHANNELS = [self::MAIL, self::SMS, self::LETTER, self::IN_PERSON, self::PHONE];

    public const TOKEN_PREFIX = 'eduksx_ga_';

    /** Zeichen des Codes: Crockford-Base32 ohne I, L, O und U. */
    public const CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const CODE_LENGTH = 8;

    private const PURPOSE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';

    private const ACCESSES = 'guest_accesses';

    private const CODES = 'guest_access_codes';

    private const SESSIONS = 'guest_access_sessions';

    public static function enabled(): bool
    {
        return (bool) config('eduksx.guest_access.enabled', false);
    }

    /**
     * Zugang ausstellen. Ohne Funktionsrolle ist es eine reine Bestätigung ohne Rechte (E54); dann gibt es weder
     * Geltungsbereiche noch eine Grundlage.
     *
     * @param  array<string, string>  $scopes  Typ → ID, mindestens einer, sobald eine Funktionsrolle genannt ist
     * @param  string|null  $basis  Grundlage als Verweis (Vertrag, Auftrag, Verfahren); nie ein Name oder eine Adresse
     * @param  string  $linkChannel  Kanal, über den das Modul den Link zustellt
     * @param  bool  $singleUse  true: Der Zugang lässt sich genau einmal einlösen (z. B. Bestätigung nach E54)
     * @return array{id: string, token: string} `token` ist der einzige Klartext des Links
     */
    public static function issue(string $organizationId, string $purpose, ?string $functionRole, array $scopes, DateTimeInterface $expiresAt, ?string $basis, string $linkChannel, bool $singleUse = false): array
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        if (preg_match(self::PURPOSE_PATTERN, $purpose) !== 1 || strlen($purpose) > 60) {
            throw new InvalidArgumentException('Der Zweck ist ein Schlüssel in Kleinbuchstaben, z. B. transition.teacher.');
        }
        self::assertChannel($linkChannel);
        $basis = $basis !== null ? trim($basis) : null;
        if ($functionRole === null) {
            if ($scopes !== [] || ($basis !== null && $basis !== '')) {
                throw new InvalidArgumentException('Ohne Funktionsrolle hat ein Zugang weder Geltungsbereiche noch Grundlage.');
            }
            $basis = null;
        } else {
            if (! RoleCatalog::isAssignable($functionRole) && ! (RoleCatalog::isCustomKey($functionRole) && RoleCatalog::keyProblems($functionRole) === [])) {
                throw new InvalidArgumentException('Die Funktionsrolle ist nicht zuweisbar.');
            }
            self::assertScopes($scopes);
            if ($basis === null || $basis === '' || mb_strlen($basis) > 200) {
                throw new InvalidArgumentException('Ein Zugang mit Funktionsrolle nennt die Grundlage (höchstens 200 Zeichen, E49).');
            }
        }
        $now = CarbonImmutable::now('UTC');
        $expires = CarbonImmutable::instance($expiresAt)->utc();
        if ($expires->lessThanOrEqualTo($now) || $expires->greaterThan($now->addDays(self::maxDays()))) {
            throw new InvalidArgumentException('Ein Zugang ohne Konto ist befristet: höchstens '.self::maxDays().' Tage (E44).');
        }

        $token = self::TOKEN_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = (string) Str::uuid7();
        ksort($scopes);
        DB::table(self::ACCESSES)->insert([
            'id' => $id,
            'organization_id' => $organizationId,
            'purpose' => $purpose,
            'function_role' => $functionRole,
            'scopes' => $functionRole === null ? null : json_encode($scopes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'basis' => $basis,
            'link_channel' => $linkChannel,
            'token_hash' => self::tokenHash($token),
            'single_use' => $singleUse,
            'expires_at' => self::stamp($expires),
            'failed_attempts' => 0,
            'session_version' => 1,
            'created_at' => self::stamp($now),
            'updated_at' => self::stamp($now),
        ]);
        self::log('guest_access.issued', $organizationId, $id, ['purpose' => $purpose]);

        return ['id' => $id, 'token' => $token];
    }

    /**
     * Neuen Einmalcode ausstellen; ältere offene Codes des Zugangs verfallen. Liefert null, wenn der Zugang nicht
     * (mehr) nutzbar ist, der letzte Code jünger als `code_interval` Sekunden ist oder in 24 Stunden schon
     * `codes_per_day` Codes ausgestellt wurden.
     *
     * @param  string  $channel  Kanal, über den das Modul den Code zustellt; nie der Kanal des Links (E44)
     * @return string|null der einzige Klartext des Codes
     */
    public static function code(string $accessId, string $channel): ?string
    {
        self::assertEnabled();
        self::assertChannel($channel);
        $now = CarbonImmutable::now('UTC');
        $access = Str::isUuid($accessId) ? DB::table(self::ACCESSES)->where('id', strtolower($accessId))->first() : null;
        if ($access === null || ! self::usable($access, $now)) {
            return null;
        }
        if ($channel === $access->link_channel) {
            throw new InvalidArgumentException('Link und Code gehen über verschiedene Kanäle (E44).');
        }
        $recent = DB::table(self::CODES)->where('guest_access_id', $access->id);
        if ((clone $recent)->where('created_at', '>', self::stamp($now->subSeconds(self::setting('code_interval', 60))))->exists()
            || (clone $recent)->where('created_at', '>', self::stamp($now->subDay()))->count() >= self::setting('codes_per_day', 10)) {
            return null;
        }

        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        DB::transaction(function () use ($access, $channel, $code, $now): void {
            DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $access->organization_id,
                'guest_access_id' => $access->id,
                'code_hash' => self::codeHash($access->id, $code),
                'channel' => $channel,
                'expires_at' => self::stamp($now->addSeconds(self::setting('code_ttl', 600))),
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);
        });
        self::log('guest_access.code_issued', $access->organization_id, $access->id, ['channel' => $channel]);

        return $code;
    }

    /**
     * Link und Code einlösen und eine Sitzung beginnen. Jeder Fehler liefert null, ohne Unterschied nach aussen:
     * unbekannter, abgelaufener, widerrufener oder gesperrter Link, falscher, verbrauchter oder abgelaufener Code.
     * Das Modul begrenzt zusätzlich die Anfragen je Adresse (Rate-Limit).
     */
    public static function redeem(string $token, string $code): ?GuestSession
    {
        if (! self::enabled()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $code = self::normalize($code);
        $access = str_starts_with($token, self::TOKEN_PREFIX) && strlen($token) <= 100
            ? DB::table(self::ACCESSES)->where('token_hash', self::tokenHash($token))->first()
            : null;
        if ($access === null || ! self::usable($access, $now)) {
            self::codeHash('00000000-0000-0000-0000-000000000000', $code);   // gleicher Aufwand wie ein echter Vergleich

            return null;
        }

        $current = DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
            ->where('expires_at', '>', self::stamp($now))->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($current === null) {
            self::codeHash($access->id, $code);   // gleicher Aufwand wie ein echter Vergleich
            self::failed($access, $now);

            return null;
        }
        // Versuch zuerst zählen, atomar: Parallele Anfragen können die Grenze nicht überschreiten
        $counted = DB::table(self::CODES)->where('id', $current->id)->whereNull('consumed_at')
            ->where('attempts', '<', self::setting('code_attempts', 5))->increment('attempts', 1, ['updated_at' => self::stamp($now)]);
        if ($counted !== 1 || ! hash_equals((string) $current->code_hash, self::codeHash($access->id, $code))) {
            self::failed($access, $now);

            return null;
        }

        // Code atomar verbrauchen: Von zwei gleichzeitigen Anfragen mit demselben Code gewinnt genau eine
        if (DB::table(self::CODES)->where('id', $current->id)->whereNull('consumed_at')->update(['consumed_at' => self::stamp($now), 'updated_at' => self::stamp($now)]) !== 1) {
            return null;
        }
        $used = ['failed_attempts' => 0, 'last_used_at' => self::stamp($now), 'updated_at' => self::stamp($now)];
        $open = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull('revoked_at')->whereNull('locked_at');
        if ((bool) $access->single_use) {
            $open->whereNull('used_at');
            $used['used_at'] = self::stamp($now);
        }
        if ($open->update($used) !== 1) {
            return null;
        }

        $expires = $now->addSeconds(self::setting('session_max', 14400));
        $until = CarbonImmutable::parse((string) $access->expires_at, 'UTC');
        $sid = (string) Str::uuid7();
        DB::table(self::SESSIONS)->insert([
            'id' => $sid,
            'organization_id' => $access->organization_id,
            'guest_access_id' => $access->id,
            'session_version' => (int) $access->session_version,
            'started_at' => self::stamp($now),
            'last_seen_at' => self::stamp($now),
            'expires_at' => self::stamp($expires->lessThan($until) ? $expires : $until),
            'created_at' => self::stamp($now),
            'updated_at' => self::stamp($now),
        ]);
        self::log('guest_access.redeemed', $access->organization_id, $access->id, ['session_id' => $sid]);

        return self::session($sid);
    }

    /**
     * Laufende Sitzung prüfen, bei jeder Anfrage (R13, E56): null, sobald die Sitzung beendet, abgelaufen oder zu
     * lange untätig ist oder der Zugang gesperrt, widerrufen oder abgelaufen ist.
     */
    public static function session(string $sessionId): ?GuestSession
    {
        if (! self::enabled() || ! Str::isUuid($sessionId)) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $session = DB::table(self::SESSIONS)->where('id', strtolower($sessionId))->whereNull('ended_at')->first();
        if ($session === null) {
            return null;
        }
        $access = DB::table(self::ACCESSES)->where('id', $session->guest_access_id)->first();
        $idle = $now->getTimestamp() - CarbonImmutable::parse((string) $session->last_seen_at, 'UTC')->getTimestamp();
        if ($access === null
            || $access->revoked_at !== null || $access->locked_at !== null
            || (int) $access->session_version !== (int) $session->session_version
            || (string) $access->expires_at <= self::stamp($now)
            || (string) $session->expires_at <= self::stamp($now)
            || $idle > self::setting('session_idle', 1800)) {
            return null;
        }
        if ($idle >= 60) {
            DB::table(self::SESSIONS)->where('id', $session->id)->update(['last_seen_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
        }
        /** @var array<string, string> $scopes */
        $scopes = $access->scopes !== null ? json_decode((string) $access->scopes, true, flags: JSON_THROW_ON_ERROR) : [];

        return new GuestSession(
            (string) $session->id,
            (string) $access->id,
            (string) $access->organization_id,
            (string) $access->purpose,
            $access->function_role !== null ? (string) $access->function_role : null,
            $scopes,
            CarbonImmutable::parse((string) $session->started_at, 'UTC'),
            CarbonImmutable::parse((string) $session->expires_at, 'UTC'),
        );
    }

    /** Sitzung beenden (Abmelden). */
    public static function end(string $sessionId): void
    {
        if (self::enabled() && Str::isUuid($sessionId)) {
            $now = self::stamp(CarbonImmutable::now('UTC'));
            DB::table(self::SESSIONS)->where('id', strtolower($sessionId))->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
        }
    }

    /** Zugang widerrufen (Abschluss, Irrtum, Verlust): endgültig; laufende Sitzungen enden sofort. */
    public static function revoke(string $accessId): bool
    {
        return self::close($accessId, 'revoked_at', 'guest_access.revoked');
    }

    /** Alle offenen Zugänge eines Zwecks widerrufen, z. B. beim Abschluss eines Übertritts (R13). */
    public static function revokePurpose(string $organizationId, string $purpose): int
    {
        self::assertEnabled();
        $ids = DB::table(self::ACCESSES)->where('organization_id', self::organization($organizationId))->where('purpose', $purpose)
            ->whereNull('revoked_at')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += self::revoke((string) $id) ? 1 : 0;
        }

        return $count;
    }

    /** Zugang sperren; laufende Sitzungen enden sofort. Entsperren nur mit {@see unlock()}. */
    public static function lock(string $accessId): bool
    {
        return self::close($accessId, 'locked_at', 'guest_access.locked');
    }

    /** Sperre aufheben (Verwaltung): Fehlversuche zurück auf null; frühere Sitzungen bleiben beendet. */
    public static function unlock(string $accessId): bool
    {
        self::assertEnabled();
        $now = self::stamp(CarbonImmutable::now('UTC'));
        $access = Str::isUuid($accessId) ? DB::table(self::ACCESSES)->where('id', strtolower($accessId))->first() : null;
        if ($access === null || DB::table(self::ACCESSES)->where('id', $access->id)->whereNotNull('locked_at')
            ->update(['locked_at' => null, 'failed_attempts' => 0, 'updated_at' => $now]) !== 1) {
            return false;
        }
        self::log('guest_access.unlocked', $access->organization_id, $access->id);

        return true;
    }

    /**
     * Aufräumen (täglich im Zeitplan): verbrauchte und abgelaufene Codes nach einem Tag, beendete und abgelaufene
     * Sitzungen sowie abgelaufene oder widerrufene Zugänge nach `retention_days`.
     *
     * @return int gelöschte Zugänge
     */
    public static function purge(): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC');
        DB::table(self::CODES)->where('expires_at', '<', self::stamp($now->subDay()))->delete();
        $before = self::stamp($now->subDays(self::setting('retention_days', 30)));
        $ids = DB::table(self::ACCESSES)->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('revoked_at', '<', $before))->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table(self::CODES)->whereIn('guest_access_id', $chunk)->delete();
            DB::table(self::SESSIONS)->whereIn('guest_access_id', $chunk)->delete();
            DB::table(self::ACCESSES)->whereIn('id', $chunk)->delete();
        }
        DB::table(self::SESSIONS)->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('ended_at', '<', $before))->delete();

        return count($ids);
    }

    /** Eingabe eines Codes vereinheitlichen: Grossbuchstaben, ohne Leerzeichen und Striche, O→0, I und L→1. */
    public static function normalize(string $code): string
    {
        return strtr(strtoupper((string) preg_replace('/[\s-]+/', '', mb_substr($code, 0, 40))), ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    private static function close(string $accessId, string $column, string $action): bool
    {
        self::assertEnabled();
        $now = self::stamp(CarbonImmutable::now('UTC'));
        $access = Str::isUuid($accessId) ? DB::table(self::ACCESSES)->where('id', strtolower($accessId))->first() : null;
        if ($access === null) {
            return false;
        }
        $changed = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull($column)
            ->update([$column => $now, 'session_version' => DB::raw('"session_version" + 1'), 'updated_at' => $now]);
        if ($changed !== 1) {
            return false;
        }
        DB::table(self::SESSIONS)->where('guest_access_id', $access->id)->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
        DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')->where('expires_at', '>', $now)
            ->update(['expires_at' => $now, 'updated_at' => $now]);
        self::log($action, $access->organization_id, $access->id);

        return true;
    }

    private static function failed(stdClass $access, CarbonImmutable $now): void
    {
        DB::table(self::ACCESSES)->where('id', $access->id)->increment('failed_attempts', 1, ['updated_at' => self::stamp($now)]);
        $over = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull('locked_at')
            ->where('failed_attempts', '>=', self::setting('lock_after', 10))->exists();
        self::log('guest_access.failed', $access->organization_id, $access->id);
        if ($over) {
            self::lock((string) $access->id);
        }
    }

    private static function usable(stdClass $access, CarbonImmutable $now): bool
    {
        return $access->revoked_at === null && $access->locked_at === null
            && (string) $access->expires_at > self::stamp($now)
            && ! ((bool) $access->single_use && $access->used_at !== null);
    }

    /** @param  array<mixed>  $scopes */
    private static function assertScopes(array $scopes): void
    {
        if ($scopes === []) {
            throw new InvalidArgumentException('Ein Zugang mit Funktionsrolle nennt mindestens einen Geltungsbereich (E38).');
        }
        foreach ($scopes as $type => $id) {
            if (! is_string($type) || ! ScopeTypes::has($type) || ! is_string($id) || $id === '' || strlen($id) > 100) {
                throw new InvalidArgumentException('Geltungsbereiche sind Typ → ID mit bekannten Typen.');
            }
        }
    }

    private static function assertChannel(string $channel): void
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Unbekannter Kanal; zulässig: '.implode(', ', self::CHANNELS).'.');
        }
    }

    private static function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new LogicException('Der Zugang ohne Konto ist nicht eingeschaltet (eduksx.guest_access.enabled).');
        }
    }

    private static function organization(string $organizationId): string
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Die Organisation ist eine UUID.');
        }

        return strtolower($organizationId);
    }

    private static function maxDays(): int
    {
        return max(1, min(self::MAX_DAYS, self::setting('max_days', self::MAX_DAYS)));
    }

    private static function setting(string $key, int $default): int
    {
        $value = config('eduksx.guest_access.'.$key);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    private static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function codeHash(string $accessId, string $code): string
    {
        return hash_hmac('sha256', 'guest-access|'.$accessId.'|'.$code, self::key());
    }

    private static function key(): string
    {
        $key = config('eduksx.guest_access.hash_key');
        $key = is_string($key) && $key !== '' ? $key : config('app.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new LogicException('Für den Zugang ohne Konto fehlt ein Schlüssel (eduksx.guest_access.hash_key oder app.key, mindestens 32 Zeichen).');
        }

        return $key;
    }

    private static function stamp(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s');
    }

    /** @param  array<string, string>  $details  nur IDs und Schlüssel, nie Link, Code oder Adresse */
    private static function log(string $action, string $organizationId, string $accessId, array $details = []): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::record($action, $organizationId, ['guest_access_id' => $accessId] + $details);
        }
    }
}
