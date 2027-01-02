<?php

namespace EduKSX\Core\Disclosure;

use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountRank;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\RequestCheck;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Ablauf der Seite «Auskunft» (KONZEPT-ADMINSEITEN E4-1 bis E4-5, #681):
 *
 * 1. {@see create()}: Gesuch mit Geschäftsnummer und geprüfter Identität.
 *    Nur für die Person selbst: Eine Vertretung, etwa ein Elternteil, läuft ausserhalb der Seite, weil der Core Sperren gegenüber der
 *    Vertretung nicht kennt (B2b AS5).
 * 2. {@see release()} durch eine zweite Person, wenn die Auskunft besonders schützenswerte oder zurückgehaltene Angaben enthält oder das
 *    Konto mindestens Rang 2 hat. Der Abruf prüft das nochmals: Kommt inzwischen etwas dazu, wartet das Gesuch wieder.
 * 3. {@see export()}: nur wer das Gesuch erfasst hat. Die Auskunft entsteht im Speicher und geht direkt in die Antwort.
 * 4. {@see decide()}: ob und wie die Angaben nach der Prüfung herausgehen. Jeder Schritt steht im Sicherheitsprotokoll, auch dieser
 *    Entscheid (DB-Standard B2b AS4).
 *
 * @internal
 */
final class DisclosureRequests
{
    /** So lange gilt ein Gesuch bis zum Abruf. */
    public const DAYS = 7;

    /** So lange bleibt ein abgerufenes Gesuch für den Entscheid offen; so lange bleibt auch die Zeile nach dem Abschluss. */
    public const KEEP_DAYS = 30;

    public const DECISIONS = ['open', 'complete', 'refused'];

    public const HANDOVERS = ['in_person', 'registered', 'encrypted'];

    public function __construct(private readonly ManagedAccounts $accounts, private readonly AccountManagement $management) {}

    public static function installed(): bool
    {
        return Schema::hasTable(DisclosureRequest::TABLE);
    }

    public function create(Authenticatable $by, string $organizationId, string $accountId, string $case, ?RequestCheck $check): DisclosureRequest
    {
        if ($check === null) {
            self::deny('check', 'disclosure_check_missing');
        }
        if (AuditPurpose::problems(AuditPurpose::SUBJECT_ACCESS, $case) !== []) {
            self::deny('case', 'disclosure_case_invalid');
        }
        $account = $this->member($by, $organizationId, $accountId);
        $second = $this->needsSecond($by, $organizationId, $account, $case);

        return DB::transaction(function () use ($by, $organizationId, $account, $case, $check, $second): DisclosureRequest {
            $request = new DisclosureRequest;
            $request->forceFill([
                'organization_id' => $organizationId, 'account_id' => $account->id, 'case_reference' => $case, 'identity_check' => $check->value,
                'status' => $second ? 'pending' : 'ready', 'requested_by_id' => self::id($by), 'expires_at' => now()->addDays(self::DAYS),
            ])->save();
            self::log('requested', $request, $by, ['check' => $check->value, 'second_person' => $second]);

            return $request;
        });
    }

    public function release(Authenticatable $by, string $organizationId, string $id): void
    {
        $this->change($organizationId, $id, ['pending'], function (DisclosureRequest $request) use ($by, $organizationId): void {
            $this->member($by, $organizationId, $request->account_id);
            if (self::same($request->requested_by_id, self::id($by)) || $request->requested_by_id === null) {
                self::deny('request', 'disclosure_second_person');
            }
            $request->forceFill(['status' => 'ready', 'confirmed_by_id' => self::id($by), 'expires_at' => now()->addDays(self::DAYS)])->save();
            self::log('released', $request, $by);
        });
    }

    /** Ablehnen oder zurückziehen, solange nichts abgerufen ist. */
    public function reject(Authenticatable $by, string $organizationId, string $id): void
    {
        $this->change($organizationId, $id, ['pending', 'ready'], function (DisclosureRequest $request) use ($by, $organizationId): void {
            $this->member($by, $organizationId, $request->account_id);
            $request->forceFill(['status' => 'rejected'])->save();
            self::log('rejected', $request, $by);
        });
    }

    /**
     * Auskunft erstellen; ein zweiter Abruf bis zum Entscheid ist möglich, steht aber ebenfalls im Protokoll und in einer Meldung.
     *
     * Der zurückgehaltene Teil steht nie in der Datei zur Herausgabe; `$withheld` liefert ihn allein, nur mit dem Recht dazu (AS4).
     *
     * @return array<string, mixed>
     */
    public function export(Authenticatable $by, string $organizationId, string $id, bool $withheld = false): array
    {
        $contact = self::contact() ?? throw new LogicException('Auskunft: eduksx.account_management.contact fehlt; ohne Funktionsadresse gibt es keine Auskunft.');
        $waits = false;
        $request = $this->change($organizationId, $id, ['ready', 'exported'], function (DisclosureRequest $request) use ($by, $organizationId, $withheld, &$waits): void {
            if (! self::same($request->requested_by_id, self::id($by))) {
                self::deny('request', 'disclosure_own_request');
            }
            $account = $this->member($by, $organizationId, $request->account_id);
            if ($withheld && ! PersonalData::seesWithheld($organizationId, $account->id, $by)) {
                self::deny('withheld', 'not_possible');
            }
            if ($request->confirmed_by_id === null && $this->needsSecond($by, $organizationId, $account, $request->case_reference)) {
                $request->forceFill(['status' => 'pending', 'expires_at' => now()->addDays(self::DAYS)])->save();
                $waits = true;

                return;
            }
            $request->forceFill(['status' => 'exported', ...($request->status === 'ready' ? ['expires_at' => now()->addDays(self::KEEP_DAYS)] : [])])->save();
        });
        if ($waits) {
            self::deny('request', 'disclosure_second_person');   // ausserhalb der Transaktion, sonst bliebe das Gesuch freigegeben
        }
        Mail::to($contact)->queue(new DisclosureNoticeMail($request->id, now()->toIso8601String()));   // zuerst melden: ohne Meldung keine Auskunft

        $disclosure = PersonalData::forAdministration($organizationId, $request->account_id, $by, $request->case_reference);

        return $withheld ? ['sections' => [], 'not_included' => [], ...array_diff_key($disclosure, ['sections' => true, 'not_included' => true])] : array_diff_key($disclosure, ['withheld' => true]);
    }

    public function decide(Authenticatable $by, string $organizationId, string $id, string $decision, ?string $handover): void
    {
        if (! in_array($decision, self::DECISIONS, true)) {
            self::deny('decision', 'not_possible');
        }
        $handover = $decision === 'refused' ? null : $handover;
        if ($decision !== 'refused' && ! in_array($handover, self::HANDOVERS, true)) {
            self::deny('handover', 'disclosure_handover_missing');
        }
        $this->change($organizationId, $id, ['exported'], function (DisclosureRequest $request) use ($by, $organizationId, $decision, $handover): void {
            $this->member($by, $organizationId, $request->account_id);
            if (! self::same($request->requested_by_id, self::id($by))) {
                self::deny('request', 'disclosure_own_request');
            }
            if ($decision === 'complete' && ! PersonalData::seesWithheld($organizationId, $request->account_id, $by)) {
                self::deny('decision', 'not_possible');   // Zurückgehaltenes gibt nur heraus, wer es sehen darf (AS4)
            }
            $request->forceFill(['status' => 'closed', 'decision' => $decision, 'handover' => $handover])->save();
            self::log('release_decided', $request, $by, ['decision' => $decision, ...($handover !== null ? ['handover' => $handover] : [])]);
        });
    }

    /** @return Builder<DisclosureRequest> */
    public static function query(string $organizationId): Builder
    {
        return DisclosureRequest::query()->where('organization_id', strtolower($organizationId));
    }

    /** Abgelaufene schliessen, abgeschlossene nach 30 Tagen löschen; der Nachweis steht im Sicherheitsprotokoll. */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        DisclosureRequest::query()->whereIn('status', DisclosureRequest::OPEN)->where('expires_at', '<=', now())->each(function (DisclosureRequest $request): void {
            $before = $request->status;
            $request->forceFill(['status' => 'expired'])->save();
            self::log('request_expired', $request, null, ['step' => $before]);   // `exported`: erstellt, aber ohne Entscheid
        });

        return (int) DisclosureRequest::query()->whereNotIn('status', DisclosureRequest::OPEN)->where('updated_at', '<=', now()->subDays(self::KEEP_DAYS))->delete();
    }

    /** Konto gelöscht: seine Gesuche und die offenen, die es erfasst hat, löschen; sonst nur den Verweis entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $id = strtolower($accountId);
        DisclosureRequest::query()->whereRaw('lower(requested_by_id) = ?', [$id])->where('status', 'exported')->each(fn (DisclosureRequest $request) => self::log('request_expired', $request, null, ['step' => 'exported']));   // erstellt, aber ohne Entscheid (AS4)
        $count = (int) DisclosureRequest::query()->whereRaw('lower(account_id) = ?', [$id])->delete()
            + (int) DisclosureRequest::query()->whereRaw('lower(requested_by_id) = ?', [$id])->whereIn('status', DisclosureRequest::OPEN)->delete();
        foreach (['requested_by_id', 'confirmed_by_id'] as $column) {
            $count += DisclosureRequest::query()->toBase()->whereRaw("lower({$column}) = ?", [$id])->update([$column => null]);   // ohne updated_at: es bestimmt die Frist
        }

        return $count;
    }

    public static function contact(): ?string
    {
        $contact = config('eduksx.account_management.contact');

        return is_string($contact) && filter_var($contact, FILTER_VALIDATE_EMAIL) !== false ? $contact : null;
    }

    private function needsSecond(Authenticatable $by, string $organizationId, ManagedAccount $account, string $case): bool
    {
        return $this->management->rankOf($account) >= AccountRank::PROTECTED || PersonalData::isSensitive($organizationId, $account->id, $by, $case);
    }

    /** Konto der eigenen Organisation, für das die Person das Recht hat, nie das eigene. */
    private function member(Authenticatable $by, string $organizationId, string $accountId): ManagedAccount
    {
        $account = $this->accounts->account($accountId, $organizationId);
        if ($account === null || ! self::same($account->organizationId, $organizationId) || self::same($account->id, self::id($by)) || ! PersonalData::mayDisclose($organizationId, $account->id, $by)) {
            self::deny('account', 'not_possible');
        }

        return $account;
    }

    /**
     * @param  list<string>  $states
     * @param  callable(DisclosureRequest): void  $work
     */
    private function change(string $organizationId, string $id, array $states, callable $work): DisclosureRequest
    {
        return DB::transaction(function () use ($organizationId, $id, $states, $work): DisclosureRequest {
            $request = Str::isUuid($id) ? self::query($organizationId)->lockForUpdate()->find($id) : null;
            if (! $request instanceof DisclosureRequest || ! $request->isOpen() || ! in_array($request->status, $states, true)) {
                self::deny('request', 'not_possible');
            }
            $work($request);

            return $request;
        });
    }

    /** @param  array<string, mixed>  $details */
    private static function log(string $step, DisclosureRequest $request, ?Authenticatable $by, array $details = []): void
    {
        if (! SecurityLog::installed()) {
            throw new LogicException('Auskunft: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Eintrag gibt es keine Auskunft.');
        }
        $id = $by !== null ? self::id($by) : null;
        $uuid = $id !== null && Str::isUuid($id) ? $id : null;
        SecurityLog::step('personal_data.'.$step, ['type' => 'account', 'id' => $request->account_id], 'ok', $request->organization_id,
            ['request_id' => $request->id, 'case' => $request->case_reference, ...($id !== null && $uuid === null ? ['by' => $id] : []), ...$details], null,
            $id !== null ? new Actor('user', $uuid) : Actor::system());
    }

    private static function id(Authenticatable $account): string
    {
        $id = (string) $account->getAuthIdentifier();

        return Str::isUuid($id) ? strtolower($id) : $id;
    }

    private static function same(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && strtolower($a) === strtolower($b);
    }

    private static function deny(string $field, string $key): never
    {
        throw ValidationException::withMessages([$field => (string) __('eduksx::admin.'.$key)]);
    }
}
