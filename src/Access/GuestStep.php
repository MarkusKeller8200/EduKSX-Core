<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Zusätzlicher Code in der laufenden Sitzung eines Zugangs ohne Konto, vor heiklen Schritten (docs/KONZEPT-ROLLEN.md
 * F145 e; Core #570), z. B. bevor besonders schützenswerte Angaben geöffnet werden ({@see GuestEntries}, UT9 d).
 *
 *     $codeId = GuestStep::request($sid, $org, GuestAccess::SMS);          // in der Sitzung angefordert
 *     $code = GuestStep::draw($codeId);                                    // erst im Versandauftrag
 *     $code = GuestStep::issue($org, $accessId, GuestAccess::PHONE);       // oder: die Verwaltung nennt ihn am Telefon
 *     GuestStep::confirm($sid, $org, $eingabe);                            // true: bestätigt
 *     GuestStep::confirmedUntil($sid, $org, secondChannel: true);          // vor dem heiklen Schritt: null = neu bestätigen
 *
 * - Die Bestätigung gilt höchstens 15 Minuten (`step_ttl`) und nur in der Sitzung, in der der Code eingegeben wurde.
 * - Ein Code gilt einmal und höchstens `code_ttl` Sekunden; ein neuer ersetzt den alten. Gespeichert ist nur der Hash.
 * - Falsche Eingaben zählen als Fehlversuche des Zugangs und sperren ihn nach `lock_after`; die Sitzung endet dann.
 * - Zweiter Kanal (`secondChannel`): Der Code kam auf einem anderen Empfangsweg als der Link. E-Mail zählt dafür nie,
 *   und SMS und Telefon gelten als derselbe Weg, weil beide zur selben Nummer führen können.
 * - Das Modul begrenzt zusätzlich die Anfragen und prüft die Bestätigung bei jedem heiklen Schritt neu.
 *
 * Tabelle: Migration `2027_01_01_000400` (`php artisan vendor:publish --tag=eduksx-guest-access-migrations`).
 *
 * @experimental
 */
final class GuestStep
{
    /** @internal */
    public const TABLE = 'guest_access_steps';

    /** Kanäle, über die der Code verschickt wird, wenn die Person ihn in der Sitzung anfordert. */
    public const REQUEST_CHANNELS = GuestAccess::SECOND_FACTOR_CHANNELS;

    /** Kanäle, über die die Verwaltung den Code nennt. */
    public const ISSUE_CHANNELS = GuestAccess::HANDOVER_CHANNELS;

    /** Empfangswege: Was zur selben Nummer führen kann, ist derselbe Weg. */
    private const WAYS = [GuestAccess::SMS => 'number', GuestAccess::PHONE => 'number'];

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Code in der laufenden Sitzung anfordern. Der Klartext entsteht erst beim Senden ({@see draw()}). Liefert null,
     * wenn die Sitzung nicht gilt oder `code_interval` bzw. `codes_per_day` greifen.
     *
     * @param  string  $channel  {@see REQUEST_CHANNELS}
     * @return string|null Referenz für den Versandauftrag
     */
    public static function request(string $sessionId, string $organizationId, string $channel): ?string
    {
        if (! in_array($channel, self::REQUEST_CHANNELS, true)) {
            throw new InvalidArgumentException('Ein angeforderter Code geht per '.implode(' oder ', self::REQUEST_CHANNELS).' hinaus.');
        }
        $session = self::installed() && SecurityLog::installed() ? GuestAccess::session($sessionId, $organizationId) : null;
        if ($session === null) {
            return null;
        }

        return self::create($session->organizationId, $session->accessId, $session->id, $channel, null, null);
    }

    /**
     * Code erst beim Senden erzeugen, wie {@see GuestAccess::draw()}: Jeder Aufruf ersetzt den vorigen Code. null, wenn
     * er ersetzt, eingelöst oder abgelaufen ist oder die Sitzung nicht mehr gilt; dann verschickt das Modul nichts.
     */
    public static function draw(string $codeId): ?string
    {
        if (! GuestAccess::enabled() || ! Str::isUuid($codeId) || ! self::installed()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $open = fn (): Builder => self::open($now)->where('id', strtolower($codeId))->whereIn('channel', self::REQUEST_CHANNELS);
        $row = $open()->first();
        if (! $row instanceof stdClass || GuestAccess::session((string) $row->session_id, (string) $row->organization_id) === null) {
            return null;
        }
        $code = GuestAccess::random(GuestAccess::CODE_LENGTH);

        return $open()->update(['code_hash' => self::hash((string) $row->guest_access_id, $code), 'updated_at' => GuestAccess::stamp($now)]) === 1 ? $code : null;
    }

    /**
     * Code durch die Verwaltung, persönlich oder am Telefon genannt. Er gilt in der Sitzung, in der die Person ihn
     * eingibt. Liefert null, wenn der Zugang nicht nutzbar ist oder `code_interval` bzw. `codes_per_day` greifen.
     *
     * @param  string  $channel  {@see ISSUE_CHANNELS}
     * @return string|null der einzige Klartext des Codes
     */
    public static function issue(string $organizationId, string $accessId, string $channel, ?Actor $actor = null): ?string
    {
        GuestAccess::assertEnabled();
        if (! self::installed()) {
            throw new LogicException('Der zusätzliche Code braucht die Migration 2027_01_01_000400 (vendor:publish --tag=eduksx-guest-access-migrations).');
        }
        if (! in_array($channel, self::ISSUE_CHANNELS, true)) {
            throw new InvalidArgumentException('Die Verwaltung nennt den Code persönlich oder am Telefon.');
        }
        $organizationId = GuestAccess::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return null;
        }
        $code = GuestAccess::random(GuestAccess::CODE_LENGTH);

        return self::create($organizationId, strtolower($accessId), null, $channel, $code, $actor) === null ? null : $code;
    }

    /** Eingegebenen Code prüfen. false bei jedem Fehler, ohne Unterschied; ein falscher Code zählt als Fehlversuch. */
    public static function confirm(string $sessionId, string $organizationId, string $code): bool
    {
        $session = self::installed() && SecurityLog::installed() ? GuestAccess::session($sessionId, $organizationId) : null;
        if ($session === null) {
            return false;
        }
        $now = CarbonImmutable::now('UTC');
        $stamp = GuestAccess::stamp($now);
        $access = DB::table('guest_accesses')->where('id', $session->accessId)->first();
        $row = self::open($now)->where('guest_access_id', $session->accessId)
            ->where(fn (Builder $q) => $q->whereNull('session_id')->orWhere('session_id', $session->id))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $hash = self::hash($session->accessId, GuestAccess::normalize($code));
        if (! $access instanceof stdClass || ! $row instanceof stdClass) {
            // ohne offenen Code gelingt kein Versuch; er zählt nicht, bleibt aber im Protokoll (F145 d)
            SecurityLog::record('guest_access.failed', $session->organizationId, ['guest_access_id' => $session->accessId, 'counted' => 'no']);

            return false;
        }
        // Versuch zuerst zählen, atomar: Parallele Anfragen können die Grenze je Code nicht überschreiten
        $counted = self::open($now)->where('id', $row->id)->where('attempts', '<', GuestAccess::setting($session->purpose, 'code_attempts', 5))
            ->increment('attempts', 1, ['updated_at' => $stamp]);
        if ($counted !== 1 || ! hash_equals((string) $row->code_hash, $hash)) {
            GuestAccess::failed($access, $now);

            return false;
        }
        $until = $now->addSeconds(GuestAccess::setting($session->purpose, 'step_ttl', 900));
        if (self::open($now)->where('id', $row->id)->where('code_hash', $hash)->update([
            'consumed_at' => $stamp, 'session_id' => $session->id, 'confirmed_until' => GuestAccess::stamp($until), 'updated_at' => $stamp,
        ]) !== 1) {
            return false;
        }
        SecurityLog::record('guest_access.step_confirmed', $session->organizationId, ['guest_access_id' => $session->accessId, 'session_id' => $session->id, 'channel' => (string) $row->channel]);

        return true;
    }

    /**
     * Bis wann ist die laufende Sitzung zusätzlich bestätigt? null = nicht (mehr) bestätigt.
     *
     * @param  bool  $secondChannel  true: nur ein Code über einen anderen Empfangsweg als der Link, nie per E-Mail (UT9 d)
     */
    public static function confirmedUntil(string $sessionId, string $organizationId, bool $secondChannel = false): ?CarbonImmutable
    {
        $session = self::installed() ? GuestAccess::session($sessionId, $organizationId) : null;
        if ($session === null) {
            return null;
        }
        $rows = DB::table(self::TABLE)->where('session_id', $session->id)->whereNotNull('consumed_at')
            ->where('confirmed_until', '>', GuestAccess::stamp(CarbonImmutable::now('UTC')))->orderByDesc('confirmed_until')->get(['channel', 'confirmed_until']);
        $link = $secondChannel ? (string) DB::table('guest_accesses')->where('id', $session->accessId)->value('link_channel') : '';
        foreach ($rows as $row) {
            $channel = (string) $row->channel;
            if (! $secondChannel || ($channel !== GuestAccess::MAIL && self::way($channel) !== self::way($link))) {
                return CarbonImmutable::parse((string) $row->confirmed_until, 'UTC');
            }
        }

        return null;
    }

    /** @internal Aufräumen in {@see GuestAccess::purge()}: Codes einen Tag nach ihrem Ablauf */
    public static function purge(CarbonImmutable $now): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->where('expires_at', '<', GuestAccess::stamp($now->subDay()))->delete();
        }
    }

    private static function create(string $organizationId, string $accessId, ?string $sessionId, string $channel, ?string $code, ?Actor $actor): ?string
    {
        $now = CarbonImmutable::now('UTC');
        $id = (string) Str::uuid7();
        $created = DB::transaction(function () use ($organizationId, $accessId, $sessionId, $channel, $code, $now, $id): bool {
            $stamp = GuestAccess::stamp($now);
            $access = DB::table('guest_accesses')->where('id', $accessId)->where('organization_id', $organizationId)->lockForUpdate()->first();
            // ein einmaliger Zugang ist nach dem Einlösen verbraucht, seine Sitzung läuft aber noch
            if (! $access instanceof stdClass || ! GuestAccess::usable((object) ([...(array) $access, 'used_at' => null]), $now)) {
                return false;
            }
            $recent = fn (): Builder => DB::table(self::TABLE)->where('guest_access_id', $accessId);
            $purpose = (string) $access->purpose;
            if ($recent()->where('created_at', '>', GuestAccess::stamp($now->subSeconds(GuestAccess::setting($purpose, 'code_interval', 60))))->exists()
                || $recent()->where('created_at', '>', GuestAccess::stamp($now->subDay()))->count() >= GuestAccess::setting($purpose, 'codes_per_day', 10)) {
                return false;
            }
            self::open($now)->where('guest_access_id', $accessId)->update(['expires_at' => $stamp, 'updated_at' => $stamp]);
            DB::table(self::TABLE)->insert([
                'id' => $id,
                'organization_id' => $organizationId,
                'guest_access_id' => $accessId,
                'session_id' => $sessionId,
                'code_hash' => $code === null ? GuestAccess::undrawn() : self::hash($accessId, $code),
                'channel' => $channel,
                'expires_at' => GuestAccess::stamp($now->addSeconds(GuestAccess::setting($purpose, 'code_ttl', 600))),
                'attempts' => 0,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);

            return true;
        });
        if (! $created) {
            return null;
        }
        SecurityLog::record('guest_access.step_code_issued', $organizationId, ['guest_access_id' => $accessId, 'channel' => $channel, 'on_demand' => $code === null ? 'yes' : 'no'], null, $actor);

        return $id;
    }

    private static function open(CarbonImmutable $now): Builder
    {
        return DB::table(self::TABLE)->whereNull('consumed_at')->where('expires_at', '>', GuestAccess::stamp($now));
    }

    private static function way(string $channel): string
    {
        return self::WAYS[$channel] ?? $channel;
    }

    /** Eigener Raum für den Hash: Ein Einmalcode der Anmeldung gilt hier nie und umgekehrt. */
    private static function hash(string $accessId, string $code): string
    {
        return GuestAccess::codeHash('step|'.$accessId, $code);
    }
}
