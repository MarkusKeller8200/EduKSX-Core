<?php

namespace EduKSX\Core\Accounts;

use Closure;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\RecoveryCodes;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Benutzerverwaltung (#95, KONZEPT-ANMELDUNG §3c, §3d PP6, §5; Rollenkonzept E122): Konten der eigenen Organisation
 * ansehen, sperren, entsperren und den zweiten Faktor zurücksetzen. Einladen und Freigeben: {@see AccountRequests};
 * Rollen: Rechteverwaltung. Die Oberfläche baut das Modul, sein Kontomodell schliesst es mit {@see ManagedAccounts} an.
 *
 * - **Ansehen** (`accounts.view`): feste Feldliste {@see ManagedAccount}.
 * - **Sperren und Entsperren** (`accounts.lock`): mit frischem zweitem Faktor, fester Grund, nie das eigene Konto, ein
 *   Notfallkonto, ein Konto mit mehr Rechten oder das letzte Verwaltungskonto.
 * - **Zweiten Faktor zurücksetzen** (`accounts.reset_factor`): mit frischem zweitem Faktor, nur bei Konten mit weniger
 *   Rechten (ZF1, ZF2). Bei einem privilegierten Konto bestätigt eine zweite Person innert 7 Tagen (PP6). Danach sind
 *   alle Faktoren und Sitzungen weg, die Person erhält einen Link an ihre Adresse und richtet den neuen Faktor selbst
 *   ein, zusammen mit ihrem Passwort oder einem Code, den ihr die Verwaltung persönlich gibt. Bis dahin öffnet das
 *   Passwort allein nichts: Das Modul fragt {@see mustUseLink()} bei jeder Anmeldung und vor jedem Einrichten.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental
 */
final class AccountManagement
{
    /** Gründe einer Sperre; kein Freitext. */
    public const LOCK_REASONS = [
        'left' => 'Austritt',
        'unused' => 'Konto wird nicht mehr gebraucht',
        'requested' => 'auf Wunsch der Person',
        'suspected_misuse' => 'Verdacht auf Missbrauch',
    ];

    public const LINK_MINUTES = 60;

    /** So lange wartet ein Antrag auf die zweite Person. */
    public const CONFIRM_DAYS = 7;

    /** So lange sperren eine fremde Änderung der Adresse das Zurücksetzen und ein Link per Mail das Passwort (PP6). */
    public const MAIL_DAYS = 7;

    /** So lange ändert, wer zurückgesetzt hat, weder Adresse noch Passwort dieses Kontos (ZF6). */
    public const SEPARATION_HOURS = 24;

    /** Vorgänge je handelnder Person innert 24 Stunden (ZF7). */
    private const RESETS_PER_DAY = 5;

    private const ATTEMPTS = 5;

    /** Sperren zwei Schritte einander gegenseitig, wiederholt sie die Datenbank. */
    private const TRIES = 3;

    private const RETENTION_DAYS = 30;

    private const LINK_INVALID = 'Der Link ist ungültig oder abgelaufen, oder die Angabe stimmt nicht.';

    private static int $mailsFailed = 0;

    public function __construct(private readonly ManagedAccounts $accounts) {}

    public static function installed(): bool
    {
        return Schema::hasTable(FactorReset::TABLE);
    }

    /**
     * Konten der eigenen Organisation.
     *
     * @return list<ManagedAccount>
     */
    public function accounts(Request $request): array
    {
        $actor = $this->actor($request, AccountRights::VIEW, critical: false);
        $organizationId = $this->accounts->organizationId($actor);
        $reasons = Gate::forUser($actor)->allows(AccountRights::LOCK);
        $accounts = [];
        foreach ($this->accounts->accounts($organizationId) as $account) {
            if ($account->organizationId === $organizationId) {   // auch wenn das Modul zu viel liefert
                $accounts[] = $account->withLockReason($reasons ? $account->lockReason : null);
            }
        }

        return $accounts;
    }

    /** Sperren und alle Sitzungen beenden. `$reason` ist ein Schlüssel aus {@see LOCK_REASONS}. */
    public function lock(Request $request, string $accountId, string $reason): void
    {
        $actor = $this->actor($request, AccountRights::LOCK);
        if (! isset(self::LOCK_REASONS[$reason])) {
            $this->deny('reason', 'Bitte einen Grund wählen.');
        }
        DB::transaction(function () use ($actor, $accountId, $reason): void {
            $account = $this->target($actor, $accountId, 0);
            if ($account->locked) {
                $this->deny('account', 'Dieses Konto ist schon gesperrt.');
            }
            if ($this->accounts->isLastAdministrator($account->id, $account->organizationId)) {
                $this->deny('account', 'Das letzte Konto der Verwaltung lässt sich nicht sperren.');
            }
            $this->accounts->lock($account->id, $reason);
            self::withdrawOf($account->id);
            self::log('accounts.locked', $actor, $account->id, $account->organizationId, ['cause' => $reason]);
        }, self::TRIES);
    }

    public function unlock(Request $request, string $accountId): void
    {
        $actor = $this->actor($request, AccountRights::LOCK);
        $this->assertLoggable($actor);
        DB::transaction(function () use ($actor, $accountId): void {
            $account = $this->target($actor, $accountId, 0);
            if (! $account->locked) {
                $this->deny('account', 'Dieses Konto ist nicht gesperrt.');
            }
            if (! $account->unlockable) {
                $this->deny('account', 'Diese Sperre lässt sich hier nicht aufheben.');
            }
            $this->accounts->unlock($account->id);
            self::log('accounts.unlocked', $actor, $account->id, $account->organizationId);
        }, self::TRIES);
    }

    /**
     * Zweiten Faktor zurücksetzen. Mit `$withCode` tritt ein einmaliger Code an die Stelle des Passworts; er erscheint
     * nur hier und wird persönlich oder über einen bekannten Kanal übergeben, nie per Mail (PP6).
     *
     * @return array{status: 'pending'|'issued', code: string|null} `pending`: eine zweite Person muss bestätigen und erhält dort den Code
     */
    public function resetFactor(Request $request, string $accountId, bool $withCode = false): array
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        $this->assertResettable($actor);
        self::expireOverdue();
        try {
            [$reset, $account, $token, $code] = $this->limited($actor, function () use ($actor, $accountId, $withCode): array {
                $account = $this->resettable($actor, $accountId);
                // ein früherer Link gilt nicht mehr; ein wartender Antrag bleibt bei der zweiten Person
                if ($this->open('pending', $account)->exists()) {
                    $this->deny('account', 'Für dieses Konto wartet schon ein Antrag auf die zweite Person.');
                }
                $this->open('issued', $account)->get()->each(fn (FactorReset $old) => self::close($old, 'expired'));
                $reset = new FactorReset;
                $reset->forceFill(['organization_id' => $account->organizationId, 'account_id' => $account->id, 'requested_by_id' => self::id($actor)]);
                if ($account->privileged) {
                    $reset->forceFill(['status' => 'pending', 'expires_at' => now()->addDays(self::CONFIRM_DAYS)])->save();
                    self::log('accounts.factor_reset_requested', $actor, $account->id, $account->organizationId, ['case' => $reset->id]);

                    return [$reset, $account, null, null];
                }

                return [$reset, $account, ...$this->perform($reset, $account, $actor, $withCode)];
            });
        } catch (UniqueConstraintViolationException) {
            $this->deny('account', 'Für dieses Konto läuft schon ein Vorgang. Bitte die Seite neu laden.');
        }
        if ($token === null) {
            return ['status' => 'pending', 'code' => null];
        }
        $this->notify($reset, $account, $token, $code !== null);

        return ['status' => 'issued', 'code' => $code];
    }

    /**
     * Anträge, die auf eine zweite Person warten, in der eigenen Organisation.
     *
     * @return Collection<int, FactorReset>
     */
    public function pendingResets(Request $request): Collection
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR, critical: false);

        return self::installed() ? $this->inOrganization($actor)->where('status', 'pending')->where('expires_at', '>', now())->orderBy('created_at')->get() : new Collection;
    }

    /**
     * Als zweite Person bestätigen: nie die erste und nie die betroffene. Die Regeln gelten beim Bestätigen nochmals.
     *
     * @return array{code: string|null}
     */
    public function confirmReset(Request $request, string $resetId, bool $withCode = false): array
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        $this->assertResettable($actor);
        [$reset, $account, $token, $code] = $this->limited($actor, function () use ($actor, $resetId, $withCode): array {
            $reset = $this->pending($actor, $resetId);
            if ($reset->requested_by_id === null || self::same($reset->requested_by_id, self::id($actor))) {
                $this->deny('account', 'Bestätigen muss eine zweite Person.');
            }
            if (! $this->accounts->hasRight($reset->requested_by_id, AccountRights::RESET_FACTOR, $reset->organization_id)) {
                $this->deny('account', 'Die erste Person hat dieses Recht nicht mehr. Bitte ablehnen und neu beantragen.');
            }
            $account = $this->resettable($actor, $reset->account_id);
            $reset->forceFill(['confirmed_by_id' => self::id($actor)]);

            return [$reset, $account, ...$this->perform($reset, $account, $actor, $withCode)];
        });
        $this->notify($reset, $account, $token, $code !== null);

        return ['code' => $code];
    }

    /** Antrag ablehnen oder, als erste Person, zurückziehen. */
    public function rejectReset(Request $request, string $resetId): void
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        DB::transaction(function () use ($actor, $resetId): void {
            $reset = $this->pending($actor, $resetId);
            if (self::same($reset->account_id, self::id($actor))) {
                $this->deny('account', 'Über das eigene Konto entscheidet eine andere Person.');
            }
            self::close($reset, 'rejected');
            self::log('accounts.factor_reset_rejected', $actor, $reset->account_id, $reset->organization_id, ['case' => $reset->id]);
        });
    }

    /**
     * Gilt der Link noch? Nur für die Seite «Zweiten Faktor einrichten»; nennt nie das Konto.
     *
     * @return array{needs: 'password'|'code'}|null
     */
    public function inspect(#[\SensitiveParameter] string $token): ?array
    {
        $reset = self::installed() ? FactorReset::query()->where('token_hash', hash('sha256', $token))->first() : null;

        return $reset instanceof FactorReset && $reset->isOpen('issued') ? ['needs' => $reset->code_hash !== null ? 'code' : 'password'] : null;
    }

    /**
     * Neuen zweiten Faktor einrichten: Link **und** Passwort bzw. Code. `$setup` speichert den neuen Faktor in derselben
     * Transaktion; wirft es eine Ausnahme, bleibt der Link gültig. Nach fünf falschen Angaben gilt er nicht mehr. Ist das
     * Konto seit dem Zurücksetzen privilegiert und hat keine zweite Person bestätigt, gilt er auch nicht.
     *
     * @param  Closure(string): void  $setup  erhält die Konto-ID
     */
    public function completeReset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret, Closure $setup): void
    {
        $done = self::installed() && DB::transaction(function () use ($token, $secret, $setup): bool {
            $reset = FactorReset::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            $account = $this->provenAccount($reset, $secret);
            if (! $reset instanceof FactorReset || $account === null) {
                return false;
            }
            $this->finish($reset, $account, $setup, passkey: false);

            return true;
        });
        if (! $done) {
            $this->deny('token', self::LINK_INVALID);
        }
    }

    /**
     * Link und Angabe prüfen, ohne den Vorgang abzuschliessen: Ein Passkey entsteht erst mit der nächsten Anfrage. Bis dahin bleibt
     * {@see mustUseLink()} true. Fehlversuche zählen wie bei {@see completeReset()}.
     *
     * @return array{case: string, account_id: string}|null
     *
     * @internal für {@see PasskeySetup}
     */
    public function proveReset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): ?array
    {
        return self::installed() ? DB::transaction(function () use ($token, $secret): ?array {
            $reset = FactorReset::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            $account = $this->provenAccount($reset, $secret);

            return $reset instanceof FactorReset && $account !== null ? ['case' => $reset->id, 'account_id' => $account->id] : null;
        }) : null;
    }

    /**
     * Geprüften Vorgang mit einem Passkey abschliessen; false, wenn er nicht mehr gilt.
     *
     * @param  Closure(string): void  $setup
     *
     * @internal für {@see PasskeySetup}
     */
    public function finishReset(string $case, string $accountId, Closure $setup): bool
    {
        return self::installed() && DB::transaction(function () use ($case, $accountId, $setup): bool {
            $reset = FactorReset::query()->lockForUpdate()->find($case);
            $account = $this->openAccount($reset);
            if (! $reset instanceof FactorReset || $account === null || ! self::same($account->id, $accountId)) {
                return false;
            }
            $this->finish($reset, $account, $setup, passkey: true);

            return true;
        });
    }

    /** @param  Closure(string): void  $setup */
    private function finish(FactorReset $reset, ManagedAccount $account, Closure $setup, bool $passkey): void
    {
        self::close($reset, 'used');   // zuerst: `$setup` darf {@see mustUseLink()} selbst fragen
        $setup($account->id);
        PasskeyRequirement::restored($account->id, $account->organizationId, $passkey);
        self::log('accounts.factor_restored', null, $account->id, $account->organizationId, ['case' => $reset->id]);
    }

    /** Konto zu einem offenen Vorgang, bei dem auch die Angabe stimmt; hält Fehlversuche fest. */
    private function provenAccount(?FactorReset $reset, #[\SensitiveParameter] string $secret): ?ManagedAccount
    {
        $account = $this->openAccount($reset);
        if ($reset === null || $account === null || $this->proves($reset, $secret)) {
            return $account;
        }
        $reset->forceFill(['attempts' => $reset->attempts + 1]);
        $reset->attempts >= self::ATTEMPTS ? self::close($reset, 'expired') : $reset->save();
        self::log('accounts.factor_restore_failed', null, $account->id, $account->organizationId, ['case' => $reset->id, 'attempts' => $reset->attempts], 'denied');

        return null;
    }

    private function openAccount(?FactorReset $reset): ?ManagedAccount
    {
        if ($reset === null || ! $reset->isOpen('issued')) {
            return null;
        }
        $account = $this->accounts->account($reset->account_id, $reset->organization_id);
        if ($account === null || $account->locked) {
            return null;
        }
        if ($account->privileged && $reset->requested_by_id !== null && $reset->confirmed_by_id === null) {   // ohne erste Person: auf dem Server ausgelöst
            self::close($reset, 'expired');
            self::log('accounts.factor_restore_failed', null, $account->id, $account->organizationId, ['case' => $reset->id, 'cause' => 'second_person'], 'denied');

            return null;
        }

        return $account;
    }

    /**
     * Auf dem Server zurücksetzen (ZF2): für Konten, die niemand mit mehr Rechten zurücksetzen kann, nur mit schriftlichem Auftrag und immer
     * mit Code. Die Person erhält den Link per Mail und den Code persönlich.
     *
     * @internal nur für `eduksx:zweiter-faktor`
     */
    public function resetOnServer(string $accountId, ?string $organizationId, string $reference): string
    {
        $this->assertReady();
        self::expireOverdue();
        [$reset, $account, $token, $code] = DB::transaction(function () use ($accountId, $organizationId, $reference): array {
            $account = $this->accounts->account($accountId, $organizationId);
            if ($account === null || $account->organizationId !== $organizationId || ! self::same($account->id, $accountId)) {
                $this->deny('account', 'Dieses Konto gibt es in dieser Organisation nicht.');
            }
            if ($account->emergency) {
                $this->deny('account', 'Notfallkonten verwaltet der Befehl eduksx:notfallkonto.');
            }
            $this->assertOpenable($account);
            $this->open('pending', $account)->get()->each(fn (FactorReset $old) => self::close($old, 'expired'));
            $this->open('issued', $account)->get()->each(fn (FactorReset $old) => self::close($old, 'expired'));
            $reset = new FactorReset;
            $reset->forceFill(['organization_id' => $account->organizationId, 'account_id' => $account->id]);

            return [$reset, $account, ...$this->perform($reset, $account, null, true, $reference)];
        }, self::TRIES);
        $this->notify($reset, $account, $token, true);

        return (string) $code;
    }

    /**
     * Darf diese Person Adresse oder Passwort des Kontos ändern oder zurücksetzen? Nicht innert 24 Stunden, nachdem sie dessen
     * zweiten Faktor zurückgesetzt hat (ZF6), auch nicht als zweite Person. Das Modul fragt vor jeder solchen Änderung.
     */
    public static function mayChangeCredentials(Authenticatable $actor, string $accountId): bool
    {
        if (! self::installed()) {
            return true;
        }
        $id = strtolower(self::id($actor));

        return ! FactorReset::query()->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('reset_at', '>', now()->subHours(self::SEPARATION_HOURS))
            ->where(fn (Builder $query) => $query->whereRaw('lower(requested_by_id) = ?', [$id])->orWhereRaw('lower(confirmed_by_id) = ?', [$id]))->exists();
    }

    /**
     * Wurde der zweite Faktor zurückgesetzt und noch nicht über den Link neu eingerichtet? Dann öffnet das Passwort keine
     * Sitzung, und ein neuer Faktor entsteht nur über {@see completeReset()} (PP6): Sonst genügte ein Passwort, das jemand
     * vor dem Zurücksetzen gesetzt hat. Gilt auch, wenn der Link verfallen ist; dann hilft ein neuer Vorgang.
     */
    public static function mustUseLink(string $accountId): bool
    {
        $last = self::installed() ? FactorReset::query()->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->whereNotNull('reset_at')
            ->orderByDesc('reset_at')->orderByDesc('id')->first() : null;

        return $last instanceof FactorReset && $last->status !== 'used';
    }

    /** @return int Anzahl verfallener Vorgänge */
    public static function expireOverdue(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $count = 0;
        foreach (FactorReset::query()->whereIn('status', FactorReset::OPEN)->where('expires_at', '<=', now())->pluck('id') as $id) {
            $count += DB::transaction(function () use ($id): int {
                $reset = FactorReset::query()->lockForUpdate()->find($id);
                if (! $reset instanceof FactorReset || ! in_array($reset->status, FactorReset::OPEN, true) || $reset->expires_at->isFuture()) {
                    return 0;
                }
                self::close($reset, 'expired');

                return 1;
            });
        }

        return $count;
    }

    /**
     * Abgeschlossene Vorgänge nach 30 Tagen löschen; das Sicherheitsprotokoll behält den Vorgang. Der letzte bleibt, solange
     * die Person noch keinen neuen Faktor hat ({@see mustUseLink()}).
     */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $count = 0;
        foreach (FactorReset::query()->whereNotIn('status', FactorReset::OPEN)->where('updated_at', '<', now()->subDays(self::RETENTION_DAYS))->orderBy('reset_at')->orderBy('id')->get() as $reset) {
            // zuerst die älteren: Bliebe ein verfallener ohne den späteren erledigten, wäre die Person wieder ausgesperrt
            if ($reset->status === 'used' && FactorReset::query()->where('account_id', $reset->account_id)->where('id', '<>', $reset->id)->where('reset_at', '<=', $reset->reset_at)->exists()) {
                continue;
            }
            $waiting = $reset->reset_at !== null && $reset->status !== 'used' && ! FactorReset::query()->where('account_id', $reset->account_id)
                ->where('id', '<>', $reset->id)->where('reset_at', '>=', $reset->reset_at)->exists();
            $count += $waiting ? 0 : (int) $reset->delete();
        }

        return $count;
    }

    /** Konto gelöscht: seine Vorgänge löschen, Verweise auf es als handelnde Person entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $id = strtolower($accountId);
        $count = FactorReset::query()->whereRaw('lower(account_id) = ?', [$id])->delete();
        self::withdrawOf($id);   // ohne diese Person liesse sich nicht mehr prüfen, ob zwei gehandelt haben

        // ohne `updated_at`: Es bestimmt die Frist zum Löschen
        return $count + FactorReset::query()->toBase()->whereRaw('lower(requested_by_id) = ?', [$id])->update(['requested_by_id' => null])
            + FactorReset::query()->toBase()->whereRaw('lower(confirmed_by_id) = ?', [$id])->update(['confirmed_by_id' => null]);
    }

    /** @return array{0: string, 1: string|null} Link-Token und Code */
    private function perform(FactorReset $reset, ManagedAccount $account, ?Authenticatable $actor, bool $withCode, ?string $reference = null): array
    {
        if (! $withCode && $this->passwordFromMail($account->id)) {
            $this->deny('code', 'Das Passwort dieses Kontos wurde vor Kurzem zurückgesetzt. Zurücksetzen geht nur mit einem persönlich übergebenen Code.');
        }
        $token = Str::random(64);
        $code = $withCode ? RecoveryCodes::generate(1) : null;
        $this->accounts->clearSecondFactor($account->id);
        Passkeys::forgetAccount($account->id);
        $reset->forceFill(['status' => 'issued', 'token_hash' => hash('sha256', $token), 'code_hash' => $code['hashes'][0] ?? null, 'attempts' => 0,
            'reset_at' => now(), 'expires_at' => now()->addMinutes(self::LINK_MINUTES)])->save();
        self::log('accounts.factor_reset', $actor, $account->id, $account->organizationId, ['case' => $reset->id, 'second_person' => $reset->confirmed_by_id !== null, 'code' => $withCode], reason: $reference);

        return [$token, $code['plain'][0] ?? null];
    }

    private function proves(FactorReset $reset, #[\SensitiveParameter] string $secret): bool
    {
        if ($reset->code_hash !== null) {
            return RecoveryCodes::use($secret, [$reset->code_hash]) !== null;
        }

        return $this->accounts->verifyPassword($reset->account_id, $secret) && ! $this->passwordFromMail($reset->account_id);
    }

    /** Dann wäre das Postfach der einzige Faktor (PP6). */
    private function passwordFromMail(string $accountId): bool
    {
        $at = $this->accounts->passwordResetByLinkAt($accountId);

        return $at !== null && $at->getTimestamp() > now()->subDays(self::MAIL_DAYS)->getTimestamp();
    }

    /** ZF2, PP6: wen darf diese Person zurücksetzen? */
    private function resettable(Authenticatable $actor, string $accountId): ManagedAccount
    {
        $account = $this->target($actor, $accountId, 1);
        $this->assertOpenable($account);

        return $account;
    }

    /** PP6 und Anmeldedienst: gilt auch auf dem Server. */
    private function assertOpenable(ManagedAccount $account): void
    {
        if ($account->locked) {
            $this->deny('account', 'Dieses Konto ist gesperrt.');
        }
        $changed = $this->accounts->addressChangedByOtherAt($account->id);
        if ($changed !== null && $changed->getTimestamp() > now()->subDays(self::MAIL_DAYS)->getTimestamp()) {
            $this->deny('account', 'Die Adresse dieses Kontos wurde vor Kurzem durch eine andere Person geändert. Zurücksetzen geht erst 7 Tage danach.');
        }
        $federated = Federation::accounts();
        $user = $federated?->find($account->id);
        if ($federated !== null && ($user === null || ! AuthMode::allowsLocal($user))) {
            $this->deny('account', 'Dieses Konto meldet sich über den Anmeldedienst an. Sein zweiter Faktor wird dort zurückgesetzt.');
        }
    }

    /** Konto der eigenen Organisation, das diese Person verwalten darf; `$rank` = so viel mehr Rechte braucht sie mindestens. */
    private function target(Authenticatable $actor, string $accountId, int $rank): ManagedAccount
    {
        $organizationId = $this->accounts->organizationId($actor);
        $account = $this->accounts->account($accountId, $organizationId);
        if ($account === null || $account->organizationId !== $organizationId || ! self::same($account->id, $accountId)) {
            $this->deny('account', 'Dieses Konto gibt es nicht.');
        }
        if (self::same($account->id, self::id($actor))) {
            $this->deny('account', 'Das eigene Konto verwaltet eine andere Person.');
        }
        if ($account->emergency) {
            $this->deny('account', 'Notfallkonten werden nur auf dem Server verwaltet.');
        }
        if ($this->accounts->compareRights($actor, $account->id) < $rank) {
            $this->deny('account', $rank > 0 ? 'Dieses Konto hat gleich viele oder mehr Rechte. Zurücksetzen geht nur auf dem Server (eduksx:zweiter-faktor).' : 'Dieses Konto hat mehr Rechte.');
        }

        return $account;
    }

    private function pending(Authenticatable $actor, string $resetId): FactorReset
    {
        $reset = self::installed() && Str::isUuid($resetId) ? $this->inOrganization($actor)->lockForUpdate()->find($resetId) : null;
        if (! $reset instanceof FactorReset || ! $reset->isOpen('pending')) {
            $this->deny('account', 'Der Antrag ist erledigt oder verfallen.');
        }

        return $reset;
    }

    /** @return Builder<FactorReset> */
    private function inOrganization(Authenticatable $actor): Builder
    {
        $organizationId = $this->accounts->organizationId($actor);

        return FactorReset::query()->when($organizationId === null, fn (Builder $query) => $query->whereNull('organization_id'), fn (Builder $query) => $query->where('organization_id', $organizationId));
    }

    /** @return Builder<FactorReset> */
    private function open(string $status, ManagedAccount $account): Builder
    {
        return FactorReset::query()->where('account_id', $account->id)->where('status', $status)->lockForUpdate();
    }

    private static function close(FactorReset $reset, string $status): void
    {
        $reset->forceFill(['status' => $status, 'token_hash' => null, 'code_hash' => null])->save();
        if ($status === 'expired') {
            self::log('accounts.factor_reset_expired', null, $reset->account_id, $reset->organization_id, ['case' => $reset->id]);
        }
    }

    /** Wer gesperrt oder gelöscht wird, soll nichts mehr in Gang haben: weder einen Antrag noch einen Code, den diese Person kennt. */
    private static function withdrawOf(string $accountId): void
    {
        if (self::installed()) {
            $id = strtolower($accountId);
            FactorReset::query()->whereIn('status', FactorReset::OPEN)
                ->where(fn (Builder $query) => $query->whereRaw('lower(requested_by_id) = ?', [$id])->orWhereRaw('lower(confirmed_by_id) = ?', [$id]))
                ->orderBy('id')->lockForUpdate()->get()->each(fn (FactorReset $reset) => self::close($reset, 'expired'));
        }
    }

    /** ZF4: ohne Eintrag mit der handelnden Person kein Schritt, der ein Konto öffnen kann. Sperren geht immer. */
    private function assertLoggable(Authenticatable $actor): void
    {
        if (! SecurityLog::installed() || ! Str::isUuid(self::id($actor))) {
            $this->deny('account', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }
    }

    private function assertResettable(Authenticatable $actor): void
    {
        $this->assertReady();
        $this->assertLoggable($actor);
    }

    private function assertReady(): void
    {
        if (! self::installed()) {
            $this->deny('account', 'Zurücksetzen ist noch nicht eingerichtet (Tabelle '.FactorReset::TABLE.').');
        }
        if (self::contact() === null) {
            $this->deny('account', 'Für die Kontrolle fehlt eine Funktionsadresse (EDUKSX_ACCOUNT_CONTACT).');
        }
        if (! SecurityLog::installed()) {
            $this->deny('account', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }
    }

    /**
     * Schritt in einer Transaktion, je handelnder Person nur einer aufs Mal: Sonst zählten gleichzeitige Anfragen einander
     * nicht (ZF7).
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    private function limited(Authenticatable $actor, Closure $step): mixed
    {
        $lock = Cache::lock('eduksx.accounts.factor-reset.'.hash('sha256', strtolower(self::id($actor))), 30);
        if (! $lock->get()) {
            $this->deny('account', 'Ein anderer Vorgang läuft noch. Bitte nochmals versuchen.');
        }
        try {
            $this->assertBelowLimit($actor);

            return DB::transaction($step, self::TRIES);
        } finally {
            $lock->release();
        }
    }

    private function assertBelowLimit(Authenticatable $actor): void
    {
        $id = strtolower(self::id($actor));
        $count = FactorReset::query()->where(fn (Builder $query) => $query->where('created_at', '>', now()->subDay())->orWhere('reset_at', '>', now()->subDay()))
            ->where(fn (Builder $query) => $query->whereRaw('lower(requested_by_id) = ?', [$id])->orWhereRaw('lower(confirmed_by_id) = ?', [$id]))->count();
        if ($count >= self::RESETS_PER_DAY) {
            self::log('accounts.factor_reset_limited', $actor, self::id($actor), $this->accounts->organizationId($actor), ['limit' => self::RESETS_PER_DAY], 'denied');
            $this->deny('account', 'Zu viele Rücksetzungen innert 24 Stunden. Bitte später oder durch eine andere Person.');
        }
    }

    private static function contact(): ?string
    {
        $contact = config('eduksx.account_management.contact');

        return is_string($contact) && filter_var($contact, FILTER_VALIDATE_EMAIL) !== false ? $contact : null;
    }

    /** Der Faktor ist schon weg: Ein Fehler beim Versand steht im Protokoll; ein neuer Vorgang schickt einen neuen Link. */
    private function notify(FactorReset $reset, ManagedAccount $account, #[\SensitiveParameter] string $token, bool $code): void
    {
        // nie url(): der Host der Anfrage gehört nicht in eine Mail, die ein Konto öffnet
        $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('eduksx.account_management.link', 'konto/zweiter-faktor'), '/').'/'.$token;
        foreach (['reset' => [$account->email, new AccountManagementMail('reset', $url, $code, $reset->id)], 'notice' => [(string) self::contact(), new AccountManagementMail('notice', case: $reset->id)]] as $kind => [$address, $mail]) {
            $before = self::$mailsFailed;
            try {
                Mail::to($address)->queue($mail->afterCommit());
            } catch (Throwable $e) {
                Log::warning('eduksx.accounts.mail_failed', ['kind' => $kind, 'exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
                if (self::$mailsFailed === $before) {   // mit `sync` hat die Mail den Fehler schon festgehalten
                    self::mailFailed($reset->id, $kind);
                }
            }
        }
    }

    /** @internal Zustellung gescheitert, sofort oder nach allen Versuchen der Warteschlange */
    public static function mailFailed(?string $case, string $kind): void
    {
        self::$mailsFailed++;
        $reset = $case !== null && self::installed() ? FactorReset::query()->find($case) : null;
        if ($reset instanceof FactorReset) {
            self::log('accounts.factor_reset_mail_failed', null, $reset->account_id, $reset->organization_id, ['case' => $reset->id, 'kind' => $kind], 'failed');
        }
    }

    private function actor(Request $request, string $right, bool $critical = true): Authenticatable
    {
        $actor = $request->user();
        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows($right) || ! $this->accounts->isActive($actor)) {
            $this->deny('account', 'Für diesen Schritt fehlt das Recht.');
        }
        if ($critical && ! StepUp::isFresh($request)) {
            $this->deny('account', 'Bitte zuerst mit dem zweiten Faktor bestätigen.');
        }

        return $actor;
    }

    private static function id(Authenticatable $account): string
    {
        return (string) $account->getAuthIdentifier();
    }

    private static function same(string $a, string $b): bool
    {
        return strtolower($a) === strtolower($b);
    }

    /** @param  array<string, mixed>  $details  nur Schlüssel und Vorgang: nie Name, Adresse, Link, Code oder Art des Faktors */
    private static function log(string $action, ?Authenticatable $actor, string $accountId, ?string $organizationId, array $details = [], string $result = 'ok', ?string $reason = null): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        $id = $actor !== null ? self::id($actor) : null;
        SecurityLog::step($action, ['type' => 'account', 'id' => $accountId], $result, $organizationId, $details, $reason,
            $actor !== null ? new Actor('user', Str::isUuid((string) $id) ? $id : null) : ($reason !== null ? new Actor('console') : Actor::system()));
    }

    private function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
