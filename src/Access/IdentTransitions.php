<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Seit wann führt Ident eine Organisation, und seit wann ist das Modul an Ident angeschlossen (Architektur
 * KONZEPT-ROLLEN §8h MX7, MX9; #442)?
 *
 *     $open = IdentTransitions::withoutIdent($organizationId);         // Konten mit Rollen, aber ohne Weg über Ident
 *     IdentTransitions::lead($organizationId, $identOrganizationId, count($open));   // von Hand zugeordnet und bestätigt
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
        return KnownTables::has(self::TABLE);
    }

    /**
     * Ident führt diese Organisation ab jetzt. Lokale Zuweisungen mit besonderem Schutz ruhen sofort, die übrigen nach
     * {@see LocalStanding::TRANSITION_DAYS} Tagen. Das Modul prüft, wer zuordnen darf, mit zweitem Faktor, zeigt der
     * Person vorher {@see withoutIdent()} und lässt sie es ausdrücklich bestätigen (MX19).
     *
     * @param  string|null  $identOrganizationId  ID der Organisation in Ident, wenn sie im Modul anders lautet
     * @param  int  $confirmed  bestätigte Anzahl der Konten aus {@see withoutIdent()}; stimmt sie nicht, geschieht nichts
     * @return int Anzahl sofort ruhender Zuweisungen
     *
     * @throws AssignmentRefused
     */
    public static function lead(string $organizationId, ?string $identOrganizationId = null, int $confirmed = 0): int
    {
        if (! Str::isUuid($organizationId) || strtolower($organizationId) === AccessState::PLATFORM || ($identOrganizationId !== null && ! Str::isUuid($identOrganizationId))) {
            throw new InvalidArgumentException('Von Ident geführte Organisation: ID ungültig.');
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $identOrganizationId, $confirmed): int {
            $open = count(self::withoutIdent($organizationId));
            if (self::ledSince($organizationId) === null && $open !== $confirmed) {
                throw new AssignmentRefused(["{$open} Konten mit einer Rolle in dieser Organisation sind nicht mit Ident verknüpft. Die Zuordnung braucht eine Bestätigung mit genau dieser Anzahl (MX19)."]);
            }

            return self::begin($organizationId, $identOrganizationId, $open, null);
        });
    }

    /**
     * Konten mit einer lokalen Rolle in dieser Organisation, die nicht mit Ident verknüpft sind (MX19). Sie verlieren die
     * Rolle mit der Zuordnung, sofort oder nach der Frist. Nur für die Person anzeigen, die zuordnen darf; weder speichern
     * noch exportieren. Namen ergänzt das Modul.
     *
     * @return array<string, list<string>> Konto-ID → Funktionsrollen
     */
    public static function withoutIdent(string $organizationId): array
    {
        if (! KnownTables::has('access_assignments')) {
            return [];
        }
        $rows = DB::table('access_assignments')->where('organization_id', strtolower($organizationId))->where('actor', Assignment::PERSON)
            ->whereIn('state', [Assignments::REQUESTED, Assignments::ACTIVE, Assignments::SUSPENDED])->whereNull('dormant_at')
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', self::now()->format('Y-m-d H:i:s')))
            ->orderBy('subject')->orderBy('function_role')->get(['subject', 'function_role']);
        $accounts = [];
        foreach ($rows->groupBy('subject') as $account => $roles) {
            if (! LocalStanding::isLinked((string) $account)) {
                $accounts[(string) $account] = array_values(array_unique(array_map(strval(...), $roles->pluck('function_role')->filter()->all())));
            }
        }

        return $accounts;
    }

    /** Ident führt die Organisation nicht (mehr). Ruhende Zuweisungen ruhen weiter (MX6). */
    public static function release(string $organizationId): void
    {
        DB::transaction(function () use ($organizationId): void {
            if (AccessState::provenByIdent($organizationId)) {
                self::hold($organizationId);   // Ident kennt sie: zuerst den Beginn festhalten, Geschütztes ruht
            }
            DormantAssignments::restOrganization(strtolower($organizationId));   // was schon hätte ruhen müssen, zuerst festhalten
            $ended = DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('organization_id', '<>', AccessState::PLATFORM)
                ->whereNull('ended_at')->update(['ended_at' => self::now(), 'updated_at' => self::now()]);
            if ($ended === 0 && self::row($organizationId) === null) {
                AccessState::disown($organizationId);   // Stand ohne Beginn: Ident kennt die Organisation nicht
                self::log('access.organization.released', strtolower($organizationId), ['confirmed_local' => 1], null);
            }
            if ($ended === 1) {
                RestRegister::recordAfterCommit(RestRegister::RELEASED, strtolower($organizationId));
                self::log('access.organization.released', strtolower($organizationId), [], null);
            }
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
            $organizationId = strtolower($organizationId);
            DB::transaction(fn () => self::begin($organizationId, null, count(self::withoutIdent($organizationId)), Actor::system()));   // Ident führt sie schon, da gibt es nichts zu bestätigen
        }
    }

    /**
     * Beginn nachtragen, wenn ein Stand aus Ident besteht, aber keiner festgehalten ist.
     *
     * @internal
     */
    public static function hold(string $organizationId): void
    {
        if (self::installed() && self::row($organizationId) === null && AccessState::known($organizationId, AccessState::IDENT)) {
            $organizationId = strtolower($organizationId);
            DB::transaction(fn () => self::begin($organizationId, null, count(self::withoutIdent($organizationId)), Actor::system()));
        }
    }

    /**
     * Beginn des Anschlusses an Ident festhalten (MX7), beim ersten Lauf der Befehle; dazu Organisationen, deren Stand
     * Ident schon liefert, die aber vor dieser Tabelle bekannt waren.
     *
     * @internal
     */
    public static function connect(): void
    {
        if (AccessState::connected() && self::installed()) {
            if (self::row(AccessState::PLATFORM) === null) {
                self::start(AccessState::PLATFORM);
                RestRegister::record(RestRegister::LED, AccessState::PLATFORM, self::startedAt(AccessState::PLATFORM));   // eine Sicherung beginnt die Frist nicht neu (MX7)
            }
            foreach (AccessState::organizations(AccessState::IDENT) as $organizationId) {
                if (self::row($organizationId) === null && ! AccessState::isStale($organizationId, AccessState::IDENT)) {
                    self::seen($organizationId);
                }
            }
        }
    }

    /**
     * Führt Ident die Organisation, oder ist es unklar? Unklar ist es, solange ein Stand aus Ident ohne festgehaltenen
     * Beginn besteht: Dann wirken lokale Rollen nicht, ruhen aber auch nicht (R34). {@see connect()} klärt es mit dem
     * nächsten gelungenen Abgleich; kennt Ident die Organisation nicht, stellt {@see release()} es klar.
     *
     * @internal
     */
    public static function concerns(string $organizationId): bool
    {
        $row = self::row($organizationId);

        return $row !== null ? $row->ended_at === null : AccessState::known($organizationId, AccessState::IDENT);
    }

    /**
     * IDs derselben Organisation: im Modul und in Ident, falls sie verschieden sind (MX13).
     *
     * @internal
     *
     * @return non-empty-list<string>
     */
    public static function sameOrganization(string $organizationId): array
    {
        $id = strtolower($organizationId);
        if ($id === AccessState::PLATFORM || ! self::installed()) {
            return [$id];
        }
        $rows = DB::table(self::TABLE)->whereNotNull('ident_organization_id')->where(fn ($query) => $query->where('organization_id', $id)->orWhere('ident_organization_id', $id))
            ->get(['organization_id', 'ident_organization_id']);

        return array_values(array_unique([$id, ...$rows->pluck('organization_id')->map(strval(...))->all(), ...$rows->pluck('ident_organization_id')->map(strval(...))->all()]));
    }

    /**
     * Organisationen von Ident, für die das Modul festgehalten hat, dass Ident sie nicht mehr führt ({@see release()}).
     *
     * @internal
     *
     * @return list<string>
     */
    public static function released(): array
    {
        $ended = $led = [];
        foreach (self::installed() ? DB::table(self::TABLE)->get(['organization_id', 'ident_organization_id', 'ended_at']) : [] as $row) {
            $ident = (string) ($row->ident_organization_id ?? $row->organization_id);
            $row->ended_at !== null ? $ended[] = $ident : $led[] = $ident;
        }

        return array_values(array_diff($ended, $led, [AccessState::PLATFORM]));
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

    /**
     * Stand aus dem Ruheregister nach dem Zurückspielen: geführt oder nicht, mit dem alten Beginn.
     *
     * @internal für {@see RestRegister}
     */
    public static function fromRegister(string $organizationId, CarbonImmutable $startedAt, ?string $identOrganizationId, bool $led): void
    {
        if (! self::installed() || ! Str::isUuid($organizationId)) {
            return;
        }
        self::start($organizationId);
        DB::table(self::TABLE)->where('organization_id', $organizationId)->update(['started_at' => $startedAt, 'updated_at' => self::now(),
            'ident_organization_id' => $identOrganizationId, 'ended_at' => $led ? null : self::now()]);
    }

    /** Beginn festhalten, ruhen lassen und mit der Anzahl der Konten ohne Weg über Ident protokollieren, nie mit Namen (MX19). */
    private static function begin(string $organizationId, ?string $identOrganizationId, int $open, ?Actor $actor): int
    {
        $before = self::ledSince($organizationId) === null ? null : self::identOrganization($organizationId);
        self::start($organizationId);
        DB::table(self::TABLE)->where('organization_id', $organizationId)->update(['ended_at' => null, 'updated_at' => self::now(),
            ...($identOrganizationId !== null ? ['ident_organization_id' => strtolower($identOrganizationId)] : [])]);
        $rested = DormantAssignments::restOrganization($organizationId);
        if ($before !== self::identOrganization($organizationId)) {
            $ident = self::identOrganization($organizationId);
            RestRegister::record(RestRegister::LED, $organizationId, self::ledSince($organizationId), $ident === $organizationId ? null : $ident);
            self::log('access.organization.led', $organizationId, ['accounts_without_ident' => $open, 'rested' => $rested], $actor);
        }

        return $rested;
    }

    /** @param  array<string, int>  $details */
    private static function log(string $action, string $organizationId, array $details, ?Actor $actor): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::step($action, ['type' => 'organization', 'id' => $organizationId], 'ok', $organizationId, $details, null, $actor);
        }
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
