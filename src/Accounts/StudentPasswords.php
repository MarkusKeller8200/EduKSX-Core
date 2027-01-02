<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Federation\AuthMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

/**
 * Vergessenes Passwort einer lernenden Person ohne Passkey-Pflicht (#677, KONZEPT-ANMELDUNG §3e PL-O4): Die Lehrperson gibt das
 * Zurücksetzen am Gerät frei, das Kind setzt das neue Passwort selbst. Je Klasse einschaltbar, ab Werk aus. Unter der Pflicht gilt
 * {@see StudentPasskeys}.
 *
 * 1. Gerät der lernenden Person: {@see request()} zeigt eine Kennzahl, auch wenn es das Konto nicht gibt.
 * 2. Lehrperson der Klasse: {@see waiting()} zeigt die Anfrage; sie liest die Kennzahl am Gerät ab und gibt sie in {@see confirm()} ein.
 * 3. Dasselbe Gerät: {@see status()} meldet `confirmed`, {@see complete()} setzt das Passwort. Danach meldet sich das Kind normal an.
 *
 * Die Lehrperson sieht und setzt nie ein Passwort. Bis das Kind fertig ist, gilt das bisherige. Ein zweiter Faktor und Passkeys bleiben
 * unverändert. Die Routen am Gerät sperren die Sitzung (`->block()`). Braucht ein {@see StudentPasskeyAccounts}.
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental seit #677
 */
final class StudentPasswords
{
    public const GROUPS = 'auth_student_password_groups';

    public const REQUESTS = 'account_student_password_requests';

    public const RESETS = 'account_student_password_resets';

    public const SESSION = 'eduksx.student_password';

    public const MINUTES = DeviceRequests::MINUTES;

    /** Freigaben je Lehrperson und Tag (PL9). */
    public const RESETS_PER_DAY = 10;

    /** So lange bleibt die Lehrperson höchstens vermerkt, wenn die Zusammenfassung nicht hinausgeht. */
    private const PERSON_DAYS = 7;

    public function __construct(private readonly PasskeyAccounts $accounts) {}

    public static function installed(): bool
    {
        return Schema::hasTable(self::GROUPS) && Schema::hasTable(self::REQUESTS) && Schema::hasTable(self::RESETS);
    }

