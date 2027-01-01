<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\LocalExit;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Settings\Settings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * Passkey-Pflicht für lokale Konten (#424, KONZEPT-ANMELDUNG §3d PP1, PP2, PP10). Für Konten aus Ident gilt
 * `Federation\PasskeyEnforcement`; beide laufen im Modus `mixed` nebeneinander.
 *
 * - **Geltung:** alle Konten ausser reinen Lernenden, selbst registrierten Externen, Notfallkonten und Konten, die sich über
 *   den Anbieter anmelden ({@see PasskeyAccount::underDuty()}).
 * - **Frist** ab dem Einschalten: 30 Tage (`auth.passkey_grace_days`, höchstens 90), für privilegierte Konten 7 Tage. Ein
 *   später angelegtes Konto hat keine Frist, es richtet den Passkey bei der Aktivierung ein (PP11).
 * - **Danach** führt das Passwort nur noch zur Einrichtung ({@see PasskeySetup}). 90 Tage nach der Frist wird ein Konto ohne
 *   Passkey gesperrt und verliert den Einmalcode; zurück geht es nur über die Verwaltung (PP6).
 * - **Einschalten** nur, wenn ein Verwaltungskonto einen Passkey hat und beide Notfallkonten bereit sind. Ab Werk schaltet der
 *   tägliche Lauf die Pflicht ein, sobald das erfüllt ist (`eduksx.auth.passkey_required`); wer sie ausschaltet, bei dem bleibt
 *   sie aus. Der Stand steht in einer eigenen Tabelle, damit er sich nie ohne die Bedingungen setzen lässt.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental
 */
final class PasskeyRequirement
{
    public const CHANGES = 'auth_passkey_requirement_changes';

    public const STATES = 'account_passkey_states';

    public const GRACE_SETTING = 'auth.passkey_grace_days';

    public const GRACE_DAYS = 30;

    public const GRACE_DAYS_MAX = 90;

    public const PRIVILEGED_DAYS = 7;

    /** So lange nach der Frist bleibt ein Konto ohne Passkey bestehen, dann wird es gesperrt. */
    public const DEACTIVATE_DAYS = 90;

    /** Schlüssel des Sperrgrunds für {@see ManagedAccounts::lock()}. */
    public const LOCK_REASON = 'no_passkey';

    private const RETENTION_DAYS = 365;

    /** Beendete Ausnahmen zählen für die Deaktivierung; danach braucht es sie nicht mehr. */
    private const STATE_DAYS = 180;

    private const PROBLEMS = [
        'not_available' => 'Die Passkey-Pflicht ist noch nicht eingerichtet (Tabellen, Bibliothek, Anschluss des Moduls oder Sicherheitsprotokoll fehlen).',
        'contact_missing' => 'Für die Kontrolle fehlt eine Funktionsadresse (EDUKSX_ACCOUNT_CONTACT).',
        'admin_passkey_missing' => 'Zuerst muss mindestens ein Konto der Verwaltung einen Passkey haben und sich damit einmal angemeldet haben.',
        'emergency_missing' => 'Zuerst müssen beide Notfallkonten bereit sein.',
    ];

    public function __construct(private readonly PasskeyAccounts $accounts) {}

    public static function installed(): bool
    {
        return Schema::hasTable(self::CHANGES) && Schema::hasTable(self::STATES) && Schema::hasTable(PasskeySetup::LINKS);
    }

    /** Seit wann die Pflicht gilt; null = aus. */
    public static function enabledAt(): ?CarbonImmutable
    {
        if (! app()->bound(PasskeyAccounts::class) || ! self::installed()) {
            return null;
        }
        $latest = self::latest();

        return $latest !== null && $latest->stage === 'on' ? CarbonImmutable::parse((string) $latest->changed_at) : null;
    }

    /**
     * Was zum Einschalten noch fehlt.
     *
     * @return array<string, string> Schlüssel → Meldung; leer = bereit
     */
    public function problems(): array
    {
        $missing = [];
        if (! self::installed() || ! Passkeys::available() || ! SecurityLog::installed()) {
            $missing[] = 'not_available';
        } else {
            if (PasskeyMail::contact() === null) {
                $missing[] = 'contact_missing';
            }
            if (! $this->administratorHasPasskey()) {
                $missing[] = 'admin_passkey_missing';
            }
            $resolver = Federation::accounts();
            if (! $resolver instanceof AccountResolver || ! $resolver instanceof ModeAccounts || ! EmergencyAccess::ready($resolver)) {
                $missing[] = 'emergency_missing';
            }
        }

        return array_intersect_key(self::PROBLEMS, array_flip($missing));
    }

    /** Einschalten; das Recht prüft das Modul an seiner Route, der Core das Verwaltungskonto und den frischen Faktor. */
    public function enable(Request $request): void
    {
        $actor = $this->administrator($request);
        if (! StepUp::isFresh($request)) {
            self::deny('passkey', 'Bitte zuerst mit dem zweiten Faktor bestätigen.');
        }
        $problems = $this->problems();
        if ($problems !== []) {
            self::log('passkey.requirement_refused', $actor, null, null, ['cause' => (string) array_key_first($problems)], 'denied');
            self::deny('passkey', implode(' ', $problems));
        }
        self::change('on', 'admin', $actor);
    }

    /** Ausschalten nur mit frisch bestätigtem Passkey (wie PM6); ohne ihn bleibt der Befehl auf dem Server. */
    public function disable(Request $request): void
    {
        $actor = $this->administrator($request);
        if (! StepUp::isFreshWithPasskey($request)) {
            self::log('passkey.requirement_refused', $actor, null, null, ['cause' => 'passkey_missing'], 'denied');
            self::deny('passkey', 'Bitte zuerst mit dem Passkey bestätigen.');
        }
        self::change('off', 'admin', $actor);
    }

    /** @internal Notfall auf dem Server (`eduksx:passkey-pflicht off`) */
    public static function disableOnServer(string $reference): bool
    {
        return self::installed() && self::change('off', 'command', null, $reference);
    }

    /** Gilt die Pflicht jetzt für dieses Konto, auch während der Frist? Nicht während einer Ausnahme. */
    public function applies(string $accountId): bool
    {
        $account = $this->accounts->passkeyAccount($accountId);

        return $account !== null && $this->covers($account) && ! self::excepted($account, self::state($account->id));
    }

    /**
     * Gilt eine Pflicht, die allgemeine (§3d) oder jene der Lernenden (§3e), ohne Rücksicht auf eine Ausnahme?
     *
     * @internal
     */
    public function covers(PasskeyAccount $account): bool
    {
        return StudentPasskeys::since($this->accounts, $account) !== null || (self::enabledAt() !== null && $this->subject($account));
    }

    /** Ende der Frist; null, wenn die Pflicht für dieses Konto nicht gilt. Für Lernende {@see StudentPasskeys::dueAt()}. */
    public function dueAt(string $accountId): ?CarbonImmutable
    {
        $account = $this->accounts->passkeyAccount($accountId);
        $enabled = self::enabledAt();

        return $account !== null && $enabled !== null && $this->subject($account) ? $this->due($account, $enabled, self::state($account->id)) : null;
    }

    /**
     * Wie geht es nach dem richtigen Passwort weiter? `$secondFactor`: Hat die Person in dieser Anmeldung auch den Einmalcode
     * richtig eingegeben? Ein Wiederherstellungscode zählt nicht. Bei jeder Anmeldung fragen, auch solange die Pflicht aus ist. `Open`
     * heisst «wie bisher»: Ob nach den Rechten ein zweiter Faktor nötig ist, prüft weiterhin das Modul. Nennt
     * {@see StudentPasskeys::dueAt()} eine Frist, führen `Prompt` und `Setup` zu {@see StudentPasskeys::request()} statt zu {@see PasskeySetup}.
     */
    public function afterPassword(string $accountId, bool $secondFactor): PasskeyStep
    {
        $account = $this->accounts->passkeyAccount($accountId);
        if ($account === null || $account->locked || AccountManagement::mustUseLink($account->id)) {
            return PasskeyStep::Link;
        }
        $state = self::state($account->id);
        if ($state?->deactivated_at !== null) {
            return PasskeyStep::Link;   // ohne Einmalcode und ohne Passkey wäre das Passwort der einzige Faktor
        }
        $student = StudentPasskeys::since($this->accounts, $account);
        if ($student !== null && ! self::excepted($account, $state)) {
            if (StudentPasskeys::hasPasskey($account, $student)) {
                return PasskeyStep::Passkey;   // kein Passwort als Rückfall, auch nicht in der Frist (PL2)
            }

            return StudentPasskeys::due($account, $student)->isFuture() && ($secondFactor || ! $account->hasCode()) ? PasskeyStep::Prompt : PasskeyStep::Setup;
        }
        $enabled = self::enabledAt();
        if ($enabled === null || ! $this->subject($account)) {
            // mit dem Passkey ging der Einmalcode verloren: Auch ohne Pflicht öffnet das Passwort allein nichts mehr
            return ! $secondFactor && ! $account->hasCode() && Schema::hasTable(Passkeys::TABLE) && Passkeys::count($account->id) > 0 ? PasskeyStep::Passkey : PasskeyStep::Open;
        }
        $hasPasskey = Passkeys::countUsable($account->id, $enabled) > 0;
        if (self::excepted($account, $state)) {
            return $secondFactor ? PasskeyStep::Open : ($hasPasskey ? PasskeyStep::Passkey : PasskeyStep::Link);
        }
        $grace = $this->due($account, $enabled, $state)->isFuture();
        if ($hasPasskey) {
            return $grace && $secondFactor ? PasskeyStep::Open : PasskeyStep::Passkey;
        }

        return $grace && ($secondFactor || (! $account->privileged && ! $account->hasCode())) ? PasskeyStep::Prompt : PasskeyStep::Setup;
    }

    /**
     * Darf die Person ihr Konto beim Verknüpfen mit einem Anbieter mit dem Passwort bestätigen (PP8)? true = ja, `$code` ist dabei geprüft;
     * false = nur mit dem Passkey; null = keine Pflicht, es gilt die Regel der Anmeldung über den Anbieter. In der Frist genügt das Passwort,
     * solange noch kein Passkey eingerichtet ist.
     *
     * @internal `Federation\LinkPolicy`
     */
    public function passwordLinks(string $accountId, #[\SensitiveParameter] ?string $code): ?bool
    {
        $account = $this->accounts->passkeyAccount($accountId);
        if ($account === null) {
            return null;
        }
        $second = fn (): bool => $code !== null && $code !== '' && $this->accounts->verifyCode($account->id, $code);
        if (StudentPasskeys::since($this->accounts, $account) !== null && ! self::excepted($account, self::state($account->id))) {
            return $this->afterPassword($account->id, $second())->opensSession();
        }
        $enabled = self::enabledAt();
        if ($enabled === null || ! $this->subject($account)) {
            return $this->afterPassword($account->id, $account->hasCode())->opensSession() ? null : false;
        }

        return $this->afterPassword($account->id, $second())->opensSession() && (Passkeys::countUsable($account->id, $enabled) === 0 || self::excepted($account, self::state($account->id)));
    }

    /**
     * Täglicher Lauf: ab Werk einschalten, Ausnahmen beenden, Konten nach der Frist sperren, Reste löschen.
     *
     * @return array{enabled: bool, exceptions: int, deactivated: int, codes: int}
     */
    public function maintain(): array
    {
        $result = ['enabled' => false, 'exceptions' => 0, 'deactivated' => 0, 'codes' => 0];
        if (! self::installed()) {
            return $result;
        }
        if (self::latest() === null && filter_var(config('eduksx.auth.passkey_required', true), FILTER_VALIDATE_BOOL) && $this->problems() === []) {
            $result['enabled'] = self::change('on', 'default', null);
        }
        foreach (DB::table(self::STATES)->whereNotNull('exception_until')->whereNull('exception_ended_at')->pluck('account_id') as $id) {
            $result['exceptions'] += (int) $this->closeException((string) $id);
        }
        $enabled = self::enabledAt();
        if ($enabled !== null && Schema::hasTable(Passkeys::TABLE)) {
            $holders = array_flip(DB::table(Passkeys::TABLE)->where(fn (Builder $query) => $query->whereNotNull('last_used_on')->orWhere('created_on', '>=', $enabled->toDateString()))->distinct()->pluck('account_id')->map(fn (mixed $id): string => strtolower((string) $id))->all());
            foreach ($this->accounts->passkeyAccounts() as $account) {
                try {
                    $done = $this->afterGrace($account, $enabled, isset($holders[strtolower($account->id)]));
                    if ($done !== null) {
                        $result[$done]++;
                    }
                } catch (Throwable $e) {   // ein Konto hält die übrigen nicht auf
                    Log::error('eduksx.passkeys.maintain_failed', ['exception' => $e::class]);
                }
            }
        }
        PasskeySetup::prune();
        $before = now()->subDays(self::STATE_DAYS);
        DB::table(self::STATES)->whereNull('deactivated_at')->where(fn (Builder $query) => $query->whereNull('exception_until')->orWhere('exception_ended_at', '<', $before))
            ->where(fn (Builder $query) => $query->whereNull('restored_at')->orWhere('restored_at', '<', $before))->delete();
        $latest = self::latest();
        if ($latest !== null) {
            DB::table(self::CHANGES)->where('changed_at', '<', now()->subDays(self::RETENTION_DAYS))->where('id', '<>', $latest->id)->delete();
        }

        return $result;
    }

    /** Konto gelöscht: Angaben löschen, Verweis auf es als erteilende Person entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $id = strtolower($accountId);

        return DB::table(self::STATES)->whereRaw('lower(account_id) = ?', [$id])->delete()
            + DB::table(PasskeySetup::LINKS)->whereRaw('lower(account_id) = ?', [$id])->delete()
            + DB::table(self::STATES)->whereRaw('lower(exception_by_id) = ?', [$id])->update(['exception_by_id' => null]);
    }

    /**
     * Faktor neu eingerichtet: Eine Deaktivierung ist damit erledigt, mit einem Passkey auch die Ausnahme. Ohne Passkey zählt
     * die Zeit bis zur Sperre ab jetzt.
     *
     * @internal
     */
    public static function restored(string $accountId, ?string $organizationId, bool $passkey): void
    {
        if (! self::installed()) {
            return;
        }
        $rows = DB::table(self::STATES)->whereRaw('lower(account_id) = ?', [strtolower($accountId)]);
        if ($passkey) {
            $rows->delete();

            return;
        }
        if ($rows->exists()) {
            $rows->update(['deactivated_at' => null, 'restored_at' => now(), 'updated_at' => now()]);
        } elseif (self::enabledAt() !== null) {
            DB::table(self::STATES)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'account_id' => $accountId, 'restored_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @internal */
    public static function state(string $accountId): ?stdClass
    {
        $row = self::installed() ? DB::table(self::STATES)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->first() : null;

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Läuft eine Ausnahme? Ein privilegiertes Konto hat nie eine, auch wenn es das Recht erst später erhielt (PP7).
     *
     * @internal
     */
    public static function excepted(PasskeyAccount $account, ?stdClass $state): bool
    {
        return ! $account->privileged && $state !== null && $state->exception_until !== null && $state->exception_ended_at === null
            && CarbonImmutable::parse((string) $state->exception_until)->isFuture();
    }

    /**
     * Fällt das Konto unter die Pflicht und meldet es sich überhaupt lokal an?
     *
     * @internal
     */
    public function subject(PasskeyAccount $account): bool
    {
        return $account->underDuty() && self::signsInLocally($account);
    }

    /** @internal */
    public static function signsInLocally(PasskeyAccount $account): bool
    {
        if (AuthMode::current() === 'local') {
            return ! LocalExit::blocksLocal($account->id);
        }
        $user = Federation::accounts()?->find($account->id);

        return $user !== null && AuthMode::allowsLocal($user);
    }

    /**
     * @param  array<string, mixed>  $details  nur Schlüssel: nie Name, Adresse, Link, Code oder Grund einer Ausnahme
     *
     * @internal
     */
    public static function log(string $action, ?Authenticatable $actor, ?string $accountId, ?string $organizationId, array $details = [], string $result = 'ok', ?string $reason = null): void
    {
        if (! SecurityLog::installed()) {
            return;
        }
        $id = $actor !== null ? (string) $actor->getAuthIdentifier() : null;
        SecurityLog::step($action, $accountId !== null ? ['type' => 'account', 'id' => $accountId] : null, $result, $organizationId, $details, $reason,
            $actor !== null ? new Actor('user', Str::isUuid((string) $id) ? $id : null) : ($reason !== null ? new Actor('console') : Actor::system()));
    }

    /** @internal */
    public static function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * Je Konto nur ein Schritt aufs Mal: Einrichten und Sperren überholen einander sonst.
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     *
     * @internal
     */
    public static function exclusive(string $accountId, Closure $step): mixed
    {
        $lock = Cache::lock('eduksx.passkeys.account.'.hash('sha256', strtolower($accountId)), 30);
        if (! $lock->get()) {
            self::deny('passkey', 'Ein anderer Vorgang läuft noch. Bitte nochmals versuchen.');
        }
        try {
            return $step();
        } finally {
            $lock->release();
        }
    }

    private function due(PasskeyAccount $account, CarbonImmutable $enabled, ?stdClass $state): CarbonImmutable
    {
        $created = CarbonImmutable::instance($account->createdAt);
        if ($account->dutySince === null && $created->greaterThan($enabled)) {
            $due = $created;   // neues Konto: Einrichtung bei der Aktivierung (PP11)
        } else {
            // solange sich das Konto nur über den Anbieter anmeldete, lief keine Frist
            $start = self::later(self::later($enabled, AuthMode::localAgainSince()), $account->dutySince);
            $due = $start->addDays(self::graceDays());
            if ($account->privileged) {
                $due = $due->min(self::later($start, $account->privilegedSince)->addDays(self::PRIVILEGED_DAYS));
            }
        }

        // nach einer Ausnahme beginnt keine neue Frist, aber die Zeit bis zur Sperre zählt ab ihrem Ende
        $ended = $state->exception_ended_at ?? $state->exception_until ?? null;
        $ended = $ended !== null ? CarbonImmutable::parse((string) $ended) : null;

        return $ended !== null && $ended->isPast() ? $due->max($ended) : $due;
    }

    private static function later(CarbonImmutable $a, ?DateTimeInterface $b): CarbonImmutable
    {
        return $b === null ? $a : $a->max(CarbonImmutable::instance($b));
    }

    /** @internal */
    public static function graceDays(): int
    {
        $settings = app(Settings::class);
        $days = array_key_exists(self::GRACE_SETTING, $settings->definitions()) ? $settings->int(self::GRACE_SETTING) : self::GRACE_DAYS;

        return max(1, min(self::GRACE_DAYS_MAX, $days));
    }

    /** @return 'deactivated'|'codes'|null */
    private function afterGrace(PasskeyAccount $account, CarbonImmutable $enabled, bool $hasPasskey): ?string
    {
        if ($account->locked || ($hasPasskey && ! $account->hasCode()) || ! $this->subject($account)) {
            return null;
        }
        $state = self::state($account->id);
        if (self::excepted($account, $state) || $state?->deactivated_at !== null) {
            return null;
        }
        $due = $this->due($account, $enabled, $state);
        if ($hasPasskey) {
            if ($due->isFuture()) {
                return null;
            }
            DB::transaction(function () use ($account): void {
                $this->accounts->forgetCode($account->id);
                self::log('passkey.code_removed', null, $account->id, $account->organizationId);
            });

            return 'codes';
        }
        $restored = $state?->restored_at !== null ? CarbonImmutable::parse((string) $state->restored_at) : null;
        if (self::later(self::later($due, $account->unlockedAt), $restored)->addDays(self::DEACTIVATE_DAYS)->isFuture()) {
            return null;
        }

        return self::exclusive($account->id, fn (): ?string => DB::transaction(function () use ($account, $enabled): ?string {
            // neu gelesen: eben eingerichtet, gesperrt oder mit einer Ausnahme
            $current = $this->accounts->passkeyAccount($account->id);
            if ($current === null || $current->locked || self::excepted($current, self::state($account->id)) || Passkeys::countUsable($account->id, $enabled) > 0 || $this->accounts->isLastAdministrator($account->id, $account->organizationId)) {
                return null;   // oder niemand könnte die Organisation mehr verwalten
            }
            $this->accounts->clearSecondFactor($account->id);
            $this->accounts->lock($account->id, self::LOCK_REASON);
            DB::table(self::STATES)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->delete();
            DB::table(PasskeySetup::LINKS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->delete();
            DB::table(self::STATES)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $account->organizationId, 'account_id' => $account->id,
                'deactivated_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            self::log('passkey.account_deactivated', null, $account->id, $account->organizationId);

            return 'deactivated';
        }));
    }

    /** Abgelaufene Ausnahme beenden, ebenso jene eines inzwischen privilegierten Kontos. */
    private function closeException(string $accountId): bool
    {
        $account = $this->accounts->passkeyAccount($accountId);

        return DB::transaction(function () use ($accountId, $account): bool {
            $row = DB::table(self::STATES)->where('account_id', $accountId)->lockForUpdate()->first();
            if (! $row instanceof stdClass || $row->exception_until === null || $row->exception_ended_at !== null || ($account !== null && self::excepted($account, $row))) {
                return false;
            }
            $until = CarbonImmutable::parse((string) $row->exception_until);
            DB::table(self::STATES)->where('id', $row->id)->update(['exception_ended_at' => $until->min(CarbonImmutable::now()), 'updated_at' => now()]);
            self::log('passkey.exception_ended', null, $accountId, $row->organization_id !== null ? (string) $row->organization_id : null, ['case' => (string) $row->id, 'cause' => $until->isFuture() ? 'privileged' : 'expired']);

            return true;
        });
    }

    private function administratorHasPasskey(): bool
    {
        foreach ($this->accounts->passkeyAccounts() as $account) {
            if ($account->administrator && ! $account->locked && ! $account->emergency && Passkeys::countUsable($account->id) > 0) {
                return true;
            }
        }

        return false;
    }

    private function administrator(Request $request): Authenticatable
    {
        $actor = $request->user();
        if ($actor instanceof Authenticatable && $this->accounts->isActive($actor)) {
            $account = $this->accounts->passkeyAccount((string) $actor->getAuthIdentifier());
            if ($account !== null && ! $account->locked && ($account->administrator || $account->emergency)) {
                return $actor;
            }
        }
        self::deny('passkey', 'Für diesen Schritt fehlt das Recht.');
    }

    /** @param  'admin'|'default'|'command'  $reason */
    private static function change(string $stage, string $reason, ?Authenticatable $actor, ?string $reference = null): bool
    {
        $log = fn () => self::log('passkey.requirement_changed', $actor, null, null, ['to' => $stage, 'cause' => $reason], reason: $reference);
        $changed = DB::transaction(function () use ($stage, $reason, $log): bool {
            $latest = self::latest(lock: true);
            if ($latest !== null && ($latest->stage === $stage || $reason === 'default')) {
                return false;   // ohne Zeile wird auch «aus» festgehalten: Dann schaltet der tägliche Lauf nicht von selbst ein
            }
            $now = CarbonImmutable::now()->startOfSecond();
            $before = $latest !== null ? CarbonImmutable::parse((string) $latest->changed_at) : null;   // auch bei nachgehender Uhr die neuste Zeile
            DB::table(self::CHANGES)->insert(['id' => (string) Str::uuid7(), 'stage' => $stage, 'reason' => $reason, 'changed_at' => $before !== null && $before->greaterThanOrEqualTo($now) ? $before->addSecond() : $now]);
            if ($reason !== 'command') {
                $log();
            }
            DB::afterCommit(fn () => rescue(fn () => event(new PasskeyRequirementChanged($stage === 'on', $reason))));

            return true;
        });
        if ($changed && $reason === 'command') {
            rescue($log);   // Notausgang: ein gestörtes Protokoll hält ihn nicht auf
        }

        return $changed;
    }

    private static function latest(bool $lock = false): ?stdClass
    {
        $query = DB::table(self::CHANGES)->orderByDesc('changed_at')->orderByDesc('id');
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return $row instanceof stdClass ? $row : null;
    }
}
