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
 *     $code = GuestAccess::code($org, $id, GuestAccess::SMS);    // Code verschicken (Kanal 2, nie derselbe)
 *     $session = GuestAccess::redeem($token, $code);            // null bei jedem Fehler, ohne Unterschied
 *     $session = GuestAccess::session($sid, $org);              // bei jeder Anfrage: null = Sitzung gilt nicht mehr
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
 * - Die Sitzungs-ID ist ein Verweis, kein Geheimnis: Sie steht im Protokoll und im Claim. Das Modul hält sie nur in
 *   seiner Serversitzung oder einem signierten Token, nie allein als Cookie.
 * - Wer den Link kennt, kann den Zugang mit falschen Codes sperren. Das ist gewollt: Ein abgefangener Link gehört
 *   gesperrt; die Verwaltung entsperrt oder stellt neu aus.
 * - Ohne Sicherheitsprotokoll (Tabelle `security_events`) stellt der Baustein nichts aus und lässt niemanden ein
 *   (E44, E68). Protokolliert werden nur IDs, nie Link, Code oder Adresse.
 * - Mit Widerruf und Ablauf fallen Funktionsrolle, Geltungsbereiche und Grundlage weg; die leere Hülle bleibt
 *   `retention_days` für die Nachvollziehbarkeit und wird dann gelöscht. `forget()` löscht sofort.
 * - Pflichten des Moduls: Anfragen je Adresse begrenzen (Rate-Limit), den Link nie in Protokolle, Referrer oder
 *   Auswertungen geben (z. B. im Fragment der Adresse führen), Zustelladressen nicht länger als nötig halten, beim
 *   Abschluss `revokePurpose()` aufrufen, Abmelden (`end()`) anbieten, die Betroffenen informieren. Link und Code
 *   müssen verschiedene Empfangswege haben; der Baustein prüft nur die Art des Kanals.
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

    /** Ein Zugang mit Funktionsrolle ist an eine Klasse im Übertritt oder ein Kind gebunden (R13). */
    public const BINDING_SCOPES = ['transition_class', 'pupil', 'relation'];

    /** Obergrenzen der Einstellungen: Eine Organisation kann strenger einstellen, nie lockerer. */
    private const LIMITS = [
        'code_ttl' => 900, 'code_attempts' => 5, 'codes_per_day' => 10, 'lock_after' => 15,
        'session_idle' => 1800, 'session_max' => 14400, 'retention_days' => 30,
    ];

    private const BASIS_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/#-]{0,99}$/';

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
     * @param  string|null  $basis  Grundlage als Verweis ohne Leerzeichen (z. B. `uebertritt-2027`, `vertrag:2026/17`);
     *                              nie ein Name oder eine Adresse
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
            if ($basis === null || preg_match(self::BASIS_PATTERN, $basis) !== 1) {
                throw new InvalidArgumentException('Ein Zugang mit Funktionsrolle nennt die Grundlage als Verweis ohne Leerzeichen, höchstens 100 Zeichen (E49).');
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
    public static function code(string $organizationId, string $accessId, string $channel): ?string
    {
        self::assertEnabled();
        self::assertChannel($channel);
        $organizationId = self::organization($organizationId);
        $now = CarbonImmutable::now('UTC');
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        // Zeile des Zugangs sperren: Zwei gleichzeitige Anfragen können die Grenzen nicht umgehen
        $issued = DB::transaction(function () use ($organizationId, $accessId, $channel, $code, $now): bool {
            $access = Str::isUuid($accessId)
                ? DB::table(self::ACCESSES)->where('id', strtolower($accessId))->where('organization_id', $organizationId)->lockForUpdate()->first()
                : null;
            if ($access === null || ! self::usable($access, $now)) {
                return false;
            }
            if ($channel === $access->link_channel) {
                throw new InvalidArgumentException('Link und Code gehen über verschiedene Kanäle (E44).');
            }
            $recent = DB::table(self::CODES)->where('guest_access_id', $access->id);
            if ((clone $recent)->where('created_at', '>', self::stamp($now->subSeconds(self::setting('code_interval', 60))))->exists()
                || (clone $recent)->where('created_at', '>', self::stamp($now->subDay()))->count() >= self::setting('codes_per_day', 10)) {
                return false;
            }
            DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'guest_access_id' => $access->id,
                'code_hash' => self::codeHash((string) $access->id, $code),
                'channel' => $channel,
                'expires_at' => self::stamp($now->addSeconds(self::setting('code_ttl', 600))),
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);

            return true;
        });
        if (! $issued) {
            return null;
        }
        self::log('guest_access.code_issued', $organizationId, strtolower($accessId), ['channel' => $channel]);

        return $code;
    }

    /**
     * Link und Code einlösen und eine Sitzung beginnen. Jeder Fehler liefert null, ohne Unterschied nach aussen:
     * unbekannter, abgelaufener, widerrufener oder gesperrter Link, falscher, verbrauchter oder abgelaufener Code.
     * Das Modul begrenzt zusätzlich die Anfragen je Adresse (Rate-Limit). Fehlversuche mit einem unbekannten oder
     * nicht mehr nutzbaren Link zählen nicht und werden hier nicht protokolliert. Die Antwortzeit ist nicht in allen
     * Fällen gleich (ein Erfolg schreibt mehr); der Link selbst ist mit 256 Bit nicht zu erraten.
     *
     * @throws LogicException wenn der Schlüssel für die Hashes fehlt (Fehler der Einrichtung)
     */
    public static function redeem(string $token, string $code): ?GuestSession
    {
        if (! self::enabled() || ! SecurityLog::installed()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $code = self::normalize($code);
        $access = str_starts_with($token, self::TOKEN_PREFIX) && strlen($token) <= 100
            ? DB::table(self::ACCESSES)->where('token_hash', self::tokenHash($token))->first()
            : null;
        if ($access === null || ! self::usable($access, $now)) {
            self::codeHash('00000000-0000-0000-0000-000000000000', $code);   // Hash auch hier rechnen

            return null;
        }

        $current = DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
            ->where('expires_at', '>', self::stamp($now))->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($current === null) {
            self::codeHash((string) $access->id, $code);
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

        // Code atomar verbrauchen: Von zwei gleichzeitigen Anfragen mit demselben Code gewinnt genau eine. Verbrauch,
        // Zugang und Sitzung in einer Transaktion: Misslingt die Sitzung, ist der Code nicht verbrannt.
        $sid = (string) Str::uuid7();
        $started = DB::transaction(function () use ($access, $current, $now, $sid): bool {
            if (DB::table(self::CODES)->where('id', $current->id)->whereNull('consumed_at')->where('expires_at', '>', self::stamp($now))
                ->update(['consumed_at' => self::stamp($now), 'updated_at' => self::stamp($now)]) !== 1) {
                return false;
            }
            $used = ['failed_attempts' => 0, 'last_used_at' => self::stamp($now), 'updated_at' => self::stamp($now)];
            $open = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull('revoked_at')->whereNull('locked_at');
            if ((bool) $access->single_use) {
                $open->whereNull('used_at');
                $used['used_at'] = self::stamp($now);
            }
            if ($open->update($used) !== 1) {
                return false;
            }
            $expires = $now->addSeconds(self::setting('session_max', 14400));
            $until = CarbonImmutable::parse((string) $access->expires_at, 'UTC');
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

            return true;
        });
        if (! $started) {
            return null;
        }
        self::log('guest_access.redeemed', (string) $access->organization_id, (string) $access->id, ['session_id' => $sid]);

        return self::session($sid);
    }

    /**
     * Laufende Sitzung prüfen, bei jeder Anfrage (R13, E56): null, sobald die Sitzung beendet, abgelaufen oder zu
     * lange untätig ist oder der Zugang gesperrt, widerrufen oder abgelaufen ist. Mit `$organizationId` gilt die
     * Sitzung nur in dieser Organisation (R22); das Modul nennt sie, wo immer es die Zielorganisation kennt.
     */
    public static function session(string $sessionId, ?string $organizationId = null): ?GuestSession
    {
        if (! self::enabled() || ! Str::isUuid($sessionId)) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $session = DB::table(self::SESSIONS)->where('id', strtolower($sessionId))->whereNull('ended_at')->first();
        if ($session === null || ($organizationId !== null && strtolower($organizationId) !== $session->organization_id)) {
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

    /**
     * Zugang widerrufen (Abschluss, Irrtum, Verlust): endgültig; laufende Sitzungen enden sofort, Funktionsrolle,
     * Geltungsbereiche und Grundlage fallen weg.
     */
    public static function revoke(string $organizationId, string $accessId): bool
    {
        return self::close($organizationId, $accessId, 'revoked_at', 'guest_access.revoked');
    }

    /** Alle offenen Zugänge eines Zwecks widerrufen, z. B. beim Abschluss eines Übertritts (R13). */
    public static function revokePurpose(string $organizationId, string $purpose): int
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        $ids = DB::table(self::ACCESSES)->where('organization_id', $organizationId)->where('purpose', $purpose)
            ->whereNull('revoked_at')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += self::revoke($organizationId, (string) $id) ? 1 : 0;
        }

        return $count;
    }

    /** Zugang sperren; laufende Sitzungen enden sofort. Entsperren nur mit {@see unlock()}. */
    public static function lock(string $organizationId, string $accessId): bool
    {
        return self::close($organizationId, $accessId, 'locked_at', 'guest_access.locked');
    }

    /** Sperre aufheben (Verwaltung): Fehlversuche zurück auf null; frühere Sitzungen bleiben beendet. */
    public static function unlock(string $organizationId, string $accessId): bool
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        $now = self::stamp(CarbonImmutable::now('UTC'));
        if (! Str::isUuid($accessId) || DB::table(self::ACCESSES)->where('id', strtolower($accessId))->where('organization_id', $organizationId)
            ->whereNotNull('locked_at')->update(['locked_at' => null, 'failed_attempts' => 0, 'updated_at' => $now]) !== 1) {
            return false;
        }
        self::log('guest_access.unlocked', $organizationId, strtolower($accessId));

        return true;
    }

    /** Zugang samt Codes und Sitzungen sofort löschen (Löschung auf Verlangen). */
    public static function forget(string $organizationId, string $accessId): bool
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId) || ! DB::table(self::ACCESSES)->where('id', strtolower($accessId))->where('organization_id', $organizationId)->exists()) {
            return false;
        }
        self::delete([strtolower($accessId)]);
        self::log('guest_access.forgotten', $organizationId, strtolower($accessId));

        return true;
    }

    /**
     * Alle Zugänge einer Organisation löschen, z. B. wenn Ident sie als gelöscht meldet (`ident.organization.deleted`).
     *
     * @return int gelöschte Zugänge
     */
    public static function forgetOrganization(string $organizationId): int
    {
        if (! self::enabled() || ! Str::isUuid($organizationId)) {
            return 0;
        }
        $organizationId = strtolower($organizationId);
        $ids = DB::table(self::ACCESSES)->where('organization_id', $organizationId)->pluck('id')->all();
        self::delete($ids);
        if ($ids !== [] && SecurityLog::installed()) {
            SecurityLog::record('guest_access.organization_forgotten', $organizationId, ['count' => count($ids)]);
        }

        return count($ids);
    }

    /**
     * Aufräumen (täglich im Zeitplan): verbrauchte und abgelaufene Codes nach einem Tag; bei abgelaufenen Zugängen
     * fallen Funktionsrolle, Geltungsbereiche und Grundlage sofort weg; die leere Hülle, beendete und abgelaufene
     * Sitzungen werden nach `retention_days` gelöscht. Die Löschung wird als Zählung vermerkt (E40).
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
        DB::table(self::ACCESSES)->where('expires_at', '<=', self::stamp($now))->whereNotNull('function_role')
            ->update(['function_role' => null, 'scopes' => null, 'basis' => null, 'updated_at' => self::stamp($now)]);
        $before = self::stamp($now->subDays(self::setting('retention_days', 30)));
        $ids = DB::table(self::ACCESSES)->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('revoked_at', '<', $before))->pluck('id')->all();
        self::delete($ids);
        DB::table(self::SESSIONS)->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('ended_at', '<', $before))->delete();
        if ($ids !== [] && SecurityLog::installed()) {
            SecurityLog::record('guest_access.purged', null, ['count' => count($ids)]);
        }

        return count($ids);
    }

    /** @param  array<array-key, mixed>  $ids */
    private static function delete(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table(self::CODES)->whereIn('guest_access_id', $chunk)->delete();
            DB::table(self::SESSIONS)->whereIn('guest_access_id', $chunk)->delete();
            DB::table(self::ACCESSES)->whereIn('id', $chunk)->delete();
        }
    }

    /** Eingabe eines Codes vereinheitlichen: Grossbuchstaben, ohne Leerzeichen und Striche, O→0, I und L→1. */
    public static function normalize(string $code): string
    {
        return strtr(strtoupper((string) preg_replace('/[\s-]+/', '', mb_substr($code, 0, 40))), ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    private static function close(string $organizationId, string $accessId, string $column, string $action): bool
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return false;
        }
        $accessId = strtolower($accessId);
        $now = self::stamp(CarbonImmutable::now('UTC'));
        $values = [$column => $now, 'session_version' => DB::raw('"session_version" + 1'), 'updated_at' => $now];
        if ($column === 'revoked_at') {
            $values += ['function_role' => null, 'scopes' => null, 'basis' => null];
        }
        if (DB::table(self::ACCESSES)->where('id', $accessId)->where('organization_id', $organizationId)->whereNull($column)->update($values) !== 1) {
            return false;
        }
        DB::table(self::SESSIONS)->where('guest_access_id', $accessId)->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
        DB::table(self::CODES)->where('guest_access_id', $accessId)->whereNull('consumed_at')->where('expires_at', '>', $now)
            ->update(['expires_at' => $now, 'updated_at' => $now]);
        self::log($action, $organizationId, $accessId);

        return true;
    }

    private static function failed(stdClass $access, CarbonImmutable $now): void
    {
        DB::table(self::ACCESSES)->where('id', $access->id)->increment('failed_attempts', 1, ['updated_at' => self::stamp($now)]);
        $over = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull('locked_at')
            ->where('failed_attempts', '>=', self::setting('lock_after', 10))->exists();
        self::log('guest_access.failed', (string) $access->organization_id, (string) $access->id);
        if ($over) {
            self::lock((string) $access->organization_id, (string) $access->id);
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
        if (array_intersect(array_keys($scopes), self::BINDING_SCOPES) === []) {
            throw new InvalidArgumentException('Ein Zugang ohne Konto ist an eine Klasse im Übertritt oder ein Kind gebunden (R13).');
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
        if (! SecurityLog::installed()) {
            throw new LogicException('Der Zugang ohne Konto braucht das Sicherheitsprotokoll (vendor:publish --tag=eduksx-security-migrations).');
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

        $value = is_numeric($value) && (int) $value > 0 ? (int) $value : $default;

        return isset(self::LIMITS[$key]) ? min($value, self::LIMITS[$key]) : $value;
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
        SecurityLog::record($action, $organizationId, ['guest_access_id' => $accessId] + $details);
    }
}
