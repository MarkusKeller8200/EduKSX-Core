<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sitzungen beenden, wenn der Anbieter eine Abmeldung meldet (Back-Channel-Logout, KONZEPT-ANMELDUNG §4, #415).
 *
 * Core kennt die Sitzungen des Moduls nicht und speichert auch keine Sitzungs-ID. Stattdessen hinterlässt eine Abmeldung
 * eine Marke, und jede über den Anbieter angemeldete Sitzung prüft bei ihrer nächsten Anfrage, ob es eine für sie gibt
 * (Middleware `EndFederatedSession`). Das geht mit jedem Sitzungsspeicher und auf mehreren Servern.
 *
 * - In Sitzung und Tabelle stehen `sid`, `sub` und `jti` nie im Klartext, nur als HMAC mit dem App-Schlüssel.
 * - Token mit `sid`: Es endet nur diese Sitzung. Sitzungen der Person ohne bekannte `sid` (der Anbieter nannte keine)
 *   enden dann mit, weil sie sich nicht unterscheiden lassen.
 * - Token nur mit `sub`: Alle Sitzungen der Person enden, deren ID-Token vor der Meldung ausgestellt wurde. Verglichen
 *   werden die Zeiten des Anbieters (`iat`), damit eine Meldung auch eine gerade laufende Anmeldung trifft.
 * - Grenze: Trifft die Meldung zwischen der Anmeldung beim Anbieter und dem Ausstellen des ID-Tokens ein (Sekunden), ist
 *   das Token jünger als die Abmeldung, und die Sitzung bleibt.
 * - Marken gelten {@see MAX_SESSION_SECONDS}. Eine über den Anbieter angemeldete Sitzung endet spätestens dann auch
 *   ohne Meldung, damit keine Sitzung ihre Marke überlebt.
 * - Eine Sitzung über den Anbieter ohne Kennzeichen (von vor dem Einschalten) gilt als beendet.
 * - Marken entstehen auch ohne Verknüpfung im Modul: Die Anmeldung kann gerade auf die Bestätigung des Kontos warten, oder
 *   die Verknüpfung wurde inzwischen gelöst.
 *
 * Grenze: Meldet das Modul Personen über «Angemeldet bleiben» neu an, kennt diese neue Sitzung den Anbieter nicht mehr.
 * Für Anmeldungen über den Anbieter gibt es deshalb kein «Angemeldet bleiben».
 *
 * @experimental
 */
final class FederatedSessions
{
    public const TABLE = 'federation_logout_marks';

    /** Schlüssel in der Sitzung: HMAC von `sid` und `sub`, Beginn. */
    public const SESSION = 'eduksx.federation.logout';

    /** Längste Dauer einer Sitzung über den Anbieter und Aufbewahrung der Marken (AN5: absolut höchstens 12 Stunden). */
    public const MAX_SESSION_SECONDS = 86400;

    /** So viele `sid` merkt sich eine Sitzung (jede Bestätigung beim Anbieter kann eine neue bringen). */
    private const MAX_SIDS = 5;

    private const PURPOSE = 'eduksx-federation-logout';

    /** Eingeschaltet mit `eduksx.federation.backchannel_logout` (Vorgabe aus). */
    public static function enabled(): bool
    {
        return Federation::enabled() && config('eduksx.federation.backchannel_logout', false) === true;
    }

    /**
     * Nach einer Anmeldung über den Anbieter: Sitzung für spätere Abmeldungen kennzeichnen. Ein eigener Abschluss
     * (`Federation::completeUsing()`) ruft das selbst auf, sonst erreicht die Abmeldung vom Anbieter seine Sitzungen nicht.
     *
     * @param  array<mixed>|null  $described  Angaben aus {@see describe()}, wenn die Anmeldung schon vorher begann
     */
    public static function begin(Request $request, Identity $identity, ?array $described = null): void
    {
        if (! self::enabled()) {
            return;
        }
        $request->session()->put(self::SESSION, (self::parse($described) ?? self::describe($identity)) + ['since' => CarbonImmutable::now()->getTimestamp()]);
    }

    /**
     * Woran sich eine Abmeldung dieser Identität erkennen lässt; nur HMAC-Werte und die Zeit des ID-Tokens.
     *
     * @return array{sids: list<string>, subject: string, at: int}
     */
    public static function describe(Identity $identity): array
    {
        return [
            'sids' => $identity->sid !== null ? [self::hash('sid', $identity->issuer, $identity->sid)] : [],
            'subject' => self::hash('sub', $identity->issuer, $identity->subject),
            'at' => $identity->issuedAt ?? CarbonImmutable::now()->getTimestamp(),
        ];
    }

    /** Nach einer Bestätigung beim Anbieter: Sie kann dort eine neue Sitzung eröffnet haben; beide gelten. */
    public static function extend(Request $request, Identity $identity): void
    {
        $data = self::data($request);
        if (! self::enabled() || $data === null || $identity->sid === null) {
            return;
        }
        // die erste (Anmeldung) bleibt immer dabei, dazu die neuesten
        $sids = array_values(array_unique([...$data['sids'], self::hash('sid', $identity->issuer, $identity->sid)]));
        $data['sids'] = count($sids) <= self::MAX_SIDS ? $sids : [$sids[0], ...array_slice($sids, 1 - self::MAX_SIDS)];
        $request->session()->put(self::SESSION, $data);
    }

    /** Hat der Anbieter diese Sitzung beendet, oder ist sie älter als die Marken? */
    public static function ended(Request $request): bool
    {
        if (! self::enabled() || ! $request->hasSession()) {
            return false;
        }
        $data = self::data($request);
        if ($data === null) {
            return $request->session()->has(Federation::SESSION_PROVIDER);
        }

        return CarbonImmutable::now()->getTimestamp() - $data['since'] >= self::MAX_SESSION_SECONDS || self::loggedOut($data);
    }

    /**
     * Hat der Anbieter die beschriebene Anmeldung ({@see describe()}) beendet? Unlesbare Angaben gelten als beendet.
     *
     * @param  array<mixed>  $described
     */
    public static function loggedOut(array $described): bool
    {
        $data = self::parse($described);
        if ($data === null) {
            return true;
        }
        $marks = DB::table(self::TABLE)->whereIn('key_hash', [...$data['sids'], $data['subject']])->where('expires_at', '>=', CarbonImmutable::now())->get(['kind', 'logged_out_at']);
        foreach ($marks as $mark) {
            // auch bei `sid` mit Zeitvergleich: Zitadel vergibt im selben Browser nach dem Abmelden wieder dieselbe
            $applies = in_array($mark->kind, ['sid', 'subject'], true) || ($mark->kind === 'subject_sid' && $data['sids'] === []);
            if ($applies && CarbonImmutable::parse((string) $mark->logged_out_at)->getTimestamp() >= $data['at']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Geprüftes Logout-Token verarbeiten; wirft `replayed`, wenn es schon gewirkt hat. Liefert die Konto-ID (null, wenn
     * das Modul die Person nicht kennt oder das Token nur `sid` nennt).
     */
    public static function receive(Provider $provider, LogoutToken $token): ?string
    {
        self::prune();

        return DB::transaction(function () use ($provider, $token): ?string {
            $now = CarbonImmutable::now();
            try {
                DB::transaction(fn () => self::insert('jti', self::hash('jti', $provider->issuer, $token->id), $now, $now->setTimestamp($token->expiresAt + IdTokenVerifier::leeway() + 1)));
            } catch (UniqueConstraintViolationException) {
                throw FederationFailed::because('replayed');
            }
            $accountId = $token->subject !== null ? IdentityLinks::accountForSubject($provider->issuer, $token->subject) : null;
            $loggedOut = $now->setTimestamp($token->issuedAt + 1);   // Zitadel stellt das Logout-Token eine Sekunde zurückdatiert aus
            $expires = $now->addSeconds(self::MAX_SESSION_SECONDS);
            if ($token->sid !== null) {
                self::mark('sid', self::hash('sid', $provider->issuer, $token->sid), $loggedOut, $expires);
            }
            if ($token->subject !== null) {
                self::mark($token->sid === null ? 'subject' : 'subject_sid', self::hash('sub', $provider->issuer, $token->subject), $loggedOut, $expires);
            }
            $accounts = Federation::accounts();
            if ($token->sid === null && $accountId !== null && $accounts instanceof EndsFederatedSessions) {
                $accounts->endingAllSessions($accountId);
            }

            return $accountId;
        });
    }

    /** Alle Sitzungen einer Identität beenden, deren Verknüpfung gelöst wurde (#453); wirkt nur eingeschaltet. */
    public static function endSubject(string $issuer, #[\SensitiveParameter] string $subject): void
    {
        if (self::enabled()) {
            $now = CarbonImmutable::now();
            self::mark('subject', self::hash('sub', $issuer, $subject), $now, $now->addSeconds(self::MAX_SESSION_SECONDS));
        }
    }

    /** Abgelaufene Zeilen entfernen; auch stündlich im Zeitplan, unabhängig vom Schalter. */
    public static function prune(): int
    {
        return DB::table(self::TABLE)->where('expires_at', '<', CarbonImmutable::now())->delete();
    }

    /** Marke setzen oder verlängern; eine verspätete ältere Meldung setzt die Zeiten nie zurück. */
    private static function mark(string $kind, string $hash, CarbonImmutable $loggedOut, CarbonImmutable $expiresAt): void
    {
        DB::table(self::TABLE)->insertOrIgnore(self::row($kind, $hash, $loggedOut, $expiresAt));
        foreach (['logged_out_at' => $loggedOut, 'expires_at' => $expiresAt] as $column => $value) {
            DB::table(self::TABLE)->where('kind', $kind)->where('key_hash', $hash)->where($column, '<', $value)->update([$column => $value]);
        }
    }

    private static function insert(string $kind, string $hash, CarbonImmutable $now, CarbonImmutable $expiresAt): void
    {
        DB::table(self::TABLE)->insert(self::row($kind, $hash, $now, $expiresAt));
    }

    /** @return array{id: string, kind: string, key_hash: string, logged_out_at: CarbonImmutable, expires_at: CarbonImmutable} */
    private static function row(string $kind, string $hash, CarbonImmutable $now, CarbonImmutable $expiresAt): array
    {
        return ['id' => (string) Str::uuid7(), 'kind' => $kind, 'key_hash' => $hash, 'logged_out_at' => $now, 'expires_at' => $expiresAt];
    }

    /** @return array{sids: list<string>, subject: string, at: int, since: int}|null */
    private static function data(Request $request): ?array
    {
        $stored = $request->hasSession() ? $request->session()->get(self::SESSION) : null;
        $data = self::parse($stored);

        return $data !== null && is_int($stored['since'] ?? null) ? $data + ['since' => $stored['since']] : null;
    }

    /** @return array{sids: list<string>, subject: string, at: int}|null */
    private static function parse(mixed $data): ?array
    {
        return is_array($data) && is_array($data['sids'] ?? null) && is_string($data['subject'] ?? null) && is_int($data['at'] ?? null)
            ? ['sids' => array_values(array_filter($data['sids'], 'is_string')), 'subject' => $data['subject'], 'at' => $data['at']]
            : null;
    }

    private static function hash(string $kind, string $issuer, #[\SensitiveParameter] string $value): string
    {
        return PseudonymousKey::of(self::PURPOSE, $kind."\n".$issuer."\n".$value);
    }
}
