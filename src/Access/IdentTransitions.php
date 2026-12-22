<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Seit wann führt Ident eine Organisation, und seit wann ist das Modul an Ident angeschlossen (Architektur
 * KONZEPT-ROLLEN §8h MX7, MX9; #442)?
 *
 *     IdentTransitions::lead($organizationId, $identOrganizationId);   // von Hand zugeordnet
 *     IdentTransitions::release($organizationId);                      // Zuordnung aufgehoben
 *
 * Eine selbst gegründete Organisation bleibt lokal, bis jemand sie von Hand zuordnet (SG8): nie über den Namen, und der
 * Core meldet nichts an Ident. Nennt ein Token von Ident eine Organisation, führt Ident sie; eigene Zuordnung braucht es
 * nur, wenn das Modul andere IDs verwendet. Der Beginn bleibt gespeichert, damit eine Frist nie neu startet.
 *
 * @experimental
 */
final class IdentTransitions
{
    public const TABLE = 'access_ident_transitions';

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Ident führt diese Organisation ab jetzt. Lokale Zuweisungen mit besonderem Schutz ruhen sofort, die übrigen nach
     * {@see LocalStanding::TRANSITION_DAYS} Tagen. Wer zuordnen darf, prüft das Modul.
     *
     * @param  string|null  $identOrganizationId  ID der Organisation in Ident, wenn sie im Modul anders lautet
     * @return int Anzahl sofort ruhender Zuweisungen
     */
    public static function lead(string $organizationId, ?string $identOrganizationId = null): int
    {
        if (! Str::isUuid($organizationId) || strtolower($organizationId) === AccessState::PLATFORM || ($identOrganizationId !== null && ! Str::isUuid($identOrganizationId))) {
            throw new InvalidArgumentException('Von Ident geführte Organisation: ID ungültig.');
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $identOrganizationId): int {
            self::start($organizationId);
            DB::table(self::TABLE)->where('organization_id', $organizationId)->update(['ended_at' => null, 'updated_at' => self::now(),
                ...($identOrganizationId !== null ? ['ident_organization_id' => strtolower($identOrganizationId)] : [])]);

            return DormantAssignments::restOrganization($organizationId);
        });
    }

    /** Ident führt die Organisation nicht mehr. Ruhende Zuweisungen ruhen weiter (MX6). */
    public static function release(string $organizationId): void
    {
        DB::transaction(function () use ($organizationId): void {
            DormantAssignments::restOrganization(strtolower($organizationId));   // was schon hätte ruhen müssen, zuerst festhalten
            DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('organization_id', '<>', AccessState::PLATFORM)
                ->whereNull('ended_at')->update(['ended_at' => self::now(), 'updated_at' => self::now()]);
        });
    }

    /**
     * Ein Token von Ident nennt diese Organisation: Ident führt sie.
     *
     * @internal
     */
    public static function seen(string $organizationId): void
    {
        if (AccessState::connected() && self::installed() && self::ledSince($organizationId) === null) {
            self::lead($organizationId);
        }
    }

    /**
     * Beginn des Anschlusses an Ident festhalten (MX7), beim ersten Lauf der Befehle.
     *
     * @internal
     */
    public static function connect(): void
    {
        if (AccessState::connected() && self::installed()) {
            self::start(AccessState::PLATFORM);
        }
    }

    /** Beginn, solange Ident die Organisation führt; null, wenn sie lokal ist. */
    public static function ledSince(string $organizationId): ?CarbonImmutable
    {
        $row = self::row($organizationId);

        return $row === null || $row->ended_at !== null ? null : self::time($row);
    }

    /** Gespeicherter Beginn, auch nach dem Aufheben; null ohne Eintrag. */
    public static function startedAt(string $organizationId): ?CarbonImmutable
    {
        $row = self::row($organizationId);

        return $row === null ? null : self::time($row);
    }

    /** ID der Organisation in Ident. */
    public static function identOrganization(string $organizationId): string
    {
        $id = self::row($organizationId)?->ident_organization_id;

        return is_string($id) ? $id : strtolower($organizationId);
    }

    /**
     * Organisationen, die Ident führt.
     *
     * @return list<string>
     */
    public static function led(): array
    {
        return self::installed() ? array_values(array_map(strval(...), DB::table(self::TABLE)->where('organization_id', '<>', AccessState::PLATFORM)
            ->whereNull('ended_at')->orderBy('organization_id')->pluck('organization_id')->all())) : [];
    }

    private static function start(string $organizationId): void
    {
        $now = self::now();
        DB::table(self::TABLE)->insertOrIgnore(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    private static function row(string $organizationId): ?stdClass
    {
        $row = self::installed() ? DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->first() : null;

        return $row instanceof stdClass ? $row : null;
    }

    private static function time(stdClass $row): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $row->started_at, 'UTC');
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }
}
