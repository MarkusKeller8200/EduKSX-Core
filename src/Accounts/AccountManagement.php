<?php

namespace EduKSX\Core\Accounts;

use Closure;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\RecoveryCodes;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\ProfileRefresh;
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
use Illuminate\Support\Facades\RateLimiter;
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
 * - **Sperren und Entsperren** (`accounts.lock`, ZF9): mit frischem zweitem Faktor, fester Grund, bis und mit Rang 3
 *   ({@see AccountRank}); nie das eigene Konto oder das letzte Verwaltungskonto. War ein Verdacht der Grund, entsperrt ein
 *   geschütztes Konto nur eine zweite Person.
 * - **Zweiten Faktor zurücksetzen** (`accounts.reset_factor`, ZF10): mit frischem zweitem Faktor, bis und mit Rang 2. Bei
 *   Rang 2 bestätigt eine zweite Person innert 7 Tagen, und es braucht Link und Code. Danach sind
 *   alle Faktoren und Sitzungen weg, die Person erhält einen Link an ihre Adresse und richtet den neuen Faktor selbst
 *   ein, zusammen mit ihrem Passwort oder einem Code, den ihr die Verwaltung persönlich gibt. Bis dahin öffnet das
 *   Passwort allein nichts: Das Modul fragt {@see mustUseLink()} bei jeder Anmeldung und vor jedem Einrichten.
 *
 * Rang 4, beim Zurücksetzen auch Rang 3, und Konten mit Rechten in mehreren Organisationen: nur auf dem Server
 * (`eduksx:konto-sperre`, `eduksx:zweiter-faktor`). Fehler kommen als ValidationException mit deutscher Meldung; eine
 * Abweisung wegen des Rangs nennt weder Rang noch Organisation noch Grund (ZF8).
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

    /** Sperre beim Rückweg von Ident auf die lokale Anmeldung (AU4, #632); setzt nur {@see IdentReturn}. */
    public const RETURNED = 'ident_return';

    public const LINK_MINUTES = 60;

    /** So lange wartet ein Antrag auf die zweite Person. */
    public const CONFIRM_DAYS = 7;

    /** So lange sperren eine fremde Änderung der Adresse das Zurücksetzen und ein Link per Mail das Passwort (PP6). */
    public const MAIL_DAYS = 7;

    /** So lange ändert, wer zurückgesetzt hat, weder Adresse noch Passwort dieses Kontos (ZF6). */
    public const SEPARATION_HOURS = 24;

    /** Dasselbe bei einem geschützten Konto, für beide Personen (ZF10). */
    public const SEPARATION_DAYS_PROTECTED = 7;

    /** Vorgänge je handelnder Person innert 24 Stunden (ZF7). */
    private const RESETS_PER_DAY = 5;

    private const ATTEMPTS = 5;

    /** Sperren zwei Schritte einander gegenseitig, wiederholt sie die Datenbank. */
    private const TRIES = 3;

    private const RETENTION_DAYS = 30;

    /** Sperren aus diesen Gründen hebt eine Person allein auf; jede andere zählt als Sicherheitsvorfall (ZF9). */
    private const HARMLESS = ['left', 'unused', 'requested', self::RETURNED, PasskeyRequirement::LOCK_REASON];

    /** Bei jeder Abweisung wegen des Kontos dieselbe (ZF8). */
    private const NOT_HERE = 'Dieser Schritt ist für dieses Konto hier nicht möglich. Bitte wenden Sie sich an den Betrieb.';

    private const CHECK_MISSING = 'Bitte angeben, wie Sie die Anfrage geprüft haben: persönlich oder mit einem Rückruf auf eine schon bekannte Nummer. Sonst geht es nicht weiter.';

    private const LINK_INVALID = 'Der Link ist ungültig oder abgelaufen, oder die Angabe stimmt nicht.';

    private static int $mailsFailed = 0;

    private ?ManagedAccount $refusedFor = null;

    private ?ManagedAccount $uncheckedFor = null;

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
        [$account, $rank] = $this->counted($actor, function () use ($actor, $accountId, $reason): array {
            $account = $this->target($actor, $accountId);
            $rank = $this->rank($actor, $account);
            $this->assertLockable($account, $reason);
            if ($rank > AccountRank::MANAGEMENT || self::elsewhere($account) || $this->accounts->isLastAdministrator($account->id, $account->organizationId)) {
                $this->refuse($account);
            }
            $this->accounts->lock($account->id, $reason);
            self::withdrawOf($account->id);
            self::log('accounts.locked', $actor, $account->id, $account->organizationId, ['cause' => $reason]);

            return [$account, $rank];
        });
        $this->tell($account, 'locked', $rank);
    }

    /**
     * Sperre des Moduls aufheben. Nach einer Sperre wegen eines Sicherheitsvorfalls hebt sie bei einem geschützten Konto nur eine
     * andere Person auf als jene, die gesperrt hat (ZF9).
     *
     * @param  RequestCheck|null  $check  Prüfweg der Anfrage, ab Rang 2 Pflicht (ZF11), nach dem Rückweg von Ident bei jedem Konto (AU4)
     */
    public function unlock(Request $request, string $accountId, ?RequestCheck $check = null): void
    {
        $actor = $this->actor($request, AccountRights::LOCK);
        $this->assertLoggable($actor);
        [$account, $rank] = $this->counted($actor, function () use ($actor, $accountId, $check): array {
            $account = $this->target($actor, $accountId);
            $rank = $this->rank($actor, $account);
            if (! $account->locked) {
                $this->deny('account', 'Dieses Konto ist nicht gesperrt.');
            }
            $this->assertReturned($account);
            if ($rank > AccountRank::MANAGEMENT || self::elsewhere($account) || ! $account->unlockable) {
                $this->refuse($account);
            }
            if ($rank > AccountRank::NORMAL) {
                $by = in_array($account->lockReason, self::HARMLESS, true) ? '' : self::lockedBy($account);
                if ($by === null || self::same($by, self::id($actor)) || self::contact() === null) {
                    if (self::contact() === null) {
                        Log::warning('eduksx.accounts.contact_missing');   // in der Antwort verriete es den Rang
                    }
                    $this->refuse($account);
                }
            }
            $checked = $this->checked($account, $account->organizationId !== null && IdentTransitions::returned($account->organizationId) ? max($rank, AccountRank::PROTECTED) : $rank, $check);   // nach dem Rückweg bei jedem Konto (AU4)
            $this->accounts->unlock($account->id);
            self::log('accounts.unlocked', $actor, $account->id, $account->organizationId, $checked);

            return [$account, $rank];
        });
        $this->tell($account, 'unlocked', $rank);
    }

    /**
     * Zweiten Faktor zurücksetzen. Mit `$withCode` tritt ein einmaliger Code an die Stelle des Passworts; er erscheint
     * nur hier und wird persönlich oder über einen bekannten Kanal übergeben, nie per Mail (PP6). Bei einem geschützten
     * Konto gibt es ihn immer, bei der zweiten Person (ZF10).
     *
     * @param  RequestCheck|null  $check  Prüfweg der Anfrage, ab Rang 2 Pflicht (ZF11); bei Rang 1 ohne Wirkung und nicht im Protokoll
     * @return array{status: 'pending'|'issued', code: string|null} `pending`: eine zweite Person muss bestätigen und erhält dort den Code
     */
    public function resetFactor(Request $request, string $accountId, bool $withCode = false, ?RequestCheck $check = null): array
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        $this->assertResettable($actor);
        self::expireOverdue();
        try {
            [$reset, $account, $token, $code] = $this->limited($actor, function () use ($actor, $accountId, $withCode, $check): array {
                [$account, $rank] = $this->resettable($actor, $accountId);
                // ein früherer Link gilt nicht mehr; ein wartender Antrag bleibt bei der zweiten Person
                if ($this->open('pending', $account)->exists()) {
                    $this->deny('account', 'Für dieses Konto wartet schon ein Antrag auf die zweite Person.');
                }
                $this->open('issued', $account)->get()->each(fn (FactorReset $old) => self::close($old, 'expired'));
                $reset = new FactorReset;
                $reset->forceFill(['organization_id' => $account->organizationId, 'account_id' => $account->id, 'requested_by_id' => self::id($actor)]);
                if ($rank > AccountRank::NORMAL) {
                    $this->assertSecondPerson($actor, $account);
                    $checked = $this->checked($account, $rank, $check);
                    $reset->forceFill(['status' => 'pending', 'expires_at' => now()->addDays(self::CONFIRM_DAYS)])->save();
                    self::log('accounts.factor_reset_requested', $actor, $account->id, $account->organizationId, ['case' => $reset->id] + $checked);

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
     * Prüfweg festhalten, bevor das Modul selbst die Adresse oder das Passwort einer anderen Person ändert (ZF11). Bei Rang 1 geschieht
     * nichts; ab Rang 2 geht es ohne Prüfweg nicht weiter. Ob die Änderung überhaupt zulässig ist, sagt {@see mayChangeCredentials()}.
     */
    public function requestChecked(Request $request, string $accountId, ?RequestCheck $check): void
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        $this->assertLoggable($actor);
        try {
            $account = $this->target($actor, $accountId);
            $checked = $this->checked($account, $this->rank($actor, $account), $check);
        } catch (ValidationException $e) {
            $this->refused($actor);
            throw $e;
        }
        if ($checked !== []) {
            self::log('accounts.request_checked', $actor, $account->id, $account->organizationId, $checked);
        }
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
     * Den Code übergibt sie der betroffenen Person persönlich.
     *
     * @return array{code: string}
     */
    public function confirmReset(Request $request, string $resetId): array
    {
        $actor = $this->actor($request, AccountRights::RESET_FACTOR);
        $this->assertResettable($actor);
        [$reset, $account, $token, $code] = $this->limited($actor, function () use ($actor, $resetId): array {
            $reset = $this->pending($actor, $resetId);
            if ($reset->requested_by_id === null || self::same($reset->requested_by_id, self::id($actor))) {
                $this->deny('account', 'Bestätigen muss eine zweite Person.');
            }
            if (! $this->accounts->hasRight($reset->requested_by_id, AccountRights::RESET_FACTOR, $reset->organization_id)) {
                $this->deny('account', 'Die erste Person hat dieses Recht nicht mehr. Bitte ablehnen und neu beantragen.');
            }
            [$account] = $this->resettable($actor, $reset->account_id);
            $reset->forceFill(['confirmed_by_id' => self::id($actor)]);

            return [$reset, $account, ...$this->perform($reset, $account, $actor, true)];
        });
        $this->notify($reset, $account, $token, true);

        return ['code' => (string) $code];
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
     * Transaktion; wirft es eine Ausnahme, bleibt der Link gültig. Nach fünf falschen Angaben gilt er nicht mehr. Steht
     * das Konto inzwischen auf einem Rang, für den der Vorgang nicht genügt, gilt er auch nicht.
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
        $rank = $this->rank(null, $account);
        if ($reset->requested_by_id !== null && ($rank > AccountRank::PROTECTED || ($rank > AccountRank::NORMAL && ($reset->confirmed_by_id === null || $reset->code_hash === null)))) {   // ohne erste Person: auf dem Server ausgelöst
            self::close($reset, 'expired');
            self::log('accounts.factor_restore_failed', null, $account->id, $account->organizationId, ['case' => $reset->id, 'cause' => 'second_person'], 'denied');

            return null;
        }

        return $account;
    }

    /**
     * Auf dem Server zurücksetzen (ZF2): für Konten, die sich in der Benutzerverwaltung nicht zurücksetzen lassen, nur mit schriftlichem Auftrag, zwei Personen und immer
     * mit Code. Die Person erhält den Link per Mail und den Code persönlich.
     *
     * @internal nur für `eduksx:zweiter-faktor`
     */
    public function resetOnServer(string $accountId, ?string $organizationId, string $reference): string
    {
        $this->assertReady();
        self::expireOverdue();
        [$reset, $account, $token, $code] = DB::transaction(function () use ($accountId, $organizationId, $reference): array {
            $account = $this->onServer($accountId, $organizationId);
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
     * Auf dem Server sperren (ZF9): auch Konten, die in der Benutzerverwaltung niemand sperren darf, und das letzte der Verwaltung.
     *
     * @internal nur für `eduksx:konto-sperre`
     */
    public function lockOnServer(string $accountId, ?string $organizationId, string $reason, string $reference): void
    {
        if (! isset(self::LOCK_REASONS[$reason])) {
            $this->deny('reason', 'Grund: '.implode(', ', array_keys(self::LOCK_REASONS)).'.');
        }
        [$account, $withdrawn] = DB::transaction(function () use ($accountId, $organizationId, $reason): array {
            $account = $this->onServer($accountId, $organizationId);
            $this->assertLockable($account, $reason);
            $this->accounts->lock($account->id, $reason);

            return [$account, self::withdrawOf($account->id, false)];
        }, self::TRIES);
        foreach ($withdrawn as $reset) {
            rescue(fn () => self::logExpired($reset));
        }
        rescue(fn () => self::log('accounts.locked', null, $account->id, $account->organizationId, ['cause' => $reason], reason: $reference));   // die Sperre geht vor (NK4)
        $this->tell($account, 'locked', (int) rescue(fn (): int => $this->rank(null, $account), AccountRank::PLATFORM));
    }

    /**
     * Auf dem Server entsperren (ZF9): nur eine Sperre des Moduls, nie eine aus Ident oder mit eigenem Weg.
     *
     * @internal nur für `eduksx:konto-sperre`
     */
    public function unlockOnServer(string $accountId, ?string $organizationId, string $reference): void
    {
        [$account, $rank] = DB::transaction(function () use ($accountId, $organizationId, $reference): array {
            $account = $this->onServer($accountId, $organizationId);
            if (! $account->locked) {
                $this->deny('account', 'Dieses Konto ist nicht gesperrt.');
            }
            if (! $account->unlockable) {
                $this->deny('account', 'Diese Sperre lässt sich hier nicht aufheben: Sie kommt aus Ident oder hat einen eigenen Weg.');
            }
            $this->assertReturned($account);
            $this->accounts->unlock($account->id);
            self::log('accounts.unlocked', null, $account->id, $account->organizationId, reason: $reference);

            return [$account, $this->rank(null, $account)];
        }, self::TRIES);
        $this->tell($account, 'unlocked', $rank);
    }

    /**
     * Alle Konten einer Organisation sperren, die auf die lokale Anmeldung zurückkehrt (AU4, Auflage 100). Schon gesperrte behalten
     * ihren Grund, Notfallkonten bleiben bedienbar. Ein Konto mit Rechten in einer weiteren Organisation ist nur in dieser gesperrt,
     * damit für die übrigen alles bleibt (Auflage 99).
     *
     * @internal für {@see IdentReturn}, in dessen Transaktion
     *
     * @return array{locked: int, already: int, elsewhere: int}
     */
    public function lockReturned(string $organizationId, string $reference): array
    {
        $count = ['locked' => 0, 'already' => 0, 'elsewhere' => 0];
        foreach ($this->accounts->accounts($organizationId) as $account) {
            if ($account->emergency || $account->organizationId === null || ! self::same($account->organizationId, $organizationId)) {
                continue;
            }
            $elsewhere = self::elsewhere($account);
            if ($elsewhere) {   // auch wenn es schon gesperrt ist: Jene Sperre kann über die andere Organisation wieder fallen
                AccessState::record($organizationId, AccessState::ACCOUNT, 'locked', $account->id);
            }
            if ($account->locked) {
                $count['already']++;

                continue;
            }
            if ($elsewhere) {
                $count['elsewhere']++;
            } else {
                $this->accounts->lock($account->id, self::RETURNED);
                self::withdrawOf($account->id);
                $count['locked']++;
            }
            self::log('accounts.locked', null, $account->id, $account->organizationId, ['cause' => self::RETURNED], reason: $reference);
        }

        return $count;
    }

    /** Nach dem Rückweg von Ident: entsperren erst nach dem Abgleich der Schule und wenn das Konto von Ident gelöst ist (AU4). */
    private function assertReturned(ManagedAccount $account): void
    {
        if ($account->organizationId === null || ! IdentTransitions::returned($account->organizationId)) {
            return;
        }
        if (IdentTransitions::awaitsReconciliation($account->organizationId)) {
            $this->deny('account', 'Die Schule hat ihre Konten noch nicht mit der Personalliste abgeglichen. Bis dahin bleibt jedes Konto gesperrt.');
        }
        if (IdentAccounts::isLinked($account->id)) {
            $this->deny('account', 'Dieses Konto meldet sich noch über EduKSX-Ident an. Zuerst nach Prüfung der Identität auf Passwort umstellen, dann entsperren.');
        }
    }

    /**
     * Darf diese Person Adresse oder Passwort des Kontos ändern oder zurücksetzen? Nicht innert 24 Stunden, nachdem sie dessen
     * zweiten Faktor zurückgesetzt hat (ZF6), bei einem geschützten Konto nicht innert 7 Tagen, auch nicht als zweite Person
     * (ZF10). Das Modul fragt vor jeder solchen Änderung.
     */
    public static function mayChangeCredentials(Authenticatable $actor, string $accountId): bool
    {
        if (! self::installed()) {
            return true;
        }
        $id = strtolower(self::id($actor));
        $last = FactorReset::query()->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('reset_at', '>', now()->subDays(self::SEPARATION_DAYS_PROTECTED))
            ->where(fn (Builder $query) => $query->whereRaw('lower(requested_by_id) = ?', [$id])->orWhereRaw('lower(confirmed_by_id) = ?', [$id]))->get();

        return $last->isEmpty() || ($last->every(fn (FactorReset $reset): bool => $reset->confirmed_by_id === null && $reset->reset_at !== null && $reset->reset_at->isBefore(now()->subHours(self::SEPARATION_HOURS)))
            && AccountRank::of($accountId) === AccountRank::NORMAL);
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

    /**
     * Passkey nach der Bestätigung durch die Lehrperson eingerichtet (PL9): Ein offener oder verfallener Vorgang ist damit erledigt.
     *
     * @internal für {@see PasskeySetup}
     */
    public static function settle(string $accountId): void
    {
        if (self::mustUseLink($accountId)) {
            FactorReset::query()->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->whereNotNull('reset_at')->where('status', '<>', 'used')->get()
                ->each(fn (FactorReset $reset) => self::close($reset, 'used'));
        }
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
        if (! $withCode && $this->accounts instanceof StudentPasskeyAccounts && ($student = $this->accounts->passkeyAccount($account->id)) !== null && StudentPasskeys::since($this->accounts, $student) !== null) {
            $this->deny('code', 'Lernende unter der Passkey-Pflicht haben kein Passwort. Zurücksetzen geht nur mit einem persönlich übergebenen Code.');
        }
        if (! $withCode && $this->passwordFromMail($account->id)) {
            $this->deny('code', 'Das Passwort dieses Kontos wurde vor Kurzem zurückgesetzt. Zurücksetzen geht nur mit einem persönlich übergebenen Code.');
        }
        if (! ProfileRefresh::addressUsable($account->id)) {
            $this->deny('account', 'EduKSX-Ident bestätigt die Adresse dieses Kontos nicht mehr. Bitte zuerst eine gültige Adresse eintragen.');
        }
        if (! $withCode && ! ProfileRefresh::mayRecover($account->id)) {
            $this->deny('code', 'Die Adresse dieses Kontos ist neu. Zurücksetzen geht in den ersten 7 Tagen nur mit einem persönlich übergebenen Code.');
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

    /**
     * ZF10: wen darf diese Person zurücksetzen? Beim Antrag und nochmals beim Ausführen.
     *
     * @return array{0: ManagedAccount, 1: int}
     */
    private function resettable(Authenticatable $actor, string $accountId): array
    {
        $account = $this->target($actor, $accountId);
        $rank = $this->rank($actor, $account);
        if ($rank > AccountRank::PROTECTED || self::elsewhere($account)) {
            $this->refuse($account);
        }
        $this->assertOpenable($account);

        return [$account, $rank];
    }

    /**
     * Prüfweg der Anfrage (ZF11): ab Rang 2 Pflicht. Fehlt er, steht das im Protokoll, denn die Frage verrät den Rang.
     *
     * @return array{check?: string}
     */
    private function checked(ManagedAccount $account, int $rank, ?RequestCheck $check): array
    {
        if ($rank <= AccountRank::NORMAL) {
            return [];
        }
        if ($check === null) {
            $this->uncheckedFor = $account;
            $this->deny('check', self::CHECK_MISSING);
        }

        return ['check' => $check->value];
    }

    /** Gibt es in der Organisation überhaupt eine zweite Person der Kontoverwaltung? Sonst geht es nur auf dem Server (ZF10). */
    private function assertSecondPerson(Authenticatable $actor, ManagedAccount $account): void
    {
        foreach ($this->accounts->accounts($account->organizationId) as $other) {
            if ($other->privileged && ! $other->locked && ! $other->emergency && $other->organizationId === $account->organizationId
                && ! self::same($other->id, self::id($actor)) && ! self::same($other->id, $account->id)
                && $this->accounts->hasRight($other->id, AccountRights::RESET_FACTOR, $account->organizationId)) {
                return;
            }
        }
        $this->refuse($account);
    }

    /**
     * Rang des Kontos: der höhere aus dem, was der Core führt, und dem, was das Modul meldet. Die handelnde Person steht als
     * Kontoverwaltung mindestens auf Rang 3, für die Plattform auf Rang 4.
     */
    /** @internal Rang 1 und tiefer als die handelnde Person? Derselbe Massstab für Ausnahmen von der Passkey-Pflicht (ZF8, PP7). */
    public function isOrdinary(Authenticatable $actor, string $accountId, ?string $organizationId): bool
    {
        $account = $this->accounts->account($accountId, $organizationId);

        return $account !== null && $this->rank($actor, $account) === AccountRank::NORMAL;
    }

    /** @internal Rang des Kontos für andere Abläufe mit zweiter Person, z. B. die Auskunft (#681) */
    public function rankOf(ManagedAccount $account): int
    {
        return $this->rank(null, $account);
    }

    private function rank(?Authenticatable $actor, ManagedAccount $account): int
    {
        $rank = max(AccountRank::of($account->id), $account->emergency ? AccountRank::PLATFORM : AccountRank::NORMAL, $account->privileged ? AccountRank::PROTECTED : AccountRank::NORMAL);
        if ($rank < AccountRank::MANAGEMENT) {
            foreach (AccountRank::managementRights() as $right) {
                if ($this->accounts->hasRight($account->id, $right, $account->organizationId)) {   // auch wenn das Modul noch «alle Rechte» vergleicht
                    $rank = AccountRank::MANAGEMENT;
                    break;
                }
            }
        }
        if ($actor === null) {
            return $rank;
        }
        $own = $account->organizationId === null ? AccountRank::PLATFORM : max(AccountRank::MANAGEMENT, AccountRank::of(self::id($actor)));
        $compared = $this->accounts->compareRights($actor, $account->id);

        return max($rank, match (true) {
            $compared < 0 => AccountRank::PLATFORM,
            $compared === 0 => $own,
            $account->privileged => $own - 1,   // tiefer als die handelnde Person, im Zweifel knapp
            default => AccountRank::NORMAL,
        });
    }

    /**
     * Hat das Konto Rechte in mehreren oder in einer anderen Organisation (ZF9, ZF10)? Eine Sperre des Moduls träfe auch jene.
     *
     * @internal
     */
    public static function elsewhere(ManagedAccount $account): bool
    {
        $organizations = AccountRank::organizations($account->id);

        return count($organizations) > 1 || ($account->organizationId !== null && array_diff($organizations, [strtolower($account->organizationId)]) !== []);
    }

    /** Wer hat das Konto zuletzt gesperrt? null, wenn es nicht im Sicherheitsprotokoll steht oder das Konto dieser Person gelöscht ist. */
    private static function lockedBy(ManagedAccount $account): ?string
    {
        $table = SecurityLog::table();
        if (! Schema::hasColumn($table, 'target_id')) {
            return null;
        }
        $last = DB::table($table)->whereIn('action', ['accounts.locked', 'accounts.unlocked'])->where('target_type', 'account')->where('target_id', strtolower($account->id))->orderByDesc('id')->first(['action', 'actor_id', 'details']);
        $details = $last !== null && is_string($last->details) ? json_decode($last->details, true) : null;

        // nur der Eintrag dieser Sperre: nicht einer früheren, aufgehobenen oder mit anderem Grund
        return $last !== null && $last->action === 'accounts.locked' && is_array($details) && ($details['cause'] ?? null) === $account->lockReason && is_string($last->actor_id) && $last->actor_id !== '' ? $last->actor_id : null;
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

    /** Konto der eigenen Organisation, nie das eigene. */
    private function target(Authenticatable $actor, string $accountId): ManagedAccount
    {
        $organizationId = $this->accounts->organizationId($actor);
        $account = $this->accounts->account($accountId, $organizationId);
        if ($account === null || $account->organizationId !== $organizationId || ! self::same($account->id, $accountId)) {
            $this->deny('account', 'Dieses Konto gibt es nicht.');
        }
        if (self::same($account->id, self::id($actor))) {
            $this->deny('account', 'Das eigene Konto verwaltet eine andere Person.');
        }

        return $account;
    }

    private function onServer(string $accountId, ?string $organizationId): ManagedAccount
    {
        $account = $this->accounts->account($accountId, $organizationId);
        if ($account === null || $account->organizationId !== $organizationId || ! self::same($account->id, $accountId)) {
            $this->deny('account', 'Dieses Konto gibt es in dieser Organisation nicht.');
        }
        if ($account->emergency) {
            $this->deny('account', 'Notfallkonten verwaltet der Befehl eduksx:notfallkonto.');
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

    private static function close(FactorReset $reset, string $status, bool $log = true): void
    {
        $reset->forceFill(['status' => $status, 'token_hash' => null, 'code_hash' => null])->save();
        if ($status === 'expired' && $log) {
            self::logExpired($reset);
        }
    }

    private static function logExpired(FactorReset $reset): void
    {
        self::log('accounts.factor_reset_expired', null, $reset->account_id, $reset->organization_id, ['case' => $reset->id]);
    }

    /**
     * Wer gesperrt oder gelöscht wird, soll nichts mehr in Gang haben: weder einen Antrag noch einen Code, den diese Person kennt.
     *
     * @return list<FactorReset> beendete Vorgänge; ohne `$log` hält sie der Aufrufer selbst fest
     */
    private static function withdrawOf(string $accountId, bool $log = true): array
    {
        $open = [];
        if (self::installed()) {
            $id = strtolower($accountId);
            $open = FactorReset::query()->whereIn('status', FactorReset::OPEN)
                ->where(fn (Builder $query) => $query->whereRaw('lower(requested_by_id) = ?', [$id])->orWhereRaw('lower(confirmed_by_id) = ?', [$id]))
                ->orderBy('id')->lockForUpdate()->get()->each(fn (FactorReset $reset) => self::close($reset, 'expired', $log))->all();
        }

        return array_values($open);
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
        $this->assertContact();
        if (! SecurityLog::installed()) {
            $this->deny('account', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }
    }

    private function assertContact(): void
    {
        if (self::contact() === null) {
            $this->deny('account', 'Für die Kontrolle fehlt eine Funktionsadresse (EDUKSX_ACCOUNT_CONTACT).');
        }
    }

    /**
     * Sperren oder Entsperren in einer Transaktion, je handelnder Person begrenzt (ZF9). Gezählt wird vor dem Schritt, damit
     * gleichzeitige Anfragen einander sehen; ein abgewiesener zählt nicht.
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    private function counted(Authenticatable $actor, Closure $step): mixed
    {
        $key = 'eduksx.accounts.lock.'.hash('sha256', strtolower(self::id($actor)));
        $limit = config('eduksx.account_management.locks_per_day', 50);
        $limit = is_int($limit) && $limit > 0 ? $limit : 50;
        if (RateLimiter::hit($key, 86400) > $limit) {
            RateLimiter::decrement($key, 86400);
            self::log('accounts.lock_limited', $actor, self::id($actor), $this->accounts->organizationId($actor), ['limit' => $limit], 'denied');
            $this->deny('account', 'Zu viele Sperren und Entsperrungen innert 24 Stunden. Bitte später oder durch eine andere Person.');
        }
        try {
            return DB::transaction($step, self::TRIES);
        } catch (Throwable $e) {
            RateLimiter::decrement($key, 86400);
            $this->refused($actor);
            throw $e;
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
        } catch (ValidationException $e) {
            $this->refused($actor);
            throw $e;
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
        $this->send(['reset' => [$account->email, new AccountManagementMail('reset', $url, $code, $reset->id)], 'notice' => [(string) self::contact(), new AccountManagementMail('notice', case: $reset->id)]], $reset->id);
    }

    /**
     * Sperren und Entsperren melden (ZF9): der Person ohne den Grund, bei einem geschützten Konto auch der Funktionsadresse.
     *
     * @param  'locked'|'unlocked'  $kind
     */
    private function tell(ManagedAccount $account, string $kind, int $rank): void
    {
        $mails = ProfileRefresh::addressUsable($account->id) ? [$kind => [$account->email, new AccountManagementMail($kind, account: $account->id, organization: $account->organizationId)]] : [];
        if ($rank > AccountRank::NORMAL) {
            if (self::contact() === null) {
                self::mailFailed(null, $kind.'_notice', $account->id, $account->organizationId);
            } else {
                $mails[$kind.'_notice'] = [self::contact(), new AccountManagementMail($kind.'_notice', account: $account->id, organization: $account->organizationId)];
            }
        }
        $this->send($mails, null);
    }

    /** @param  array<string, array{0: string, 1: AccountManagementMail}>  $mails */
    private function send(array $mails, ?string $case): void
    {
        foreach ($mails as $kind => [$address, $mail]) {
            $before = self::$mailsFailed;
            try {
                Mail::to($address)->queue($mail->afterCommit());
            } catch (Throwable $e) {
                Log::warning('eduksx.accounts.mail_failed', ['kind' => $kind, 'exception' => $e::class]);   // nie der Text: er kann die Adresse nennen
                if (self::$mailsFailed === $before) {   // mit `sync` hat die Mail den Fehler schon festgehalten
                    self::mailFailed($case, $kind, $mail->account, $mail->organization);
                }
            }
        }
    }

    /** @internal Zustellung gescheitert, sofort oder nach allen Versuchen der Warteschlange */
    public static function mailFailed(?string $case, string $kind, ?string $account = null, ?string $organization = null): void
    {
        self::$mailsFailed++;
        if ($account !== null) {
            rescue(fn () => self::log('accounts.notice_failed', null, $account, $organization, ['kind' => $kind], 'failed'));   // der Schritt selbst ist schon geschehen

            return;
        }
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

    /** Abweisung wegen des Kontos: nach aussen immer gleich, im Protokoll nach dem Zurückrollen ({@see refused()}). */
    private function refuse(ManagedAccount $account): never
    {
        $this->refusedFor = $account;
        $this->deny('account', self::NOT_HERE);
    }

    /** Hält eine Abweisung wegen des Kontos fest, ohne den Grund: Sonst liesse sich unbemerkt ausprobieren, welche Konten geschützt sind. */
    private function refused(Authenticatable $actor): void
    {
        if ($this->refusedFor !== null) {
            self::log('accounts.refused', $actor, $this->refusedFor->id, $this->refusedFor->organizationId, result: 'denied');
            $this->refusedFor = null;
        }
        if ($this->uncheckedFor !== null) {
            self::log('accounts.check_missing', $actor, $this->uncheckedFor->id, $this->uncheckedFor->organizationId, result: 'denied');
            $this->uncheckedFor = null;
        }
    }

    /** Ein gesperrtes Konto lässt sich nur noch wegen eines Verdachts sperren: Der strengere Grund ersetzt den harmlosen, nie umgekehrt. */
    private function assertLockable(ManagedAccount $account, string $reason): void
    {
        if ($account->locked && (in_array($reason, self::HARMLESS, true) || ! in_array($account->lockReason, self::HARMLESS, true) || ! $account->unlockable)) {
            $this->deny('account', 'Dieses Konto ist schon gesperrt.');
        }
    }

    private function deny(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
