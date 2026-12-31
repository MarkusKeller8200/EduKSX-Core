<?php

namespace EduKSX\Core\Auth;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Security\Alerts;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Anmeldung aus einer ungewohnten Umgebung (#385, docs/KONZEPT-ROLLEN.md F140 i): Meldet sich ein Konto zum ersten Mal in einem
 * Browser oder aus einem Land an, erhält die Person eine Mail, höchstens eine je Tag. Die allererste Anmeldung löst nichts aus.
 *
 * - Der Browser trägt nur eine Zufallszahl in einem Cookie. Der Server speichert je Konto einen eigenen Prüfwert (HMAC) davon; dass zwei
 *   Personen denselben Computer nutzen, lässt sich daraus nicht erkennen.
 * - Vom Land speichert er nur den Code. Die IP-Adresse liest oder speichert der Baustein nicht: Das Land nennt der Server des Betriebs
 *   (`eduksx.alerts.country_header`, nur von einem vertrauten Proxy) oder {@see countryUsing()}. Es gibt keine Abfrage bei einem
 *   externen Dienst. Ohne Quelle zählt nur der Browser.
 * - Ein Merkmal verfällt spätestens 180 Tage nach der letzten Anmeldung; je Konto und Art bleiben höchstens 20.
 *
 * Bei Passkeys und bei einem Anbieter ausser EduKSX-Ident ruft der Core {@see succeeded()} auf; bei EduKSX-Ident meldet Ident selbst.
 * Module mit eigener Anmeldung rufen es nach vollständig geprüfter Anmeldung auf (Passwort und zweiter Faktor):
 *
 *     SignInEnvironment::succeeded($request, (string) $user->id);
 *
 * Tabelle: php artisan vendor:publish --tag=eduksx-sign-in-environment-migrations
 *
 * @experimental
 */
final class SignInEnvironment
{
    public const TABLE = 'auth_sign_in_marks';

    public const COOKIE = 'eduksx_browser';

    public const DAYS = 180;

    public const MAX = 20;

    private const PURPOSE = 'eduksx-sign-in-environment';

    private const ATTRIBUTE = 'eduksx.sign_in_environment';

    /** Kein Land: unbekannt (XX), Tor (T1). */
    private const NO_COUNTRY = ['XX', 'T1', 'ZZ'];

    /** @var (Closure(Request): ?string)|null */
    private static ?Closure $country = null;

    /**
     * Land der Anfrage selbst bestimmen, z. B. mit einer Liste auf dem eigenen Server; ISO-Code mit zwei Buchstaben oder null.
     *
     * @param  (Closure(Request): ?string)|null  $country
     */
    public static function countryUsing(?Closure $country): void
    {
        self::$country = $country;
    }

    public static function enabled(): bool
    {
        return Alerts::enabled() && config('eduksx.alerts.new_environment', true) === true;
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Gelungene Anmeldung melden. Ein Fehler hält die Anmeldung nie auf. */
    public static function succeeded(Request $request, string $accountId): void
    {
        if (! self::enabled() || $accountId === '' || strlen($accountId) > 64) {
            return;
        }
        Alerts::guarded(function () use ($request, $accountId): void {
            if (! self::installed()) {
                return;
            }
            $value = self::browser($request);
            $country = self::country($request);
            $id = strtolower($accountId);
            $new = DB::transaction(function () use ($id, $value, $country): bool {
                $known = DB::table(self::TABLE)->where('account_id', $id)->where('last_seen_month', '>=', self::oldest())->lockForUpdate()->get(['id', 'kind', 'mark']);
                $new = self::seen($id, 'browser', PseudonymousKey::all(self::PURPOSE, $id.'|'.$value), $known->where('kind', 'browser')->pluck('id', 'mark')->all());
                $newCountry = $country !== null && self::seen($id, 'country', [$country], $known->where('kind', 'country')->pluck('id', 'mark')->all());

                return $new || $newCountry;
            });
            if ($new) {
                SignInNotices::unfamiliar($id);
            }
        });
    }

    /** Merkmale löschen, deren letzte Anmeldung zu lange zurückliegt (täglich). */
    public static function prune(): int
    {
        return self::installed() ? DB::table(self::TABLE)->where('last_seen_month', '<', self::oldest())->delete() : 0;
    }

    /**
     * Was der Core zu einem Konto gespeichert hat, für ein Auskunftsbegehren der Person (IDG § 20): je Browser und Land der Monat der
     * letzten Anmeldung. Den Browser nennt er nicht, gespeichert ist nur ein Zufallswert.
     *
     * @return list<array{kind: string, country: string|null, last_seen_month: string}>
     */
    public static function describe(string $accountId): array
    {
        if (! self::installed()) {
            return [];
        }

        return array_values(DB::table(self::TABLE)->where('account_id', strtolower($accountId))->orderByDesc('last_seen_month')->orderBy('id')->get(['kind', 'mark', 'last_seen_month'])
            ->map(fn (object $row): array => ['kind' => (string) $row->kind, 'country' => $row->kind === 'country' ? (string) $row->mark : null, 'last_seen_month' => (string) $row->last_seen_month])->all());
    }

    /** Alle Merkmale eines Kontos löschen; `SecurityLog::forget()` ruft es auf. */
    public static function forgetAccount(string $accountId): int
    {
        return self::installed() ? DB::table(self::TABLE)->where('account_id', strtolower($accountId))->delete() : 0;
    }

    /**
     * Merkmal vermerken. Wahr, wenn es neu ist und das Konto schon andere derselben Art hat.
     *
     * @param  non-empty-list<string>  $marks  gültiger Wert zuerst, danach die Werte mit früheren App-Schlüsseln
     * @param  array<array-key, mixed>  $known  Merkmal → ID der Zeile
     */
    private static function seen(string $accountId, string $kind, array $marks, array $known): bool
    {
        $month = CarbonImmutable::now('UTC')->format('Y-m');
        foreach ($marks as $mark) {
            if (isset($known[$mark])) {
                DB::table(self::TABLE)->where('id', $known[$mark])->update(['mark' => $marks[0], 'last_seen_month' => $month]);

                return false;
            }
        }
        DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid7(), 'account_id' => $accountId, 'kind' => $kind, 'mark' => $marks[0], 'last_seen_month' => $month]);
        $keep = DB::table(self::TABLE)->where('account_id', $accountId)->where('kind', $kind)->orderByDesc('last_seen_month')->orderByDesc('id')->limit(self::MAX)->pluck('id');
        DB::table(self::TABLE)->where('account_id', $accountId)->where('kind', $kind)->whereNotIn('id', $keep)->delete();

        return $known !== [];
    }

    /** Ältester Monat, der noch gilt: Bekannt ist nur der Monat, deshalb zählen die 180 Tage ab seinem ersten Tag. */
    private static function oldest(): string
    {
        $limit = CarbonImmutable::now('UTC')->subDays(self::DAYS);

        return ($limit->day === 1 ? $limit : $limit->addMonthNoOverflow())->format('Y-m');
    }

    private static function browser(Request $request): string
    {
        $value = $request->attributes->get(self::ATTRIBUTE) ?? $request->cookie(self::COOKIE);
        if (! is_string($value) || preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            $value = bin2hex(random_bytes(32));
        }
        $request->attributes->set(self::ATTRIBUTE, $value);   // zweiter Aufruf in derselben Anfrage: derselbe Browser
        Cookie::queue(Cookie::make(self::COOKIE, $value, self::DAYS * 1440, null, null, null, true, false, 'lax'));

        return $value;
    }

    private static function country(Request $request): ?string
    {
        $header = config('eduksx.alerts.country_header');
        $code = match (true) {
            self::$country !== null => (self::$country)($request),
            is_string($header) && $header !== '' && $request->isFromTrustedProxy() => $request->headers->get($header),
            default => null,
        };
        $code = is_string($code) ? strtoupper(trim($code)) : '';

        return preg_match('/^[A-Z]{2}$/', $code) === 1 && ! in_array($code, self::NO_COUNTRY, true) ? $code : null;
    }
}
