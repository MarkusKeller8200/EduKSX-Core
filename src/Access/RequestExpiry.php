<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * Verfall offener Anträge auf eine Zuweisung oder Plattformrolle (#678, KONZEPT-ADMINSEITEN E2-3). Ein verfallener Antrag steht als
 * abgelehnt durch {@see BY} in der Tabelle; so bleibt er ohne Migration von jeder anderen Ablehnung unterscheidbar.
 *
 * @internal
 */
final class RequestExpiry
{
    public const BY = 'system:request_expired';

    private const SYSTEM = 'system';

    /** Ist dieser Antrag verfallen, auch wenn der tägliche Lauf noch aussteht? */
    public static function lapsed(stdClass $row, DateTimeImmutable $now): bool
    {
        return $row->state === Assignments::REQUESTED && substr((string) $row->created_at, 0, 19) <= self::before($now);
    }

    /**
     * @param  string  $type  Art des Ziels im Sicherheitsprotokoll
     * @param  string  $prefix  Anfang der Aktion, ohne Punkt am Schluss
     * @return array{expired: int, pruned: int}
     */
    public static function run(string $table, string $type, string $prefix, ?DateTimeImmutable $now = null): array
    {
        if (! SecurityLog::installed() || ! Schema::hasTable($table)) {
            return ['expired' => 0, 'pruned' => 0];   // ohne Protokoll verfällt und verschwindet nichts
        }
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone('UTC');
        $before = self::before($now);

        return DB::transaction(function () use ($table, $type, $prefix, $now, $before): array {
            $expired = 0;
            $stamp = $now->format('Y-m-d H:i:s');
            foreach (DB::table($table)->where('state', Assignments::REQUESTED)->where('created_at', '<=', $before)->orderBy('id')->lockForUpdate()->get() as $row) {
                DB::table($table)->where('id', $row->id)->update(['state' => Assignments::REJECTED, 'decided_by_id' => self::BY, 'decided_at' => $stamp,
                    'updated_at' => $stamp, 'updated_by_id' => self::SYSTEM, ...(property_exists($row, 'lock_version') ? ['lock_version' => (int) $row->lock_version + 1] : [])]);
                SecurityLog::step($prefix.'.request_expired', ['type' => $type, 'id' => (string) $row->id], 'ok',
                    isset($row->organization_id) ? (string) $row->organization_id : null, ['assignment_id' => (string) $row->id], null, Actor::system());
                $expired++;
            }
            $pruned = DB::table($table)->where('state', Assignments::REJECTED)->where('decided_by_id', self::BY)->where('decided_at', '<=', $before)->delete();
            if ($pruned > 0) {
                SecurityLog::record($prefix.'.pruned', null, ['count' => $pruned], null, Actor::system());
            }

            return ['expired' => $expired, 'pruned' => $pruned];
        });
    }

    private static function before(DateTimeImmutable $now): string
    {
        return CarbonImmutable::instance($now)->setTimezone('UTC')->subDays(Assignments::REQUEST_DAYS)->format('Y-m-d H:i:s');
    }
}
