<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\LoginThrottle;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\LinkPolicy;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Passkey-Pflicht für Lernende (#424, KONZEPT-ANMELDUNG §3e PL1–PL13), zusätzlich zu {@see PasskeyRequirement} und nur mit einem
 * {@see StudentPasskeyAccounts}. Ab Werk aus; die Schule schaltet sie je Organisation oder Gruppe ein und bestätigt dabei, dass jede
 * lernende Person ein verwaltetes Gerät oder einen Sicherheitsschlüssel der Schule hat.
 *
 * Unter der Pflicht gibt es kein Passwort als Rückfall und keine Wiederherstellungscodes. An ihre Stelle tritt die Lehrperson:
 *
 * 1. Gerät der lernenden Person: {@see request()} zeigt eine Kennzahl; in der Frist und ohne Passkey nur mit dem Passwort (PL10).
 * 2. Lehrperson der Klasse: {@see waiting()} zeigt die Anfrage; sie liest die Kennzahl am Gerät ab und gibt sie in {@see confirm()} ein.
 * 3. Dasselbe Gerät: {@see status()} meldet `confirmed`, {@see start()} öffnet die Einrichtung in {@see PasskeySetup}.
 *
 * Die Kennzahl nützt niemandem sonst: Einrichten lässt sich nur in der Sitzung, in der die Anfrage entstand. Die Routen dafür sperren die
 * Sitzung (`->block()`). Ausnahmen erteilt die Verwaltung ({@see PasskeyExceptions}, PL11).
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental
 */
final class StudentPasskeys
{
    public const CHANGES = 'auth_student_passkey_changes';

    public const REQUESTS = 'account_student_passkey_requests';

    public const RESETS = 'account_student_passkey_resets';

    public const SESSION = 'eduksx.student_passkey';

    public const MINUTES = 15;

    /** Bestätigte Rücksetzungen je Lehrperson und Tag (PL9). */
    public const RESETS_PER_DAY = 10;

    /** Bestätigte erste Einrichtungen je Lehrperson und Tag: reicht für mehrere Klassen (PL10). */
    public const FIRST_PER_DAY = 100;

    /** Falsche Kennzahlen, bis die offenen Anfragen des Kontos verfallen. */
    private const ATTEMPTS = 3;

    /** Offene Anfragen je Konto: Eine fremde Anfrage verdrängt die eigene nicht gleich. */
    private const OPEN = 10;

    private const PER_HOUR = 30;

    private const PER_HOUR_AND_ADDRESS = 8;   // kleiner als OPEN: Eine fremde Adresse allein verdrängt nichts

    private const RETENTION_DAYS = 365;

    /** So lange bleibt die Lehrperson höchstens vermerkt, wenn die Zusammenfassung nicht hinausgeht. */
    private const PERSON_DAYS = 7;

    private const WRONG = 'Die Angaben stimmen nicht.';

    public function __construct(private readonly PasskeyAccounts $accounts, private readonly PasskeyRequirement $requirement) {}

    public static function installed(): bool
    {
        return Schema::hasTable(self::CHANGES) && Schema::hasTable(self::REQUESTS) && Schema::hasTable(self::RESETS);
    }

    /**
     * Pflicht einschalten, für die Organisation der handelnden Person oder eine ihrer Gruppen (PL1).
     *
     * @param  bool  $devicesConfirmed  Die Person bestätigt: Jede betroffene lernende Person hat ein verwaltetes Gerät oder einen Schlüssel der Schule
     */
    public function enable(Request $request, ?string $groupId, bool $devicesConfirmed): void
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_DUTY, critical: true);
        $organizationId = $accounts->organizationId($actor);
        $this->assertGroup($accounts, $organizationId, $groupId);
        if (! $devicesConfirmed) {
            PasskeyRequirement::deny('devices', 'Bitte bestätigen: Jede betroffene lernende Person hat ein persönliches, von der Schule verwaltetes Gerät oder einen Sicherheitsschlüssel der Schule.');
        }
        if (AuthMode::current() === 'federated') {
            PasskeyRequirement::deny('passkey', 'Lernende melden sich über den Anbieter an. Dort gilt diese Einstellung nicht.');
        }
        $problems = $this->requirement->problems();
        if (self::address($accounts->studentPasskeyContact($organizationId)) === null) {
            $problems['school_contact_missing'] = 'Für die tägliche Zusammenfassung fehlt eine Funktionsadresse der Schule.';
        }
        if ($problems !== []) {
            PasskeyRequirement::deny('passkey', implode(' ', $problems));
        }
        $this->change('on', $actor, $organizationId, $groupId);
    }

    /** Ausschalten nur mit frisch bestätigtem Passkey. Wer schon einen Passkey hat, meldet sich weiter damit an. */
    public function disable(Request $request, ?string $groupId): void
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_DUTY, critical: true);
        if (! StepUp::isFreshWithPasskey($request)) {
            PasskeyRequirement::deny('passkey', 'Bitte zuerst mit dem Passkey bestätigen.');
        }
        $this->change('off', $actor, $accounts->organizationId($actor), $groupId);   // auch für eine Gruppe, die es nicht mehr gibt
    }

    /**
     * Wofür ist die Pflicht in der eigenen Organisation eingeschaltet? `group_id` null = ganze Organisation.
     *
     * @return list<array{group_id: string|null, since: CarbonImmutable}>
     */
    public function enabledFor(Request $request): array
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_DUTY, critical: false);
        $on = [];
        foreach (self::latest($accounts->organizationId($actor)) as $row) {
            if ($row->stage === 'on') {
                $on[] = ['group_id' => $row->group_id !== null ? (string) $row->group_id : null, 'since' => CarbonImmutable::parse((string) $row->changed_at)];
            }
        }

        return $on;
    }

    /**
     * Seit wann gilt die Pflicht für dieses Konto? null = nicht; sie gilt nur für Konten, die ausschliesslich Lernenden gehören und sich
     * lokal anmelden. Ein Konto mit privilegierten Rechten ist ausgenommen: Eine Lehrperson könnte es nicht bestätigen, und der zweite Faktor
     * bleibt dort immer Pflicht (KONZEPT-ANMELDUNG §3).
     *
     * @internal
     */
    public static function since(PasskeyAccounts $accounts, PasskeyAccount $account): ?CarbonImmutable
    {
        if (! $accounts instanceof StudentPasskeyAccounts || ! $account->onlyStudent() || $account->privileged || ! self::installed()) {
            return null;
        }
        $groups = null;
        $since = null;
        foreach (self::latest($account->organizationId) as $row) {
            if ($row->stage !== 'on' || ($row->group_id !== null && ! in_array((string) $row->group_id, $groups ??= $accounts->studentGroups($account->id), true))) {
                continue;
            }
            $at = CarbonImmutable::parse((string) $row->changed_at);
            $since = $since === null ? $at : $since->min($at);
        }
        if ($since === null || ! PasskeyRequirement::signsInLocally($account)) {
            return null;
        }
        foreach ([AuthMode::localAgainSince(), $account->dutySince] as $later) {
            $since = $later !== null ? $since->max(CarbonImmutable::instance($later)) : $since;
        }

        return $since;
    }

    /** Bis wann meldet das Passwort noch an? null = keine Pflicht. Ein später angelegtes Konto hat keine Frist. */
    public function dueAt(string $accountId): ?CarbonImmutable
    {
        $account = $this->accounts->passkeyAccount($accountId);
        $since = $account !== null ? self::since($this->accounts, $account) : null;

        return $account !== null && $since !== null ? self::due($account, $since) : null;
    }

    /** @internal */
    public static function due(PasskeyAccount $account, CarbonImmutable $since): CarbonImmutable
    {
        $created = CarbonImmutable::instance($account->createdAt);

        return $account->dutySince === null && $created->greaterThan($since) ? $created : $since->addDays(PasskeyRequirement::graceDays());
    }

    /**
     * Anfrage am Gerät der lernenden Person. Das Modul übergibt die eingegebene Kennung und das Konto dazu, null, wenn es keines gibt;
     * die Antwort ist immer eine Kennzahl, auch ohne passendes Konto. Mit `$password` ist es die erste Einrichtung (PL10), und falsche
     * Angaben werden abgewiesen. `$login` dient nur der Bremse: Sie zählt die Eingabe, damit sie nicht verrät, ob es das Konto gibt.
     */
    public function request(Request $request, string $login, ?string $accountId, #[\SensitiveParameter] ?string $password = null): string
    {
        $account = $accountId !== null ? $this->accounts->passkeyAccount($accountId) : null;
        $kind = $this->kind($account);
        if ($password !== null) {
            $key = 'student-passkey|'.$login;
            if (LoginThrottle::blockedFor($key, $request->ip()) > 0) {
                PasskeyRequirement::deny('password', 'Zu viele Versuche. Bitte später nochmals versuchen.');
            }
            $passwordOk = $account !== null ? $this->accounts->verifyPassword($account->id, $password) : LinkPolicy::blindCheck($password);
            if ($account === null || ! $passwordOk || $kind !== 'first') {
                LoginThrottle::hit($key, $request->ip(), $account?->id);
                if ($account !== null) {
                    PasskeyRequirement::log('passkey.setup_failed', null, $account->id, $account->organizationId, ['via' => 'password'], 'denied');
                }
                PasskeyRequirement::deny('password', self::WRONG);
            }
        } elseif ($kind === 'first') {
            $kind = null;   // in der Frist nur mit Passwort; dieselbe Antwort wie ohne Konto
        }
        $number = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(64);
        $until = CarbonImmutable::now()->addMinutes(self::MINUTES);
        $id = $account !== null && $kind !== null && $this->belowLimit($account, $request->ip()) ? $this->open($account, $kind, $number, $token, $until) : null;
        $request->session()->put(self::SESSION, ['id' => $id, 'token' => $token, 'number' => $number, 'until' => $until->getTimestamp()]);

        return $number;
    }

    /**
     * Stand der Anfrage dieser Sitzung, mit der Kennzahl zum Anzeigen. Fällt eine Anfrage vorher weg (verdrängt, drei falsche Kennzahlen),
     * bleibt sie bis zum Ablauf «waiting»: Sonst verriete die Antwort, dass es das Konto gibt.
     *
     * @return array{status: 'waiting'|'confirmed'|'expired', number: string}|null null = keine Anfrage
     */
    public function status(Request $request): ?array
    {
        $held = self::held($request);
        if ($held === null) {
            return null;
        }
        $status = 'waiting';
        if ($held['until'] <= now()->getTimestamp()) {
            $status = 'expired';
        } elseif ($held['id'] !== null) {
            $row = self::own($held);
            $status = $row !== null && $row->confirmed_at !== null ? 'confirmed' : 'waiting';
        }

        return ['status' => $status, 'number' => $held['number']];
    }

    /** Bestätigte Anfrage dieser Sitzung einlösen; danach richtet {@see PasskeySetup} den Passkey ein. */
    public function start(Request $request): void
    {
        $held = self::held($request);
        $account = $held === null ? null : DB::transaction(function () use ($held): ?PasskeyAccount {
            $row = self::own($held, lock: true);
            if ($row === null || $row->confirmed_at === null) {
                return null;
            }
            DB::table(self::REQUESTS)->where('id', $row->id)->delete();

            return $this->accounts->passkeyAccount((string) $row->account_id);
        });
        $request->session()->forget(self::SESSION);
        if ($account === null) {
            PasskeyRequirement::deny('passkey', 'Die Anfrage ist abgelaufen oder noch nicht bestätigt. Bitte neu beginnen.');
        }
        app(PasskeySetup::class)->startConfirmed($request, $account);
    }

    /**
     * Offene Anfragen der eigenen Klassen. Die Kennzahl steht nicht dabei: Die Lehrperson liest sie am Gerät ab.
     *
     * @return list<array{account_id: string, kind: 'first'|'reset', requested_at: CarbonImmutable}>
     */
    public function waiting(Request $request): array
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_CONFIRM, critical: false);
        $taught = $accounts->taughtGroups($actor);
        $waiting = [];
        foreach ($this->within($accounts->organizationId($actor))->whereNull('confirmed_at')->where('expires_at', '>', now())->orderByDesc('created_at')->get() as $row) {
            $id = (string) $row->account_id;
            if (! isset($waiting[$id]) && array_intersect($taught, $accounts->studentGroups($id)) !== []) {
                $waiting[$id] = ['account_id' => $id, 'kind' => $row->kind === 'first' ? 'first' : 'reset', 'requested_at' => CarbonImmutable::parse((string) $row->created_at)];
            }
        }

        return array_values($waiting);
    }

    /**
     * Bestätigen mit der Kennzahl vom Gerät der lernenden Person und frischem eigenem Faktor (PL9). Beim Zurücksetzen verfallen damit
     * Passkeys, Passwort und Sitzungen des Kontos.
     */
    public function confirm(Request $request, string $accountId, string $number): void
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_CONFIRM, critical: true);
        $teacher = (string) $actor->getAuthIdentifier();
        $own = $accounts->passkeyAccount($teacher);
        $account = $accounts->passkeyAccount($accountId);
        if ($own === null || $own->onlyStudent() || $account === null || $account->locked || $account->privileged || $account->organizationId !== $accounts->organizationId($actor)
            || strtolower($account->id) === strtolower($teacher) || self::since($accounts, $account) === null
            || array_intersect($accounts->taughtGroups($actor), $accounts->studentGroups($account->id)) === []) {
            PasskeyRequirement::deny('account', 'Dieses Konto können Sie nicht bestätigen.');
        }
        $done = PasskeyRequirement::exclusive($teacher, fn (): bool => DB::transaction(function () use ($accounts, $actor, $teacher, $account, $number): bool {
            $open = DB::table(self::REQUESTS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->whereNull('confirmed_at')->where('expires_at', '>', now())->lockForUpdate()->get();
            $row = $open->first(fn (stdClass $row): bool => hash_equals((string) $row->number_hash, self::numberHash((string) $row->id, trim($number))));
            if (! $row instanceof stdClass) {
                $ids = $open->pluck('id')->all();
                DB::table(self::REQUESTS)->whereIn('id', $ids)->increment('attempts');
                DB::table(self::REQUESTS)->whereIn('id', $ids)->where('attempts', '>=', self::ATTEMPTS)->delete();
                PasskeyRequirement::log('passkey.student_refused', $actor, $account->id, $account->organizationId, ['cause' => 'number'], 'denied');

                return false;
            }
            $kind = (string) $row->kind;
            $today = DB::table(self::RESETS)->where('confirmed_by_id', $teacher)->where('kind', $kind)->where('confirmed_at', '>=', now()->startOfDay())->count();
            if ($today >= ($kind === 'first' ? self::FIRST_PER_DAY : self::RESETS_PER_DAY)) {
                PasskeyRequirement::deny('account', 'Die Zahl der Bestätigungen für heute ist erreicht. Bitte an die Verwaltung wenden.');
            }
            DB::table(self::REQUESTS)->where('id', $row->id)->update(['confirmed_at' => now()]);
            DB::table(self::REQUESTS)->whereIn('id', $open->pluck('id')->all())->where('id', '<>', $row->id)->delete();
            if ($kind === 'reset') {
                Passkeys::forgetAccount($account->id);
                $accounts->forgetPassword($account->id);
                $accounts->endSessions($account->id);
            }
            $case = (string) Str::uuid7();
            DB::table(self::RESETS)->insert(['id' => $case, 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'kind' => $kind, 'confirmed_by_id' => $teacher, 'confirmed_at' => now()]);
            PasskeyRequirement::log('passkey.student_confirmed', $actor, $account->id, $account->organizationId, ['case' => $case, 'kind' => $kind]);

            return true;
        }));
        if (! $done) {
            PasskeyRequirement::deny('number', 'Die Kennzahl stimmt nicht, oder die Anfrage ist abgelaufen. Nach drei falschen Kennzahlen beginnt die lernende Person neu.');
        }
    }

    /**
     * Wer in dieser Klasse hat einen Passkey eingerichtet? Nur ja oder nein (PL12).
     *
     * @return list<array{account_id: string, passkey: bool}>
     */
    public function classOverview(Request $request, string $groupId): array
    {
        [$actor, $accounts] = $this->actor($request, AccountRights::STUDENT_PASSKEY_CONFIRM, critical: false);
        if (! in_array($groupId, $accounts->taughtGroups($actor), true)) {
            PasskeyRequirement::deny('account', 'Diese Klasse gehört nicht zu Ihren Klassen.');
        }
        $overview = [];
        foreach ($accounts->groupStudents($groupId) as $account) {
            $since = $account->organizationId === $accounts->organizationId($actor) ? self::since($accounts, $account) : null;
            if ($since !== null) {
                $overview[] = ['account_id' => $account->id, 'passkey' => self::hasPasskey($account, $since)];
            }
        }

        return $overview;
    }

    /**
     * «Zurückgesetzt am …» für das Konto der lernenden Person, dauerhaft (PL9). Nur für sie selbst und die Verwaltung, nie für die Lehrperson.
     *
     * @return list<array{kind: 'first'|'reset', at: CarbonImmutable}>
     */
    public static function resets(string $accountId): array
    {
        $resets = [];
        foreach (self::installed() ? DB::table(self::RESETS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->orderByDesc('confirmed_at')->get() : [] as $row) {
            $resets[] = ['kind' => $row->kind === 'first' ? 'first' : 'reset', 'at' => CarbonImmutable::parse((string) $row->confirmed_at)];
        }

        return $resets;
    }

    /**
     * Täglicher Lauf: Zusammenfassung der Vortage an die Schulen, synchronisierte Passkeys nach der Frist und Reste löschen.
     *
     * @return array{reports: int, synced: int}
     */
    public function maintain(): array
    {
        $result = ['reports' => 0, 'synced' => 0];
        if (! $this->accounts instanceof StudentPasskeyAccounts || ! self::installed()) {
            return $result;
        }
        DB::table(self::REQUESTS)->where('expires_at', '<=', now())->delete();
        $result['reports'] = $this->report($this->accounts);
        if (DB::table(self::CHANGES)->where('stage', 'on')->exists() && Schema::hasTable(Passkeys::TABLE)) {
            foreach ($this->accounts->passkeyAccounts() as $account) {
                try {
                    $result['synced'] += $this->removeSynced($this->accounts, $account);
                } catch (Throwable $e) {   // ein Konto hält die übrigen nicht auf
                    Log::error('eduksx.passkeys.student_maintain_failed', ['exception' => $e::class]);
                }
            }
        }
        // abgelöste Zeilen nach einem Jahr; die geltende je Organisation und Gruppe bleibt (PL13)
        foreach (DB::table(self::CHANGES)->distinct()->pluck('organization_id') as $organizationId) {
            $current = array_map(fn (stdClass $row): string => (string) $row->id, self::latest($organizationId !== null ? (string) $organizationId : null));
            self::scope(DB::table(self::CHANGES), $organizationId !== null ? (string) $organizationId : null)->whereNotIn('id', $current)->where('changed_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();
        }

        return $result;
    }

    /** Konto gelöscht: Anfragen und Vermerke löschen, Verweis auf es als Lehrperson entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $id = strtolower($accountId);

        return DB::table(self::REQUESTS)->whereRaw('lower(account_id) = ?', [$id])->delete()
            + DB::table(self::RESETS)->whereRaw('lower(account_id) = ?', [$id])->delete()
            + DB::table(self::RESETS)->whereRaw('lower(confirmed_by_id) = ?', [$id])->update(['confirmed_by_id' => null]);
    }

    /** Organisation gelöscht: Stand der Pflicht und offene Anfragen löschen. */
    public static function forgetOrganization(string $organizationId): int
    {
        return ! self::installed() ? 0 : DB::table(self::CHANGES)->where('organization_id', $organizationId)->delete()
            + DB::table(self::REQUESTS)->where('organization_id', $organizationId)->delete()
            + DB::table(self::RESETS)->where('organization_id', $organizationId)->delete();
    }

    /** @internal Noch kein gültiger Passkey unter der Pflicht: Der erste entsteht nur nach der Bestätigung durch die Lehrperson (PL10). */
    public function needsConfirmation(string $accountId): bool
    {
        $account = $this->accounts instanceof StudentPasskeyAccounts ? $this->accounts->passkeyAccount($accountId) : null;
        $since = $account !== null ? self::since($this->accounts, $account) : null;

        return $account !== null && $since !== null && ! PasskeyRequirement::excepted($account, PasskeyRequirement::state($account->id)) && ! self::hasPasskey($account, $since);
    }

    /** Synchronisierte Passkeys nach der Frist (PL5). */
    private function removeSynced(StudentPasskeyAccounts $accounts, PasskeyAccount $account): int
    {
        $since = self::since($accounts, $account);
        if ($since === null || ! self::due($account, $since)->isPast() || PasskeyRequirement::excepted($account, PasskeyRequirement::state($account->id))) {
            return 0;
        }
        $removed = Passkeys::forgetSynced($account->id);
        if ($removed > 0) {
            PasskeyRequirement::log('passkey.student_synced_removed', null, $account->id, $account->organizationId, ['count' => $removed]);
        }

        return $removed;
    }

    /** @internal Nur gerätegebundene Passkeys zählen (PL5). */
    public static function hasPasskey(PasskeyAccount $account, CarbonImmutable $since): bool
    {
        return Passkeys::countUsable($account->id, $since, deviceBoundOnly: true) > 0;
    }

    /** @return 'first'|'reset'|null Welcher Weg steht diesem Konto offen? */
    private function kind(?PasskeyAccount $account): ?string
    {
        $since = $account !== null && ! $account->locked && ! $account->privileged ? self::since($this->accounts, $account) : null;
        if ($account === null || $since === null) {
            return null;
        }
        $known = self::hasPasskey($account, $since) || AccountManagement::mustUseLink($account->id)
            || DB::table(self::RESETS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->where('kind', 'reset')->exists();   // zurückgesetzt, aber nicht fertig eingerichtet

        return $known || self::due($account, $since)->isPast() ? 'reset' : 'first';
    }

    private function open(PasskeyAccount $account, string $kind, string $number, #[\SensitiveParameter] string $token, CarbonImmutable $until): string
    {
        return DB::transaction(function () use ($account, $kind, $number, $token, $until): string {
            $rows = DB::table(self::REQUESTS)->whereRaw('lower(account_id) = ?', [strtolower($account->id)]);
            $keep = (clone $rows)->where('expires_at', '>', now())->orderByDesc('created_at')->orderByDesc('id')->limit(self::OPEN - 1)->pluck('id')->all();
            $rows->whereNotIn('id', $keep)->delete();
            $id = (string) Str::uuid7();
            DB::table(self::REQUESTS)->insert(['id' => $id, 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'kind' => $kind, 'number_hash' => self::numberHash($id, $number),
                'token_hash' => hash('sha256', $token), 'attempts' => 0, 'expires_at' => $until, 'created_at' => now()]);

            return $id;
        });
    }

    /**
     * Je Konto und je Konto und Adresse: Jemand von ausserhalb kann das Zurücksetzen in der Schule nicht verbrauchen. Ist die Grenze erreicht,
     * steht das einmal je Stunde im Sicherheitsprotokoll; die Antwort bleibt gleich.
     */
    private function belowLimit(PasskeyAccount $account, ?string $address): bool
    {
        $id = strtolower($account->id);
        $all = 'eduksx-student-passkey:'.PseudonymousKey::of('eduksx-student-passkey', $id);
        $here = 'eduksx-student-passkey-ip:'.PseudonymousKey::of('eduksx-student-passkey', $id.'|'.$address);
        if (! RateLimiter::tooManyAttempts($all, self::PER_HOUR) && ! RateLimiter::tooManyAttempts($here, self::PER_HOUR_AND_ADDRESS)) {
            RateLimiter::hit($all, 3600);
            RateLimiter::hit($here, 3600);

            return true;
        }
        if (RateLimiter::hit($all.':noted', 3600) === 1) {
            PasskeyRequirement::log('passkey.student_refused', null, $account->id, $account->organizationId, ['cause' => 'limit'], 'denied');
        }

        return false;
    }

    /** Immer, nicht erst bei Häufung; ohne Namen und Konto, sie stehen im Sicherheitsprotokoll (PL9). */
    private function report(StudentPasskeyAccounts $accounts): int
    {
        $today = CarbonImmutable::now()->startOfDay();
        $sent = 0;
        $open = DB::table(self::RESETS)->whereNull('reported_at')->where('confirmed_at', '<', $today)->orderBy('confirmed_at')->get();
        foreach ($open->groupBy(fn (stdClass $row): string => (string) $row->organization_id) as $organizationId => $rows) {
            $contact = self::address($accounts->studentPasskeyContact((string) $organizationId !== '' ? (string) $organizationId : null));
            if ($contact === null) {
                Log::warning('eduksx.passkeys.student_contact_missing');

                continue;
            }
            $perTeacher = $rows->where('kind', 'reset')->groupBy('confirmed_by_id')->map->count();
            DB::transaction(function () use ($rows, $contact, $perTeacher): void {
                DB::table(self::RESETS)->whereIn('id', $rows->pluck('id')->all())->update(['reported_at' => now(), 'confirmed_by_id' => null]);
                PasskeyMail::dispatchTo($contact, new PasskeyMail('student_report', summary: [
                    'until' => now()->subDay()->format('d.m.Y'), 'first' => $rows->where('kind', 'first')->count(), 'reset' => $rows->where('kind', 'reset')->count(),
                    'teachers' => $perTeacher->count(), 'most' => (int) $perTeacher->max(), 'cases' => array_values($rows->where('kind', 'reset')->take(50)->map(fn (stdClass $row): string => (string) $row->id)->all()),
                ]));
            });
            $sent++;
        }
        DB::table(self::RESETS)->whereNotNull('confirmed_by_id')->where('confirmed_at', '<', now()->subDays(self::PERSON_DAYS))->update(['confirmed_by_id' => null]);

        return $sent;
    }

    private function change(string $stage, Authenticatable $actor, ?string $organizationId, ?string $groupId): void
    {
        DB::transaction(function () use ($stage, $actor, $organizationId, $groupId): void {
            $current = self::scope(DB::table(self::CHANGES), $organizationId)->when($groupId === null, fn (Builder $q) => $q->whereNull('group_id'), fn (Builder $q) => $q->where('group_id', $groupId))
                ->orderByDesc('changed_at')->orderByDesc('id')->lockForUpdate()->first();
            if (($current->stage ?? 'off') === $stage) {
                return;
            }
            $now = CarbonImmutable::now()->startOfSecond();
            $before = $current !== null ? CarbonImmutable::parse((string) $current->changed_at) : null;   // auch bei nachgehender Uhr die neuste Zeile
            DB::table(self::CHANGES)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'group_id' => $groupId, 'stage' => $stage,
                'changed_at' => $before !== null && $before->greaterThanOrEqualTo($now) ? $before->addSecond() : $now]);
            PasskeyRequirement::log('passkey.student_duty_changed', $actor, null, $organizationId, ['to' => $stage, 'scope' => $groupId === null ? 'organization' : 'group']
                + ($groupId !== null ? ['group' => $groupId] : []) + ($stage === 'on' ? ['devices_confirmed' => true] : []));
        });
    }

    /** @return array{0: Authenticatable, 1: StudentPasskeyAccounts} */
    private function actor(Request $request, string $right, bool $critical): array
    {
        $actor = $request->user();
        if (! $this->accounts instanceof StudentPasskeyAccounts || ! self::installed() || ! PasskeyRequirement::installed()
            || ! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows($right) || ! $this->accounts->isActive($actor)) {
            PasskeyRequirement::deny('account', 'Für diesen Schritt fehlt das Recht.');
        }
        if ($critical && ! StepUp::isFresh($request)) {
            PasskeyRequirement::deny('account', 'Bitte zuerst mit dem zweiten Faktor bestätigen.');
        }
        if ($critical && (! SecurityLog::installed() || ! Str::isUuid((string) $actor->getAuthIdentifier()))) {
            PasskeyRequirement::deny('account', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }

        return [$actor, $this->accounts];
    }

    private function assertGroup(StudentPasskeyAccounts $accounts, ?string $organizationId, ?string $groupId): void
    {
        if ($groupId !== null && ($groupId === '' || strlen($groupId) > 64 || ! $accounts->hasGroup($organizationId, $groupId))) {
            PasskeyRequirement::deny('group', 'Diese Gruppe gibt es in Ihrer Organisation nicht.');
        }
    }

    private function within(?string $organizationId): Builder
    {
        return self::scope(DB::table(self::REQUESTS), $organizationId);
    }

    private static function scope(Builder $query, ?string $organizationId): Builder
    {
        return $organizationId === null ? $query->whereNull('organization_id') : $query->where('organization_id', $organizationId);
    }

    /** @return list<stdClass> letzte Zeile je Geltung: Organisation und jede Gruppe */
    private static function latest(?string $organizationId): array
    {
        $latest = [];
        foreach (self::scope(DB::table(self::CHANGES), $organizationId)->orderBy('changed_at')->orderBy('id')->get() as $row) {
            $latest['g:'.$row->group_id] = $row;
        }

        return array_values($latest);
    }

    /** Die Kennzahl ist kurz: ohne den Schlüssel der Anwendung liesse sie sich aus dem Hash erraten. */
    private static function numberHash(string $id, string $number): string
    {
        return hash('sha256', PseudonymousKey::of('eduksx-student-passkey-number', $id.'|'.$number));
    }

    /** @return array{id: string|null, token: string, number: string, until: int}|null */
    private static function held(Request $request): ?array
    {
        $held = $request->hasSession() ? $request->session()->get(self::SESSION) : null;

        return is_array($held) && is_string($held['token'] ?? null) && is_string($held['number'] ?? null)
            ? ['id' => is_string($held['id'] ?? null) ? $held['id'] : null, 'token' => $held['token'], 'number' => $held['number'], 'until' => (int) ($held['until'] ?? 0)] : null;
    }

    /** @param  array{id: string|null, token: string, number: string, until: int}  $held */
    private static function own(array $held, bool $lock = false): ?stdClass
    {
        $row = $held['id'] === null ? null : DB::table(self::REQUESTS)->where('id', $held['id'])->where('token_hash', hash('sha256', $held['token']))->where('expires_at', '>', now())
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();

        return $row instanceof stdClass ? $row : null;
    }

    private static function address(?string $address): ?string
    {
        return $address !== null && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }
}
