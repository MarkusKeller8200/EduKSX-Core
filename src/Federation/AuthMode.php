<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Auth\LocalLogin;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Events\AuthModeChanged;
use EduKSX\Core\Federation\Events\BreakGlassLogin;
use EduKSX\Core\Federation\Events\FederationGraceEnding;
use EduKSX\Core\Federation\Events\UnlinkedAccountsDeactivated;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Settings\Settings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Anmeldemodus `auth.mode` (KONZEPT-ANMELDUNG §2, AN2, AN5; Core #189; Plan docs/PLAN-OIDC-CLIENT-2026-12.md §7).
 *
 * - `local` (Standard): alle melden sich lokal an.
 * - `federated`: normale Konten nur über den Anbieter, lokal nur Notfallkonten.
 * - `mixed` (Ausnahme, `eduksx.federation.mixed_allowed`): zusätzlich selbstregistrierte Externe ohne Verwaltungsrechte.
 *
 * Der Modus steht nicht in den allgemeinen Einstellungen, sondern in der Hilfstabelle `auth_mode_changes` (nur anhängen,
 * ohne Konto-ID): so lässt er sich nie ohne Probeanmeldung setzen. Fehlt die Tabelle oder eine Zeile, gilt `local`;
 * ein Lesefehler der Datenbank wird nicht verschluckt. Das Modul ruft `attemptLocal()` (oder `allowsLocal()`) in seinem
 * lokalen Login auf; ohne diesen Aufruf gibt es keine Sperre. Konto-IDs sind UUIDs (DB-Standard): nur dann steht die
 * handelnde Person im Sicherheitsprotokoll.
 *
 * @experimental
 */
final class AuthMode
{
    public const TABLE = 'auth_mode_changes';

    public const MODES = ['local', 'federated', 'mixed'];

    /** Probeanmeldung in der Sitzung: Anbieter, interne Konto-ID, Zeitpunkt (Auflage 1 der Datenschutzprüfung #189). */
    public const SESSION_PROBE = 'eduksx.federation.probe';

    public const PROBE_SECONDS = 600;

    /** Aufbewahrung der Zeilen vor dem letzten Wechsel weg von `local` (Entscheid 18.12.2026, wie DB-E15). */
    public const RETENTION_DAYS = 365;

    /** Tage vor Fristende, an denen das Modul erinnert wird (Entscheid 18.12.2026). */
    public const REMINDER_DAYS = 7;

    /** Feste Ereignisse im Sicherheitsprotokoll. */
    public const EVENTS = ['auth.mode_changed', 'auth.mode_refused', 'breakglass.login', 'auth.grace_ended', 'account.deactivated', 'auth.local_login_linked', 'auth.local_released'];

    /** Ersatz-Hash mit dem Hash-Verfahren des Moduls, damit die Antwortzeiten gleich bleiben (Auflage 6). */
    private static ?string $blindHash = null;

    /** @var (Closure(string): bool)|null */
    private static ?Closure $functionalRoles = null;

    /** @var (Closure(string): ?string)|null */
    private static ?Closure $switchCheck = null;

    /** Rückweg der Organisation eines Kontos (AU4, #632): Konten noch nicht abgeglichen. */
    public const RETURN_OPEN = 'open';

    /** Ebenso, das Konto hat aber Rechte in weiteren Organisationen: gesperrt ist es nur in dieser. */
    public const RETURN_PARTLY = 'partly';

    /** Konten abgeglichen. */
    public const RETURN_DONE = 'done';

    /** @var (Closure(string): ?string)|null */
    private static ?Closure $returned = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $linkedPaused = null;

    /** @var (Closure(string): bool)|null */
    private static ?Closure $externalWithRole = null;

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public static function current(): string
    {
        if (! self::installed()) {
            return 'local';
        }
        $mode = DB::table(self::TABLE)->orderByDesc('changed_at')->orderByDesc('id')->value('mode');

        return is_string($mode) && in_array($mode, self::MODES, true) ? $mode : 'local';
    }

    /** Beginn des laufenden Modus `federated`/`mixed` (letzter Wechsel weg von `local`); bei `local` null. */
    public static function since(): ?CarbonImmutable
    {
        if (self::current() === 'local') {
            return null;
        }
        $lastLocal = DB::table(self::TABLE)->where('mode', 'local')->max('changed_at');
        $query = DB::table(self::TABLE)->where('mode', '!=', 'local');
        if ($lastLocal !== null) {
            $query->where('changed_at', '>', $lastLocal);
        }
        $at = $query->min('changed_at');

        return $at !== null ? CarbonImmutable::parse((string) $at) : null;
    }

    /**
     * Seit wann melden sich Konten wieder lokal an, die es vorher nicht durften? null, wenn der Modus das nie eingeschränkt hat. Die
     * Fristen der Passkey-Pflicht beginnen dann neu (#424).
     */
    public static function localAgainSince(): ?CarbonImmutable
    {
        $current = self::current();
        if ($current === 'federated' || ! self::installed()) {
            return null;
        }
        $before = DB::table(self::TABLE)->when($current === 'local', fn ($query) => $query->where('mode', '!=', 'local'), fn ($query) => $query->where('mode', 'federated'))->max('changed_at');
        $at = $before !== null ? DB::table(self::TABLE)->where('changed_at', '>', $before)->min('changed_at') : null;

        return $at !== null ? CarbonImmutable::parse((string) $at) : null;
    }

    public static function graceEndsAt(): ?CarbonImmutable
    {
        $since = self::since();

        return $since?->addDays(self::graceDays());
    }

    public static function inGrace(): bool
    {
        $end = self::graceEndsAt();

        return $end !== null && CarbonImmutable::now()->lessThan($end);
    }

    /** Nach einer Anmeldung über den Anbieter (FederatedLogin): Probe für genau dieses Konto merken. */
    public static function rememberProbe(Request $request, string $provider, string $accountId): void
    {
        $request->session()->put(self::SESSION_PROBE, ['provider' => $provider, 'account' => $accountId, 'at' => CarbonImmutable::now()->getTimestamp()]);
    }

    public static function forgetProbe(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION_PROBE);
        }
    }

    /**
     * Modus wechseln (Admin in der Oberfläche des Moduls). Verlangt immer Verwaltungsrecht und frischen zweiten Faktor;
     * Richtung `federated`/`mixed` zusätzlich die Probeanmeldung desselben Kontos (höchstens 10 Minuten alt, einmalig)
     * und beide Notfallkonten bereit (NK1, {@see EmergencyAccess::ready()}). Zurück auf `local` geht nur, solange Ident keine
     * Organisation führt, sonst mit `eduksx:ident-rueckweg` (AU4, #632); in Modulen ohne diesen Weg nur auf dem Server (#645). Wirft AuthModeRefused mit festem Grund.
     */
    public static function switchTo(Request $request, string $mode, Authenticatable $admin): void
    {
        $from = self::current();
        $accountId = (string) $admin->getAuthIdentifier();
        try {
            $accounts = self::modeAccounts($mode);
            $user = $request->user();
            $sameAccount = $user instanceof Authenticatable && (string) $user->getAuthIdentifier() === $accountId;
            if (! $sameAccount || $accounts->isLocked($admin) || ! $accounts->isPrivileged($admin)) {
                throw AuthModeRefused::because('not_privileged');
            }
            if (! StepUp::isFresh($request)) {
                throw AuthModeRefused::because('step_up_missing');
            }
            if ($mode === 'local' && PasskeyEnforcement::recorded() === 'on' && ! StepUp::isFreshWithPasskey($request)) {
                throw AuthModeRefused::because('passkey_missing');   // beendet auch die Passkey-Durchsetzung (PM6, #396)
            }
            $provider = null;
            if ($mode !== 'local') {
                $provider = self::probe($request, $accountId);
                if (! $accounts instanceof ModeAccounts || ! EmergencyAccess::ready($accounts)) {
                    throw AuthModeRefused::because('emergency_missing');
                }
            }
            if ($mode !== $from) {
                DB::transaction(function () use ($mode, $provider, $admin): void {
                    $refusal = self::$switchCheck !== null ? (self::$switchCheck)($mode) : null;
                    if ($refusal !== null) {
                        throw AuthModeRefused::because($refusal);
                    }
                    self::store($mode, $provider, $mode === 'local' ? 'step_up' : 'probe');
                    if ($provider !== null && IdentAccounts::isIdentIssuer((string) Federation::provider($provider)?->issuer)) {
                        LocalExit::clear();   // nur die Rückkehr zu Ident beendet die Sperren (AU4, MX19, #645)
                    }
                    if ($mode === 'local') {
                        PasskeyEnforcement::endForLocalMode($admin);
                    }
                });
            }
        } catch (AuthModeRefused $e) {
            self::log('auth.mode_refused', $accountId, ['to' => in_array($mode, self::MODES, true) ? $mode : 'unknown'], $e->reason);

            throw $e;
        }
        self::forgetProbe($request);
        if ($mode === $from) {
            return;
        }
        self::log('auth.mode_changed', $accountId, ['from' => $from, 'to' => $mode, 'provider' => $provider]);
        if ($mode !== 'local' && $accounts instanceof ModeAccounts) {
            $accounts->revokeLocalSessions($admin);
        }
        event(new AuthModeChanged($from, $mode, self::graceEndsAt()));
    }

    /**
     * Notfall auf dem Server (`eduksx:anmeldemodus local`): nur zurück auf `local`, Konto muss bestehen. Kann das Modul den Rückweg von
     * Ident je Organisation nicht gehen, braucht es dazu die Angaben nach AU4; der Wechsel sperrt dann Konten ({@see LocalExit}, #645).
     *
     * @param  array{reference: string, finding: string, since: string|null}|null  $exit  Entscheid der verantwortlichen Stelle, Feststellung des Betriebs, Beginn des Ausfalls (null: eingestellt); der Aufrufer hat sie geprüft
     * @return int|null gesperrte Konten; null ohne Notausgang nach AU4
     */
    public static function switchToLocalByCommand(string $accountId, ?array $exit = null): ?int
    {
        $accounts = Federation::accounts();
        if ($accounts === null || $accounts->find($accountId) === null) {
            self::log('auth.mode_refused', null, ['to' => 'local'], 'account_missing', new Actor('console'));

            throw AuthModeRefused::because('account_missing');
        }
        $from = self::current();
        if ($from === 'local') {
            return null;
        }
        $refusal = self::localRefusal();
        $exits = $refusal === 'exit_on_server' && $exit !== null && LocalExit::installed();
        if ($refusal !== null && ! $exits) {
            self::log('auth.mode_refused', null, ['to' => 'local'], $refusal, new Actor('console'));

            throw AuthModeRefused::because($refusal);
        }
        $account = ['account' => Str::isUuid($accountId) ? strtolower($accountId) : null];
        if (! $exits) {
            self::changeByCommand($from, 'local', $account);

            return null;
        }

        return DB::transaction(function () use ($from, $accounts, $account, $exit): int {
            $held = LocalExit::hold($accounts);
            self::changeByCommand($from, 'local', $account + ['reference' => $exit['reference'], 'finding' => $exit['finding'],
                'cause' => $exit['since'] === null ? 'discontinued' : 'outage', 'since' => $exit['since'], 'held' => $held]);

            return $held;
        });
    }

    /**
     * Was dem Weg zurück auf `local` im Weg steht; `exit_on_server`: nur der Notausgang mit Feststellung und Entscheid (#645).
     *
     * @internal
     */
    public static function localRefusal(): ?string
    {
        return self::$switchCheck !== null ? (self::$switchCheck)('local') : null;
    }

    /**
     * Rückweg einer Organisation von Ident auf die lokale Anmeldung (AU4, #632): `mixed`, solange Ident weitere Organisationen
     * führt, sonst `local`. Ist der Modus schon `local`, bleibt er. Läuft in der Transaktion des Aufrufers.
     *
     * @internal für `Accounts\IdentReturn`
     *
     * @return string Modus danach
     *
     * @throws AuthModeRefused
     */
    public static function returnTo(string $mode): string
    {
        $from = self::current();
        if ($from === 'local' || $from === $mode) {
            return $from;
        }
        self::modeAccounts($mode);
        self::changeByCommand($from, $mode, []);

        return $mode;
    }

    /** @param  array<string, mixed>  $details */
    private static function changeByCommand(string $from, string $mode, array $details): void
    {
        $provider = $mode === 'local' ? null : DB::table(self::TABLE)->orderByDesc('changed_at')->orderByDesc('id')->value('provider');
        $provider = is_string($provider) ? $provider : null;
        DB::transaction(function () use ($mode, $provider): void {
            self::store($mode, $provider, 'command');
            if ($mode === 'local') {
                PasskeyEnforcement::endForLocalMode(null, new Actor('console'));
            }
        });
        self::log('auth.mode_changed', null, ['from' => $from, 'to' => $mode, 'provider' => $provider] + $details, 'command', new Actor('console'));
        event(new AuthModeChanged($from, $mode, self::graceEndsAt()));
    }

    /**
     * Gehört das Konto zu einer Organisation, die nach dem Rückweg wieder lokal anmeldet, und ist es von Ident gelöst (AU4)? Dann
     * gelten für es im Modus `mixed` die Regeln von `local`.
     *
     * @internal
     */
    public static function returned(string $accountId): bool
    {
        return self::returnsToLocal($accountId) && ! IdentAccounts::isLinked($accountId);
    }

    /**
     * Darf sich das Konto nach dem Lösen von Ident lokal anmelden, weil seine Organisation zurückgekehrt und abgeglichen ist oder weil
     * es nach dem Notausgang einzeln freigegeben ist (AU4, {@see LocalExit})?
     * Für {@see ManagesIdentityLinks::hasOtherLogin()}: Dort ist das Konto noch verknüpft.
     */
    public static function returnsToLocal(string $accountId): bool
    {
        return self::returnStanding($accountId) === self::RETURN_DONE || LocalExit::released($accountId);
    }

    /**
     * @internal
     *
     * @return string|null {@see RETURN_OPEN}, {@see RETURN_PARTLY} oder {@see RETURN_DONE}; null: Die Organisation des Kontos ist nicht zurückgekehrt
     */
    public static function returnStanding(string $accountId): ?string
    {
        return self::$returned !== null ? (self::$returned)($accountId) : null;
    }

    /**
     * Setzt der CoreServiceProvider.
     *
     * @internal
     *
     * @param  (Closure(string): ?string)|null  $standing
     */
    public static function returnedUsing(?Closure $standing): void
    {
        self::$returned = $standing;
    }

    /**
     * Darf sich dieses Konto lokal anmelden? `local`: ja, nach dem Notausgang ohne Rückweg erst nach der Freigabe ({@see LocalExit}). `federated`: nur Notfallkonten. `mixed`: zusätzlich
     * selbstregistrierte Externe ohne Verwaltungsrechte (Auflage 4) oder nur mit solchen, die ein Modul neben Ident
     * lokal führen darf ({@see ExternalPrivileges}, MX8), und Konten einer zurückgekehrten Organisation ({@see returned()}). Ein verknüpftes Konto nie, solange nach dem Wiedereintragen der
     * Adresse von Ident der Sperrstand noch nicht abgeglichen ist (MX21), und keines ausser Notfallkonten, solange die zurückgekehrte
     * Organisation ihre Konten nicht abgeglichen hat oder das Konto noch verknüpft ist, auch wenn seine Sperre inzwischen weg ist (AU4).
     */
    public static function allowsLocal(Authenticatable $account): bool
    {
        $mode = self::current();
        $accounts = Federation::accounts();
        if (self::$linkedPaused !== null && ! ($accounts instanceof ModeAccounts && $accounts->isEmergency($account))
            && IdentAccounts::isLinked((string) $account->getAuthIdentifier()) && (self::$linkedPaused)()) {
            return false;
        }
        $standing = self::returnStanding((string) $account->getAuthIdentifier());
        if (($standing === self::RETURN_OPEN || ($standing === self::RETURN_DONE && IdentAccounts::isLinked((string) $account->getAuthIdentifier()))) && ! ($accounts instanceof ModeAccounts && $accounts->isEmergency($account))) {
            return false;
        }
        if (LocalExit::blocksLocal((string) $account->getAuthIdentifier()) && ! ($accounts instanceof ModeAccounts && $accounts->isEmergency($account))) {
            return false;
        }
        if ($mode === 'local') {
            return true;
        }
        if (! $accounts instanceof ModeAccounts) {
            return false;
        }
        if ($accounts->isEmergency($account)) {
            return true;
        }

        if ($mode === 'mixed' && self::returned((string) $account->getAuthIdentifier())) {
            return true;
        }

        return $mode === 'mixed' && $accounts->isExternal($account) && (! $accounts->isPrivileged($account) || self::mayStayLocal($accounts, $account));
    }

    /**
     * Prüfung des Core zu den Zuweisungen eines Externen (MX8); setzt der CoreServiceProvider. Ohne sie bleibt es dabei,
     * dass Externe mit Verwaltungsrechten sich nicht lokal anmelden.
     *
     * @internal
     *
     * @param  (Closure(string): bool)|null  $check  Konto-ID → stammen alle Plattformrollen aus der fachlichen Stufe?
     * @param  (Closure(string): bool)|null  $externalWithRole  Konto-ID → externes Konto mit einer lokalen Rolle (MX8)?
     */
    public static function functionalRolesUsing(?Closure $check, ?Closure $externalWithRole = null): void
    {
        self::$functionalRoles = $check;
        self::$externalWithRole = $externalWithRole;
    }

    /**
     * Prüfung des Core, ob verknüpfte Konten auf den Abgleich mit Ident warten (MX21); setzt der CoreServiceProvider.
     *
     * @internal
     *
     * @param  (Closure(): bool)|null  $check
     */
    public static function linkedPausedUsing(?Closure $check): void
    {
        self::$linkedPaused = $check;
    }

    /**
     * Prüfung des Core vor dem Wechsel, in derselben Transaktion wie der Wechsel (KONZEPT-ROLLEN §8p PE2, #563; AU4, #632); setzt der CoreServiceProvider.
     *
     * @internal
     *
     * @param  (Closure(string): ?string)|null  $check  Modus → Grund aus {@see AuthModeRefused::REASONS} oder null
     */
    public static function switchCheckUsing(?Closure $check): void
    {
        self::$switchCheck = $check;
    }

    private static function mayStayLocal(AccountResolver $accounts, Authenticatable $account): bool
    {
        return $accounts instanceof ExternalPrivileges && ! $accounts->hasOtherPrivileges($account)
            && self::$functionalRoles !== null && (self::$functionalRoles)((string) $account->getAuthIdentifier());
    }

    /**
     * Braucht dieses Konto bei jeder lokalen Anmeldung den zweiten Faktor, ohne «diesem Gerät vertrauen»? Ja mit
     * Verwaltungsrechten (KONZEPT-ANMELDUNG §3) und für Externe mit einer lokalen Rolle neben Ident, auch wenn das Modul sie
     * nicht als privilegiert meldet (MX8). Das Modul fragt das bei seiner Anmeldung und verlangt den Faktor.
     */
    public static function requiresSecondFactor(Authenticatable $account): bool
    {
        $accounts = Federation::accounts();

        return $accounts !== null && ($accounts->isPrivileged($account) || ($accounts instanceof ModeAccounts && $accounts->isEmergency($account))
            || (self::$externalWithRole !== null && (self::$externalWithRole)((string) $account->getAuthIdentifier())));
    }

    /**
     * Lokale Passwortprüfung mit Sperre: unbekanntes, gesperrtes oder nicht zugelassenes Konto prüft gegen einen
     * Ersatz-Hash, damit Antwort und Antwortzeit gleich bleiben (Auflage 6). Der zweite Faktor folgt im Modul.
     */
    public static function attemptLocal(?Authenticatable $account, #[\SensitiveParameter] string $password): bool
    {
        $accounts = Federation::accounts();
        if ($account === null || $accounts === null || $accounts->isLocked($account) || ! self::allowsLocal($account)) {
            Hash::check($password, self::$blindHash ??= Hash::make(bin2hex(random_bytes(16))));

            return false;
        }

        return $accounts->verifyPassword($account, $password);
    }

    /** Nach erfolgreicher lokaler Anmeldung inklusive zweitem Faktor: Notfallkonto protokollieren und melden, verknüpftes Konto protokollieren. */
    public static function localLoginSucceeded(Authenticatable $account): void
    {
        $accounts = Federation::accounts();
        $id = (string) $account->getAuthIdentifier();
        if (IdentAccounts::isLinked($id)) {
            self::log('auth.local_login_linked', $id, ['mode' => self::current()], organizationId: Federation::fixedOrganization());   // hat in dieser Sitzung nur Grundrechte (MX5, MX16)
        }
        if (! $accounts instanceof ModeAccounts || ! $accounts->isEmergency($account)) {
            return;
        }
        if ($accounts instanceof EmergencyAccounts) {
            EmergencyAccess::record(EmergencyAccess::numberOf($accounts, $account) ?? EmergencyAccess::OTHER, $id, 'login', new Actor('user', $id));   // jede Anmeldung, auch im Modus local (NK4)
        } elseif (self::current() !== 'local') {
            self::log('breakglass.login', $id, ['mode' => self::current()]);
        }
        if (self::current() !== 'local') {
            event(new BreakGlassLogin($id));
        }
    }

    /**
     * Aktive, nicht verknüpfte normale Konten (ohne Notfallkonten und Externe). Nur IDs.
     *
     * @return list<string>
     */
    public static function unlinked(): array
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof ModeAccounts || self::current() === 'local') {
            return [];
        }
        $ids = [];
        foreach ($accounts->activeAccountIds() as $id) {
            $account = $accounts->find($id);
            if ($account === null || $accounts->isLocked($account) || $accounts->isEmergency($account) || $accounts->isExternal($account) || IdentityLinks::isLinked($id) || self::returned($id)) {
                continue;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Nicht verknüpfte Konten nach der Frist deaktivieren (Entscheid 18.12.2026: von Hand per Befehl, zuerst Probelauf).
     *
     * @return list<string> betroffene IDs; ohne `$confirmed` nur ermittelt
     */
    public static function deactivateUnlinked(bool $confirmed): array
    {
        $accounts = Federation::accounts();
        if (! $accounts instanceof ModeAccounts || self::current() === 'local' || self::inGrace()) {
            return [];
        }
        $ids = self::unlinked();
        if (! $confirmed || $ids === []) {
            return $ids;
        }
        foreach ($ids as $id) {
            $accounts->deactivate($id);
            self::log('account.deactivated', null, ['account' => Str::isUuid($id) ? strtolower($id) : null], 'federation_grace', new Actor('console'));
        }
        self::log('auth.grace_ended', null, ['count' => count($ids)], null, new Actor('console'));
        event(new UnlinkedAccountsDeactivated($ids));

        return $ids;
    }

    /**
     * Täglich: ab REMINDER_DAYS vor Fristende einmal das Modul anstossen (Entscheid 18.12.2026). Fällt der Zeitplan an
     * einem Tag aus oder ist die Frist kürzer, folgt die Erinnerung beim nächsten Lauf; eine Marke im Cache verhindert
     * Wiederholungen.
     */
    public static function remindIfDue(): bool
    {
        $end = self::graceEndsAt();
        $now = CarbonImmutable::now();
        if ($end === null || $now->lessThan($end->subDays(self::REMINDER_DAYS)) || ! $now->lessThan($end)
            || ! Cache::add('eduksx.auth_mode.reminded.'.$end->getTimestamp(), true, $end->addDay())) {
            return false;
        }
        event(new FederationGraceEnding($end, self::unlinked()));

        return true;
    }

    /** Zeilen älter als ein Jahr löschen; die Zeilen des laufenden Modus bleiben (Auflage 9). */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $keepFrom = self::since() ?? DB::table(self::TABLE)->max('changed_at');
        $cutoff = CarbonImmutable::now()->subDays(self::RETENTION_DAYS);
        $query = DB::table(self::TABLE)->where('changed_at', '<', $cutoff);
        if ($keepFrom !== null) {
            $query->where('changed_at', '<', $keepFrom);
        }

        return $query->delete();
    }

    /**
     * Gesperrte Konten nach dem Notausgang einzeln freigeben (AU4, #645), je Konto ein Eintrag.
     *
     * @internal `eduksx:anmeldemodus --freigeben`
     *
     * @param  list<string>  $accountIds
     * @return list<string> nicht gesperrte Konten; dann ist keines freigegeben
     */
    public static function releaseHeld(array $accountIds, string $reference): array
    {
        return DB::transaction(function () use ($accountIds, $reference): array {
            $missing = LocalExit::release($accountIds);
            foreach ($missing === [] ? $accountIds : [] as $id) {
                SecurityLog::step('auth.local_released', ['type' => 'account', 'id' => $id], 'ok', Federation::fixedOrganization(), ['reference' => $reference], 'command', new Actor('console'));
            }

            return $missing;
        });
    }

    private static function graceDays(): int
    {
        $settings = app(Settings::class);
        $days = array_key_exists('auth.federation_grace_days', $settings->definitions()) ? $settings->int('auth.federation_grace_days') : 30;

        return max(1, min(30, $days));
    }

    private static function modeAccounts(string $mode): AccountResolver
    {
        if (! in_array($mode, self::MODES, true)) {
            throw AuthModeRefused::because('unknown_mode');
        }
        if ($mode === 'mixed' && ! (bool) config('eduksx.federation.mixed_allowed', false)) {
            throw AuthModeRefused::because('mixed_not_allowed');
        }
        $accounts = Federation::accounts();
        if ($accounts === null || ($mode !== 'local' && ! $accounts instanceof ModeAccounts)) {
            throw AuthModeRefused::because('resolver_missing');
        }
        if (! self::installed()) {
            throw AuthModeRefused::because('resolver_missing');
        }

        return $accounts;
    }

    /** Probe desselben Kontos, höchstens PROBE_SECONDS alt, bei einem eingetragenen Anbieter, Konto verknüpft. */
    private static function probe(Request $request, string $accountId): string
    {
        $probe = $request->hasSession() ? $request->session()->get(self::SESSION_PROBE) : null;
        if (! is_array($probe) || ($probe['account'] ?? null) !== $accountId || ! is_int($probe['at'] ?? null)
            || CarbonImmutable::now()->getTimestamp() - $probe['at'] > self::PROBE_SECONDS || ! IdentityLinks::isLinked($accountId)) {
            throw AuthModeRefused::because('probe_missing');
        }
        $provider = is_string($probe['provider'] ?? null) ? $probe['provider'] : '';
        if (Federation::provider($provider) === null) {
            throw AuthModeRefused::because('provider_unknown');
        }

        return $provider;
    }

    private static function store(string $mode, ?string $provider, string $reason): void
    {
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid7(),   // zeitlich geordnet: entscheidet bei gleicher Zeit (#641)
            'mode' => $mode,
            'provider' => $provider,
            'reason' => $reason,
            'changed_at' => CarbonImmutable::now(),
        ]);
    }

    /** @param  array<string, mixed>  $details */
    private static function log(string $event, ?string $accountId, array $details, ?string $reason = null, ?Actor $actor = null, ?string $organizationId = null): void
    {
        if (! in_array($event, self::EVENTS, true) || ! SecurityLog::installed()) {
            return;
        }
        $actor ??= $accountId !== null && Str::isUuid($accountId) ? new Actor('user', $accountId) : Actor::system();
        $reasons = [...AuthModeRefused::REASONS, 'command', 'federation_grace'];
        LocalLogin::log($event, $organizationId, $actor, $details, $reason !== null && in_array($reason, $reasons, true) ? $reason : null);
    }
}
