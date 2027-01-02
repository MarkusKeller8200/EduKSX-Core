<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Auth\LoginThrottle;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\RecoveryCodes;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

/**
 * Passkey einrichten unter der Passkey-Pflicht (#424, KONZEPT-ANMELDUNG §3d PP3, PP6, PP10, PP11). Jeder Weg verlangt zwei
 * Dinge; das Passwort allein genügt nie:
 *
 * | Weg | Nachweis | Methode |
 * | --- | --- | --- |
 * | erste Einrichtung | Passwort und Einmalcode | {@see startWithCode()} |
 * | erste Einrichtung ohne Einmalcode | Passwort und Link an die Adresse | {@see requestLink()}, {@see openLink()} |
 * | Passkey verloren | Wiederherstellungscode und Link | {@see requestRecovery()}, {@see openLink()} |
 * | von der Verwaltung zurückgesetzt | Link und Passwort bzw. Code | {@see openReset()} |
 * | neues Konto | Aktivierungslink | {@see startAfterActivation()} |
 * | Lernende unter der Pflicht (§3e) | Bestätigung der Lehrperson | {@see StudentPasskeys::start()} |
 *
 * Danach liegt für 15 Minuten eine Erlaubnis in der Sitzung, nur für {@see options()} und {@see complete()}; angemeldet ist die
 * Person damit nicht. Nach dem Einrichten meldet sie sich mit dem neuen Passkey an.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung, ein abgewiesener Passkey als `Auth\PasskeyFailed`.
 *
 * @experimental
 */
final class PasskeySetup
{
    public const LINKS = 'account_passkey_links';

    public const SESSION = 'eduksx.passkey_setup';

    public const LINK_MINUTES = 60;

    public const GRANT_MINUTES = 15;

    private const ATTEMPTS = 5;

    /** Falsche Einmalcodes je Konto und Stunde, bei richtigem Passwort. */
    private const CODES_PER_HOUR = 10;

    /** Links je Konto und Stunde. */
    private const LINKS_PER_HOUR = 3;

    /** So lange nach dem Anlegen gilt {@see startAfterActivation()}. */
    private const ACTIVATION_MINUTES = 15;

    private const INVALID = 'Der Link ist ungültig oder abgelaufen, oder die Angabe stimmt nicht.';

    private const WRONG = 'Die Angaben stimmen nicht.';

    private const ADMINISTRATION = 'Der Passkey lässt sich hier nicht einrichten. Bitte bei der Verwaltung melden.';

    public function __construct(
        private readonly PasskeyAccounts $accounts,
        private readonly PasskeyRequirement $requirement,
        private readonly AccountManagement $management,
    ) {}

    /** Erste Einrichtung mit Passwort und Einmalcode. Der Einmalcode muss vor dem Einschalten der Pflicht bestanden haben, sonst {@see requestLink()}. */
    public function startWithCode(Request $request, string $accountId, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): void
    {
        $account = $this->withPassword($request, $accountId, $password, function (PasskeyAccount $account) use ($code): bool {
            $key = 'eduksx-passkey-code:'.PseudonymousKey::of('eduksx-passkey-code', strtolower($account->id));   // ohne Adresse: gilt für alle zusammen
            if (RateLimiter::tooManyAttempts($key, self::CODES_PER_HOUR) || ! self::codeProves($account) || ! $this->accounts->verifyCode($account->id, $code)) {
                RateLimiter::hit($key, 3600);

                return false;
            }

            return true;
        });
        LoginThrottle::clear('passkey-setup|'.$accountId, $request->ip());
        $this->assertFirst($account);
        $this->grant($request, $account, 'code', self::short($password));
    }