    /** Für eine Klasse der eigenen Organisation einschalten; vorher führt das Modul seine Folgenabschätzung nach. */
    public function enable(Request $request, string $groupId): void
    {
        [$actor, $accounts] = StudentPasskeys::person($this->accounts, self::installed(), $request, AccountRights::STUDENT_PASSWORD_SWITCH, critical: true);
        $organizationId = $accounts->organizationId($actor);
        if ($groupId === '' || strlen($groupId) > 64 || ! $accounts->hasGroup($organizationId, $groupId)) {
            PasskeyRequirement::deny('group', 'Diese Gruppe gibt es in Ihrer Organisation nicht.');
        }
        if (AuthMode::current() === 'federated') {
            PasskeyRequirement::deny('password', 'Lernende melden sich über den Anbieter an. Dort gilt diese Einstellung nicht.');
        }
        if (StudentPasskeys::address($accounts->studentPasskeyContact($organizationId)) === null) {
            PasskeyRequirement::deny('password', 'Für die tägliche Zusammenfassung fehlt eine Funktionsadresse der Schule.');
        }
        DB::transaction(function () use ($actor, $organizationId, $groupId): void {
            if (self::groups($organizationId)->where('group_id', $groupId)->lockForUpdate()->exists()) {
                return;
            }
            DB::table(self::GROUPS)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'group_id' => $groupId, 'enabled_at' => now()]);
            PasskeyRequirement::log('password.student_switched', $actor, null, $organizationId, ['to' => 'on', 'group' => $groupId]);
        });
    }

    /** Ausschalten wirkt sofort, auch für offene und schon bestätigte Anfragen. */
    public function disable(Request $request, string $groupId): void
    {
        [$actor, $accounts] = StudentPasskeys::person($this->accounts, self::installed(), $request, AccountRights::STUDENT_PASSWORD_SWITCH, critical: true);
        $organizationId = $accounts->organizationId($actor);
        DB::transaction(function () use ($actor, $organizationId, $groupId): void {
            if (self::groups($organizationId)->where('group_id', $groupId)->delete() > 0) {
                PasskeyRequirement::log('password.student_switched', $actor, null, $organizationId, ['to' => 'off', 'group' => $groupId]);
            }
        });
    }

    /** @return list<array{group_id: string, since: CarbonImmutable}> eingeschaltete Klassen der eigenen Organisation */
    public function enabledFor(Request $request): array
    {
        [$actor, $accounts] = StudentPasskeys::person($this->accounts, self::installed(), $request, AccountRights::STUDENT_PASSWORD_SWITCH, critical: false);

        return array_values(self::groups($accounts->organizationId($actor))->orderBy('group_id')->get()
            ->map(fn (stdClass $row): array => ['group_id' => (string) $row->group_id, 'since' => CarbonImmutable::parse((string) $row->enabled_at)])->all());
    }

    /**
     * Anfrage am Gerät der lernenden Person. Das Modul übergibt das Konto zur eingegebenen Kennung, null, wenn es keines gibt; die Antwort
     * ist immer eine Kennzahl.
     */
    public function request(Request $request, ?string $accountId): string
    {
        $account = $accountId !== null && self::installed() ? $this->accounts->passkeyAccount($accountId) : null;

        return self::device()->present($request, $account !== null && $this->openGroups($account) !== [] ? $account : null);
    }

    /**
     * Stand der Anfrage dieser Sitzung, mit der Kennzahl zum Anzeigen; verrät nie, ob es das Konto gibt.
     *
     * @return array{status: 'waiting'|'confirmed'|'expired', number: string}|null null = keine Anfrage
     */
    public function status(Request $request): ?array
    {
        return self::device()->status($request);
    }

    /**
     * Neues Passwort der lernenden Person setzen, genau einmal je Freigabe. Es gelten die üblichen Regeln mit mindestens 15 Zeichen; ein zu
     * kurzes verbraucht die Freigabe nicht. Alle Sitzungen des Kontos enden.
     */
    public function complete(Request $request, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): void
    {
        Validator::make(['password' => $password, 'password_confirmation' => $confirmation], ['password' => ['required', 'confirmed', PasswordRules::rule()]])->validate();
        $done = DB::transaction(function () use ($request, $password): bool {
            $row = self::device()->redeem($request);
            $account = $row !== null ? $this->accounts->passkeyAccount((string) $row->account_id) : null;
            if ($row === null || $account === null || $this->openGroups($account) === []) {   // inzwischen gesperrt, ausgeschaltet oder unter der Pflicht
                return false;
            }
            $this->accounts->setPassword($account->id, $password);
            $this->accounts->endSessions($account->id);
            DB::table(self::RESETS)->where('id', $row->id)->update(['completed_at' => now()]);
            PasskeyRequirement::log('password.student_reset', null, $account->id, $account->organizationId, ['case' => (string) $row->id]);

            return true;
        });
        if (! $done) {
            PasskeyRequirement::deny('password', 'Die Anfrage ist abgelaufen oder noch nicht bestätigt. Bitte neu beginnen.');
        }
    }

    /**
     * Offene Anfragen der eigenen Klassen. Die Kennzahl steht nicht dabei: Die Lehrperson liest sie am Gerät ab.
     *
     * @return list<array{account_id: string, requested_at: CarbonImmutable}>
     */
    public function waiting(Request $request): array
    {
        [$actor, $accounts] = StudentPasskeys::person($this->accounts, self::installed(), $request, AccountRights::STUDENT_PASSWORD_CONFIRM, critical: false);
        $taught = $accounts->taughtGroups($actor);
        $waiting = [];
        foreach (self::device()->waiting($accounts->organizationId($actor)) as $row) {
            $account = $accounts->passkeyAccount((string) $row->account_id);
            if ($account !== null && array_intersect($taught, $this->openGroups($account)) !== []) {
                $waiting[] = ['account_id' => $account->id, 'requested_at' => CarbonImmutable::parse((string) $row->created_at)];
            }
        }

        return $waiting;
    }

    /** Freigeben mit der Kennzahl vom Gerät der lernenden Person und frischem eigenem Faktor. Am Konto ändert sich damit noch nichts. */
    public function confirm(Request $request, string $accountId, string $number): void
    {
        [$actor, $accounts] = StudentPasskeys::person($this->accounts, self::installed(), $request, AccountRights::STUDENT_PASSWORD_CONFIRM, critical: true);
        $teacher = (string) $actor->getAuthIdentifier();
        $own = $accounts->passkeyAccount($teacher);
        $account = $accounts->passkeyAccount($accountId);
        if ($own === null || $own->onlyStudent() || $account === null || $account->organizationId !== $accounts->organizationId($actor)
            || strtolower($account->id) === strtolower($teacher) || array_intersect($accounts->taughtGroups($actor), $this->openGroups($account)) === []) {
            PasskeyRequirement::deny('account', 'Dieses Konto können Sie nicht bestätigen.');
        }
        if (StudentPasskeys::address($accounts->studentPasskeyContact($account->organizationId)) === null) {
            PasskeyRequirement::deny('password', 'Für die tägliche Zusammenfassung fehlt eine Funktionsadresse der Schule.');   // ohne Kontrolle keine Freigabe (PL9)
        }
        $done = PasskeyRequirement::exclusive($teacher, fn (): bool => DB::transaction(function () use ($actor, $teacher, $account, $number): bool {
            $row = self::device()->confirm($account->id, $number);
            if ($row === null) {
                PasskeyRequirement::log('password.student_refused', $actor, $account->id, $account->organizationId, ['cause' => 'number'], 'denied');

                return false;
            }
            if (DB::table(self::RESETS)->where('confirmed_by_id', $teacher)->where('confirmed_at', '>=', now()->startOfDay())->count() >= self::RESETS_PER_DAY) {
                PasskeyRequirement::deny('account', 'Die Zahl der Freigaben für heute ist erreicht. Bitte an die Verwaltung wenden.');
            }
            DB::table(self::RESETS)->insert(['id' => $row->id, 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'confirmed_by_id' => $teacher, 'confirmed_at' => now()]);
            PasskeyRequirement::log('password.student_confirmed', $actor, $account->id, $account->organizationId, ['case' => (string) $row->id]);

            return true;
        }));
        if (! $done) {
            PasskeyRequirement::deny('number', 'Die Kennzahl stimmt nicht, oder die Anfrage ist abgelaufen. Nach drei falschen Kennzahlen beginnt die lernende Person neu.');
        }
    }

    /**
     * «Passwort zurückgesetzt am …» für das Konto der lernenden Person, dauerhaft. Nur für sie selbst und die Verwaltung, nie für die
     * Lehrperson. `completed` ist false, wenn freigegeben, aber kein neues Passwort gesetzt wurde.
     *
     * @return list<array{at: CarbonImmutable, completed: bool}>
     */
    public static function resets(string $accountId): array
    {
        return ! self::installed() ? [] : array_values(DB::table(self::RESETS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->orderByDesc('confirmed_at')->get()
            ->map(fn (stdClass $row): array => ['at' => CarbonImmutable::parse((string) ($row->completed_at ?? $row->confirmed_at)), 'completed' => $row->completed_at !== null])->all());
    }

    /** Täglicher Lauf: Zusammenfassung der Vortage an die Schulen, Reste löschen. Gibt die Zahl der Zusammenfassungen zurück. */
    public function maintain(): int
    {
        if (! $this->accounts instanceof StudentPasskeyAccounts || ! self::installed()) {
            return 0;
        }
        self::device()->prune();
        $sent = 0;
        $open = DB::table(self::RESETS)->whereNull('reported_at')->where('confirmed_at', '<', CarbonImmutable::now()->startOfDay())->orderBy('confirmed_at')->get();
        foreach ($open->groupBy(fn (stdClass $row): string => (string) $row->organization_id) as $organizationId => $rows) {
            $contact = StudentPasskeys::address($this->accounts->studentPasskeyContact((string) $organizationId !== '' ? (string) $organizationId : null));
            if ($contact === null) {
                Log::warning('eduksx.passwords.student_contact_missing');

                continue;
            }
            $perTeacher = $rows->groupBy('confirmed_by_id')->map->count();
            DB::transaction(function () use ($rows, $contact, $perTeacher): void {
                DB::table(self::RESETS)->whereIn('id', $rows->pluck('id')->all())->update(['reported_at' => now(), 'confirmed_by_id' => null]);
                // ohne Namen und Konto, sie stehen im Sicherheitsprotokoll (PL9)
                PasskeyMail::dispatchTo($contact, new PasskeyMail('student_password_report', summary: [
                    'until' => now()->subDay()->format('d.m.Y'), 'first' => 0, 'reset' => $rows->count(), 'teachers' => $perTeacher->count(), 'most' => (int) $perTeacher->max(),
                    'cases' => array_values($rows->take(50)->map(fn (stdClass $row): string => (string) $row->id)->all()),
                ]));
            });
            $sent++;
        }
        DB::table(self::RESETS)->whereNotNull('confirmed_by_id')->where('confirmed_at', '<', now()->subDays(self::PERSON_DAYS))->update(['confirmed_by_id' => null]);

        return $sent;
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

    /** Organisation gelöscht: eingeschaltete Klassen, Anfragen und Vermerke löschen. */
    public static function forgetOrganization(string $organizationId): int
    {
        return ! self::installed() ? 0 : DB::table(self::GROUPS)->where('organization_id', $organizationId)->delete()
            + DB::table(self::REQUESTS)->where('organization_id', $organizationId)->delete()
            + DB::table(self::RESETS)->where('organization_id', $organizationId)->delete();
    }

    /**
     * Klassen dieser Person, für die es eingeschaltet ist. Leer, wo der Weg nicht gilt: andere Personengruppe, privilegiert, gesperrt, unter
     * der Passkey-Pflicht, Anmeldung über einen Anbieter oder nach dem Zurücksetzen durch die Verwaltung (§3c).
     *
     * @return list<string>
     */
    private function openGroups(PasskeyAccount $account): array
    {
        if (! $this->accounts instanceof StudentPasskeyAccounts || ! $account->onlyStudent() || $account->privileged || $account->locked
            || StudentPasskeys::since($this->accounts, $account) !== null || AccountManagement::mustUseLink($account->id) || ! PasskeyRequirement::signsInLocally($account)) {
            return [];
        }

        return array_values(array_intersect($this->accounts->studentGroups($account->id), self::groups($account->organizationId)->pluck('group_id')->map(fn (mixed $id): string => (string) $id)->all()));
    }

    private static function groups(?string $organizationId): Builder
    {
        return DB::table(self::GROUPS)->when($organizationId === null, fn (Builder $q) => $q->whereNull('organization_id'), fn (Builder $q) => $q->where('organization_id', $organizationId));
    }

    private static function device(): DeviceRequests
    {
        return new DeviceRequests(self::REQUESTS, self::SESSION, 'eduksx-student-password', 'password.student_refused');
    }
}
