<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityHolds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Wartet die Löschung eines Datensatzes, weil seine Bearbeitung eingeschränkt ist oder war? (EduKSX-Architektur DB-Standard B13 EB6 a–g,
 * DB-E38; docs/KONZEPT-ROLLEN.md F141 f; #523)
 *
 *     // im Löschlauf, je Datensatz, unmittelbar vor dem Löschen und in derselben Transaktion
 *     if (RestrictedDeletions::check($organizationId, 'pupils', $schueler->id, $fristAbgelaufenAm)->waits) {
 *         continue;   // der nächste Lauf fragt wieder
 *     }
 *
 * - **Während der Einschränkung (a, b):** Die Löschfrist läuft weiter, gelöscht wird nicht, auch nicht bei einem vorgemerkten Konto. Das
 *   betrifft nur Einschränkungen aus {@see ProcessingRestrictions}: Sie tragen immer eine Geschäftsnummer und stammen von einer Person mit
 *   dem Recht. Ein eigenes Merkmal des Moduls (ruhendes Konto) schiebt nichts auf.
 * - **Nach dem Aufheben (c):** War die Frist am Tag des Aufhebens abgelaufen, folgt einmalig eine Nachfrist von {@see GRACE_DAYS} Tagen, danach löscht
 *   der nächste Lauf. Eine erneute Einschränkung braucht dann eine neue Geschäftsnummer; der Rest der Nachfrist ruht so lange und läuft
 *   danach ab. War die Frist nicht abgelaufen, läuft sie unverändert zu Ende.
 * - **Verlangt die Person die Löschung (f):** zuerst aufheben, dann {@see ProcessingRestrictions::waiveGrace()}.
 *
 * Ein Halt ({@see SecurityHolds}) geht vor und wird hier nicht geprüft. Der Aufruf schreibt: Er hält den Ablauf der Frist und den Beginn der
 * Nachfrist im Sicherheitsprotokoll fest.
 *
 * Tabelle: php artisan vendor:publish --tag=eduksx-processing-restriction-migrations
 *
 * @experimental
 */
final class RestrictedDeletions
{
    public const TABLE = 'processing_restriction_graces';

    /** Einmalige Nachfrist in Tagen (EB6 c); nicht verlängerbar. */
    public const GRACE_DAYS = 30;

    /** Nach Ablauf der Löschfrist liegt die nächste Überprüfung höchstens so viele Tage voraus (EB6 e). */
    public const REVIEW_DAYS = 90;

    /** Tage, die eine abgelaufene Nachfrist noch bekannt bleibt, wenn das Modul den Datensatz nicht gelöscht hat. */
    private const KEEP_DAYS = 365;

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumn(ProcessingRestrictions::TABLE, 'deletion_due_on');
    }

    /**
     * Wartet die Löschung dieses Datensatzes?
     *
     * @param  string  $recordId  technische ID wie bei {@see ProcessingRestrictions::restrict()}
     * @param  string  $dueOn  Tag, an dem die Löschfrist abgelaufen ist (JJJJ-MM-TT), nie in der Zukunft
     *
     * @throws InvalidArgumentException bei ungültigen Angaben
     * @throws LogicException wenn die Tabelle fehlt: ohne Antwort wird nicht gelöscht
     */
    public static function check(string $organizationId, string $resource, string $recordId, string $dueOn): DeletionWait
    {
        if (! self::installed()) {
            throw new LogicException('Löschung bei eingeschränkter Bearbeitung: Die Tabelle fehlt (php artisan vendor:publish --tag=eduksx-processing-restriction-migrations, dann migrate).');
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();
        // ein Tag Spielraum: Das Modul rechnet in seiner Zeitzone
        if (! Str::isUuid($organizationId) || ! self::isDate($dueOn) || $dueOn > $today->addDay()->toDateString() || ! ProcessingRestrictions::validRecord($resource, $recordId)) {
            throw new InvalidArgumentException('Löschung bei eingeschränkter Bearbeitung: Organisation, Ressource, technische ID und der Tag des Fristablaufs (JJJJ-MM-TT, nicht in der Zukunft) sind Pflicht.');
        }
        $organizationId = strtolower($organizationId);
        $started = null;
        $wait = DB::transaction(function () use ($organizationId, $resource, $recordId, $dueOn, $today, &$started): DeletionWait {
            self::lockRecord($organizationId, $resource, $recordId);
            $same = fn (string $table) => DB::table($table)->where('organization_id', $organizationId)->where('resource', $resource)
                ->whereIn('record_id', array_values(array_unique([$recordId, strtolower($recordId), strtoupper($recordId)])))->lockForUpdate()->first();
            $restriction = $same(ProcessingRestrictions::TABLE);
            if ($restriction !== null) {
                if ($restriction->deletion_due_on === null) {
                    self::deadlinePassed((string) $restriction->id, $organizationId, $resource, (string) $restriction->record_id, (string) $restriction->review_on, $dueOn, $today);
                }

                return new DeletionWait(true, DeletionWait::RESTRICTED);
            }
            $grace = $same(self::TABLE);
            if ($grace === null) {
                return new DeletionWait(false);
            }
            $ends = is_string($grace->ends_on) ? substr($grace->ends_on, 0, 10) : null;
            if ($ends === null) {
                $lifted = substr((string) $grace->lifted_on, 0, 10);
                if ($dueOn > $lifted) {
                    return new DeletionWait(false);   // Frist lief beim Aufheben noch und endete unverändert (EB6 c)
                }
                $ends = CarbonImmutable::parse($lifted, 'UTC')->addDays((int) $grace->remaining_days)->toDateString();
                DB::table(self::TABLE)->where('id', $grace->id)->update(['deletion_due_on' => $dueOn, 'ends_on' => $ends, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
                if ($today->toDateString() <= $ends) {
                    $started = $ends;
                }
            }

            return $today->toDateString() <= $ends ? new DeletionWait(true, DeletionWait::GRACE, self::dayAfter($ends)) : new DeletionWait(false);
        });
        if ($started !== null) {
            self::started($organizationId, $resource, $recordId, $started);
        }

        return $wait;
    }

    /**
     * Wie {@see check()}, aber nur lesen: für die Vorschau eines Löschlaufs (#595). Nie die Grundlage für ein Löschen.
     *
     * @param  string|null  $asOf  Stichtag (JJJJ-MM-TT, UTC); null: heute
     */
    public static function preview(string $organizationId, string $resource, string $recordId, string $dueOn, ?string $asOf = null): DeletionWait
    {
        if (! self::installed()) {
            throw new LogicException('Löschung bei eingeschränkter Bearbeitung: Die Tabelle fehlt (php artisan vendor:publish --tag=eduksx-processing-restriction-migrations, dann migrate).');
        }
        if (! Str::isUuid($organizationId) || ! self::isDate($dueOn) || ! ProcessingRestrictions::validRecord($resource, $recordId)) {
            throw new InvalidArgumentException('Löschung bei eingeschränkter Bearbeitung: Organisation, Ressource, technische ID und der Tag des Fristablaufs sind Pflicht.');
        }
        $today = $asOf ?? CarbonImmutable::now('UTC')->toDateString();
        $same = fn (string $table) => DB::table($table)->where('organization_id', strtolower($organizationId))->where('resource', $resource)
            ->whereIn('record_id', array_values(array_unique([$recordId, strtolower($recordId), strtoupper($recordId)])))->first();
        if ($same(ProcessingRestrictions::TABLE) !== null) {
            return new DeletionWait(true, DeletionWait::RESTRICTED);
        }
        $grace = $same(self::TABLE);
        if ($grace === null) {
            return new DeletionWait(false);
        }
        $ends = is_string($grace->ends_on) ? substr($grace->ends_on, 0, 10) : null;
        if ($ends === null) {
            $lifted = substr((string) $grace->lifted_on, 0, 10);
            if ($dueOn > $lifted) {
                return new DeletionWait(false);
            }
            $ends = CarbonImmutable::parse($lifted, 'UTC')->addDays((int) $grace->remaining_days)->toDateString();
        }

        return $today <= $ends ? new DeletionWait(true, DeletionWait::GRACE, self::dayAfter($ends)) : new DeletionWait(false);
    }

    /**
     * Prüfung vor einer neuen Einschränkung: Nach Fristablauf braucht sie eine neue Geschäftsnummer (EB6 c) und eine nahe Überprüfung (e).
     *
     * @internal für {@see ProcessingRestrictions}
     *
     * @return list<string>
     */
    public static function problems(string $organizationId, string $resource, string $recordId, string $caseRef, ?string $reviewOn): array
    {
        $grace = self::expired($organizationId, $resource, $recordId);
        if ($grace === null) {
            return [];
        }
        $problems = [];
        if (in_array(strtolower($caseRef), array_map(strtolower(...), self::cases($grace)), true)) {
            $problems[] = 'Die Löschfrist dieses Datensatzes ist abgelaufen: Eine erneute Einschränkung braucht eine neue Geschäftsnummer.';
        }
        if ($reviewOn !== null && $reviewOn > self::latestReview()) {
            $problems[] = 'Die Löschfrist dieses Datensatzes ist abgelaufen: Die Überprüfung liegt höchstens '.self::REVIEW_DAYS.' Tage voraus.';
        }

        return $problems;
    }

    /**
     * Erneute Einschränkung nach Fristablauf: Der Rest der Nachfrist ruht.
     *
     * @internal für {@see ProcessingRestrictions}
     */
    public static function paused(string $restrictionId, string $organizationId, string $resource, string $recordId): void
    {
        $grace = self::expired($organizationId, $resource, $recordId);
        if ($grace === null) {
            return;
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $remaining = (int) $grace->remaining_days;
        if (is_string($grace->ends_on)) {
            $remaining = max(-1, min(self::GRACE_DAYS, (int) $today->diffInDays(CarbonImmutable::parse(substr($grace->ends_on, 0, 10), 'UTC'), false)));
        }
        DB::table(self::TABLE)->where('id', $grace->id)->update(['remaining_days' => $remaining, 'ends_on' => null, 'updated_at' => $now]);
        DB::table(ProcessingRestrictions::TABLE)->where('id', $restrictionId)->update(['deletion_due_on' => substr((string) $grace->deletion_due_on, 0, 10), 'updated_at' => $now]);
    }

    /**
     * Aufgehoben: Nachfrist beginnen, wenn die Löschfrist abgelaufen ist, sonst nur den Tag merken.
     *
     * @internal für {@see ProcessingRestrictions}, innerhalb ihrer Transaktion
     *
     * @return string|null letzter Tag der Nachfrist, wenn sie jetzt läuft
     */
    public static function lifted(string $organizationId, string $resource, string $recordId, string $caseRef, ?string $dueOn): ?string
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $grace = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('resource', $resource)->where('record_id', $recordId)->first();
        $remaining = $grace !== null && $grace->deletion_due_on !== null ? (int) $grace->remaining_days : self::GRACE_DAYS;
        $cases = array_values(array_unique([...($grace !== null ? self::cases($grace) : []), $caseRef]));
        $ends = $dueOn === null ? null : $today->addDays($remaining)->toDateString();
        $values = ['case_refs' => json_encode($cases), 'lifted_on' => $today->toDateString(), 'deletion_due_on' => $dueOn, 'remaining_days' => $remaining, 'ends_on' => $ends, 'updated_at' => $now];
        if ($grace !== null) {
            DB::table(self::TABLE)->where('id', $grace->id)->update($values);
        } else {
            DB::table(self::TABLE)->insert(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'resource' => $resource, 'record_id' => $recordId, 'created_at' => $now, ...$values]);
        }

        return $ends !== null && $ends >= $today->toDateString() ? $ends : null;
    }

    /**
     * Beginn der Nachfrist festhalten und melden, nach der Transaktion.
     *
     * @internal für {@see ProcessingRestrictions}
     */
    public static function started(string $organizationId, string $resource, string $recordId, string $endsOn): void
    {
        ProcessingRestrictions::step('access.processing.grace_started', null, 'ok', $organizationId, ['resource' => $resource, 'record_id' => $recordId, 'delete_on' => self::dayAfter($endsOn)], null, Actor::system());
        try {
            event(new DeletionGraceStarted($organizationId, $resource, $recordId, self::dayAfter($endsOn)));
        } catch (Throwable $e) {
            Log::warning('Eingeschränkte Bearbeitung: Beginn der Nachfrist nicht zugestellt', ['error' => $e::class]);
        }
    }

    /**
     * Auf Verlangen der Person entfällt die Nachfrist (EB6 f).
     *
     * @internal für {@see ProcessingRestrictions::waiveGrace()}
     *
     * @return bool ob es eine aufgehobene Einschränkung gab
     */
    public static function waived(string $organizationId, string $resource, string $recordId): bool
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return DB::table(self::TABLE)->where('organization_id', $organizationId)->where('resource', $resource)->where('record_id', $recordId)
            ->update(['deletion_due_on' => $today->toDateString(), 'remaining_days' => -1, 'ends_on' => $today->subDay()->toDateString(), 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]) > 0;
    }

    /** @internal für {@see ProcessingRestrictions::forgetRecord()} */
    public static function forget(string $organizationId, string $resource, string $recordId): void
    {
        if (Str::isUuid($organizationId) && self::installed()) {
            DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('resource', $resource)->where('record_id', $recordId)->delete();
        }
    }

    /**
     * Täglicher Lauf: nicht mehr nötige Zeilen entfernen, nie zu einer bestehenden Einschränkung.
     *
     * @internal für {@see ProcessingRestrictions::expire()}
     */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $graces = self::TABLE;

        return DB::table($graces)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('deletion_due_on')->where('lifted_on', '<', $today->subDays(self::GRACE_DAYS + 1)->toDateString()))
                ->orWhere(fn ($q) => $q->whereNotNull('ends_on')->where('ends_on', '<', $today->subDays(self::KEEP_DAYS)->toDateString())))
            ->whereNotExists(fn ($q) => $q->from(ProcessingRestrictions::TABLE)->whereColumn(ProcessingRestrictions::TABLE.'.organization_id', $graces.'.organization_id')
                ->whereColumn(ProcessingRestrictions::TABLE.'.resource', $graces.'.resource')->whereColumn(ProcessingRestrictions::TABLE.'.record_id', $graces.'.record_id'))
            ->delete();
    }

    /**
     * Sperre je Datensatz bis zum Ende der Transaktion: Zwischen der Nachfrage und dem Löschen entsteht keine Einschränkung. SQLite
     * schreibt ohnehin nacheinander.
     *
     * @internal für {@see ProcessingRestrictions::restrict()}
     */
    public static function lockRecord(string $organizationId, string $resource, string $recordId): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['eduksx-restriction|'.strtolower($organizationId.'|'.$resource.'|'.$recordId)]);
        }
    }

    /** Spätester Tag der nächsten Überprüfung nach Fristablauf. */
    public static function latestReview(): string
    {
        return CarbonImmutable::now('UTC')->startOfDay()->addDays(self::REVIEW_DAYS)->toDateString();
    }

    /** Die Löschfrist ist während der Einschränkung abgelaufen: einmal festhalten, Überprüfung in die Nähe holen (EB6 e). */
    private static function deadlinePassed(string $id, string $organizationId, string $resource, string $recordId, string $reviewOn, string $dueOn, CarbonImmutable $today): void
    {
        $review = min(substr($reviewOn, 0, 10), $today->addDays(self::REVIEW_DAYS)->toDateString());
        DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->update(['deletion_due_on' => $dueOn, 'review_on' => $review, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
        ProcessingRestrictions::step('access.processing.deletion_waiting', ['type' => ProcessingRestrictions::TARGET, 'id' => $id], 'ok', $organizationId,
            ['resource' => $resource, 'record_id' => $recordId, 'deletion_due_on' => $dueOn, 'review_on' => $review], null, Actor::system());
    }

    /** Zeile eines Datensatzes, dessen Löschfrist nachweislich abgelaufen ist. */
    private static function expired(string $organizationId, string $resource, string $recordId): ?\stdClass
    {
        return ! self::installed() ? null : DB::table(self::TABLE)->where('organization_id', $organizationId)->where('resource', $resource)->where('record_id', $recordId)->whereNotNull('deletion_due_on')->first();
    }

    /** @return list<string> */
    private static function cases(\stdClass $grace): array
    {
        $cases = json_decode((string) ($grace->case_refs ?? ''), true);

        return is_array($cases) ? array_values(array_filter($cases, is_string(...))) : [];
    }

    private static function dayAfter(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString();
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
