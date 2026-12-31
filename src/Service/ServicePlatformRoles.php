<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformCutover;
use EduKSX\Core\Database\KnownTables;
use Illuminate\Support\Facades\DB;

/**
 * Servicekonten mit einer lokalen Plattformrolle beim Anschluss an Ident (Architektur KONZEPT-ROLLEN §8p PE6; #563): zuerst
 * ankündigen mit {@see ServicePlatformRoleEnding}, nach dem Stichtag die bisherigen Tokens widerrufen, frühestens
 * {@see NOTICE_DAYS} Tage nach der Ankündigung. Das Servicekonto selbst bleibt bestehen.
 *
 * @internal
 */
final class ServicePlatformRoles
{
    /** So viele Tage vorher erfährt die verantwortliche Person, dass die Tokens eines Servicekontos enden (PE6). */
    public const NOTICE_DAYS = 14;

    /** Aktionen im Protokoll der Servicekonten. */
    public const ANNOUNCED = 'service.platform_ending';

    public const TOKENS_REVOKED = 'service.platform_tokens_revoked';

    /**
     * Servicekonten mit einer lokalen Plattformrolle: zuerst ankündigen, nach dem Stichtag die bisherigen Tokens widerrufen (PE6).
     * Die Rolle selbst ruht mit dem Stichtag; Tokens, die danach ausgestellt wurden, bleiben.
     *
     * @return array{announced: int, revoked: int}
     */
    public static function run(): array
    {
        $result = ['announced' => 0, 'revoked' => 0];
        $end = AccessState::connected() ? PlatformCutover::endsAt() : null;
        if ($end === null || ! self::ready()) {
            return $result;
        }
        $begin = $end->subDays(LocalStanding::TRANSITION_DAYS);
        foreach (self::rows() as $id => $dormantAt) {
            $account = ServiceAccounts::accountModel()::query()->find($id);
            if ($account === null) {
                continue;
            }
            $announced = self::announcedAt((string) $id, $begin);
            $now = CarbonImmutable::now('UTC')->startOfSecond();
            if ($announced === null) {
                $until = max($dormantAt ?? $end, $now->addDays(self::NOTICE_DAYS));
                $done = rescue(fn (): bool => DB::transaction(function () use ($id, $account, $until): bool {
                    self::log((string) $id, self::ANNOUNCED, ['until' => $until->format('Y-m-d\TH:i:s\Z')]);
                    event(new ServicePlatformRoleEnding((string) $id, $account->organization_id, $until->format('Y-m-d\TH:i:s\Z')));

                    return true;
                }), false);   // scheitert die Meldung, gilt sie nicht als erfolgt; der nächste Lauf wiederholt sie
                $result['announced'] += $done ? 1 : 0;
            } elseif ($dormantAt !== null && PlatformCutover::reached() && $announced->addDays(self::NOTICE_DAYS)->lessThanOrEqualTo($now)) {
                $revoked = $account->tokens()->whereNull('revoked_at')->where('created_at', '<=', $dormantAt->setTimezone((string) config('app.timezone', 'UTC')))->update(['revoked_at' => now()]);
                if ($revoked > 0) {
                    self::log((string) $id, self::TOKENS_REVOKED, ['tokens_revoked' => $revoked]);
                    $result['revoked'] += $revoked;
                }
            }
        }

        return $result;
    }

    /**
     * Servicekonten mit einer lokalen Plattformrolle, deren verantwortliche Person es noch nicht seit {@see NOTICE_DAYS} Tagen
     * weiss. Solange es solche gibt, wird der Wechsel nicht freigegeben.
     */
    public static function unannounced(): int
    {
        $begin = PlatformCutover::endsAt()?->subDays(LocalStanding::TRANSITION_DAYS);
        if (! self::ready()) {
            return 0;
        }
        $count = 0;
        foreach (self::rows() as $id => $dormantAt) {
            if (ServiceAccounts::accountModel()::query()->find($id) === null) {
                continue;   // gelöscht: Seine Tokens gelten nicht mehr, und es gibt niemanden zu benachrichtigen
            }
            $announced = $begin === null ? null : self::announcedAt((string) $id, $begin);
            $count += $dormantAt === null && ($announced === null || $announced->addDays(self::NOTICE_DAYS)->isFuture()) ? 1 : 0;
        }

        return $count;
    }

    private static function ready(): bool
    {
        $account = ServiceAccounts::accountModel();
        $audit = ServiceAccounts::auditModel();

        return KnownTables::has(PlatformAssignments::TABLE) && KnownTables::has((new $account)->getTable()) && KnownTables::has((new $audit)->getTable());
    }

    /**
     * Servicekonten mit einer Plattformrolle, die noch wirkt (null) oder wegen des Anschlusses ruht (seit wann).
     *
     * @return array<string, CarbonImmutable|null>
     */
    private static function rows(): array
    {
        $out = [];
        foreach (DB::table(PlatformAssignments::TABLE)->where('actor', Assignment::SERVICE)->whereIn('state', [PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED])
            ->where(fn ($query) => $query->whereNull(PlatformAssignments::TABLE.'.dormant_at')->orWhereIn('dormant_reason', [DormantAssignments::PLATFORM, DormantAssignments::REGISTER]))
            ->where(fn ($query) => $query->whereNotNull(PlatformAssignments::TABLE.'.dormant_at')->orWhere('valid_until', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')))
            ->orderBy('dormant_at')->orderBy('id')->get(['subject', 'dormant_at']) as $row) {
            $at = $row->dormant_at === null ? null : CarbonImmutable::parse((string) $row->dormant_at, 'UTC');
            $id = (string) $row->subject;
            $out[$id] = array_key_exists($id, $out) && ($out[$id] === null || $at === null) ? null : $at;
        }

        return $out;
    }

    /** Erste Ankündigung seit dem Beginn. */
    private static function announcedAt(string $id, CarbonImmutable $begin): ?CarbonImmutable
    {
        $zone = (string) config('app.timezone', 'UTC');
        $at = ServiceAccounts::auditModel()::query()->where('service_account_id', $id)->where('action', self::ANNOUNCED)
            ->where('created_at', '>=', $begin->setTimezone($zone))->min('created_at');

        return is_string($at) ? CarbonImmutable::parse($at, $zone)->setTimezone('UTC') : null;
    }

    /** @param  array<string, int|string>  $details */
    private static function log(string $id, string $action, array $details): void
    {
        ServiceAccounts::auditModel()::query()->create(['service_account_id' => $id, 'actor_label' => 'System', 'action' => $action, 'details' => $details, 'result' => 'ok']);
    }
}
