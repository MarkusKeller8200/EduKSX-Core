<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\ProfileMail;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\RefreshesProfile;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Geänderte Namen und Adressen aus Ident nachführen (KONZEPT-ANMELDUNG FA9, #686). Nur mit {@see RefreshesProfile} und Angaben auf
 * Anforderung ({@see ProfileClaims::onDemand()}).
 *
 * 1. `ident.user.updated` nennt keine Werte und setzt beim Konto nur ein Merkmal ({@see mark()}).
 * 2. Nach der nächsten Anmeldung fordert der Core Name und Adresse in einer zweiten Anfrage an ({@see afterLogin()}), höchstens
 *    {@see MAX_ATTEMPTS}-mal und frühestens alle {@see RETRY_DAYS} Tage. Die Person ist dann schon angemeldet; ein Fehler ändert daran nichts.
 * 3. Weicht etwas ab, zeigt eine Seite bisher und neu. Erst {@see accept()} übernimmt. Die Werte liegen bis dahin verschlüsselt in der
 *    Sitzung, der Schlüssel dazu höchstens 10 Minuten im Cache: Danach liest sie niemand mehr, auch wenn die Sitzung weiterläuft.
 *
 * Eine neue Adresse verlangt einen frischen Faktor (FA4), ab Rang 2 zusätzlich die Prüfung durch die Kontoverwaltung (ZF11,
 * {@see releaseAddress()}). Sie dient erst nach {@see WAIT_DAYS} Tagen der Wiederherstellung ({@see mayRecover()}).
 *
 * @experimental seit #686
 */
final class ProfileRefresh
{
    public const TABLE = 'identity_profile_refreshes';

    public const EMAIL = 'email';

    public const NAME = 'name';

    public const MAX_ATTEMPTS = 3;

    public const RETRY_DAYS = 7;

    public const WAIT_DAYS = 7;

    /** So lange gilt die Prüfung durch die Kontoverwaltung, wie eine Freigabe nach VK4. */
    public const RELEASE_DAYS = 7;

    public const TTL = 600;

    /** Laufende zweite Anfrage: Griff, Konto, Ziel danach; keine Angaben zur Person. */
    public const SESSION = 'eduksx.federation.profile_refresh';

    /** Gelieferte Angaben bis zur Antwort der Person, verschlüsselt. */
    public const SESSION_OFFER = 'eduksx.federation.profile_offer';

    private const IDENT = 'ident';

    private const SELF = 'self';

    private const WITHDRAWN = 'withdrawn';

    public static function installed(): bool
    {
        return KnownTables::has(self::TABLE);
    }

    /** Führt dieses Modul Angaben aus Ident nach? */
    public static function enabled(): bool
    {
        return self::installed() && Federation::accounts() instanceof RefreshesProfile && self::provider() !== null;
    }

    /**
     * Angaben, die aus Ident stammen. Beim Anlegen nach der Hinweisseite merkt sich das der Core selbst; ein Modul ruft es nur einmal für
     * Konten auf, die es vorher aus Ident angelegt hat.
     *
     * @param  list<'name'|'email'>  $kinds
     */
    public static function fromIdent(string $accountId, array $kinds): void
    {
        self::origin($accountId, $kinds, self::IDENT);
    }

    /** @internal neues Konto nach der Hinweisseite: alle verlangten Angaben stammen aus Ident */
    public static function provisioned(string $accountId): void
    {
        self::fromIdent($accountId, array_values(array_unique(array_map(self::kind(...), ProfileClaims::accountClaims()))));
    }

    /**
     * Die Person oder die Kontoverwaltung pflegt diese Angaben ab jetzt im Modul: Der Core überschreibt sie nicht mehr.
     *
     * @param  list<'name'|'email'>  $kinds
     */
    public static function maintained(string $accountId, array $kinds): void
    {
        self::origin($accountId, $kinds, self::SELF);
    }

    /**
     * Ident meldet eine Änderung an diesem Konto. Gilt auch für ruhende und gesperrte Konten; abgearbeitet wird erst bei einer Anmeldung.
     *
     * @internal
     */
    public static function mark(string $accountId): void
    {
        self::row($accountId)->where(fn ($query) => $query->whereIn('name_origin', [self::IDENT])->orWhereIn('email_origin', [self::IDENT, self::WITHDRAWN]))
            ->where(fn ($query) => $query->whereNull('marked_at')->orWhere('attempts', '>=', self::MAX_ATTEMPTS))   // ein offenes Merkmal zählt weiter
            ->update(['marked_at' => now(), 'attempts' => 0]);   // `last_attempt_at` bleibt: auch dann frühestens nach 7 Tagen
    }

    /**
     * Zweite Anfrage nach einer gelungenen Anmeldung, wenn das Konto das Merkmal trägt; sonst die Antwort des Moduls.
     *
     * @internal
     */
    public static function afterLogin(Request $request, Provider $provider, string $accountId, Response $response): Response
    {
        if (! $response instanceof RedirectResponse || ! self::enabled() || $provider->key !== self::provider()?->key || StepUp::awaitsOwnFactor($request)) {
            return $response;
        }
        $due = DB::transaction(function () use ($accountId): bool {
            $row = self::row($accountId)->lockForUpdate()->first();
            if ($row === null || $row->marked_at === null || (int) $row->attempts >= self::MAX_ATTEMPTS || self::kinds($row) === []
                || ($row->last_attempt_at !== null && CarbonImmutable::parse((string) $row->last_attempt_at)->isAfter(now()->subDays(self::RETRY_DAYS)))) {
                return false;
            }
            self::row($accountId)->update(['attempts' => (int) $row->attempts + 1, 'last_attempt_at' => now()]);   // vorher: auch ein Abbruch zählt

            return true;
        });
        try {
            return $due ? self::ask($request, $provider, $accountId, $response->getTargetUrl()) : $response;
        } catch (FederationFailed) {
            return $response;
        }
    }

    /**
     * «Angaben aus Ident neu holen» auf der Kontoseite: ersetzt das Merkmal und zählt nicht als Versuch.
     *
     * @throws FederationFailed
     */
    public static function start(Request $request, string $to): Response
    {
        $accountId = Federation::currentAccount();
        $provider = self::provider();
        if ($accountId === null || $provider === null || ! self::available($accountId)) {
            throw FederationFailed::because('not_configured');
        }

        return self::ask($request, $provider, $accountId, $to);
    }

    /** Hat das Konto Angaben aus Ident, die sich neu holen lassen? Nur dann zeigt die Kontoseite den Weg. */
    public static function available(string $accountId): bool
    {
        $provider = self::enabled() ? self::provider() : null;
        $row = $provider !== null ? self::row($accountId)->first() : null;

        return $provider !== null && $row !== null && self::kinds($row) !== [] && IdentityLinks::linkedTo($provider->issuer, $accountId);
    }

    /** @throws FederationFailed */
    private static function ask(Request $request, Provider $provider, string $accountId, string $to): Response
    {
        $row = self::row($accountId)->first();
        $claims = $row === null ? [] : self::claims(self::kinds($row));
        if ($claims === []) {
            throw FederationFailed::because('not_configured');
        }
        self::close($request);
        $handle = Str::random(40);
        $url = AuthorizationRequest::startProfile($request, $provider, Discovery::metadata($provider), route('eduksx.federation.callback', ['provider' => $provider->key]),
            $claims, Federation::loginOnly($provider) ? null : IdentClaims::organization($request, $provider->key), $handle);
        $request->session()->put(self::SESSION, ['handle' => $handle, 'account' => $accountId, 'to' => $to, 'at' => CarbonImmutable::now()->getTimestamp()]);

        return redirect()->away($url);
    }

    /**
     * Antwort von Ident auswerten. Die Claims bleiben in dieser Anfrage; nur was abweicht, wartet verschlüsselt auf die Person.
     *
     * @internal
     *
     * @param  array<string, mixed>  $claims
     *
     * @throws FederationFailed
     */
    public static function receive(Request $request, string $handle, Identity $identity, #[\SensitiveParameter] array $claims): Response
    {
        $state = self::state($request);
        $accounts = Federation::accounts();
        if ($state === null || ! hash_equals($state['handle'], $handle) || ! $accounts instanceof RefreshesProfile || ! self::enabled()) {
            throw FederationFailed::because('account_offer_expired');
        }
        $accountId = $state['account'];
        if (IdentityLinks::accountFor($identity) !== $accountId) {
            throw FederationFailed::because('subject_mismatch');   // gemeinsam benutztes Gerät: nichts zeigen, nichts behalten
        }
        $account = $accounts->find($accountId) ?? throw FederationFailed::because('account_missing');
        $row = self::row($accountId)->first();
        $kinds = $row === null ? [] : self::kinds($row);
        $delivered = array_intersect_key(ProfileClaims::forAccount($claims), array_flip(self::claims($kinds)));
        $current = $accounts->accountProfile($account);
        $changes = [];
        foreach ($delivered as $claim => $value) {
            if ($value !== null && ! self::same($claim, $current[$claim] ?? null, $value)) {
                $changes[$claim] = $value;   // fehlt ein Name, bleibt der bisherige
            }
        }
        $asked = in_array('email', self::claims($kinds), true);   // was nicht angefordert ist, kann Ident auch nicht entziehen
        $withdrawn = $asked && ($delivered['email'] ?? null) === null && ($current['email'] ?? null) !== null;
        if ($asked) {
            self::confirmAddress($accountId, $row->email_origin ?? null, $withdrawn, isset($changes['email']));
        }
        $request->session()->forget(self::SESSION);
        if ($changes === []) {
            self::done($accountId);
            if (! $withdrawn) {
                return redirect($state['to'])->with('status', __('eduksx::auth.federation_profile_unchanged'));
            }
        }
        self::hold($request, $accountId, $state['to'], $changes, $withdrawn);

        return redirect()->route('eduksx.federation.profile');
    }

    /** Liefert Ident keine bestätigte Adresse mehr, dient die bisherige bis zur Klärung nicht mehr; kommt dieselbe wieder, gilt sie. */
    private static function confirmAddress(string $accountId, ?string $before, bool $withdrawn, bool $changed): void
    {
        $now = $withdrawn ? self::WITHDRAWN : ($changed ? $before : self::IDENT);
        if ($now !== $before && $now !== null) {
            self::row($accountId)->whereIn('email_origin', [self::IDENT, self::WITHDRAWN])->update(['email_origin' => $now]);
            self::log($withdrawn ? 'profile.address_withdrawn' : 'profile.address_confirmed', $accountId, ['email']);
        }
    }

    /**
     * Anfrage gescheitert oder abgewiesen: Die Person bleibt angemeldet und geht dorthin, wohin sie wollte.
     *
     * @internal
     */
    public static function failed(Request $request, FederationFailed $e): Response
    {
        $to = self::state($request)['to'] ?? (string) config('eduksx.step_up.home', '/');
        self::close($request);

        return redirect($to)->with('status', __($e->reason === 'subject_mismatch' ? 'eduksx::auth.federation_profile_other_account' : 'eduksx::auth.federation_profile_failed'));
    }

    /**
     * Was die Seite zeigt; null, wenn nichts (mehr) offen ist.
     *
     * @return array{changes: array<string, array{old: ?string, new: string}>, withdrawn: bool, address: 'none'|'factor'|'management'|'ready', correction: string}|null
     */
    public static function pending(Request $request): ?array
    {
        $offer = self::offer($request);
        $accounts = Federation::accounts();
        $account = $offer !== null && $accounts instanceof RefreshesProfile ? $accounts->find($offer['account']) : null;
        if ($offer === null || $account === null) {
            return null;
        }
        $current = $accounts->accountProfile($account);
        $changes = [];
        foreach ($offer['values'] as $claim => $value) {
            $changes[$claim] = ['old' => $current[$claim] ?? null, 'new' => $value];
        }

        return ['changes' => $changes, 'withdrawn' => $offer['withdrawn'], 'correction' => $accounts->profileCorrection($account),
            'address' => ! isset($changes['email']) ? 'none' : (! self::released($accounts, $account) ? 'management' : (StepUp::isFresh($request) ? 'ready' : 'factor'))];
    }

    /**
     * Übernehmen. Für eine neue Adresse führt der Weg zuerst zur Bestätigung mit dem zweiten Faktor; fehlt die Prüfung durch die
     * Kontoverwaltung, gelten nur die Namen, und das Merkmal bleibt.
     *
     * @throws FederationFailed
     */
    public static function accept(Request $request): Response
    {
        $offer = self::offer($request);
        $accounts = Federation::accounts();
        $account = $offer !== null && $accounts instanceof RefreshesProfile ? $accounts->find($offer['account']) : null;
        if ($offer === null || $account === null) {
            throw FederationFailed::because('account_offer_expired');
        }
        $values = $offer['values'];
        $waiting = false;
        if (isset($values['email'])) {
            $waiting = ! self::released($accounts, $account);
            if (! $waiting && ! StepUp::isFresh($request)) {
                $factor = self::factorPage($request);
                if ($factor === null) {
                    $waiting = true;
                } else {
                    $request->session()->put('url.intended', route('eduksx.federation.profile'));

                    return redirect($factor)->with('status', __('eduksx::auth.step_up_required'));
                }
            }
        }
        if ($waiting) {
            unset($values['email']);
        }
        $previous = self::save($accounts, $account, $offer['account'], $values, ! $waiting);
        if ($previous !== null) {
            ProfileMail::notify($previous, $accounts->profileCorrection($account), $offer['account']);
        }
        self::close($request);

        return redirect($offer['to'])->with('status', __($waiting ? 'eduksx::auth.federation_profile_address_waits' : 'eduksx::auth.federation_profile_saved'));
    }

    /** «Später»: nichts übernehmen; der Versuch ist schon gezählt. Gibt die Zieladresse zurück. */
    public static function later(Request $request): string
    {
        $to = self::offer($request)['to'] ?? (string) config('eduksx.step_up.home', '/');
        self::close($request);

        return $to;
    }

    /**
     * @param  array<string, string>  $values
     * @return string|null bisherige Adresse für die Nachricht, wenn eine neue an ihre Stelle trat
     */
    private static function save(RefreshesProfile $accounts, Authenticatable $account, string $accountId, #[\SensitiveParameter] array $values, bool $complete): ?string
    {
        return FederatedLogin::withoutValues($values, fn (): ?string => DB::transaction(function () use ($accounts, $account, $accountId, $values, $complete): ?string {
            $provider = self::provider();
            $row = self::row($accountId)->lockForUpdate()->first();
            if ($row === null || $provider === null || ! IdentityLinks::linkedTo($provider->issuer, $accountId)) {
                throw FederationFailed::because('account_offer_expired');   // inzwischen gelöst
            }
            $values = array_intersect_key($values, array_flip(self::claims(self::kinds($row))));   // inzwischen selbst gepflegt: bleibt
            if ($values === []) {
                return null;
            }
            $address = isset($values['email']);
            $previous = $address && $row->email_origin === self::IDENT ? ($accounts->accountProfile($account)['email'] ?? null) : null;
            $accounts->applyProfile($account, $values);
            if ($complete) {
                self::done($accountId);
            }
            if ($address) {
                self::row($accountId)->update(['email_origin' => self::IDENT, 'address_changed_at' => now()]);
            }
            if ($address) {
                Cache::forget(self::releaseKey($accountId));
            }
            self::log('profile.updated_from_ident', $accountId, array_keys($values));

            return $previous;
        }));
    }

    /**
     * Anfrage zu einem geschützten Konto geprüft (ZF11): Die Person darf eine neue Adresse aus Ident innert 7 Tagen einmal übernehmen.
     * Verlangt das Recht und den Prüfweg wie {@see AccountManagement::requestChecked()}, nie für das eigene Konto. Im Protokoll steht
     * nur der Prüfweg; die Freigabe selbst liegt ohne Angaben zur Person im Cache.
     *
     * @throws ValidationException
     */
    public static function releaseAddress(Request $request, string $accountId, RequestCheck $check): void
    {
        $actor = $request->user();
        if ($actor === null || strtolower((string) $actor->getAuthIdentifier()) === strtolower($accountId) || ! AccountManagement::mayChangeCredentials($actor, $accountId)) {
            throw ValidationException::withMessages(['account' => 'Diese Adresse gibt eine andere Person der Kontoverwaltung frei.']);
        }
        app(AccountManagement::class)->requestChecked($request, $accountId, $check);
        self::log('profile.address_released', $accountId, ['email']);
        Cache::put(self::releaseKey($accountId), true, now()->addDays(self::RELEASE_DAYS));
        self::row($accountId)->whereNotNull('marked_at')->update(['attempts' => 0, 'last_attempt_at' => null]);   // gleich bei der nächsten Anmeldung fragen
    }

    /**
     * Darf die gespeicherte Adresse den Zugang wiederherstellen? Nicht in den ersten 7 Tagen nach der Übernahme aus Ident und nicht, solange
     * Ident sie nicht mehr bestätigt. Bis dahin hilft nur die Kontoverwaltung. Das Modul fragt vor jedem Link, der ein Konto öffnet.
     */
    public static function mayRecover(string $accountId): bool
    {
        return self::addressUsable($accountId) && self::addressChangedAt($accountId) === null;
    }

    /** Darf das Modul an die gespeicherte Adresse Nachrichten mit Inhalt schicken? Nicht, wenn Ident sie nicht mehr bestätigt. */
    public static function addressUsable(string $accountId): bool
    {
        return ! self::installed() || ! self::row($accountId)->where('email_origin', self::WITHDRAWN)->exists();
    }

    /** Zeitpunkt, an dem eine neue Adresse aus Ident übernommen wurde, 7 Tage lang: Das Modul zeigt ihn nach jeder Anmeldung. */
    public static function addressChangedAt(string $accountId): ?CarbonImmutable
    {
        $at = self::installed() ? self::row($accountId)->where('address_changed_at', '>', now()->subDays(self::WAIT_DAYS))->value('address_changed_at') : null;

        return is_string($at) || $at instanceof DateTimeInterface ? CarbonImmutable::parse($at) : null;
    }

    /** Täglicher Lauf: abgelaufene Wartefristen entfernen. */
    public static function prune(): int
    {
        return self::installed() ? DB::table(self::TABLE)->where('address_changed_at', '<=', now()->subDays(self::WAIT_DAYS))->update(['address_changed_at' => null]) : 0;
    }

    /** @internal Verknüpfung gelöst: Merkmal und Zähler enden, die Herkunft bleibt. */
    public static function unlinked(string $accountId): void
    {
        if (self::installed()) {
            self::done($accountId);
        }
        Cache::forget(self::releaseKey($accountId));
    }

    public static function forgetAccount(string $accountId): int
    {
        Cache::forget(self::releaseKey($accountId));

        return self::installed() ? self::row($accountId)->delete() : 0;
    }

    /** @internal Offene Anfrage und gelieferte Angaben verwerfen. */
    public static function close(Request $request): void
    {
        $request->session()->forget(self::SESSION);
        $offer = $request->session()->pull(self::SESSION_OFFER);
        if (is_array($offer) && is_string($offer['key'] ?? null)) {
            Cache::forget(self::offerKey($offer['key']));
        }
    }

    private static function done(string $accountId): void
    {
        self::row($accountId)->update(['marked_at' => null, 'attempts' => 0, 'last_attempt_at' => null]);
    }

    /** @param  array<string, string>  $values */
    private static function hold(Request $request, string $accountId, string $to, #[\SensitiveParameter] array $values, bool $withdrawn): void
    {
        $key = Str::random(40);
        $secret = Str::random(32);
        Cache::put(self::offerKey($key), Crypt::encryptString($secret), self::TTL);
        $request->session()->put(self::SESSION_OFFER, ['key' => $key, 'data' => (new Encrypter($secret, 'aes-256-cbc'))->encryptString(json_encode([
            'account' => $accountId, 'to' => $to, 'values' => $values, 'withdrawn' => $withdrawn, 'at' => CarbonImmutable::now()->getTimestamp(),
        ], JSON_THROW_ON_ERROR))]);
    }

    /** @return array{account: string, to: string, values: array<string, string>, withdrawn: bool}|null */
    private static function offer(Request $request): ?array
    {
        $held = $request->session()->get(self::SESSION_OFFER);
        if (! is_array($held)) {
            return null;
        }
        try {
            $secret = Cache::get(self::offerKey((string) ($held['key'] ?? '')));
            $data = is_string($secret) ? json_decode((new Encrypter(Crypt::decryptString($secret), 'aes-256-cbc'))->decryptString((string) ($held['data'] ?? '')), true) : null;
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_array($data) || Federation::currentAccount() !== $data['account'] || CarbonImmutable::now()->getTimestamp() - (int) $data['at'] > self::TTL) {
            self::close($request);

            return null;
        }

        /** @var array{account: string, to: string, values: array<string, string>, withdrawn: bool} $data */
        return $data;
    }

    /** @return array{handle: string, account: string, to: string}|null */
    private static function state(Request $request): ?array
    {
        $state = $request->session()->get(self::SESSION);
        if (! is_array($state) || Federation::currentAccount() !== ($state['account'] ?? null) || CarbonImmutable::now()->getTimestamp() - (int) ($state['at'] ?? 0) > self::TTL) {
            return null;
        }

        return ['handle' => (string) $state['handle'], 'account' => (string) $state['account'], 'to' => (string) $state['to']];
    }

    /** Ab Rang 2 braucht eine neue Adresse die Prüfung durch die Kontoverwaltung (ZF11). */
    private static function released(RefreshesProfile $accounts, Authenticatable $account): bool
    {
        $accountId = (string) $account->getAuthIdentifier();

        return (AccountRank::of($accountId) === AccountRank::NORMAL && ! $accounts->isPrivileged($account)) || Cache::get(self::releaseKey($accountId)) === true;
    }

    private static function factorPage(Request $request): ?string
    {
        if (Route::has('eduksx.step-up')) {
            return route('eduksx.step-up');
        }
        $provider = Federation::provider((string) $request->session()->get(Federation::SESSION_PROVIDER));

        return $provider?->secondFactor === true ? route('eduksx.federation.step-up', ['provider' => $provider->key]) : null;
    }

    private static function provider(): ?Provider
    {
        $key = config('eduksx.federation.ident_provider');
        try {
            $provider = is_string($key) && $key !== '' ? Federation::provider($key) : null;
        } catch (InvalidArgumentException) {
            return null;
        }

        return ProfileClaims::onDemand($provider) ? $provider : null;
    }

    /** @param  list<string>  $kinds */
    private static function origin(string $accountId, array $kinds, string $origin): void
    {
        if (array_diff($kinds, [self::NAME, self::EMAIL]) !== []) {
            throw new InvalidArgumentException('Herkunft: nur name und email.');
        }
        if ($kinds !== [] && self::installed()) {
            DB::table(self::TABLE)->upsert([['account_id' => $accountId] + array_fill_keys(array_map(fn (string $kind): string => $kind.'_origin', $kinds), $origin)], ['account_id']);
        }
    }

    /** @return list<string> Arten, die aus Ident stammen */
    private static function kinds(object $row): array
    {
        $row = (array) $row;

        return array_values(array_filter([self::NAME, self::EMAIL], fn (string $kind): bool => in_array($row[$kind.'_origin'] ?? null, [self::IDENT, self::WITHDRAWN], true)));
    }

    /**
     * Freigegebene Claims zu diesen Arten: Was das Modul nicht braucht oder die Person selbst pflegt, fordert der Core nicht an.
     *
     * @param  list<string>  $kinds
     * @return list<string>
     */
    private static function claims(array $kinds): array
    {
        return array_values(array_filter(ProfileClaims::accountClaims(), fn (string $claim): bool => in_array(self::kind($claim), $kinds, true)));
    }

    /**
     * @internal Art einer Angabe
     *
     * @return 'name'|'email'
     */
    public static function kind(string $claim): string
    {
        return $claim === 'email' ? self::EMAIL : self::NAME;
    }

    private static function same(string $claim, ?string $old, string $new): bool
    {
        return $old !== null && ($claim === 'email' ? mb_strtolower(trim($old)) === mb_strtolower(trim($new)) : trim($old) === trim($new));
    }

    private static function row(string $accountId): Builder
    {
        return DB::table(self::TABLE)->where('account_id', $accountId);
    }

    private static function releaseKey(string $accountId): string
    {
        return 'eduksx.federation.profile_release.'.PseudonymousKey::of('eduksx-profile-release', strtolower($accountId));
    }

    private static function offerKey(string $key): string
    {
        return 'eduksx.federation.profile_offer.'.hash('sha256', $key);
    }

    /** @param  list<string>  $claims  Arten, nie Werte */
    private static function log(string $action, string $accountId, array $claims): void
    {
        if (SecurityLog::installed()) {
            $organization = Federation::fixedOrganization();
            SecurityLog::step($action, ['type' => 'account', 'id' => $accountId], 'ok', $organization, ['fields' => implode(', ', $claims)], null, Str::isUuid($accountId) ? new Actor('user', $accountId) : Actor::system());
        }
    }
}
