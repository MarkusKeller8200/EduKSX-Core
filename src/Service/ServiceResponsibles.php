<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Federation;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Verantwortliche Person jedes Servicekontos prüfen (EduKSX-Architektur KONZEPT-ROLLEN §8h MX15; docs/KONZEPT-ROLLEN.md
 * F108; #442). Ab Werk aus; einschalten mit `eduksx.service_accounts.check_responsible`.
 *
 * - Hat die Person keinen wirksamen Zugang mehr, beginnt eine Frist: {@see DAYS} Tage, mit privilegierten Scopes
 *   {@see PRIVILEGED_DAYS} Tage. Danach ist das Servicekonto gesperrt. Privilegiert sind die Scopes aus
 *   `eduksx.service_accounts.privileged_scopes`; ohne Liste gelten alle als privilegiert.
 * - Meldet das Kontomodell mit {@see ReportsTemporaryLock} eine automatische, vorübergehende Sperre (#560), läuft das Servicekonto weiter.
 *   Nach {@see TEMPORARY_HOURS} Stunden oder bei einer weiteren Sperre innert {@see RECURRENCE_DAYS} Tagen ruht es; mit privilegierten oder
 *   besonders schützenswerten Scopes und ohne Organisation ruht es sofort. Danach läuft es von selbst weiter. Mit einer wirksamen
 *   Stellvertretung ruht es nicht. Braucht die Migration `add_temporary_lock_to_service_accounts`; ohne sie gilt der nächste Punkt.
 * - Ist die Person sonst gesperrt, sperrt der Baustein das Servicekonto sofort, spätestens mit dem nächsten Aufruf.
 *   {@see AccountResolver::isLocked()} meldet darum nur Sperren, nie eine Drosselung nach falschen
 *   Passwörtern: Sonst hielten Dritte einen Dienst an.
 * - Entsteht Zugang im Modul ohne Zuweisung im Core, etwa aus der Mitgliedschaft, meldet ihn das Kontomodell mit
 *   {@see ReportsModuleAccess} (#545). Sperren und Notfallkonten gehen vor.
 * - Bei einem mit Ident verknüpften Konto erkennt das Modul nur Austritt, Löschung und Sperre (MX15).
 * - Ein gesperrtes Servicekonto entsperrt eine berechtigte Person von Hand, erst mit einer verantwortlichen Person mit
 *   Zugang ({@see ServiceAccounts::proposeResponsible()}).
 *
 * @experimental
 */
final class ServiceResponsibles
{
    public const DAYS = 30;

    public const PRIVILEGED_DAYS = 7;

    /** So viele Tage lässt sich ein Vorschlag annehmen. */
    public const PROPOSAL_DAYS = 14;

    /** So lange läuft ein gewöhnliches Servicekonto bei einer vorübergehenden Sperre weiter (MX15 b). */
    public const TEMPORARY_HOURS = 24;

    /** Beginnt innert so vieler Tage nach dem Ende der letzten eine neue vorübergehende Sperre, ruht das Servicekonto sofort. */
    public const RECURRENCE_DAYS = 7;

    private const NO_LOCK = ['responsible_locked_since' => null, 'responsible_lock_ended_at' => null, 'rests_since' => null];

    /** Die Person hat Zugang. */
    public const PRESENT = 'present';

    /** Kein wirksamer Zugang mehr: Die Frist läuft. */
    public const LOST = 'lost';

    /** Gesperrt: Das Servicekonto wird sofort gesperrt. */
    public const LOCKED = 'locked';

    /** Nur automatisch und vorübergehend gesperrt (MX15 b bis d). */
    public const TEMPORARY = 'temporary';

    /** Nicht feststellbar: Nach dem Zurückspielen wirken lokale Zuweisungen bis zum Pflichtlauf nicht. Ändert keine Frist. */
    public const UNKNOWN = 'unknown';

    public static function enabled(): bool
    {
        return config('eduksx.service_accounts.check_responsible', false) === true;
    }

    /** Stand einer Person für ein Servicekonto dieser Organisation (null = ohne Organisation). */
    public static function standing(?string $person, ?string $organizationId): string
    {
        $user = self::person($person);
        if ($user === null || $person === null) {
            return self::LOST;
        }
        $lock = self::lock($person, $organizationId);
        if ($lock !== null) {
            return $lock instanceof CarbonImmutable ? self::TEMPORARY : self::LOCKED;
        }

        return self::access($person, $organizationId);
    }

    /** Stand ohne Rücksicht auf eine Sperre. */
    private static function access(string $person, ?string $organizationId): string
    {
        $access = LocalStanding::isEmergencyAccount($person) ? false : self::hasAccess($person, $organizationId);

        return match ($access) {
            true => self::PRESENT,
            false => self::LOST,
            null => self::UNKNOWN,
        };
    }

    /**
     * Täglicher Lauf über alle aktiven Servicekonten: Frist beginnen, aufheben oder sperren.
     *
     * @param  bool  $restored  nach dem Zurückspielen einer Sicherung: Ein seither eingetretener Verlust hat keinen
     *                          bekannten Beginn, darum sperrt der Lauf ohne Frist; eine schon laufende gilt weiter
     * @return array{started: int, suspended: int}
     */
    public static function run(bool $restored = false): array
    {
        $result = ['started' => 0, 'suspended' => 0];
        if (! self::enabled()) {
            return $result;
        }
        $model = ServiceAccounts::accountModel();
        self::prune();
        foreach ($model::query()->where('status', 'active')->orderBy('id')->pluck('id') as $id) {
            $step = self::check((string) $id, $restored);
            if ($step !== null) {
                $result[$step]++;
            }
        }

        return $result;
    }

    /**
     * Konto vergessen (Rollenkonzept F104 c, #398): Bei Servicekonten und in ihrem Protokoll steht danach eine zufällige
     * Ersatzreferenz, ein Vorschlag an die Person fällt weg. Eine Neubesetzung erzwingt das nicht. Jedes aktive
     * Servicekonto ohne verantwortliche Person wird mit {@see ServiceAccountResponsibleLost} gemeldet und steht in der
     * Systemprüfung `service_accounts`, bis jemand die Verantwortung annimmt. Ist die Prüfung eingeschaltet, beginnt sofort die
     * Frist bis zur Sperre.
     *
     * @internal registriert mit `SecurityLog::forgetting()`
     *
     * @return int Anzahl der Servicekonten, für die das Konto verantwortlich war
     */
    public static function forget(string $accountId): int
    {
        $model = ServiceAccounts::accountModel();
        $table = (new $model)->getTable();
        if ($accountId === '' || AccountReferences::isForgotten($accountId) || ! Schema::hasTable($table)) {
            return 0;
        }
        $id = strtolower($accountId);
        $replacement = AccountReferences::PREFIX.bin2hex(random_bytes(16));
        $affected = DB::transaction(function () use ($model, $table, $id, $replacement): array {
            if (Schema::hasColumn($table, 'responsible_proposed_id')) {
                DB::table($table)->whereRaw('lower(cast(responsible_proposed_id as text)) = ?', [$id])->update(['responsible_proposed_id' => null, 'responsible_proposed_at' => null, ...(Schema::hasColumn($table, 'responsible_proposed_as_deputy') ? ['responsible_proposed_as_deputy' => false] : [])]);
            }
            if (Schema::hasColumn($table, 'deputy_user_id')) {
                DB::table($table)->whereRaw('lower(cast(deputy_user_id as text)) = ?', [$id])->update(['deputy_user_id' => null]);
            }
            $affected = array_map(strval(...), DB::table($table)->whereRaw('lower(cast(responsible_user_id as text)) = ?', [$id])->lockForUpdate()->pluck('id')->all());
            if ($affected !== []) {
                // Tabelle eines Moduls mit UUID oder Fremdschlüssel: Die Ersatzreferenz passt nicht hinein, die Spalte wird leer
                DB::table($table)->whereIn('id', $affected)->update(['responsible_user_id' => AccountReferences::replaceable($table, 'responsible_user_id') ? $replacement : null]);
            }
            self::forgetInAudit($id, $replacement);
            foreach ($model::query()->whereKey($affected)->get() as $account) {
                self::log($account, 'service.responsible_deleted', []);
            }

            return $affected;
        });
        foreach ($affected as $serviceAccountId) {
            // ein Fehler im Modul (z. B. beim Mailversand) darf das Vergessen nicht abbrechen; die Systemprüfung zeigt das Konto weiter
            rescue(function () use ($model, $serviceAccountId): void {
                if (self::enabled()) {
                    self::check($serviceAccountId, false);   // meldet mit der Frist

                    return;
                }
                $account = $model::query()->find($serviceAccountId);
                if ($account !== null && $account->isActive()) {
                    event(new ServiceAccountResponsibleLost($account->id, $account->organization_id, false));
                }
            });
        }

        return count($affected);
    }

    /** @return int Anzahl der aktiven Servicekonten, deren verantwortliche Person gelöscht ist oder fehlt */
    public static function withoutPerson(): int
    {
        $model = ServiceAccounts::accountModel();
        if (! Schema::hasTable((new $model)->getTable())) {
            return 0;
        }

        return $model::query()->where('status', 'active')
            ->where(fn (Builder $query) => $query->whereNull('responsible_user_id')->orWhere('responsible_user_id', 'like', AccountReferences::PREFIX.'%'))->count();
    }

    /** Handelnde Person und die Angaben `person` und `previous` im Protokoll der Servicekonten. */
    private static function forgetInAudit(string $id, string $replacement): void
    {
        $model = ServiceAccounts::auditModel();
        $table = (new $model)->getTable();
        if (! Schema::hasTable($table)) {
            return;
        }
        DB::table($table)->whereRaw('lower(cast(actor_id as text)) = ?', [$id])->update(['actor_id' => AccountReferences::replaceable($table, 'actor_id') ? $replacement : null]);
        $rows = DB::table($table)->whereIn('action', ['service.responsible_proposed', 'service.responsible_accepted', 'service.deputy_proposed', 'service.deputy_accepted', 'service.deputy_removed'])->whereNotNull('details')->get(['id', 'details']);
        foreach ($rows as $row) {
            $details = json_decode((string) $row->details, true);
            if (! is_array($details)) {
                continue;
            }
            $changed = $details;
            foreach (['person', 'previous'] as $key) {
                if (is_string($details[$key] ?? null) && strtolower($details[$key]) === $id) {
                    $changed[$key] = $replacement;
                }
            }
            if ($changed !== $details) {
                DB::table($table)->where('id', $row->id)->update(['details' => json_encode($changed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
        }
    }

    /** Nicht angenommene Vorschläge nach {@see PROPOSAL_DAYS} Tagen entfernen; läuft täglich, auch bei ausgeschalteter Prüfung. */
    public static function prune(): int
    {
        $model = ServiceAccounts::accountModel();
        $table = (new $model)->getTable();
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'responsible_proposed_at')) {
            return 0;
        }

        if (Schema::hasColumn($table, 'responsible_lock_ended_at')) {
            $model::query()->whereNotNull('responsible_lock_ended_at')->where('responsible_lock_ended_at', '<', self::now()->subDays(self::RECURRENCE_DAYS))->update(['responsible_lock_ended_at' => null]);
            // ausgeschaltet oder Prüfung aus: Niemand sieht das Ende der Sperre, darum bleibt auch ihr Beginn nicht stehen
            $model::query()->when(self::enabled(), fn ($query) => $query->where('status', '!=', 'active'))
                ->where(fn ($query) => $query->whereNotNull('responsible_locked_since')->orWhereNotNull('rests_since'))->update(self::NO_LOCK);
        }

        return $model::query()->whereNotNull('responsible_proposed_at')->where('responsible_proposed_at', '<', self::now()->subDays(self::PROPOSAL_DAYS))
            ->update(['responsible_proposed_id' => null, 'responsible_proposed_at' => null, ...(Schema::hasColumn($table, 'responsible_proposed_as_deputy') ? ['responsible_proposed_as_deputy' => false] : [])]);
    }

    /**
     * Sofort prüfen, wenn das Modul eine Person sperrt oder entsperrt (#560). Ohne diesen Aufruf bemerkt der Core eine
     * vorübergehende Sperre erst mit dem nächsten Aufruf des Dienstes oder dem täglichen Lauf; endet sie vorher, zählt sie
     * nicht als Wiederholung und wird nicht gemeldet.
     */
    public static function lockChanged(string $accountId): void
    {
        if ($accountId === '' || ! self::enabled()) {
            return;
        }
        foreach (ServiceAccounts::accountModel()::query()->where('status', 'active')->where('responsible_user_id', $accountId)->orderBy('id')->pluck('id') as $id) {
            self::check((string) $id, false);
        }
    }

    /**
     * Vor jedem Aufruf: Darf das Servicekonto noch handeln? Sperrt es, wenn die Person gesperrt oder die Frist abgelaufen
     * ist, auch wenn der tägliche Lauf noch aussteht.
     *
     * @internal für {@see ServiceAccounts::authenticate()}
     */
    public static function permits(ServiceAccount $account): bool
    {
        if (! self::enabled() || ! $account->isActive()) {
            return $account->isActive();
        }
        if (! self::overdue($account) && ! self::hasLockMark($account) && self::lock($account->responsible_user_id, $account->organization_id) === null) {
            return true;
        }
        self::check($account->id, false);
        $account->refresh();

        return $account->isActive() && ! $account->isResting();
    }

    /**
     * Darf das Servicekonto wieder eingeschaltet werden bzw. diese Person die Verantwortung haben?
     *
     * @internal
     *
     * @throws ServiceAccountDenied
     */
    public static function assertPresent(?string $person, ?string $organizationId): void
    {
        if (self::enabled() && self::standing($person, $organizationId) !== self::PRESENT) {
            throw new ServiceAccountDenied('Das Servicekonto braucht zuerst eine verantwortliche Person mit wirksamem Zugang.');
        }
    }

    /** @return 'started'|'suspended'|null */
    private static function check(string $id, bool $restored): ?string
    {
        $events = [];
        $step = DB::transaction(function () use ($id, $restored, &$events): ?string {
            $account = ServiceAccounts::accountModel()::query()->whereKey($id)->lockForUpdate()->first();
            if ($account === null || ! $account->isActive()) {
                return null;
            }
            $standing = self::standing($account->responsible_user_id, $account->organization_id);
            if ($standing === self::TEMPORARY && ! self::tracksLocks($account)) {
                $standing = self::LOCKED;   // ohne die Migration lässt sich die Dauer nicht festhalten
            }
            $locked = self::trackLock($account, $standing);
            if ($locked !== null) {
                $events[] = $locked;
            }
            if ($standing === self::TEMPORARY) {
                $standing = self::access((string) $account->responsible_user_id, $account->organization_id);   // die Frist läuft daneben weiter
            }
            if ($standing === self::PRESENT) {
                if ($account->responsible_lost_at !== null) {
                    $account->forceFill(['responsible_lost_at' => null])->save();
                    self::log($account, 'service.responsible_restored', []);
                }

                return null;
            }
            if ($standing === self::UNKNOWN && ! self::overdue($account)) {
                return null;
            }
            $lost = $account->responsible_lost_at ?? self::now();
            if ($standing === self::LOCKED || ($restored && $account->responsible_lost_at === null) || self::overdue($account)) {
                $account->forceFill(['status' => 'disabled', 'responsible_lost_at' => $lost, ...(self::tracksLocks($account) ? self::NO_LOCK : [])])->save();
                self::log($account, 'service.responsible_suspended', ['reason' => $standing]);
                $events = [new ServiceAccountResponsibleLost($account->id, $account->organization_id, true)];

                return 'suspended';
            }
            if ($account->responsible_lost_at !== null) {
                return null;
            }
            $account->forceFill(['responsible_lost_at' => $lost])->save();
            $until = $lost->addDays(self::days($account))->utc()->format('Y-m-d\TH:i:s\Z');
            self::log($account, 'service.responsible_lost', ['until' => $until]);
            $events[] = new ServiceAccountResponsibleLost($account->id, $account->organization_id, false, $until);

            return 'started';
        });
        foreach ($events as $event) {
            DB::afterCommit(fn () => event($event));   // rollt eine äussere Transaktion zurück, gibt es auch keine Meldung
        }

        return $step;
    }

    /**
     * Vorübergehende Sperre festhalten (MX15 b, c): Beginn, Ruhen und Ende. Eintrag und Ereignis nennen nie einen Grund.
     */
    private static function trackLock(ServiceAccount $account, string $standing): ?ServiceAccountResponsibleLocked
    {
        if (! self::tracksLocks($account)) {
            return null;
        }
        $since = $standing === self::TEMPORARY ? self::lock($account->responsible_user_id, $account->organization_id) : null;
        if ($account->isResting() && self::person($account->responsible_user_id) === null) {
            return null;   // Konto gelöscht: Der Dienst ruht weiter, bis jemand die Verantwortung übernimmt oder die Frist endet
        }
        if (! $since instanceof CarbonImmutable) {
            if ($account->responsible_locked_since !== null || $account->isResting()) {
                $rested = $account->isResting();
                $account->forceFill(['responsible_locked_since' => null, 'responsible_lock_ended_at' => self::now(), 'rests_since' => null])->save();
                if ($standing !== self::LOCKED) {   // sonst löst eine verfügte Sperre die vorübergehende ab, es folgt responsible_suspended
                    self::log($account, 'service.responsible_unlocked', $rested ? ['rested' => 'yes'] : []);
                }
            }

            return null;
        }
        $known = $account->responsible_locked_since;
        $new = $known === null || ! $known->equalTo($since);
        if ($new) {
            // eine andere Sperre als die festgehaltene: Jene endete unbemerkt, spätestens jetzt
            $account->forceFill(['responsible_locked_since' => $since, ...($known !== null ? ['responsible_lock_ended_at' => $since] : [])]);
        }
        $rests = self::mustRest($account, $since);
        $begins = $rests && ! $account->isResting();
        if ($rests !== $account->isResting()) {
            $account->forceFill(['rests_since' => $rests ? self::now() : null]);
        }
        if (! $account->isDirty()) {
            return null;
        }
        $account->save();
        if ($new) {
            self::log($account, 'service.responsible_locked', []);
        }
        if ($begins) {
            self::log($account, 'service.rests', []);
        } elseif (! $rests && ! $new) {
            self::log($account, 'service.resumed', []);   // Stellvertretung wirksam
        }

        return $new || $begins ? new ServiceAccountResponsibleLocked($account->id, $account->organization_id, $rests) : null;
    }

    private static function mustRest(ServiceAccount $account, CarbonImmutable $since): bool
    {
        $due = self::isSensitive($account) || self::now()->greaterThanOrEqualTo($since->addHours(self::TEMPORARY_HOURS))
            || ($account->responsible_lock_ended_at !== null && $since->lessThan($account->responsible_lock_ended_at->addDays(self::RECURRENCE_DAYS)));

        return $due && ($account->deputy_user_id === null || self::standing($account->deputy_user_id, $account->organization_id) !== self::PRESENT);
    }

    /**
     * Ruht bei jeder vorübergehenden Sperre sofort (MX15 c): Plattformkontext, privilegierte oder besonders schützenswerte Scopes. Fehlt
     * eine der beiden Listen, gilt jeder Scope als heikel.
     */
    private static function isSensitive(ServiceAccount $account): bool
    {
        $sensitive = config('eduksx.service_accounts.sensitive_scopes');

        return $account->organization_id === null || self::days($account) === self::PRIVILEGED_DAYS || ! is_array($sensitive)
            || array_intersect(ServiceAccounts::expand($account->scopes), array_map(strval(...), $sensitive)) !== [];
    }

    private static function tracksLocks(ServiceAccount $account): bool
    {
        return array_key_exists('responsible_locked_since', $account->getAttributes());
    }

    private static function hasLockMark(ServiceAccount $account): bool
    {
        return self::tracksLocks($account) && ($account->responsible_locked_since !== null || $account->isResting());
    }

    private static function overdue(ServiceAccount $account): bool
    {
        return $account->responsible_lost_at !== null && self::now()->greaterThanOrEqualTo($account->responsible_lost_at->addDays(self::days($account)));
    }

    private static function days(ServiceAccount $account): int
    {
        $privileged = config('eduksx.service_accounts.privileged_scopes');

        return ! is_array($privileged) || array_intersect(ServiceAccounts::expand($account->scopes), array_map(strval(...), $privileged)) !== []
            ? self::PRIVILEGED_DAYS : self::DAYS;
    }

    /**
     * Sperre der Person: null ohne Sperre, der Beginn bei einer automatischen, vorübergehenden, sonst {@see LOCKED}. Der Sperrstand
     * nennt die Art nicht und gilt darum immer als verfügt (MX15 d).
     */
    private static function lock(?string $person, ?string $organizationId): CarbonImmutable|string|null
    {
        $user = self::person($person);
        if ($user === null) {
            return null;
        }
        if (self::blocked((string) $person, $organizationId)) {
            return self::LOCKED;
        }
        $accounts = self::accounts();
        if (! $accounts->isLocked($user)) {
            return null;
        }
        $since = $accounts instanceof ReportsTemporaryLock ? $accounts->temporarilyLockedSince($user) : null;
        if ($since === null || $since->getTimestamp() > self::now()->getTimestamp() + 60) {
            return self::LOCKED;   // unbekannt oder unmöglich
        }

        return CarbonImmutable::instance($since)->setTimezone(self::zone())->startOfSecond();
    }

    /** Sperre im Sperrstand der Organisation oder der Plattform, aus beiden Quellen. */
    private static function blocked(string $person, ?string $organizationId): bool
    {
        if (! AccessState::enabled()) {
            return false;
        }

        return AccessState::isBlocked(AccessState::PLATFORM, AccessState::ACCOUNT, $person)
            || ($organizationId !== null && AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $person));
    }

    /**
     * Neben Ident braucht ein nicht verknüpftes Konto eine wirksame lokale Zuweisung oder Zugang nach {@see ReportsModuleAccess}; sonst genügt das Konto. Null, solange
     * lokale Zuweisungen nach dem Zurückspielen gesperrt sind.
     */
    private static function hasAccess(string $person, ?string $organizationId): ?bool
    {
        if (! AccessState::enabled() || ! AccessState::beside()) {
            return true;
        }
        if (RestRegister::paused()) {
            return null;   // auch die Verknüpfungen können aus der Sicherung stammen
        }
        if (LocalStanding::isLinked($person)) {
            return true;
        }
        if (KnownTables::has(PlatformAssignments::TABLE) && PlatformAssignments::effective($person) !== []) {
            return true;
        }
        $organizations = $organizationId !== null ? [$organizationId]
            : (KnownTables::has('access_assignments') ? DB::table('access_assignments')->where('subject', $person)->where('state', Assignments::ACTIVE)->distinct()->pluck('organization_id')->all() : []);
        foreach ($organizations as $organization) {
            if (Assignments::effective((string) $organization, $person) !== []) {
                return true;
            }
        }

        $accounts = self::accounts();
        $user = $accounts instanceof ReportsModuleAccess ? $accounts->find($person) : null;

        return $user !== null && $accounts->hasModuleAccess($user, $organizationId);
    }

    /** Konto der Person; eine Ersatzreferenz nach {@see forget()} geht nie an das Kontomodell. */
    private static function person(?string $person): ?Authenticatable
    {
        return $person === null || $person === '' || AccountReferences::isForgotten($person) ? null : self::accounts()->find($person);
    }

    private static function accounts(): AccountResolver
    {
        return Federation::accounts() ?? throw new LogicException('eduksx.service_accounts.check_responsible braucht die Konten des Moduls (Federation::accountsUsing()).');
    }

    /** @param  array<string, string>  $details */
    private static function log(ServiceAccount $account, string $action, array $details): void
    {
        ServiceAccounts::auditModel()::query()->create(['service_account_id' => $account->id, 'actor_label' => 'System', 'action' => $action, 'details' => $details, 'result' => 'ok']);
    }

    /** Zeitstempel stehen ohne Zone in der Datenbank und gelten in der Zeitzone des Moduls (#462). */
    private static function zone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::zone())->startOfSecond();
    }
}
