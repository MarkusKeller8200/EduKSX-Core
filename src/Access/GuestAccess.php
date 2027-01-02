<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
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
 * Zugang ohne Konto per Link und Einmalcode (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», R13, E38, E44, E54;
 * #149). Für abgebende Lehrpersonen, Eltern und die bestätigende Stelle beim ersten Organisations-Admin. Lernende
 * erhalten vorerst keinen Zugang ohne Konto (E80, #314).
 *
 *     ['id' => $id, 'token' => $token] = GuestAccess::issue($org, 'transition.teacher', 'transition.teacher',
 *         ['transition' => $t, 'sending_organization' => $s, 'transition_class' => $c], $until, 'Übertritt 2027',
 *         GuestAccess::MAIL);                                   // Link verschicken (Kanal 1)
 *     $code = GuestAccess::code($org, $id, GuestAccess::SMS);    // Code verschicken (Kanal 2, nie derselbe)
 *     $session = GuestAccess::redeem($token, $code);            // null bei jedem Fehler, ohne Unterschied
 *     $session = GuestAccess::session($sid, $org);              // bei jeder Anfrage: null = Sitzung gilt nicht mehr
 *
 * Mit Zugangscode aus dem Brief (E71, E103) braucht jede Sitzung zusätzlich einen Einmalcode über einen zweiten Kanal:
 *
 *     $letter = GuestAccess::accessCode($org, $id, GuestAccess::LETTER);               // per Brief
 *     GuestAccess::typo($eingabe);                                                     // Tippfehler melden, ohne Fehlversuch
 *     $step = GuestAccess::verifyAccessCode($token, $letter, GuestAccess::MAIL);       // Schritt 1: Zugangscode prüfen
 *     // $step['code_id'] in die Warteschlange, $step['challenge'] nur in die Serversitzung des Moduls
 *     $code = GuestAccess::draw($codeId);                                              // erst im Versand: Klartext des Einmalcodes
 *     $session = GuestAccess::redeem($token, $codeAusDerMail, $step['challenge']);     // Schritt 2: Einmalcode
 *
 * Regeln:
 *
 * - Der Baustein verschickt nichts und kennt keine Adresse: Das Modul stellt Link und Code zu. Den Klartext gibt es
 *   genau einmal als Rückgabewert; gespeichert sind nur Hashes (Link: SHA-256 über 256 Bit Zufall, Code: HMAC mit
 *   `eduksx.guest_access.hash_key`).
 * - Link und Code gehen über verschiedene Kanäle (E44): `code()` weist den Kanal des Links ab. Ausnahme (E70):
 *   `requestCode($token, $channel)` stellt den Code erst in der laufenden Anmeldung aus; dann darf er über denselben
 *   Kanal an die hinterlegte Adresse gehen und gilt höchstens 10 Minuten.
 * - Der Klartext eines Codes, den das Modul verschickt, entsteht erst beim Senden (F145 c): `requestCode()` und
 *   `verifyAccessCode()` liefern nur eine Referenz (`code_id`); der Versandauftrag ruft damit {@see draw()} auf. In der
 *   Warteschlange liegt so nie ein Code. Codes der Verwaltung (`code()`, `handoverCode()`) ruft das Modul erst dort ab,
 *   wo es sie anzeigt oder verschickt.
 * - Ein Einmalcode gilt einmal und kurz; er wird atomar verbraucht. Jede neue Sitzung braucht einen neuen Code.
 * - Zugangscode (E71): `accessCode()` stellt einen längeren Code aus, der bis zur Frist des Zugangs mehrfach gilt.
 *   Er geht nur per Brief oder persönlich hinaus, nie über den Kanal des Links, und nur für Zugänge mit
 *   Funktionsrolle. Ein neuer Zugangscode ersetzt den alten und beendet laufende Sitzungen.
 * - Zugangscode nie allein (E103, EduKSX-Architektur RO21 b): Solange er gilt, löst `redeem()` keinen Zugangscode
 *   ein. `verifyAccessCode()` prüft ihn und stellt erst dann einen Einmalcode für einen zweiten Kanal aus, nie für
 *   den Brief und nie für den Kanal des Zugangscodes (nur E-Mail oder SMS); er gilt höchstens {@see ON_DEMAND_TTL} Sekunden und nur mit der
 *   Bestätigung (`challenge`) aus demselben Schritt. Die Verwaltung und der Link allein erzeugen für diesen Zugang
 *   keine Einmalcodes (`code()`, `requestCode()` liefern null). Fehlversuche beider Codes zählen auf dieselbe Sperre.
 *   Auf Wunsch der Eltern stellt `endAccessCode()` auf den Zugang ohne Brief um (RO21 c): Der Zugangscode verfällt,
 *   danach gilt `requestCode()`.
 *   Ausnahme für Eltern ohne E-Mail und SMS (E103 f): `handoverCode()` (Verwaltung, persönlich oder Telefon) und
 *   `redeemHandover($token, $zugangscode, $einmalcode)`; der Zugangscode bleibt auch dann nötig.
 *   Das Modul hält dafür je Zugang genau eine Adresse (E-Mail oder Mobilnummer), nur für diesen Zweck, und löscht
 *   sie mit Ablauf, Widerruf oder `forget()` des Zugangs (E103 e).
 * - Fehlversuche zählen atomar; nach `lock_after` ist der Zugang gesperrt, bis ihn die Verwaltung entsperrt. Ein
 *   falscher Einmalcode zählt nur, wenn er aus der begonnenen Anmeldung kommt (passende `challenge`) oder die Verwaltung
 *   den Code ausgestellt hat; andere Versuche scheitern immer und stehen mit `counted: no` im Protokoll (E103 c, F145 d).
 * - Link tauschen (`replaceLink()`): Der alte Link gilt nicht mehr, der Zugangscode aus dem Brief bleibt gültig.
 * - Einstellungen je Zweck stehen in `eduksx.guest_access.purposes`; auch sie gelten nur innerhalb der Obergrenzen.
 * - Ein zusätzlicher Code in der laufenden Sitzung, vor heiklen Schritten: {@see GuestStep}. Besonders schützenswerte
 *   Angaben erfassen nur abgebende Lehrpersonen, nur nach {@see GuestEntries} (UT9).
 * - Wer verwaltet, gibt sich mit `$actor` an (Konto als ID, nie ein Name); ohne Angabe gilt das angemeldete Konto.
 * - Ein Zugang gilt höchstens 90 Tage (die Organisation kann kürzen, nie verlängern) und trägt mit einer
 *   Funktionsrolle immer Geltungsbereiche und Grundlage (E38, E49).
 * - Sperre, Widerruf und Ablauf wirken auf laufende Sitzungen: `session()` prüft bei jeder Anfrage.
 * - Die Sitzungs-ID ist ein Verweis, kein Geheimnis: Sie steht im Protokoll und im Claim. Das Modul hält sie nur in
 *   seiner Serversitzung oder einem signierten Token, nie allein als Cookie.
 * - Wer den Link kennt, kann den Zugang mit falschen Zugangscodes oder mit falschen Einmalcodes aus einer selbst
 *   begonnenen Anmeldung sperren. Das ist gewollt: Ein abgefangener Link gehört gesperrt; die Verwaltung tauscht ihn.
 * - Ohne Sicherheitsprotokoll (Tabelle `security_events`) stellt der Baustein nichts aus und lässt niemanden ein
 *   (E44, E68). Protokolliert werden nur IDs, nie Link, Code oder Adresse.
 * - Mit Widerruf und Ablauf fallen Funktionsrolle, Geltungsbereiche und Grundlage weg; die leere Hülle bleibt
 *   `retention_days` für die Nachvollziehbarkeit und wird dann gelöscht. `forget()` löscht sofort.
 * - Code auf Anforderung gibt es nur für Zugänge, die mit `$codeOnDemand` ausgestellt sind. Wer dort den Link hat,
 *   kann Nachrichten an die hinterlegte Adresse auslösen (begrenzt durch `code_interval` und `codes_per_day`) und
 *   einen früheren Code verdrängen; das Modul begrenzt zusätzlich je Adresse.
 * - Link und Zugangscode gehen nie in derselben Sendung hinaus. Bei Verdacht, dass ein Zugangscode bekannt wurde,
 *   stellt die Verwaltung zuerst einen neuen aus (auch bei gesperrtem Zugang möglich) und entsperrt erst danach.
 * - Pflichten des Moduls: Anfragen je Adresse begrenzen (Rate-Limit), den Link nie in Protokolle, Referrer oder
 *   Auswertungen geben (z. B. im Fragment der Adresse führen), Zustelladressen nicht länger als nötig halten, beim
 *   Abschluss `revokePurpose()` aufrufen, Abmelden (`end()`) anbieten, die Betroffenen informieren. Link und Code
 *   müssen verschiedene Empfangswege haben; der Baustein prüft nur die Art des Kanals.
 * - Steht der Link im Fragment, nennt das Modul seine Einstiegsseite in `eduksx.auth.entry_paths` (#573): Der Core leitet sie dann
 *   nie um, auch nicht nach einer abgelaufenen Sitzung. Die Seite liest das Fragment und entfernt es aus der Adresse.
 * - Lernende vorerst nicht (E80): Funktionsrollen aus dem Bereich `pupil` (auch eigene Rollen `org.pupil.…`) stellt
 *   `issue()` nicht aus. Ein bestehender Zugang mit einer solchen Rolle lässt sich nicht mehr einlösen, erhält keine
 *   Codes, und laufende Sitzungen gelten nicht mehr ({@see excluded()}).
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

    /** Länge des mehrfach verwendbaren Zugangscodes (E71): 12 zufällige Zeichen (60 Bit) und ein Prüfzeichen ({@see typo()}). */
    public const ACCESS_CODE_LENGTH = 13;

    /** Kanäle, über die ein Zugangscode hinausgehen darf (E71). */
    public const ACCESS_CODE_CHANNELS = [self::LETTER, self::IN_PERSON];

    /** Kanäle für den Einmalcode zum Zugangscode (E103 b, Entscheid 21.12.2026): E-Mail oder SMS, nie Brief, Telefon oder persönlich. */
    public const SECOND_FACTOR_CHANNELS = [self::MAIL, self::SMS];

    /** Kanäle für den Einmalcode der Verwaltung an Eltern ohne E-Mail und SMS (E103 f, Entscheid 21.12.2026). */
    public const HANDOVER_CHANNELS = [self::IN_PERSON, self::PHONE];

    /** Präfix der Bestätigung aus {@see verifyAccessCode()}; das Modul hält sie nur in seiner Serversitzung. */
    public const CHALLENGE_PREFIX = 'eduksx_gc_';

    /** Längste Gültigkeit eines Codes, der über denselben Kanal geht wie der Link (E70), in Sekunden. */
    public const ON_DEMAND_TTL = 600;

    /** Bereiche, deren Funktionsrollen vorerst keinen Zugang ohne Konto erhalten (E80: Lernende). */
    public const EXCLUDED_AREAS = ['pupil'];

    /** Ein Zugang mit Funktionsrolle ist an eine Klasse im Übertritt oder ein Kind gebunden (R13). */
    public const BINDING_SCOPES = ['transition_class', 'pupil', 'relation'];

    /** Obergrenzen der Einstellungen: Eine Organisation kann strenger einstellen, nie lockerer. */
    private const LIMITS = [
        'code_ttl' => 900, 'code_attempts' => 5, 'codes_per_day' => 10, 'lock_after' => 15,
        'session_idle' => 1800, 'session_max' => 14400, 'retention_days' => 30, 'step_ttl' => 900,
    ];

    /** Untergrenze für `code_interval` in Sekunden: Kürzer wäre lockerer. */
    private const MIN_INTERVAL = 30;

    private const BASIS_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/#-]{0,99}$/';

    private const PURPOSE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';

    private const ACCESSES = 'guest_accesses';

    private const CODES = 'guest_access_codes';

    /** Merkmal der Anfrage: Eine Sitzung ohne Konto gilt; ihre Antworten bewahrt der Browser nicht auf (#656). */
    public const ACTIVE = 'eduksx.guest_session';

    private const SESSIONS = 'guest_access_sessions';

    public static function enabled(): bool
    {
        return (bool) config('eduksx.guest_access.enabled', false);
    }

    /**
     * Ist die Funktionsrolle vom Zugang ohne Konto ausgenommen (E80)? Gilt für Grundrollen des Bereichs und für
     * eigene Rollen der Schule darin (`org.pupil.…`); unbekannte Schlüssel sind nicht ausgenommen, sie weist
     * {@see issue()} ohnehin ab.
     */
    public static function excluded(?string $functionRole): bool
    {
        if ($functionRole === null) {
            return false;
        }
        if (RoleCatalog::isCustomKey($functionRole)) {
            return in_array(explode('.', $functionRole)[1] ?? '', self::EXCLUDED_AREAS, true);
        }

        return RoleCatalog::has($functionRole) && in_array(RoleCatalog::area($functionRole), self::EXCLUDED_AREAS, true);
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
     * @param  bool  $codeOnDemand  true: {@see requestCode()} ist für diesen Zugang erlaubt (E70)
     * @param  Actor|null  $actor  handelnde Person für das Protokoll; ohne Angabe das angemeldete Konto
     * @return array{id: string, token: string} `token` ist der einzige Klartext des Links
     */
    public static function issue(string $organizationId, string $purpose, ?string $functionRole, array $scopes, DateTimeInterface $expiresAt, ?string $basis, string $linkChannel, bool $singleUse = false, bool $codeOnDemand = false, ?Actor $actor = null): array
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
            if (self::excluded($functionRole)) {
                throw new InvalidArgumentException('Lernende erhalten vorerst keinen Zugang ohne Konto; er bleibt abgebenden Lehrpersonen und Eltern vorbehalten (E80).');
            }
            if (SupplementaryRoles::is($functionRole)) {
                throw new InvalidArgumentException('Eine Zusatzrolle gibt es nur für ein Konto mit zweitem Faktor, nie für einen Zugang ohne Konto (E133).');
            }
            self::assertScopes($scopes);
            if ($basis === null || preg_match(self::BASIS_PATTERN, $basis) !== 1) {
                throw new InvalidArgumentException('Ein Zugang mit Funktionsrolle nennt die Grundlage als Verweis ohne Leerzeichen, höchstens 100 Zeichen (E49).');
            }
        }
        $now = CarbonImmutable::now('UTC');
        $expires = CarbonImmutable::instance($expiresAt)->utc();
        if ($expires->lessThanOrEqualTo($now) || $expires->greaterThan($now->addDays(self::maxDays($purpose)))) {
            throw new InvalidArgumentException('Ein Zugang ohne Konto ist befristet: höchstens '.self::maxDays($purpose).' Tage (E44).');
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
            'code_on_demand' => $codeOnDemand,
            'expires_at' => self::stamp($expires),
            'failed_attempts' => 0,
            'session_version' => 1,
            'created_at' => self::stamp($now),
            'updated_at' => self::stamp($now),
        ]);
        self::log('guest_access.issued', $organizationId, $id, ['purpose' => $purpose], $actor);

        return ['id' => $id, 'token' => $token];
    }

    /**
     * Neuen Einmalcode durch die Verwaltung ausstellen; ältere offene Codes des Zugangs verfallen. Liefert null, wenn
     * der Zugang nicht (mehr) nutzbar ist, ein Zugangscode gilt (E71), der letzte Code jünger als `code_interval` Sekunden ist oder in 24 Stunden
     * schon `codes_per_day` Codes ausgestellt wurden.
     *
     * @param  string  $channel  Kanal, über den das Modul den Code zustellt; nie der Kanal des Links (E44)
     * @return string|null der einzige Klartext des Codes
     */
    public static function code(string $organizationId, string $accessId, string $channel, ?Actor $actor = null): ?string
    {
        self::assertEnabled();
        self::assertChannel($channel);
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return null;
        }
        $accessId = strtolower($accessId);

        return self::newCode(fn () => DB::table(self::ACCESSES)->where('id', $accessId)->where('organization_id', $organizationId), $channel, false, $actor)['code'] ?? null;
    }

    /**
     * Zugangscode ausstellen (E71): gilt mehrfach bis zur Frist des Zugangs, z. B. im Brief an die Eltern. Nur per
     * Brief oder persönlich ({@see ACCESS_CODE_CHANNELS}), nie über den Kanal des Links, nur für Zugänge mit
     * Funktionsrolle und nicht für einmalige Zugänge. Ein neuer Zugangscode ersetzt jeden früheren Code und beendet
     * laufende Sitzungen (Verlust des Briefs). Fehlversuche sperren den Zugang wie beim Einmalcode (`lock_after`).
     * Auch bei gesperrtem Zugang möglich (die Sperre bleibt): So lässt sich ein bekannt gewordener Code ersetzen,
     * bevor entsperrt wird. Liefert null, wenn der Zugang widerrufen, abgelaufen, unbekannt oder nach E80 ausgenommen ist.
     *
     * @return string|null der einzige Klartext des Zugangscodes
     */
    public static function accessCode(string $organizationId, string $accessId, string $channel, ?Actor $actor = null): ?string
    {
        self::assertEnabled();
        if (! in_array($channel, self::ACCESS_CODE_CHANNELS, true)) {
            throw new InvalidArgumentException('Ein Zugangscode geht nur per Brief oder persönlich hinaus (E71).');
        }
        if (! self::secondFactorInstalled()) {
            throw new LogicException('Ein Zugangscode braucht den Einmalcode je Sitzung (E103): Migration 2026_12_21_000100 ausführen.');
        }
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return null;
        }
        $accessId = strtolower($accessId);
        $now = CarbonImmutable::now('UTC');
        $code = self::random(self::ACCESS_CODE_LENGTH - 1);
        $code .= self::checkCharacter($code);

        $issued = DB::transaction(function () use ($organizationId, $accessId, $channel, $code, $now): bool {
            $access = DB::table(self::ACCESSES)->where('id', $accessId)->where('organization_id', $organizationId)->lockForUpdate()->first();
            if (! $access instanceof stdClass || $access->revoked_at !== null || (string) $access->expires_at <= self::stamp($now)
                || self::excluded($access->function_role !== null ? (string) $access->function_role : null)) {
                return false;
            }
            if ($channel === $access->link_channel || $access->function_role === null || (bool) $access->single_use) {
                throw new InvalidArgumentException('Ein Zugangscode braucht einen anderen Kanal als der Link, eine Funktionsrolle und einen mehrfach nutzbaren Zugang (E44, E71).');
            }
            DB::table(self::CODES)->where('guest_access_id', $accessId)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::SESSIONS)->where('guest_access_id', $accessId)->whereNull('ended_at')
                ->update(['ended_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::ACCESSES)->where('id', $accessId)
                ->update(['session_version' => DB::raw('"session_version" + 1'), 'failed_attempts' => 0, 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'guest_access_id' => $accessId,
                'code_hash' => self::codeHash($accessId, $code),
                'channel' => $channel,
                'reusable' => true,
                'expires_at' => (string) $access->expires_at,
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);

            return true;
        });
        if (! $issued) {
            return null;
        }
        self::log('guest_access.code_issued', $organizationId, $accessId, ['channel' => $channel, 'on_demand' => 'no', 'reusable' => 'yes'], $actor);

        return $code;
    }

    /**
     * Link tauschen (F145 a), z. B. wenn er verloren ging oder in falsche Hände kam: Es entsteht ein neuer Link, der
     * alte gilt sofort nicht mehr. Der Zugangscode aus dem Brief bleibt gültig; offene Einmalcodes und laufende Sitzungen
     * enden. Auch bei gesperrtem Zugang möglich; die Sperre bleibt, bis die Verwaltung entsperrt. Liefert null, wenn der
     * Zugang widerrufen, abgelaufen, verbraucht, unbekannt oder nach E80 ausgenommen ist.
     *
     * @param  string  $linkChannel  Kanal, über den das Modul den neuen Link zustellt; nie der Kanal des Zugangscodes
     * @return string|null der einzige Klartext des neuen Links
     */
    public static function replaceLink(string $organizationId, string $accessId, string $linkChannel, ?Actor $actor = null): ?string
    {
        self::assertEnabled();
        self::assertChannel($linkChannel);
        $token = self::TOKEN_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $replaced = self::renew($organizationId, $accessId, function (stdClass $access, ?stdClass $letter) use ($linkChannel, $token): array {
            if ($letter !== null && $letter->channel === $linkChannel) {
                throw new InvalidArgumentException('Der Link geht nie über den Kanal des Zugangscodes (E44, E71).');
            }

            return ['token_hash' => self::tokenHash($token), 'link_channel' => $linkChannel];
        }, false);
        if (! $replaced) {
            return null;
        }
        self::log('guest_access.link_replaced', strtolower($organizationId), strtolower($accessId), ['channel' => $linkChannel], $actor);

        return $token;
    }

    /**
     * Auf Wunsch der Eltern auf den Zugang ohne Brief umstellen (Architektur RO21 c, E103 g): Der Zugangscode verfällt,
     * danach gilt allein der Einmalcode auf Anforderung an die bestätigte Adresse ({@see requestCode()}, E70). Offene
     * Codes und laufende Sitzungen enden. Zurück geht es mit {@see accessCode()}. false, wenn kein Zugangscode gilt.
     */
    public static function endAccessCode(string $organizationId, string $accessId, ?Actor $actor = null): bool
    {
        self::assertEnabled();
        if (! self::renew($organizationId, $accessId, fn (stdClass $access, ?stdClass $letter): ?array => $letter === null ? null : ['code_on_demand' => true], true)) {
            return false;
        }
        self::log('guest_access.access_code_ended', strtolower($organizationId), strtolower($accessId), [], $actor);

        return true;
    }

    /**
     * Zugang ändern: offene Codes und laufende Sitzungen enden, Fehlversuche beginnen bei null.
     *
     * @param  Closure(stdClass, ?stdClass): ?array<string, mixed>  $values  neue Werte des Zugangs; null = nichts tun
     */
    private static function renew(string $organizationId, string $accessId, Closure $values, bool $withLetter): bool
    {
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return false;
        }
        $accessId = strtolower($accessId);
        $now = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($organizationId, $accessId, $values, $withLetter, $now): bool {
            $access = DB::table(self::ACCESSES)->where('id', $accessId)->where('organization_id', $organizationId)->lockForUpdate()->first();
            if (! $access instanceof stdClass || ! self::usable((object) (['locked_at' => null] + (array) $access), $now)) {
                return false;
            }
            $new = $values($access, self::letter($accessId, $now));
            if ($new === null) {
                return false;
            }
            DB::table(self::CODES)->where('guest_access_id', $accessId)->whereNull('consumed_at')->where('expires_at', '>', self::stamp($now))
                ->when(! $withLetter, fn (Builder $q) => $q->where('reusable', false))
                ->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::SESSIONS)->where('guest_access_id', $accessId)->whereNull('ended_at')
                ->update(['ended_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::ACCESSES)->where('id', $accessId)
                ->update($new + ['session_version' => DB::raw('"session_version" + 1'), 'failed_attempts' => 0, 'updated_at' => self::stamp($now)]);

            return true;
        });
    }

    /**
     * Tippfehler im Zugangscode (F145 f): true, wenn Länge, Zeichen oder Prüfzeichen nicht stimmen. Damit meldet die
     * Seite einen Vertipper sofort, ohne Fehlversuch. Das Prüfzeichen ist öffentlich berechenbar und sagt nicht, ob der
     * Code gilt; es erkennt jedes einzelne falsche Zeichen und fast alle vertauschten Nachbarn.
     */
    public static function typo(string $accessCode): bool
    {
        $code = self::normalize($accessCode);

        return strlen($code) !== self::ACCESS_CODE_LENGTH || strspn($code, self::CODE_ALPHABET) !== self::ACCESS_CODE_LENGTH
            || self::checkCharacter(substr($code, 0, -1)) !== substr($code, -1);
    }

    /** Prüfzeichen nach Luhn, Modulo 32 über {@see CODE_ALPHABET}. */
    private static function checkCharacter(string $code): string
    {
        $base = strlen(self::CODE_ALPHABET);
        $sum = 0;
        foreach (array_reverse(str_split($code)) as $position => $character) {
            $value = (int) strpos(self::CODE_ALPHABET, $character) * ($position % 2 === 0 ? 2 : 1);
            $sum += intdiv($value, $base) + $value % $base;
        }

        return self::CODE_ALPHABET[($base - $sum % $base) % $base];
    }

    /**
     * Schritt 1 der Anmeldung mit Zugangscode (E103): Link und Zugangscode prüfen und erst dann einen Einmalcode für
     * den zweiten Kanal ausstellen. Das Modul gibt `code_id` in den Versandauftrag ({@see draw()}) und hält `challenge` nur in
     * seiner Serversitzung; {@see redeem()} verlangt beide. Ein falscher Zugangscode zählt als Fehlversuch und sperrt
     * nach `lock_after` den Zugang; ein Tippfehler ({@see typo()}) zählt nicht. Liefert null bei jedem Fehler, ohne Unterschied, auch wenn die Grenzen
     * `code_interval` und `codes_per_day` greifen; das Modul antwortet in jedem Fall gleich.
     *
     * @param  string  $channel  Kanal des Einmalcodes ({@see SECOND_FACTOR_CHANNELS}); nie der Brief und nie der Kanal
     *                           des Zugangscodes
     * @return array{id: string, organization_id: string, code_id: string, challenge: string}|null `code_id` für {@see draw()}
     *
     * @throws InvalidArgumentException wenn der Kanal nicht zulässig ist (Fehler des Moduls)
     */
    public static function verifyAccessCode(string $token, string $accessCode, string $channel): ?array
    {
        if (! self::enabled() || ! SecurityLog::installed() || ! self::secondFactorInstalled()) {
            return null;
        }
        if (! in_array($channel, self::SECOND_FACTOR_CHANNELS, true)) {
            throw new InvalidArgumentException('Der Einmalcode zum Zugangscode geht nie per Brief (E103); zulässig: '.implode(', ', self::SECOND_FACTOR_CHANNELS).'.');
        }
        $now = CarbonImmutable::now('UTC');
        $accessCode = self::normalize($accessCode);
        $access = str_starts_with($token, self::TOKEN_PREFIX) && strlen($token) <= 100
            ? DB::table(self::ACCESSES)->where('token_hash', self::tokenHash($token))->first()
            : null;
        if (! $access instanceof stdClass || ! self::usable($access, $now)) {
            self::codeHash('00000000-0000-0000-0000-000000000000', $accessCode);   // Hash auch hier rechnen

            return null;
        }
        if (self::typo($accessCode)) {
            return null;   // Tippfehler: nie ein gültiger Zugangscode, darum kein Fehlversuch (F145 f)
        }
        $letter = self::letter((string) $access->id, $now);
        // Kanal vor dem Vergleich prüfen: Die Antwort verrät nie, ob der Zugangscode stimmt
        if ($letter !== null && $channel === $letter->channel) {
            throw new InvalidArgumentException('Der Einmalcode geht nie über den Kanal des Zugangscodes (E103).');
        }
        if ($letter === null || ! hash_equals((string) $letter->code_hash, self::codeHash((string) $access->id, $accessCode))) {
            if ($letter === null) {
                self::codeHash((string) $access->id, $accessCode);
            }
            self::failed($access, $now);

            return null;
        }

        $codeId = (string) Str::uuid7();
        $challenge = self::challenge();
        $issued = DB::transaction(function () use ($access, $letter, $channel, $codeId, $challenge, $now): bool {
            $row = DB::table(self::ACCESSES)->where('id', $access->id)->lockForUpdate()->first();
            if (! $row instanceof stdClass || ! self::usable($row, $now)
                || ! DB::table(self::CODES)->where('id', $letter->id)->where('expires_at', '>', self::stamp($now))->exists()) {
                return false;
            }
            $recent = DB::table(self::CODES)->where('guest_access_id', $access->id)->where('reusable', false);
            if ((clone $recent)->where('created_at', '>', self::stamp($now->subSeconds(self::setting((string) $access->purpose, 'code_interval', 60))))->exists()
                || (clone $recent)->where('created_at', '>', self::stamp($now->subDay()))->count() >= self::setting((string) $access->purpose, 'codes_per_day', 10)) {
                return false;
            }
            DB::table(self::CODES)->where('guest_access_id', $access->id)->where('reusable', false)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => $codeId,
                'organization_id' => $access->organization_id,
                'guest_access_id' => $access->id,
                'code_hash' => self::undrawn(),
                'channel' => $channel,
                'reusable' => false,
                'challenge_hash' => self::challengeHash($challenge),
                'expires_at' => self::stamp($now->addSeconds(min(self::setting((string) $access->purpose, 'code_ttl', 600), self::ON_DEMAND_TTL))),
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);

            return true;
        });
        if (! $issued) {
            return null;
        }
        self::log('guest_access.code_issued', (string) $access->organization_id, (string) $access->id, ['channel' => $channel, 'on_demand' => 'yes', 'second_factor' => 'yes']);

        return ['id' => (string) $access->id, 'organization_id' => (string) $access->organization_id, 'code_id' => $codeId, 'challenge' => $challenge];
    }

    /**
     * Einmalcode auf Anforderung in der laufenden Anmeldung (E70): Wer den Link vorweist, löst einen Code aus, den
     * das Modul an die hinterlegte Adresse zustellt ({@see draw()}). Nur dann darf der Code über denselben Kanal gehen wie der Link;
     * er gilt höchstens {@see ON_DEMAND_TTL} Sekunden. Nur für Zugänge, die mit `$codeOnDemand` ausgestellt sind. Eine reine Bestätigung ohne Funktionsrolle (E54) braucht
     * immer zwei Kanäle. Liefert null, wenn der Link nicht nutzbar ist oder die Grenzen von {@see code()} greifen;
     * das Modul antwortet in jedem Fall gleich.
     *
     * @param  string  $channel  {@see SECOND_FACTOR_CHANNELS}: E-Mail oder SMS
     * @return array{id: string, organization_id: string, code_id: string, challenge: string}|null `code_id` für den
     *                                                                                             Versandauftrag, `challenge` nur in die Serversitzung, {@see redeem()} verlangt sie
     */
    public static function requestCode(string $token, string $channel): ?array
    {
        if (! self::enabled() || ! SecurityLog::installed() || ! self::secondFactorInstalled()) {
            return null;
        }
        if (! in_array($channel, self::SECOND_FACTOR_CHANNELS, true)) {
            throw new InvalidArgumentException('Ein Einmalcode auf Anforderung geht per '.implode(' oder ', self::SECOND_FACTOR_CHANNELS).' hinaus (E70).');
        }
        if (! str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) > 100) {
            return null;
        }
        $hash = self::tokenHash($token);

        $issued = self::newCode(fn () => DB::table(self::ACCESSES)->where('token_hash', $hash), $channel, true);

        return $issued === null ? null : ['id' => $issued['id'], 'organization_id' => $issued['organization_id'], 'code_id' => $issued['code_id'], 'challenge' => $issued['challenge']];
    }

    /**
     * Einmalcode erst beim Senden erzeugen (F145 c): Der Versandauftrag ruft dies mit der `code_id` aus
     * {@see requestCode()} oder {@see verifyAccessCode()} auf und verschickt den Klartext sofort. Jeder Aufruf erzeugt
     * einen neuen Code und macht den vorigen ungültig; so bleibt ein wiederholter Versandauftrag möglich. Die Gültigkeit
     * läuft ab der Anforderung. Liefert null, wenn der Code ersetzt, eingelöst oder abgelaufen ist oder der Zugang nicht
     * mehr nutzbar ist; dann verschickt das Modul nichts.
     *
     * @return string|null der einzige Klartext des Codes
     */
    public static function draw(string $codeId): ?string
    {
        if (! self::enabled() || ! Str::isUuid($codeId) || ! self::secondFactorInstalled()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $open = fn (): Builder => DB::table(self::CODES)->where('id', strtolower($codeId))->where('reusable', false)->whereNull('consumed_at')
            ->whereNotNull('challenge_hash')->whereIn('channel', self::SECOND_FACTOR_CHANNELS)->where('expires_at', '>', self::stamp($now));
        $accessId = $open()->value('guest_access_id');
        $access = is_string($accessId) ? DB::table(self::ACCESSES)->where('id', $accessId)->first() : null;
        if (! $access instanceof stdClass || ! self::usable($access, $now)) {
            return null;
        }
        $code = self::random(self::CODE_LENGTH);

        return $open()->update(['code_hash' => self::codeHash((string) $access->id, $code), 'updated_at' => self::stamp($now)]) === 1 ? $code : null;
    }

    /**
     * @param  Closure(): Builder  $find
     * @return array{id: string, organization_id: string, code_id: string, code: string, challenge: string}|null
     */
    private static function newCode(Closure $find, string $channel, bool $onDemand, ?Actor $actor = null): ?array
    {
        $now = CarbonImmutable::now('UTC');
        $code = self::random(self::CODE_LENGTH);
        $codeId = (string) Str::uuid7();
        $challenge = self::challenge();

        // Zeile des Zugangs sperren: Zwei gleichzeitige Anfragen können die Grenzen nicht umgehen
        $access = DB::transaction(function () use ($find, $channel, $onDemand, $code, $codeId, $challenge, $now): ?stdClass {
            $access = $find()->lockForUpdate()->first();
            if (! $access instanceof stdClass || ! self::usable($access, $now)) {
                return null;
            }
            if ($onDemand && ! (bool) $access->code_on_demand) {
                return null;
            }
            $sameChannel = $channel === $access->link_channel;
            if ($sameChannel && ! ($onDemand && $access->function_role !== null)) {
                if ($onDemand) {
                    return null;
                }
                throw new InvalidArgumentException('Link und Code gehen über verschiedene Kanäle; derselbe Kanal nur auf Anforderung in der laufenden Anmeldung (E44, E70).');
            }
            $recent = DB::table(self::CODES)->where('guest_access_id', $access->id);
            // Solange ein Zugangscode gilt, gibt es keine Einmalcodes: Wer nur den Link hat, kann ihn nicht verdrängen
            if ((clone $recent)->where('reusable', true)->where('expires_at', '>', self::stamp($now))->exists()) {
                return null;
            }
            if ((clone $recent)->where('created_at', '>', self::stamp($now->subSeconds(self::setting((string) $access->purpose, 'code_interval', 60))))->exists()
                || (clone $recent)->where('created_at', '>', self::stamp($now->subDay()))->count() >= self::setting((string) $access->purpose, 'codes_per_day', 10)) {
                return null;
            }
            $ttl = self::setting((string) $access->purpose, 'code_ttl', 600);
            DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => $codeId,
                'organization_id' => $access->organization_id,
                'guest_access_id' => $access->id,
                'code_hash' => $onDemand ? self::undrawn() : self::codeHash((string) $access->id, $code),
                'channel' => $channel,
                'reusable' => false,
                ...($onDemand ? ['challenge_hash' => self::challengeHash($challenge)] : []),
                'expires_at' => self::stamp($now->addSeconds($sameChannel ? min($ttl, self::ON_DEMAND_TTL) : $ttl)),
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);

            return $access;
        });
        if ($access === null) {
            return null;
        }
        self::log('guest_access.code_issued', (string) $access->organization_id, (string) $access->id, ['channel' => $channel, 'on_demand' => $onDemand ? 'yes' : 'no'], $actor);

        return ['id' => (string) $access->id, 'organization_id' => (string) $access->organization_id, 'code_id' => $codeId, 'code' => $code, 'challenge' => $challenge];
    }

    /**
     * Link und Code einlösen und eine Sitzung beginnen. Jeder Fehler liefert null, ohne Unterschied nach aussen:
     * unbekannter, abgelaufener, widerrufener oder gesperrter Link, falscher, verbrauchter oder abgelaufener Code.
     * Das Modul begrenzt zusätzlich die Anfragen je Adresse (Rate-Limit). Fehlversuche mit einem unbekannten oder
     * nicht mehr nutzbaren Link zählen nicht und werden hier nicht protokolliert. Die Antwortzeit ist nicht in allen
     * Fällen gleich (ein Erfolg schreibt mehr); der Link selbst ist mit 256 Bit nicht zu erraten.
     *
     * Gilt für den Zugang ein Zugangscode (E71), löst nur der Einmalcode aus {@see verifyAccessCode()} zusammen mit
     * dessen `challenge` eine Sitzung aus (E103). Dasselbe gilt für einen Code auf Anforderung ({@see requestCode()}).
     *
     * Gezählt wird ein falscher Code nur mit der passenden Bestätigung aus der begonnenen Anmeldung oder gegen einen Code
     * der Verwaltung ({@see code()}). Ein Versuch ohne offenen Code oder ohne passende Bestätigung kann nie gelingen; er
     * steht im Protokoll, sperrt den Zugang aber nicht (E103 c, F145 d).
     *
     * @param  string|null  $challenge  Bestätigung aus {@see verifyAccessCode()} oder {@see requestCode()}
     *
     * @throws LogicException wenn der Schlüssel für die Hashes fehlt (Fehler der Einrichtung)
     */
    public static function redeem(string $token, string $code, ?string $challenge = null): ?GuestSession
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

        // E103: Gilt ein Zugangscode, zählt nur der Einmalcode aus verifyAccessCode(), nie der Zugangscode selbst
        $letter = self::letter((string) $access->id, $now);
        if ($letter !== null && ! self::secondFactorInstalled()) {
            return null;   // E103 d: ohne Migration nie der Zugangscode allein
        }
        $open = DB::table(self::CODES)->where('guest_access_id', $access->id)->whereNull('consumed_at')
            ->where('expires_at', '>', self::stamp($now))->where('reusable', false);
        if ($letter !== null) {
            $open->whereNotNull('challenge_hash')->whereIn('channel', self::SECOND_FACTOR_CHANNELS);
        }
        $current = $open->orderByDesc('created_at')->orderByDesc('id')->first();
        $expected = $current->challenge_hash ?? null;
        // E103 c, F145 d: Ohne offenen Code oder ohne passende Bestätigung gelingt kein Versuch; er zählt darum nicht
        if ($current === null || ($expected !== null && ($challenge === null || strlen($challenge) > 100
            || ! hash_equals((string) $expected, self::challengeHash($challenge))))) {
            self::codeHash((string) $access->id, $code);
            self::log('guest_access.failed', (string) $access->organization_id, (string) $access->id, ['counted' => 'no']);

            return null;
        }
        // Versuch zuerst zählen, atomar: Parallele Anfragen können die Grenze je Einmalcode nicht überschreiten
        $counted = DB::table(self::CODES)->where('id', $current->id)->whereNull('consumed_at')
            ->where('attempts', '<', self::setting((string) $access->purpose, 'code_attempts', 5))->increment('attempts', 1, ['updated_at' => self::stamp($now)]);
        if ($counted !== 1 || ! hash_equals((string) $current->code_hash, self::codeHash((string) $access->id, $code))) {
            self::failed($access, $now);

            return null;
        }

        return self::start($access, $current, $letter, $now, $letter !== null ? ['second_factor' => 'yes'] : []);
    }

    /**
     * Ausnahme für Eltern ohne E-Mail und SMS (E103 f, Entscheid 21.12.2026): Die Verwaltung erzeugt bei Bedarf einen
     * Einmalcode und übergibt ihn persönlich oder am Telefon. Nur für Zugänge mit gültigem Zugangscode; nie für den
     * Kanal des Zugangscodes; gilt höchstens `code_ttl` Sekunden und einmal; ältere offene Einmalcodes verfallen. Die
     * Eltern lösen ihn nur zusammen mit dem Zugangscode ein ({@see redeemHandover()}). Liefert null, wenn der Zugang
     * nicht nutzbar ist, kein Zugangscode gilt oder die Grenzen `code_interval` und `codes_per_day` greifen.
     *
     * @param  string  $channel  {@see HANDOVER_CHANNELS}: persönlich oder Telefon
     * @return string|null der einzige Klartext des Codes
     */
    public static function handoverCode(string $organizationId, string $accessId, string $channel, ?Actor $actor = null): ?string
    {
        self::assertEnabled();
        if (! in_array($channel, self::HANDOVER_CHANNELS, true)) {
            throw new InvalidArgumentException('Ein Einmalcode der Verwaltung zum Zugangscode geht nur persönlich oder am Telefon (E103 f).');
        }
        if (! self::secondFactorInstalled()) {
            return null;
        }
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId)) {
            return null;
        }
        $accessId = strtolower($accessId);
        $now = CarbonImmutable::now('UTC');
        $code = self::random(self::CODE_LENGTH);

        $issued = DB::transaction(function () use ($organizationId, $accessId, $channel, $code, $now): bool {
            $access = DB::table(self::ACCESSES)->where('id', $accessId)->where('organization_id', $organizationId)->lockForUpdate()->first();
            if (! $access instanceof stdClass || ! self::usable($access, $now)) {
                return false;
            }
            $letter = self::letter($accessId, $now);
            if ($letter === null) {
                return false;
            }
            if ($channel === $letter->channel) {
                throw new InvalidArgumentException('Der Einmalcode geht nie über den Kanal des Zugangscodes (E103).');
            }
            $recent = DB::table(self::CODES)->where('guest_access_id', $accessId)->where('reusable', false);
            if ((clone $recent)->where('created_at', '>', self::stamp($now->subSeconds(self::setting((string) $access->purpose, 'code_interval', 60))))->exists()
                || (clone $recent)->where('created_at', '>', self::stamp($now->subDay()))->count() >= self::setting((string) $access->purpose, 'codes_per_day', 10)) {
                return false;
            }
            DB::table(self::CODES)->where('guest_access_id', $accessId)->where('reusable', false)->whereNull('consumed_at')
                ->where('expires_at', '>', self::stamp($now))->update(['expires_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
            DB::table(self::CODES)->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organizationId,
                'guest_access_id' => $accessId,
                'code_hash' => self::codeHash($accessId, $code),
                'channel' => $channel,
                'reusable' => false,
                // Bestätigung, die niemand kennt: Über redeem() lässt sich dieser Code nie einlösen
                'challenge_hash' => self::challengeHash(bin2hex(random_bytes(32))),
                'expires_at' => self::stamp($now->addSeconds(self::setting((string) $access->purpose, 'code_ttl', 600))),
                'attempts' => 0,
                'created_at' => self::stamp($now),
                'updated_at' => self::stamp($now),
            ]);

            return true;
        });
        if (! $issued) {
            return null;
        }
        self::log('guest_access.code_issued', $organizationId, $accessId, ['channel' => $channel, 'on_demand' => 'no', 'second_factor' => 'yes', 'handover' => 'yes'], $actor);

        return $code;
    }

    /**
     * Sitzung mit Zugangscode und dem übergebenen Einmalcode der Verwaltung ({@see handoverCode()}, E103 f). Beide
     * Codes müssen stimmen; jeder Fehler zählt als Fehlversuch und liefert null, ohne Unterschied.
     */
    public static function redeemHandover(string $token, string $accessCode, string $code): ?GuestSession
    {
        if (! self::enabled() || ! SecurityLog::installed() || ! self::secondFactorInstalled()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $accessCode = self::normalize($accessCode);
        $code = self::normalize($code);
        $access = str_starts_with($token, self::TOKEN_PREFIX) && strlen($token) <= 100
            ? DB::table(self::ACCESSES)->where('token_hash', self::tokenHash($token))->first()
            : null;
        if (! $access instanceof stdClass || ! self::usable($access, $now)) {
            self::codeHash('00000000-0000-0000-0000-000000000000', $code);

            return null;
        }
        if (self::typo($accessCode)) {
            return null;   // Tippfehler: kein Fehlversuch (F145 f)
        }
        $letter = self::letter((string) $access->id, $now);
        $current = DB::table(self::CODES)->where('guest_access_id', $access->id)->where('reusable', false)->whereNull('consumed_at')
            ->where('expires_at', '>', self::stamp($now))->whereIn('channel', self::HANDOVER_CHANNELS)->whereNotNull('challenge_hash')
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        $letterOk = $letter !== null && hash_equals((string) $letter->code_hash, self::codeHash((string) $access->id, $accessCode));
        if ($current === null) {
            self::codeHash((string) $access->id, $code);
            self::failed($access, $now);

            return null;
        }
        $counted = DB::table(self::CODES)->where('id', $current->id)->whereNull('consumed_at')
            ->where('attempts', '<', self::setting((string) $access->purpose, 'code_attempts', 5))->increment('attempts', 1, ['updated_at' => self::stamp($now)]);
        if ($counted !== 1 || ! $letterOk || ! hash_equals((string) $current->code_hash, self::codeHash((string) $access->id, $code))) {
            self::failed($access, $now);

            return null;
        }

        return self::start($access, $current, $letter, $now, ['second_factor' => 'yes', 'handover' => 'yes']);
    }

    /**
     * Code verbrauchen und Sitzung beginnen.
     *
     * @param  array<string, string>  $details  zusätzliche Angaben für das Protokoll
     */
    private static function start(stdClass $access, stdClass $current, ?stdClass $letter, CarbonImmutable $now, array $details): ?GuestSession
    {
        // Einmalcode atomar verbrauchen: Von zwei gleichzeitigen Anfragen mit demselben Code gewinnt genau eine.
        // Verbrauch, Zugang und Sitzung in einer Transaktion: Misslingt die Sitzung, ist der Code nicht verbrannt.
        // Beim Zugangscode (E103) muss dieser bis zuletzt gelten: Ein neuer Zugangscode macht den Schritt ungültig.
        $sid = (string) Str::uuid7();
        $started = DB::transaction(function () use ($access, $current, $letter, $now, $sid): bool {
            if ($letter !== null && ! DB::table(self::CODES)->where('id', $letter->id)->where('expires_at', '>', self::stamp($now))->exists()) {
                return false;
            }
            $open = DB::table(self::CODES)->where('id', $current->id)->where('code_hash', $current->code_hash)->whereNull('consumed_at')->where('expires_at', '>', self::stamp($now));
            if ($open->update(['consumed_at' => self::stamp($now), 'updated_at' => self::stamp($now)]) !== 1) {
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
            $expires = $now->addSeconds(self::setting((string) $access->purpose, 'session_max', 14400));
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
        self::log('guest_access.redeemed', (string) $access->organization_id, (string) $access->id, ['session_id' => $sid] + $details);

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
            || $idle > self::setting((string) $access->purpose, 'session_idle', 1800)
            || self::excluded($access->function_role !== null ? (string) $access->function_role : null)) {   // E80
            return null;
        }
        if ($idle >= 60) {
            DB::table(self::SESSIONS)->where('id', $session->id)->update(['last_seen_at' => self::stamp($now), 'updated_at' => self::stamp($now)]);
        }
        /** @var array<string, string> $scopes */
        $scopes = $access->scopes !== null ? json_decode((string) $access->scopes, true, flags: JSON_THROW_ON_ERROR) : [];
        request()->attributes->set(self::ACTIVE, true);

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
    public static function revoke(string $organizationId, string $accessId, ?Actor $actor = null): bool
    {
        return self::close($organizationId, $accessId, 'revoked_at', 'guest_access.revoked', $actor);
    }

    /** Alle offenen Zugänge eines Zwecks widerrufen, z. B. beim Abschluss eines Übertritts (R13). */
    public static function revokePurpose(string $organizationId, string $purpose, ?Actor $actor = null): int
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        $ids = DB::table(self::ACCESSES)->where('organization_id', $organizationId)->where('purpose', $purpose)
            ->whereNull('revoked_at')->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += self::revoke($organizationId, (string) $id, $actor) ? 1 : 0;
        }

        return $count;
    }

    /** Zugang sperren; laufende Sitzungen enden sofort. Entsperren nur mit {@see unlock()}. */
    public static function lock(string $organizationId, string $accessId, ?Actor $actor = null): bool
    {
        return self::close($organizationId, $accessId, 'locked_at', 'guest_access.locked', $actor);
    }

    /**
     * Sperre aufheben (Verwaltung): Fehlversuche zurück auf null; frühere Sitzungen bleiben beendet. Ein Zugangscode
     * (E71) gilt danach weiter; besteht der Verdacht, dass er bekannt wurde, stellt die Verwaltung einen neuen aus.
     */
    public static function unlock(string $organizationId, string $accessId, ?Actor $actor = null): bool
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        $now = self::stamp(CarbonImmutable::now('UTC'));
        if (! Str::isUuid($accessId) || DB::table(self::ACCESSES)->where('id', strtolower($accessId))->where('organization_id', $organizationId)
            ->whereNotNull('locked_at')->update(['locked_at' => null, 'failed_attempts' => 0, 'updated_at' => $now]) !== 1) {
            return false;
        }
        self::log('guest_access.unlocked', $organizationId, strtolower($accessId), [], $actor);

        return true;
    }

    /** Zugang samt Codes und Sitzungen sofort löschen (Löschung auf Verlangen). */
    public static function forget(string $organizationId, string $accessId, ?Actor $actor = null): bool
    {
        self::assertEnabled();
        $organizationId = self::organization($organizationId);
        if (! Str::isUuid($accessId) || ! DB::table(self::ACCESSES)->where('id', strtolower($accessId))->where('organization_id', $organizationId)->exists()) {
            return false;
        }
        self::delete([strtolower($accessId)]);
        self::log('guest_access.forgotten', $organizationId, strtolower($accessId), [], $actor);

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
     * Sitzungen werden nach `retention_days` gelöscht. Zugänge mit einer Rolle von Lernenden aus der Zeit vor E80
     * werden widerrufen; Funktionsrolle, Geltungsbereiche und Grundlage fallen sofort weg. Die Löschung wird als Zählung
     * vermerkt (E40).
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
        // E80: Bestand vor dem Entscheid nicht nur sperren, sondern auch die Angaben zum Kind entfernen (Datenminimierung)
        $excluded = DB::table(self::ACCESSES)->whereNull('revoked_at')->where(function (Builder $q): void {
            foreach (self::EXCLUDED_AREAS as $area) {
                $q->orWhere('function_role', 'like', $area.'.%')->orWhere('function_role', 'like', RoleCatalog::CUSTOM_PREFIX.'.'.$area.'.%');
            }
        })->update(['revoked_at' => self::stamp($now), 'function_role' => null, 'scopes' => null, 'basis' => null,
            'session_version' => DB::raw('"session_version" + 1'), 'updated_at' => self::stamp($now)]);
        if ($excluded > 0 && SecurityLog::installed()) {
            SecurityLog::record('guest_access.excluded_revoked', null, ['count' => $excluded]);
        }
        DB::table(self::ACCESSES)->where('expires_at', '<=', self::stamp($now))->whereNotNull('function_role')
            ->update(['function_role' => null, 'scopes' => null, 'basis' => null, 'updated_at' => self::stamp($now)]);
        $ids = [];
        foreach (DB::table(self::ACCESSES)->distinct()->pluck('purpose')->all() as $purpose) {
            $before = self::stamp($now->subDays(self::setting((string) $purpose, 'retention_days', 30)));
            $accesses = fn (): Builder => DB::table(self::ACCESSES)->where('purpose', $purpose);
            $ids = [...$ids, ...$accesses()->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('revoked_at', '<', $before))->pluck('id')->all()];
            DB::table(self::SESSIONS)->whereIn('guest_access_id', $accesses()->select('id'))
                ->where(fn ($q) => $q->where('expires_at', '<', $before)->orWhere('ended_at', '<', $before))->delete();
        }
        self::delete($ids);
        GuestStep::purge($now);
        GuestEntries::purge($now);
        if ($ids !== [] && SecurityLog::installed()) {
            SecurityLog::record('guest_access.purged', null, ['count' => count($ids)]);
        }

        return count($ids);
    }

    /** @param  array<array-key, mixed>  $ids */
    private static function delete(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (array_filter([GuestStep::TABLE => GuestStep::installed(), GuestEntries::TABLE => GuestEntries::installed()]) as $table => $installed) {
                DB::table($table)->whereIn('guest_access_id', $chunk)->delete();
            }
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

    private static function close(string $organizationId, string $accessId, string $column, string $action, ?Actor $actor): bool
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
        // Eine Sperre lässt den Zugangscode (E71) bestehen: Nach dem Entsperren gilt der Brief weiter
        DB::table(self::CODES)->where('guest_access_id', $accessId)->whereNull('consumed_at')->where('expires_at', '>', $now)
            ->when($column === 'locked_at', fn (Builder $q) => $q->where('reusable', false))
            ->update(['expires_at' => $now, 'updated_at' => $now]);
        self::log($action, $organizationId, $accessId, [], $actor);

        return true;
    }

    /**
     * Fehlversuch zählen und nach `lock_after` sperren.
     *
     * @internal auch für {@see GuestStep}
     */
    public static function failed(stdClass $access, CarbonImmutable $now): void
    {
        DB::table(self::ACCESSES)->where('id', $access->id)->increment('failed_attempts', 1, ['updated_at' => self::stamp($now)]);
        $over = DB::table(self::ACCESSES)->where('id', $access->id)->whereNull('locked_at')
            ->where('failed_attempts', '>=', self::setting((string) $access->purpose, 'lock_after', 10))->exists();
        self::log('guest_access.failed', (string) $access->organization_id, (string) $access->id);
        if ($over) {
            self::lock((string) $access->organization_id, (string) $access->id);
        }
    }

    /** @internal auch für {@see GuestStep} und {@see GuestEntries} */
    public static function usable(stdClass $access, CarbonImmutable $now): bool
    {
        return $access->revoked_at === null && $access->locked_at === null
            && (string) $access->expires_at > self::stamp($now)
            && ! self::excluded($access->function_role !== null ? (string) $access->function_role : null)   // E80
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

    /** @internal auch für {@see GuestStep} und {@see GuestEntries} */
    public static function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new LogicException('Der Zugang ohne Konto ist nicht eingeschaltet (eduksx.guest_access.enabled).');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Der Zugang ohne Konto braucht das Sicherheitsprotokoll (vendor:publish --tag=eduksx-security-migrations).');
        }
    }

    /** @internal auch für {@see GuestStep} und {@see GuestEntries} */
    public static function organization(string $organizationId): string
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Die Organisation ist eine UUID.');
        }

        return strtolower($organizationId);
    }

    private static function maxDays(string $purpose): int
    {
        return max(1, min(self::MAX_DAYS, self::setting($purpose, 'max_days', self::MAX_DAYS)));
    }

    /**
     * Einstellung für einen Zweck (F145 b): `purposes.<zweck>`, sonst der allgemeine Wert; nie über der Obergrenze.
     *
     * @internal für {@see GuestStep}
     */
    public static function setting(string $purpose, string $key, int $default): int
    {
        $purposes = config('eduksx.guest_access.purposes');   // Zwecke enthalten Punkte, darum kein Schlüssel in Punktschreibweise
        $own = is_array($purposes) && is_array($purposes[$purpose] ?? null) ? ($purposes[$purpose][$key] ?? null) : null;
        $value = is_numeric($own) && (int) $own > 0 ? $own : config('eduksx.guest_access.'.$key);

        $value = is_numeric($value) && (int) $value > 0 ? (int) $value : $default;

        if ($key === 'code_interval') {
            return max(self::MIN_INTERVAL, $value);
        }

        return isset(self::LIMITS[$key]) ? min($value, self::LIMITS[$key]) : $value;
    }

    /** Spalte für den Einmalcode zum Zugangscode angelegt (Migration 2026_12_21_000100, E103)? */
    public static function secondFactorInstalled(): bool
    {
        return Schema::hasColumn(self::CODES, 'challenge_hash');
    }

    /** Gültiger Zugangscode des Zugangs (E71) oder null. */
    private static function letter(string $accessId, CarbonImmutable $now): ?stdClass
    {
        $row = DB::table(self::CODES)->where('guest_access_id', $accessId)->where('reusable', true)->whereNull('consumed_at')
            ->where('expires_at', '>', self::stamp($now))->orderByDesc('created_at')->first();

        return $row instanceof stdClass ? $row : null;
    }

    private static function challenge(): string
    {
        return self::CHALLENGE_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Platzhalter, bis {@see draw()} den Code erzeugt: ein Hash über Zufall, zu dem es keinen Code gibt.
     *
     * @internal auch für {@see GuestStep}
     */
    public static function undrawn(): string
    {
        return hash('sha256', random_bytes(32));
    }

    private static function challengeHash(string $challenge): string
    {
        return hash('sha256', $challenge);
    }

    private static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @internal auch für {@see GuestStep} */
    public static function codeHash(string $accessId, string $code): string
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

    /** @internal auch für {@see GuestStep} */
    public static function random(int $length): string
    {
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return $code;
    }

    /** @internal auch für {@see GuestStep} und {@see GuestEntries} */
    public static function stamp(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s');
    }

    /** @param  array<string, string>  $details  nur IDs und Schlüssel, nie Link, Code oder Adresse */
    private static function log(string $action, string $organizationId, string $accessId, array $details = [], ?Actor $actor = null): void
    {
        SecurityLog::record($action, $organizationId, ['guest_access_id' => $accessId] + $details, null, $actor);
    }
}