    /** Erste Einrichtung ohne Einmalcode: Passwort prüfen und einen Link an die Adresse des Kontos schicken. */
    public function requestLink(Request $request, string $accountId, #[\SensitiveParameter] string $password): void
    {
        $account = $this->withPassword($request, $accountId, $password, fn (): bool => true);
        $this->assertFirst($account);
        if (self::codeProves($account)) {
            PasskeyRequirement::deny('code', 'Bitte den Einmalcode eingeben.');
        }
        if (! $this->mailboxTrusted($account) || $this->recent($this->accounts->passwordResetByLinkAt($account->id))) {
            PasskeyRequirement::deny('password', self::ADMINISTRATION);   // sonst wäre das Postfach der einzige Faktor (PP6)
        }
        if (! $this->send($account, 'setup')) {
            PasskeyRequirement::deny('password', 'Zu viele Links verlangt. Bitte später nochmals versuchen.');
        }
    }

    /**
     * Passkey verloren: Link für die Einrichtung mit einem Wiederherstellungscode. Das Modul sucht das Konto zur eingegebenen
     * Adresse und übergibt null, wenn es keines gibt; die Antwort an die Person ist immer dieselbe.
     */
    public function requestRecovery(?string $accountId): void
    {
        SendPasskeyRecovery::dispatch($accountId);
    }

    /** @internal für {@see SendPasskeyRecovery} */
    public function sendRecovery(?string $accountId): void
    {
        $account = $accountId !== null ? $this->accounts->passkeyAccount($accountId) : null;
        if ($account !== null && $this->recoverable($account) && $this->mailboxTrusted($account)) {
            $this->send($account, 'recovery');
        }
    }

    /**
     * Gilt der Link noch? Nur für die Seite dahinter; nennt nie das Konto.
     *
     * @return array{needs: 'password'|'recovery_code'}|null
     */
    public function inspect(#[\SensitiveParameter] string $token): ?array
    {
        $link = self::link($token);

        return $link !== null ? ['needs' => $link->purpose === 'recovery' ? 'recovery_code' : 'password'] : null;
    }

    /** Link und Passwort bzw. Wiederherstellungscode prüfen; der Link ist damit verbraucht. Nach fünf falschen Angaben gilt er nicht mehr. */
    public function openLink(Request $request, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): void
    {
        /** @var array{0: PasskeyAccount, 1: string}|null $proven */
        $proven = DB::transaction(function () use ($token, $secret): ?array {
            $link = self::link($token, lock: true);
            $account = $link !== null ? $this->accounts->passkeyAccount((string) $link->account_id) : null;
            if ($link === null || $account === null) {
                return null;
            }
            $recovery = $link->purpose === 'recovery';
            $ready = $this->mailboxTrusted($account) && ($recovery ? $this->recoverable($account)
                : $this->mayStart($account) && $this->usable($account) === 0 && ! $this->recent($this->accounts->passwordResetByLinkAt($account->id)));
            $rest = $recovery ? RecoveryCodes::use($secret, $this->accounts->recoveryCodes($account->id)) : null;
            $right = $recovery ? $rest !== null : $this->accounts->verifyPassword($account->id, $secret);
            if ($ready && $right) {
                if ($rest !== null) {
                    $this->accounts->storeRecoveryCodes($account->id, $rest);   // auch dieser Code gilt nur einmal
                }
                DB::table(self::LINKS)->where('id', $link->id)->delete();

                return [$account, $recovery ? 'recovery' : 'link'];
            }
            $attempts = (int) $link->attempts + 1;
            $row = DB::table(self::LINKS)->where('id', $link->id);
            $attempts >= self::ATTEMPTS || ! $ready ? $row->delete() : $row->update(['attempts' => $attempts]);
            PasskeyRequirement::log('passkey.setup_failed', null, $account->id, $account->organizationId, ['via' => $recovery ? 'recovery' : 'link', 'attempts' => $attempts], 'denied');

            return null;
        });
        if ($proven === null) {
            PasskeyRequirement::deny('token', self::INVALID);
        }
        $this->grant($request, $proven[0], $proven[1], $proven[1] === 'link' && self::short($secret));
    }

    /** Link aus {@see AccountManagement::resetFactor()} mit einem Passkey abschliessen, statt mit `completeReset()`. */
    public function openReset(Request $request, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $secret): void
    {
        $needs = $this->management->inspect($token);
        $proven = $needs !== null ? $this->management->proveReset($token, $secret) : null;
        $account = $proven !== null ? $this->accounts->passkeyAccount($proven['account_id']) : null;
        $student = $account !== null && $this->student($account);
        if ($needs === null || $proven === null || $account === null || (! $student && $this->requirement->dueAt($account->id) === null)) {
            PasskeyRequirement::deny('token', self::INVALID);
        }
        $this->grant($request, $account, 'reset', ! $student && ($needs['needs'] === 'code' || self::short($secret)), $proven['case']);
    }

    /** @internal für {@see StudentPasskeys::start()}: Die Lehrperson hat am Gerät bestätigt (PL9) */
    public function startConfirmed(Request $request, PasskeyAccount $account): void
    {
        if (! $this->mayStart($account, 'teacher')) {
            PasskeyRequirement::deny('passkey', self::ADMINISTRATION);
        }
        $this->grant($request, $account, 'teacher', false);
    }

    /** Neues Konto: gleich nach {@see AccountRequests::accept()}, in derselben Anfrage und nur mit dem eben angelegten Konto (PP11). */
    public function startAfterActivation(Request $request, string $accountId): void
    {
        $account = $this->accounts->passkeyAccount($accountId);
        if ($account === null || ! $this->mayStart($account) || $this->usable($account) > 0
            || CarbonImmutable::instance($account->createdAt)->lessThan(CarbonImmutable::now()->subMinutes(self::ACTIVATION_MINUTES))) {
            PasskeyRequirement::deny('passkey', self::ADMINISTRATION);
        }
        $this->grant($request, $account, 'activation', false);
    }

    /**
     * Darf in dieser Sitzung ein Passkey eingerichtet werden? `new_password`: Das bisherige Passwort ist kürzer als 15 Zeichen oder
     * vergessen und wird dabei ersetzt (PP10).
     *
     * @return array{new_password: bool}|null
     */
    public function pending(Request $request): ?array
    {
        $grant = self::grantOf($request);

        return $grant !== null ? ['new_password' => $grant['renew']] : null;
    }

    /** @return array<string, mixed> JSON für `parseCreationOptionsFromJSON` */
    public function options(Request $request): array
    {
        $account = $this->granted($request)[1];

        return Passkeys::registrationOptions($request, $account->id, $account->email, confirmed: true);
    }

    /**
     * Passkey speichern. Zugleich verfallen Einmalcode, alte Wiederherstellungscodes und alle Sitzungen. Die neuen Codes erscheinen
     * nur hier; danach fordert das Modul zu einem zweiten Passkey auf einem anderen Gerät auf (PP3). Ist `passkeys` grösser als 1, zeigt es
     * die übrigen, damit die Person jenen eines verlorenen Geräts entfernt: Er gilt sonst weiter.
     *
     * Lernende unter der Pflicht erhalten keine Codes, ihr Passwort wird gelöscht, und frühere Passkeys gelten nicht mehr (PL2).
     *
     * @return array{account_id: string, recovery_codes: list<string>, passkeys: int}
     */
    public function complete(Request $request, string $response, string $label, #[\SensitiveParameter] ?string $newPassword = null): array
    {
        [$grant, $account] = $this->granted($request);
        if ($grant['renew']) {
            Validator::make(['password' => $newPassword], ['password' => ['required', 'string', PasswordRules::rule()]])->validate();
        }
        $student = $this->student($account);
        $codes = $student ? ['plain' => [], 'hashes' => []] : RecoveryCodes::generate();
        $setup = function () use ($request, $response, $label, $grant, $account, $codes, $newPassword, $student): void {
            if ($student && $this->accounts instanceof StudentPasskeyAccounts) {
                Passkeys::forgetAccount($account->id);
                $this->accounts->forgetPassword($account->id);
                AccountManagement::settle($account->id);
            }
            Passkeys::register($request, $account->id, $response, $label);
            $this->accounts->forgetCode($account->id);
            $this->accounts->storeRecoveryCodes($account->id, $codes['hashes']);
            if ($grant['renew'] && $newPassword !== null) {
                $this->accounts->setPassword($account->id, $newPassword);
            }
            $this->accounts->endSessions($account->id);
            DB::table(self::LINKS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->delete();
            $state = PasskeyRequirement::state($account->id);
            if ($state !== null && PasskeyRequirement::excepted($account, $state)) {
                PasskeyRequirement::log('passkey.exception_ended', null, $account->id, $account->organizationId, ['case' => (string) $state->id, 'cause' => 'passkey']);
            }
            PasskeyRequirement::restored($account->id, $account->organizationId, passkey: true);
            PasskeyRequirement::log('passkey.setup_completed', null, $account->id, $account->organizationId, ['via' => $grant['via'], 'code_removed' => $account->hasCode()]);
        };
        $done = PasskeyRequirement::exclusive($account->id, fn (): bool => $this->store($grant, $account, $setup));
        $request->session()->forget(self::SESSION);
        if (! $done) {
            PasskeyRequirement::deny('passkey', self::ADMINISTRATION);
        }
        if (ProfileRefresh::addressUsable($account->id) && (! $student || filter_var($account->email, FILTER_VALIDATE_EMAIL) !== false)) {   // Lernende haben oft keine Adresse
            PasskeyMail::dispatchTo($account->email, new PasskeyMail('added'));
        }

        return ['account_id' => $account->id, 'recovery_codes' => $codes['plain'], 'passkeys' => Passkeys::count($account->id)];
    }

    /**
     * Neue Wiederherstellungscodes für die angemeldete Person, nur mit frisch bestätigtem Passkey; die alten gelten nicht mehr.
     *
     * @return list<string>
     */
    public function renewRecoveryCodes(Request $request): array
    {
        $user = $request->user();
        $account = $user instanceof Authenticatable ? $this->accounts->passkeyAccount((string) $user->getAuthIdentifier()) : null;
        if ($account === null || $account->locked || $this->student($account) || ! StepUp::isFreshWithPasskey($request)) {
            PasskeyRequirement::deny('passkey', 'Bitte zuerst mit dem Passkey bestätigen.');
        }
        $codes = RecoveryCodes::generate();
        DB::transaction(function () use ($account, $codes, $user): void {
            $this->accounts->storeRecoveryCodes($account->id, $codes['hashes']);
            PasskeyRequirement::log('passkey.recovery_codes_renewed', $user, $account->id, $account->organizationId);
        });

        return $codes['plain'];
    }

    /** Fehlt der zweite Weg (weiterer Passkey oder Codes)? Dann fordert das Modul dazu auf, bei privilegierten Konten zwingend (PP3). */
    public function needsBackup(string $accountId): bool
    {
        $account = $this->accounts->passkeyAccount($accountId);

        return $account !== null && ! $this->student($account) && $this->requirement->applies($accountId) && Passkeys::count($accountId) < 2 && $this->accounts->recoveryCodes($accountId) === [];
    }

    /** Verfallene Links löschen. */
    public static function prune(): int
    {
        return Schema::hasTable(self::LINKS) ? DB::table(self::LINKS)->where('expires_at', '<=', now())->delete() : 0;
    }

    /**
     * @param  array{account: string, via: string, renew: bool, until: int, case: string|null, state: string}  $grant
     * @param  Closure(): void  $setup
     */
    private function store(array $grant, PasskeyAccount $account, Closure $setup): bool
    {
        if ($grant['via'] === 'reset') {
            return $this->management->finishReset((string) $grant['case'], $account->id, $setup);
        }

        return DB::transaction(function () use ($grant, $account, $setup): bool {
            // seit der Erlaubnis eingerichtet, zurückgesetzt, wiederhergestellt oder gesperrt: Sie gilt nicht mehr
            $current = $this->accounts->passkeyAccount($account->id);
            if ($current === null || ! $this->mayStart($current, $grant['via']) || ! hash_equals($grant['state'], $this->fingerprint($current))) {
                return false;
            }
            $setup();

            return true;
        });
    }

    /** @param  Closure(PasskeyAccount): bool  $second */
    private function withPassword(Request $request, string $accountId, #[\SensitiveParameter] string $password, Closure $second): PasskeyAccount
    {
        $key = 'passkey-setup|'.$accountId;
        // auch hier gilt die Kontosperre (#385): Sonst liesse sich das Passwort beim Einrichten von vielen Adressen aus durchprobieren
        if (($wait = LoginThrottle::blockedFor($key, $request->ip())) > 0) {
            PasskeyRequirement::deny('password', 'Zu viele Versuche. Bitte in '.($wait <= 60 ? 'einer Minute' : (int) ceil($wait / 60).' Minuten').' nochmals versuchen.');
        }
        $account = $this->accounts->passkeyAccount($accountId);
        if ($account === null || ! $this->accounts->verifyPassword($account->id, $password) || ! $second($account)) {
            LoginThrottle::hit($key, $request->ip());
            if ($account !== null) {
                PasskeyRequirement::log('passkey.setup_failed', null, $account->id, $account->organizationId, ['via' => 'password'], 'denied');
            }
            PasskeyRequirement::deny('password', self::WRONG);
        }

        return $account;
    }

    /** Einer, der erst unter der Pflicht entstand, kann mit dem Passwort allein eingerichtet worden sein (PP10: «bestehender TOTP»). */
    private static function codeProves(PasskeyAccount $account): bool
    {
        $enabled = PasskeyRequirement::enabledAt();

        return $account->codeSince !== null && $enabled !== null && $account->codeSince->getTimestamp() <= $enabled->getTimestamp();
    }

    private function usable(PasskeyAccount $account): int
    {
        return Passkeys::countUsable($account->id, PasskeyRequirement::enabledAt());
    }

    /** Stand der Faktoren; ändert er sich, verfällt die Erlaubnis. */
    private function fingerprint(PasskeyAccount $account): string
    {
        return hash('sha256', (string) json_encode([$this->accounts->recoveryCodes($account->id), array_column(Passkeys::forOwner($account->id), 'id')]));
    }

    /** Hat das Konto schon einen Passkey, kommt ein weiterer nur nach der Anmeldung damit dazu. */
    private function assertFirst(PasskeyAccount $account): void
    {
        if (! $this->mayStart($account)) {
            PasskeyRequirement::deny('password', self::ADMINISTRATION);
        }
        if ($this->usable($account) > 0) {
            PasskeyRequirement::deny('password', 'Dieses Konto hat schon einen Passkey. Bitte damit anmelden.');
        }
    }

    /** Lernende unter der Pflicht (§3e): kein Passwort, keine Codes, nur gerätegebundene Passkeys. */
    private function student(PasskeyAccount $account): bool
    {
        return StudentPasskeys::since($this->accounts, $account) !== null;
    }

    private function mayStart(PasskeyAccount $account, string $via = ''): bool
    {
        if ($via === 'teacher') {
            return ! $account->locked && $this->student($account);
        }

        return ! $account->locked && $this->requirement->dueAt($account->id) !== null && ! AccountManagement::mustUseLink($account->id)
            && PasskeyRequirement::state($account->id)?->deactivated_at === null;
    }

    private function recoverable(PasskeyAccount $account): bool
    {
        return $this->mayStart($account) && $this->usable($account) > 0 && $this->accounts->recoveryCodes($account->id) !== [];
    }

    /** Wurde die Adresse in den letzten 7 Tagen geändert, auch mit dem Passwort allein, geht kein Link dorthin (PP6, PP10 «bisherige Adresse»). */
    private function mailboxTrusted(PasskeyAccount $account): bool
    {
        return ProfileRefresh::mayRecover($account->id) && ! $this->recent($account->addressChangedAt) && ! $this->recent($this->accounts->addressChangedByOtherAt($account->id));
    }

    private function recent(?\DateTimeInterface $at): bool
    {
        return $at !== null && $at->getTimestamp() > now()->subDays(AccountManagement::MAIL_DAYS)->getTimestamp();
    }

    private function send(PasskeyAccount $account, string $purpose): bool
    {
        $key = 'eduksx-passkey-link:'.PseudonymousKey::of('eduksx-passkey-link', strtolower($account->id));
        if (! RateLimiter::attempt($key, self::LINKS_PER_HOUR, fn (): bool => true, 3600)) {
            return false;
        }
        $token = Str::random(64);
        DB::transaction(function () use ($account, $purpose, $token): void {
            DB::table(self::LINKS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->delete();   // nur der neuste gilt
            DB::table(self::LINKS)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'purpose' => $purpose,
                'token_hash' => hash('sha256', $token), 'attempts' => 0, 'expires_at' => now()->addMinutes(self::LINK_MINUTES), 'created_at' => now()]);
            PasskeyRequirement::log('passkey.link_sent', null, $account->id, $account->organizationId, ['purpose' => $purpose]);
        });
        // nie url(): der Host der Anfrage gehört nicht in eine Mail, die ein Konto öffnet
        $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('eduksx.account_management.passkey_link', 'konto/passkey-einrichten'), '/').'/'.$token;
        PasskeyMail::dispatchTo($account->email, new PasskeyMail($purpose, $url));

        return true;
    }

    private static function link(#[\SensitiveParameter] string $token, bool $lock = false): ?stdClass
    {
        $query = DB::table(self::LINKS)->where('token_hash', hash('sha256', $token))->where('expires_at', '>', now());
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        return $row instanceof stdClass ? $row : null;
    }

    private static function short(#[\SensitiveParameter] string $password): bool
    {
        return mb_strlen($password) < PasswordRules::MIN_WITHOUT_SECOND_FACTOR;
    }

    private function grant(Request $request, PasskeyAccount $account, string $via, bool $renew, ?string $case = null): void
    {
        $request->session()->migrate(true);
        $request->session()->put(self::SESSION, ['account' => $account->id, 'via' => $via, 'renew' => $renew, 'until' => now()->addMinutes(self::GRANT_MINUTES)->getTimestamp(), 'case' => $case, 'state' => $this->fingerprint($account)]);
    }

    /** @return array{account: string, via: string, renew: bool, until: int, case: string|null, state: string}|null */
    private static function grantOf(Request $request): ?array
    {
        $grant = $request->hasSession() ? $request->session()->get(self::SESSION) : null;
        if (! is_array($grant) || ! is_string($grant['account'] ?? null) || (int) ($grant['until'] ?? 0) <= now()->getTimestamp()) {
            return null;
        }

        return ['account' => $grant['account'], 'via' => (string) ($grant['via'] ?? ''), 'renew' => (bool) ($grant['renew'] ?? true), 'until' => (int) $grant['until'],
            'case' => is_string($grant['case'] ?? null) ? $grant['case'] : null, 'state' => (string) ($grant['state'] ?? '')];
    }

    /** @return array{0: array{account: string, via: string, renew: bool, until: int, case: string|null, state: string}, 1: PasskeyAccount} */
    private function granted(Request $request): array
    {
        $grant = self::grantOf($request);
        $account = $grant !== null ? $this->accounts->passkeyAccount($grant['account']) : null;
        // seit der Erlaubnis gesperrt, zurückgesetzt oder nicht mehr unter der Pflicht: neu beginnen
        if ($grant === null || $account === null || $account->locked || ($grant['via'] === 'reset' ? ! $this->requirement->covers($account) : ! $this->mayStart($account, $grant['via']))) {
            $request->session()->forget(self::SESSION);
            PasskeyRequirement::deny('passkey', 'Die Einrichtung ist abgelaufen. Bitte neu beginnen.');
        }

        return [$grant, $account];
    }
}
