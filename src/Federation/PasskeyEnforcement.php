<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\LocalLogin;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Events\PasskeyEnforcementChanged;
use EduKSX\Core\Federation\Events\PasskeyEnforcementDisrupted;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Durchsetzung der Passkey-Pflicht für Konten aus EduKSX-Ident (KONZEPT-ANMELDUNG §3d, PM1 bis PM8 und PD1 bis PD3;
 * #396, #413). Ident sagt im ID-Token mit `eduksx_passkey_required`, ob ein Konto unter der Pflicht steht; das Modul
 * weist die Anmeldung ohne Passkey-Beleg ({@see ProviderFactor::passkey()}) ab. Frist, Ausnahme und Personengruppe führt
 * nur Ident (PM4).
 *
 * - **Stand** `off` → `ready` → `on` (PD3), ab Werk `off`. Bei `ready` liefert Ident das Merkmal, das Modul wertet es noch
 *   nicht aus. `ready` gilt höchstens {@see READY_DAYS} Tage. Der Stand steht in `auth_passkey_enforcement_changes` (nur
 *   anhängen, ohne Konto-ID), nicht in den allgemeinen Einstellungen: so lässt er sich nie ohne die Bedingungen setzen.
 *   Er erfüllt den Zweck von `auth.passkey_required` im Modus mit Ident (PM6).
 * - **Voraussetzung:** Anbieter der Art `ident`, Anmeldemodus `federated` oder `mixed`. Sonst ist die Durchsetzung aus und
 *   {@see published()} gibt null (PD12). Der Wechsel auf `local` beendet sie ({@see endForLocalMode()}).
 * - **Auswertung** nur beim ID-Token einer Anmeldung oder einer erneuten Bestätigung ({@see assert()}), nie beim stillen
 *   Erneuern. Der Wert des Merkmals kommt nie in Sitzung, Claim-Zustand, Protokoll oder Anzeige (PM5).
 * - Pflicht des Moduls: auf {@see PasskeyEnforcementChanged} und {@see PasskeyEnforcementDisrupted} hin eine Meldung an
 *   die Funktionsadresse senden und den Stand in der Administration zeigen (PM6).
 *
 * Ab Werk aus, bis die Erprobung mit dem echten Anmeldedienst bestanden ist (PM7; EduKSX-Ident #118: T1, T2, T8;
 * docs/plan/PLAN-402-faktor-ueber-amr-2026-12.md: G1, G2).
 *
 * @experimental
 */
final class PasskeyEnforcement
{
    public const TABLE = 'auth_passkey_enforcement_changes';

    public const STAGES = ['off', 'ready', 'on'];

    /** Merkmal im ID-Token von Ident (PM1). */
    public const CLAIM = 'eduksx_passkey_required';

    /** So lange gilt `ready` höchstens (PD3). */
    public const READY_DAYS = 7;

    /** Aufbewahrung früherer Zeilen (wie AuthMode); die geltende Zeile bleibt. */
    public const RETENTION_DAYS = 365;

    /** Notfallkonten, die zum Einschalten bereit sein müssen (PM7, NK1). */
    public const EMERGENCY_ACCOUNTS = 2;

    /** Wie der Stand gewechselt hat. */
    public const CHANGE_REASONS = ['admin', 'command', 'ready_expired', 'mode_local'];

    /** Feste Ereignisse im Sicherheitsprotokoll (PP13). */
    public const EVENTS = ['auth.passkey_enforcement_changed', 'auth.passkey_enforcement_refused'];

    /**
     * Nachweis in der Sitzung für das Einschalten (PM7 Bedingung 2): Konto, Zeitpunkt und ob das Merkmal im Token stand.
     * Nie sein Wert (PM5).
     */
    public const SESSION_PROOF = 'eduksx.federation.passkey_proof';

    private const COUNTER = 'eduksx.passkey_enforcement.disrupted.';

    /** Tabelle angelegt? */
    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Meldet das Modul über Ident an, sodass die Durchsetzung überhaupt gilt (PD12)? */
    public static function available(): bool
    {
        return Federation::enabled() && self::provider() !== null && self::installed() && AuthMode::current() !== 'local';
    }

    /** Geltender Stand; ohne Voraussetzungen oder nach Ablauf von `ready` immer `off`. */
    public static function stage(): string
    {
        return self::available() ? self::stored() : 'off';
    }

    /**
     * Wert für `auth.passkey_enforcement` im Steckbrief (PD1); null = Feld weglassen (PD12). Lesefehler werden nicht
     * verschluckt, ein ungültig eingerichteter Ident-Anbieter nur dann, wenn nie etwas eingeschaltet war (PD7).
     */
    public static function published(): ?string
    {
        try {
            return self::available() ? self::stored() : null;
        } catch (InvalidArgumentException $e) {
            if (self::recorded() !== 'off') {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Festgehaltener Stand ohne Blick auf Anbieter und Anmeldemodus; für Wege, die auch bei falsch eingerichtetem
     * Anbieter gehen müssen (Rückkehr auf `local`, Befehl auf dem Server).
     *
     * @internal
     */
    public static function recorded(): string
    {
        return self::installed() ? self::stored() : 'off';
    }

    /**
     * Heikle Aktion in einer über Ident begonnenen Sitzung bei `on`: Schlüssel des Anbieters, bei dem die Person
     * bestätigt (`eduksx.federation.step-up`), sonst null. Der lokale Code genügt dann nicht (KONZEPT-ANMELDUNG §4
     * «Frischer Faktor»): Ob das Konto unter der Pflicht steht, zeigt erst das neue Token. Module mit eigener
     * Bestätigungsseite fragen das hier ab, bevor sie einen Code annehmen. Notfallkonten melden sich lokal an und sind nicht betroffen.
     */
    public static function stepUpProvider(Request $request): ?string
    {
        if (StepUp::awaitsOwnFactor($request)) {
            return null;   // beim Anbieter eben bestätigt, es fehlt nur der eigene Faktor (#427): sonst ginge es im Kreis
        }
        $key = $request->hasSession() ? $request->session()->get(Federation::SESSION_PROVIDER) : null;

        return is_string($key) && self::stage() === 'on' && self::provider()?->key === $key ? $key : null;
    }

    /** Ende der Vorbereitung; null, wenn der Stand nicht `ready` ist. */
    public static function readyEndsAt(): ?CarbonImmutable
    {
        if (self::stage() !== 'ready') {
            return null;
        }
        $latest = self::latest();

        return $latest !== null ? $latest['at']->addDays(self::READY_DAYS) : null;
    }

    /**
     * ID-Token einer Anmeldung oder Bestätigung prüfen (PM2, PM3, PM5, PM8). Wirft `passkey_required` (Konto unter der
     * Pflicht, kein Passkey), `passkey_claim_missing` (Merkmal fehlt) oder `passkey_recognition_off` (Anerkennung des
     * Faktors ausgeschaltet, PM7). Bei `off` und `ready` ohne Wirkung.
     *
     * @param  array<string, mixed>  $claims  geprüfte Claims des ID-Tokens
     */
    public static function assert(Provider $provider, #[\SensitiveParameter] array $claims): void
    {
        if (! $provider->isIdent() || self::stage() !== 'on') {
            return;
        }
        $required = $claims[self::CLAIM] ?? null;
        if ($required === false) {
            return;
        }
        $missing = $required !== true;   // auch ein Wert, der kein Wahrheitswert ist (PM3)
        if ($missing && ! array_key_exists(self::CLAIM, $claims) && self::withoutPerson($claims)) {
            return;   // Servicekonten und Gäste erhalten das Merkmal nicht (PM2)
        }
        if ($missing) {
            self::disrupted($provider, 'claim_missing');
        } elseif (! $provider->secondFactor) {
            self::disrupted($provider, 'recognition_off');
        }
        if (ProviderFactor::passkey($provider, $claims)) {
            return;
        }

        throw FederationFailed::because(match (true) {
            $missing => 'passkey_claim_missing',
            ! $provider->secondFactor => 'passkey_recognition_off',
            default => 'passkey_required',
        });
    }

    /**
     * Nach einer gelungenen Bestätigung über Ident: Nachweis für das Einschalten merken, nur im Stand `ready` und nur mit
     * Passkey-Beleg. Festgehalten wird, ob das Merkmal geliefert wurde, nie sein Wert.
     *
     * @param  array<string, mixed>  $claims
     *
     * @internal
     */
    public static function rememberProof(Request $request, Provider $provider, array $claims, string $accountId): void
    {
        $request->session()->forget(self::SESSION_PROOF);
        if ($provider->isIdent() && ProviderFactor::passkey($provider, $claims) && self::stage() === 'ready') {
            $request->session()->put(self::SESSION_PROOF, [
                'account' => $accountId,
                'at' => CarbonImmutable::now()->getTimestamp(),
                'delivered' => is_bool($claims[self::CLAIM] ?? null),
            ]);
        }
    }

    /** `off` → `ready`: Ident soll das Merkmal liefern (PD3). Keine heikle Aktion, steht aber im Protokoll. */
    public static function prepare(Request $request, Authenticatable $admin): void
    {
        self::guarded('ready', $admin, function () use ($request, $admin): void {
            self::privileged($request, $admin);
            if (! self::change('off', 'ready', 'admin', $admin)) {
                throw PasskeyEnforcementRefused::because('wrong_stage');
            }
        });
    }

    /**
     * `ready` → `on` (PM7): Anerkennung des Faktors eingeschaltet, eben über Ident mit Passkey bestätigt, das Token trug
     * das Merkmal, zwei Notfallkonten bereit. Fehlt das Merkmal, bleibt der Stand `ready` (`claim_missing`). Das Modul
     * schickt die Person vorher zu `eduksx.federation.step-up`.
     */
    public static function enable(Request $request, Authenticatable $admin): void
    {
        self::guarded('on', $admin, function () use ($request, $admin): void {
            $accounts = self::privileged($request, $admin);
            if (self::stage() !== 'ready') {
                throw PasskeyEnforcementRefused::because('wrong_stage');
            }
            if (self::provider()?->secondFactor !== true) {
                throw PasskeyEnforcementRefused::because('recognition_off');
            }
            $proof = $request->hasSession() ? $request->session()->get(self::SESSION_PROOF) : null;
            if (! is_array($proof) || ($proof['account'] ?? null) !== (string) $admin->getAuthIdentifier() || ! is_int($proof['at'] ?? null)
                || CarbonImmutable::now()->getTimestamp() - $proof['at'] > StepUp::minutes() * 60 || ! StepUp::isFreshWithPasskey($request)) {
                throw PasskeyEnforcementRefused::because('passkey_missing');
            }
            if (($proof['delivered'] ?? null) !== true) {
                throw PasskeyEnforcementRefused::because('claim_missing');
            }
            if ($accounts->readyEmergencyAccounts() < self::EMERGENCY_ACCOUNTS || ($accounts instanceof AccountResolver && $accounts instanceof EmergencyAccounts && ! EmergencyAccess::ready($accounts))) {
                throw PasskeyEnforcementRefused::because('emergency_missing');
            }
            if (! self::change('ready', 'on', 'admin', $admin)) {
                throw PasskeyEnforcementRefused::because('wrong_stage');   // inzwischen ausgeschaltet: das Ausschalten gilt
            }
        });
        $request->session()->forget(self::SESSION_PROOF);
    }

    /**
     * Ausschalten: aus `on` nur mit frischer Bestätigung mit Passkey (PM6), über Ident oder mit dem lokalen Passkey eines
     * Notfallkontos; aus `ready` ohne. Ohne Passkey bleibt der Befehl auf dem Server.
     */
    public static function disable(Request $request, Authenticatable $admin): void
    {
        self::guarded('off', $admin, function () use ($request, $admin): void {
            self::privileged($request, $admin);
            $from = self::stage();
            if ($from === 'on' && ! StepUp::isFreshWithPasskey($request)) {
                throw PasskeyEnforcementRefused::because('passkey_missing');
            }
            if ($from !== 'off' && ! self::change($from, 'off', 'admin', $admin)) {
                throw PasskeyEnforcementRefused::because('wrong_stage');
            }
        });
    }

    /** Notfall auf dem Server (`eduksx:passkey-durchsetzung off`): nur ausschalten, das Konto muss bestehen. */
    public static function disableByCommand(string $accountId): void
    {
        if (Federation::accounts()?->find($accountId) === null) {
            self::log('auth.passkey_enforcement_refused', ['to' => 'off'], new Actor('console'), 'account_missing');

            throw PasskeyEnforcementRefused::because('account_missing');
        }
        if (self::installed()) {
            self::turnOff('command', null, new Actor('console'), ['account' => Str::isUuid($accountId) ? strtolower($accountId) : null]);
        }
    }

    /**
     * Wechsel des Anmeldemodus auf `local` (AuthMode): Die Durchsetzung endet ausdrücklich, damit sie nach einer späteren
     * Rückkehr nicht ohne Prüfung der Bedingungen wieder gilt.
     *
     * @internal
     */
    public static function endForLocalMode(?Authenticatable $admin, ?Actor $actor = null): void
    {
        if (self::installed()) {
            self::turnOff('mode_local', $admin, $actor);
        }
    }

    /** Abgelaufene Vorbereitung festhalten (Zeitplan): Zeile, Eintrag im Protokoll und Ereignis. Gelten tut sie schon vorher nicht mehr. */
    public static function expireReady(): bool
    {
        return self::installed() && self::change('ready', 'off', 'ready_expired', null, Actor::system());
    }

    /** Zeilen älter als ein Jahr löschen; die geltende Zeile bleibt. */
    public static function prune(): int
    {
        $latest = self::installed() ? self::latest() : null;
        if ($latest === null) {
            return 0;
        }

        return DB::table(self::TABLE)->where('changed_at', '<', CarbonImmutable::now()->subDays(self::RETENTION_DAYS))->where('id', '!=', $latest['id'])->delete();
    }

    /** Anbieter der Art `ident`; null ohne. */
    public static function provider(): ?Provider
    {
        // nur diesen Anbieter lesen: ein ungültig eingerichteter anderer Anbieter stört den Steckbrief nicht
        foreach ((array) config('eduksx.federation.providers', []) as $key => $config) {
            if (is_array($config) && ($config['kind'] ?? null) === ProviderKind::Ident->value) {
                return Federation::provider((string) $key);
            }
        }

        return null;
    }

    /** Stand aus der Tabelle, unabhängig von den Voraussetzungen; abgelaufenes `ready` zählt als `off`. */
    private static function stored(): string
    {
        return self::effective(self::latest());
    }

    /** @param  array{id: string, stage: string, at: CarbonImmutable}|null  $latest */
    private static function effective(?array $latest): string
    {
        if ($latest === null || ($latest['stage'] === 'ready' && self::expired($latest['at']))) {
            return 'off';
        }

        return $latest['stage'];
    }

    private static function expired(CarbonImmutable $since): bool
    {
        return CarbonImmutable::now()->greaterThanOrEqualTo($since->addDays(self::READY_DAYS));
    }

    /** @return array{id: string, stage: string, at: CarbonImmutable}|null */
    private static function latest(bool $lock = false): ?array
    {
        $row = DB::table(self::TABLE)->orderByDesc('changed_at')->orderByDesc('id')->when($lock, fn (Builder $query) => $query->lockForUpdate())->first(['id', 'stage', 'changed_at']);

        return $row !== null ? ['id' => (string) $row->id, 'stage' => (string) $row->stage, 'at' => CarbonImmutable::parse((string) $row->changed_at)] : null;
    }

    /**
     * Token ohne Person: `actor` ist `service` oder `guest` (spec/v2/oidc-claims); sonst gilt es als Person (PM2).
     *
     * @param  array<string, mixed>  $claims
     */
    private static function withoutPerson(array $claims): bool
    {
        $actors = [];
        foreach (['eduksx_roles', 'eduksx_platform'] as $claim) {
            if (is_array($claims[$claim] ?? null)) {
                $actors[] = $claims[$claim]['actor'] ?? null;
            }
        }

        return $actors !== [] && array_diff(array_map(fn (mixed $actor): string => is_string($actor) ? $actor : '', $actors), ['service', 'guest']) === [];
    }

    /**
     * Störung ohne Angabe zum Konto zählen und melden (PM3). Ein Ausfall des Zwischenspeichers ändert am Ergebnis der
     * Anmeldung nichts.
     */
    private static function disrupted(Provider $provider, string $reason): void
    {
        Log::warning('Passkey-Durchsetzung gestört: Anmeldungen über Ident ohne Merkmal oder ohne Anerkennung des Faktors.', ['provider' => $provider->key, 'reason' => $reason]);
        $count = rescue(function () use ($reason): int {
            $key = self::COUNTER.$reason;
            Cache::add($key, 0, 3600);

            return (int) Cache::increment($key);
        }, 0);
        if ($count === max(1, (int) config('eduksx.federation.passkey_alert_after', 5))) {
            // ein Fehler beim Melden (z. B. Mailversand) verhindert keine Anmeldung
            rescue(fn () => event(new PasskeyEnforcementDisrupted($provider->key, $reason, $count)));
        }
    }

    /** Verwaltungsrecht des angemeldeten, nicht gesperrten Kontos (wie AuthMode::switchTo()). */
    private static function privileged(Request $request, Authenticatable $admin): PasskeyEnforcementAccounts
    {
        if (! self::available()) {
            throw PasskeyEnforcementRefused::because('not_available');
        }
        $accounts = Federation::accounts();
        if (! $accounts instanceof PasskeyEnforcementAccounts) {
            throw PasskeyEnforcementRefused::because('resolver_missing');
        }
        $user = $request->user();
        if (! $user instanceof Authenticatable || (string) $user->getAuthIdentifier() !== (string) $admin->getAuthIdentifier()
            || $accounts->isLocked($admin) || ! $accounts->isPrivileged($admin)) {
            throw PasskeyEnforcementRefused::because('not_privileged');
        }

        return $accounts;
    }

    /** @param  callable(): void  $conditions */
    private static function guarded(string $to, Authenticatable $admin, callable $conditions): void
    {
        try {
            $conditions();
        } catch (PasskeyEnforcementRefused $e) {
            self::log('auth.passkey_enforcement_refused', ['to' => $to], self::actor($admin), $e->reason);

            throw $e;
        }
    }

    /**
     * Notausgang (Befehl, Wechsel auf `local`): schaltet auch dann aus, wenn das Sicherheitsprotokoll nicht schreibbar ist.
     *
     * @param  array<string, mixed>  $details
     */
    private static function turnOff(string $reason, ?Authenticatable $admin, ?Actor $actor, array $details = []): void
    {
        try {
            self::change(null, 'off', $reason, $admin, $actor, $details);
        } catch (Throwable $e) {
            rescue(fn () => report($e), report: false);
            self::change(null, 'off', $reason, $admin, $actor, log: false);
            rescue(fn () => Log::critical('Passkey-Durchsetzung ausgeschaltet, Eintrag im Sicherheitsprotokoll fehlt.', ['reason' => $reason]), report: false);
        }
    }

    /**
     * Stand wechseln: unter Sperre neu gelesen, Zeile und Protokoll zusammen oder gar nicht, Ereignis nach dem Abschluss.
     * So überschreibt ein gleichzeitiges Einschalten nie das Ausschalten im Notfall.
     *
     * @param  string|null  $expected  Stand, von dem aus gewechselt wird; null = von jedem anderen aus
     * @param  array<string, mixed>  $details
     * @return bool false, wenn der Stand inzwischen ein anderer ist (ohne Wirkung)
     */
    private static function change(?string $expected, string $to, string $reason, ?Authenticatable $admin, ?Actor $actor = null, array $details = [], bool $log = true): bool
    {
        return DB::transaction(function () use ($expected, $to, $reason, $admin, $actor, $details, $log): bool {
            self::latest(lock: true);   // wartet auf einen laufenden Wechsel; dessen neue Zeile zeigt erst das zweite Lesen
            $latest = self::latest(lock: true);
            $from = self::effective($latest);
            if ($reason === 'ready_expired') {
                if ($latest === null || $latest['stage'] !== 'ready' || $from !== 'off') {
                    return false;
                }
                $from = 'ready';
            } elseif ($expected === null ? $from === $to : $from !== $expected) {
                return false;
            }
            // immer nach der letzten Zeile, auch wenn die Uhr dieses Servers nachgeht: sonst gälte die alte weiter
            $now = CarbonImmutable::now()->startOfSecond();
            DB::table(self::TABLE)->insert(['id' => (string) Str::uuid7(), 'stage' => $to, 'reason' => $reason, 'changed_at' => $latest !== null && $latest['at']->greaterThanOrEqualTo($now) ? $latest['at']->addSecond() : $now]);
            if ($log) {
                self::log('auth.passkey_enforcement_changed', ['from' => $from, 'to' => $to] + $details, $actor ?? ($admin !== null ? self::actor($admin) : Actor::system()), $reason);
            }
            // ein Fehler beim Melden ändert nichts am Wechsel
            DB::afterCommit(fn () => rescue(fn () => event(new PasskeyEnforcementChanged($from, $to, $reason))));

            return true;
        });
    }

    private static function actor(Authenticatable $admin): Actor
    {
        $id = (string) $admin->getAuthIdentifier();

        return Str::isUuid($id) ? new Actor('user', $id) : Actor::system();
    }

    /** @param  array<string, mixed>  $details */
    private static function log(string $event, array $details, Actor $actor, string $reason): void
    {
        if (SecurityLog::installed()) {
            LocalLogin::log($event, null, $actor, $details, $reason);
        }
    }
}
