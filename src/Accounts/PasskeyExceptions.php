<?php

namespace EduKSX\Core\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Befristete Ausnahmen von der Passkey-Pflicht (#424, KONZEPT-ANMELDUNG §3d PP7), mit dem Recht `accounts.passkey_exception` und
 * frischem zweitem Faktor. Während der Ausnahme meldet sich die Person mit Passwort und Einmalcode an. Hat sie keinen Einmalcode,
 * setzt die Verwaltung danach den Faktor zurück ({@see AccountManagement::resetFactor()}), und die Person richtet ihn über den Link ein.
 *
 * Lernende melden sich während der Ausnahme an wie ohne Pflicht (PL11). Ihr Passwort ist meist gelöscht: Auch dann setzt die Verwaltung zurück.
 *
 * - höchstens 90 Tage; verlängern heisst neu erteilen
 * - nie für das eigene Konto, ein Konto mit gleichen oder höheren Rechten, ein privilegiertes oder ein Notfallkonto
 * - gespeichert werden nur Konto, Frist und handelnde Person. **Kein Grund und kein Freitext**, auch nicht im Modul: Er liesse
 *   auf die Gesundheit schliessen
 *
 * Fehler kommen als ValidationException mit deutscher Meldung.
 *
 * @experimental
 */
final class PasskeyExceptions
{
    public const MAX_DAYS = 90;

    public function __construct(private readonly PasskeyAccounts $accounts, private readonly PasskeyRequirement $requirement) {}

    /** Erteilen oder verlängern; die Frist zählt ab heute. */
    public function grant(Request $request, string $accountId, int $days): CarbonImmutable
    {
        $actor = $this->actor($request, AccountRights::PASSKEY_EXCEPTION, critical: true);
        if ($days < 1 || $days > self::MAX_DAYS) {
            PasskeyRequirement::deny('days', 'Eine Ausnahme gilt 1 bis '.self::MAX_DAYS.' Tage.');
        }
        $contact = PasskeyMail::contact();
        if ($contact === null) {
            PasskeyRequirement::deny('account', 'Für die Kontrolle fehlt eine Funktionsadresse (EDUKSX_ACCOUNT_CONTACT).');
        }
        $until = CarbonImmutable::now()->addDays($days);
        [$account, $case] = DB::transaction(function () use ($actor, $accountId, $until): array {
            $account = $this->target($actor, $accountId);
            if (PasskeyRequirement::enabledAt() === null && ! $this->requirement->covers($account)) {
                PasskeyRequirement::deny('account', 'Die Passkey-Pflicht ist nicht eingeschaltet.');
            }
            if ($account->privileged || ! $this->requirement->covers($account)) {
                PasskeyRequirement::deny('account', 'Für dieses Konto gibt es keine Ausnahme.');
            }
            $row = DB::table(PasskeyRequirement::STATES)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->lockForUpdate()->first();
            $case = $row !== null ? (string) $row->id : (string) Str::uuid7();
            $values = ['exception_until' => $until, 'exception_by_id' => (string) $actor->getAuthIdentifier(), 'exception_ended_at' => null, 'updated_at' => now()];
            $extended = $row !== null && PasskeyRequirement::excepted($account, $row);
            $row !== null ? DB::table(PasskeyRequirement::STATES)->where('id', $case)->update($values)
                : DB::table(PasskeyRequirement::STATES)->insert(['id' => $case, 'organization_id' => $account->organizationId, 'account_id' => $account->id, 'created_at' => now()] + $values);
            PasskeyRequirement::log($extended ? 'passkey.exception_extended' : 'passkey.exception_granted', $actor, $account->id, $account->organizationId, ['case' => $case, 'until' => $until->toDateString()]);

            return [$account, $case];
        });
        if (ProfileRefresh::addressUsable($account->id)) {
            PasskeyMail::dispatchTo($account->email, new PasskeyMail('exception', until: $until->format('d.m.Y')));
        }
        PasskeyMail::dispatchTo($contact, new PasskeyMail('exception_notice', case: $case));

        return $until;
    }

    /** Vorzeitig beenden. Danach führt das Passwort nur noch zur Einrichtung. */
    public function end(Request $request, string $accountId): void
    {
        $actor = $this->actor($request, AccountRights::PASSKEY_EXCEPTION, critical: true);
        DB::transaction(function () use ($actor, $accountId): void {
            $account = $this->target($actor, $accountId);
            $row = DB::table(PasskeyRequirement::STATES)->whereRaw('lower(account_id) = ?', [strtolower($account->id)])->lockForUpdate()->first();
            if ($row === null || ! PasskeyRequirement::excepted($account, $row)) {
                PasskeyRequirement::deny('account', 'Für dieses Konto läuft keine Ausnahme.');
            }
            DB::table(PasskeyRequirement::STATES)->where('id', $row->id)->update(['exception_ended_at' => now(), 'updated_at' => now()]);
            $this->accounts->endSessions($account->id);
            PasskeyRequirement::log('passkey.exception_ended', $actor, $account->id, $account->organizationId, ['case' => (string) $row->id, 'cause' => 'revoked']);
        });
    }

    /**
     * Laufende Ausnahmen der eigenen Organisation; nur mit dem Recht, sie zu erteilen.
     *
     * @return list<array{account_id: string, until: CarbonImmutable, granted_by_id: string|null}>
     */
    public function running(Request $request): array
    {
        $actor = $this->actor($request, AccountRights::PASSKEY_EXCEPTION, critical: false);

        return array_values($this->open($actor)->orderBy('exception_until')->get()->map(fn (\stdClass $row): array => [
            'account_id' => (string) $row->account_id, 'until' => CarbonImmutable::parse((string) $row->exception_until), 'granted_by_id' => $row->exception_by_id !== null ? (string) $row->exception_by_id : null,
        ])->all());
    }

    /** Zahl der laufenden Ausnahmen; dafür genügt `accounts.view`. */
    public function count(Request $request): int
    {
        return $this->open($this->actor($request, AccountRights::VIEW, critical: false))->count();
    }

    private function open(Authenticatable $actor): Builder
    {
        $organizationId = $this->accounts->organizationId($actor);

        return DB::table(PasskeyRequirement::STATES)->whereNull('exception_ended_at')->where('exception_until', '>', now())
            ->when($organizationId === null, fn (Builder $query) => $query->whereNull('organization_id'), fn (Builder $query) => $query->where('organization_id', $organizationId));
    }

    private function actor(Request $request, string $right, bool $critical): Authenticatable
    {
        $actor = $request->user();
        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows($right) || ! $this->accounts->isActive($actor) || ! PasskeyRequirement::installed()) {
            PasskeyRequirement::deny('account', 'Für diesen Schritt fehlt das Recht.');
        }
        if ($critical && ! StepUp::isFresh($request)) {
            PasskeyRequirement::deny('account', 'Bitte zuerst mit dem zweiten Faktor bestätigen.');
        }
        if ($critical && (! SecurityLog::installed() || ! Str::isUuid((string) $actor->getAuthIdentifier()))) {
            PasskeyRequirement::deny('account', 'Dieser Schritt lässt sich nicht protokollieren und ist darum gesperrt.');
        }

        return $actor;
    }

    private function target(Authenticatable $actor, string $accountId): PasskeyAccount
    {
        $account = $this->accounts->passkeyAccount($accountId);
        if ($account === null || $account->organizationId !== $this->accounts->organizationId($actor) || $account->locked) {
            PasskeyRequirement::deny('account', 'Dieses Konto gibt es nicht oder es ist gesperrt.');
        }
        if (strtolower($account->id) === strtolower((string) $actor->getAuthIdentifier())) {
            PasskeyRequirement::deny('account', 'Über das eigene Konto entscheidet eine andere Person.');
        }
        if ($account->emergency || ! (new AccountManagement($this->accounts))->isOrdinary($actor, $account->id, $account->organizationId)) {
            PasskeyRequirement::deny('account', 'Für dieses Konto gibt es keine Ausnahme.');
        }

        return $account;
    }
}
