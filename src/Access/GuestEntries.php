<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Besonders schützenswerte Angaben im Zugang ohne Konto: die einzige Ausnahme von R13 und E44, nur für abgebende
 * Lehrpersonen (EduKSX-Architektur KONZEPT-IDENT UT9 a bis h; docs/KONZEPT-ROLLEN.md F145 h; Core #570). Ab Werk aus
 * (`eduksx.guest_access.sensitive_entry`).
 *
 *     // Manifest: Recht mit 'guest_entry' => ['purpose' => '…', 'fields' => ['…']], in keiner Modulrolle
 *     $batch = GuestEntries::request($org, [$accessId1, $accessId2], ['special_needs.write_own'], $admin);   // je Klasse
 *     GuestEntries::confirm($org, $batch, $secondPerson, declined: [$accessId2]);                        // zweite Person
 *     // in der Sitzung: GuestStep bestätigen, dann je Kind
 *     AccessCheck::decide($claim, new AccessRequest('special_needs.write_own', $org, $scopes, [$pupilId]))->allowed;
 *
 * Ein solches Recht gilt nur, wenn alles zugleich stimmt; fehlt eine Bedingung, wird verweigert:
 *
 * - (a) Zugang mit der Funktionsrolle `transition.teacher`, gebunden an eine Klasse im Übertritt, und das Kind liegt darin.
 * - (b) Das Manifest kennzeichnet das Recht mit `guest_entry`, mit Zweck und Feldern; nie privilegiert oder erhöht
 *   geschützt. Ändert sich das Recht im Manifest, gilt die Freigabe nicht mehr.
 * - (c) Je Kind: `AccessRequest::$records` nennt genau einen Datensatz. {@see AccessCheck::scopes()} verweigert immer.
 * - (d) Frischer Code über einen zweiten Kanal, höchstens 15 Minuten alt, nur in dieser Sitzung ({@see GuestStep}).
 * - (f) Jeder Zugriff steht im Zugriffsprotokoll mit dem Datensatz, nie mit Werten.
 * - (g) Je Zugang eingeschaltet und von einer zweiten Person bestätigt; beides steht im Sicherheitsprotokoll.
 * - (h) Endet mit dem Zugang (höchstens 90 Tage); ein neuer Zugang braucht eine neue Freigabe.
 *
 * Beide Personen brauchen das Recht {@see RIGHT} in dieser Klasse; das Modul nennt es im Manifest als privilegiert, und
 * der Core prüft es mit dem Claim der Person ({@see AccessGates}).
 *
 * Pflichten des Moduls, denn der Core kennt die Urheberschaft nicht: Es prüft sie bei jedem Zugriff. Rechte auf `_own` gelten nur für selbst
 * Erfasstes, `read_class` und `print_class` auch für Angaben anderer abgebender Lehrpersonen derselben Klasse in diesem Übertritt (#690);
 * nie für Ergänzungen der Schule und nie für gesperrte Angaben (e). Es bietet keine Liste, Suche, Sammelansicht und keinen Export (c) und
 * widerruft Zugänge beim Abschluss.
 *
 * Druck der Rückseite (`print_class`, UT9 i bis m): bei jedem Abruf neu entscheiden, ein Blatt je Kind, als PDF im Browser mit `no-store`,
 * ohne Angaben zum Kind im Dateinamen, ohne Knopf zum Herunterladen, ohne Versand; der Server speichert höchstens den Dokumentcode. Enthielte das Blatt
 * gesperrte Angaben oder solche anderer Personen, entsteht es nicht; die Seite verweist ohne Grund an die aufnehmende Schule. Nur, wenn die
 * Unterschrift nötig ist und nicht digital eingeholt wird. Vor dem Druck stehen die Hinweise zum Papier, auch wer das Blatt
 * erhalten darf (keine Zustellsperre). Das Modul legt `print_class` erst an, wenn es (d), (g) und (j) umgesetzt hat.
 * Mit echten Daten erst nach geklärter Rechtsgrundlage, Folgenabschätzung, Prüfung der Vorabkontrolle und Information.
 *
 * @experimental
 */
final class GuestEntries
{
    /** @internal */
    public const TABLE = 'guest_access_entries';

    /** Einzige Funktionsrolle mit dieser Ausnahme (UT9 a). */
    public const ROLE = 'transition.teacher';

    /** Geltungsbereich, an den der Zugang gebunden ist (UT9 a). */
    public const SCOPE = 'transition_class';

    /** Recht der Schulverwaltung, die Erfassung einzuschalten und als zweite Person zu bestätigen (UT9 g, E43, E127). */
    public const RIGHT = 'guest_access.sensitive_entry';

    /** Unbestätigte Anträge verfallen nach so vielen Tagen. */
    public const REQUEST_DAYS = 14;

    public static function enabled(): bool
    {
        return GuestAccess::enabled() && config('eduksx.guest_access.sensitive_entry') === true;
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Rechte für Zugänge einer Klasse einschalten (UT9 g). Sie gelten erst, wenn eine zweite Person bestätigt.
     *
     * @param  list<string>  $accessIds  Zugänge abgebender Lehrpersonen, alle zur selben Klasse im Übertritt
     * @param  list<string>  $abilities  Rechte mit `guest_entry` im Manifest
     * @param  Authenticatable  $by  einschaltende Person mit dem Recht {@see RIGHT}
     * @return string Kennung des Antrags für {@see confirm()}
     *
     * @throws AuthorizationException wenn der Person das Recht fehlt
     * @throws InvalidArgumentException wenn ein Zugang oder ein Recht nicht passt; dann entsteht nichts
     */
    public static function request(string $organizationId, array $accessIds, array $abilities, Authenticatable $by): string
    {
        self::assertReady();
        $organizationId = GuestAccess::organization($organizationId);
        $manifest = ReleasedRights::manifest();
        $pinned = [];
        foreach ($abilities as $ability) {
            $pinned[$ability] = self::pin($manifest, $ability) ?? throw new InvalidArgumentException("Recht «{$ability}»: im Manifest nicht für die Erfassung ohne Konto gekennzeichnet (guest_entry, UT9 b).");
        }
        $accessIds = array_values(array_unique(array_map(strtolower(...), $accessIds)));
        if ($pinned === [] || $accessIds === []) {
            throw new InvalidArgumentException('Ein Antrag nennt mindestens einen Zugang und ein Recht.');
        }
        ksort($pinned);
        $by = self::authorize($organizationId, $accessIds, $by);
        $person = self::person($by);
        $now = CarbonImmutable::now('UTC');
        $stamp = GuestAccess::stamp($now);
        $batch = (string) Str::uuid7();
        DB::transaction(function () use ($organizationId, $accessIds, $pinned, $person, $by, $now, $stamp, $batch): void {
            $class = null;
            foreach ($accessIds as $accessId) {
                $access = Str::isUuid($accessId) ? DB::table('guest_accesses')->where('id', $accessId)->where('organization_id', $organizationId)->lockForUpdate()->first() : null;
                $own = $access instanceof stdClass && GuestAccess::usable($access, $now) && $access->function_role === self::ROLE
                    ? (json_decode((string) $access->scopes, true)[self::SCOPE] ?? null) : null;
                if (! is_string($own) || ($class !== null && $own !== $class)) {
                    throw new InvalidArgumentException('Nur gültige Zugänge abgebender Lehrpersonen derselben Klasse im Übertritt (UT9 a, g).');
                }
                $class = $own;
                if (self::pending($now)->where('guest_access_id', $accessId)->exists() || DB::table(self::TABLE)->where('guest_access_id', $accessId)->where('state', 'active')->exists()) {
                    throw new InvalidArgumentException('Für einen Zugang besteht schon ein Antrag oder eine Freigabe; zuerst beenden.');
                }
                DB::table(self::TABLE)->insert([
                    'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'guest_access_id' => $accessId, 'batch_id' => $batch,
                    'abilities' => json_encode($pinned, JSON_THROW_ON_ERROR), 'state' => 'requested', 'requested_by_id' => $person,
                    'requested_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp,
                ]);
            }
            foreach ($accessIds as $accessId) {
                self::log('requested', $organizationId, $accessId, $batch, array_keys($pinned), $by);
            }
        });

        return $batch;
    }

    /**
     * Offene Anträge, damit die zweite Person jede Lehrperson einzeln sieht.
     *
     * @return list<array{batch_id: string, guest_access_id: string, abilities: list<string>, requested_by_id: string, requested_at: string}>
     */
    public static function open(string $organizationId): array
    {
        if (! self::enabled() || ! self::installed()) {
            return [];
        }

        return array_values(self::pending(CarbonImmutable::now('UTC'))->where('organization_id', GuestAccess::organization($organizationId))->orderBy('id')->get()
            ->map(fn (stdClass $row): array => [
                'batch_id' => (string) $row->batch_id, 'guest_access_id' => (string) $row->guest_access_id,
                'abilities' => array_keys(self::pins($row)), 'requested_by_id' => (string) $row->requested_by_id, 'requested_at' => (string) $row->requested_at,
            ])->all());
    }

    /**
     * Antrag als zweite Person bestätigen; einzelne Lehrpersonen lassen sich ablehnen. Zugänge, die inzwischen nicht
     * mehr nutzbar sind, und Anträge mit einem seither geänderten Recht gelten als abgelehnt.
     *
     * @param  Authenticatable  $by  zweite Person mit dem Recht {@see RIGHT}, nie dieselbe wie beim Antrag
     * @param  list<string>  $declined  abgelehnte Zugänge; alle = ganzer Antrag abgelehnt
     * @return int Anzahl der freigegebenen Zugänge
     *
     * @throws AuthorizationException wenn der Person das Recht fehlt
     * @throws InvalidArgumentException bei derselben Person oder wenn `$declined` einen Zugang nennt, der nicht im Antrag steht
     */
    public static function confirm(string $organizationId, string $batchId, Authenticatable $by, array $declined = []): int
    {
        self::assertReady();
        $organizationId = GuestAccess::organization($organizationId);
        $batchId = strtolower($batchId);
        $accessIds = ! Str::isUuid($batchId) ? [] : self::pending(CarbonImmutable::now('UTC'))->where('organization_id', $organizationId)->where('batch_id', $batchId)
            ->orderBy('id')->pluck('guest_access_id')->map(fn (mixed $id): string => (string) $id)->all();
        if ($accessIds === []) {
            return 0;
        }
        $by = self::authorize($organizationId, $accessIds, $by);
        $person = self::person($by);
        $declined = array_map(strtolower(...), $declined);

        return DB::transaction(function () use ($organizationId, $batchId, $by, $person, $declined): int {
            $now = CarbonImmutable::now('UTC');
            $stamp = GuestAccess::stamp($now);
            $rows = self::pending($now)->where('organization_id', $organizationId)->where('batch_id', $batchId)->orderBy('id')->lockForUpdate()->get();
            if (array_diff($declined, $rows->pluck('guest_access_id')->all()) !== []) {
                throw new InvalidArgumentException('Abgelehnt werden nur Zugänge aus diesem Antrag.');
            }
            $active = 0;
            foreach ($rows as $row) {
                $accessId = (string) $row->guest_access_id;
                $access = DB::table('guest_accesses')->where('id', $accessId)->lockForUpdate()->first();
                $yes = ! in_array($accessId, $declined, true) && $access instanceof stdClass && GuestAccess::usable($access, $now) && self::unchanged($row);
                if ($yes && strtolower((string) $row->requested_by_id) === strtolower($person)) {
                    throw new InvalidArgumentException('Die Freigabe bestätigt eine zweite Person (UT9 g, E43).');
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['state' => $yes ? 'active' : 'declined', 'decided_by_id' => $person, 'decided_at' => $stamp, 'updated_at' => $stamp]);
                self::log($yes ? 'confirmed' : 'declined', $organizationId, $accessId, $batchId, array_keys(self::pins($row)), $by);
                $active += $yes ? 1 : 0;
            }

            return $active;
        });
    }

    /** Freigabe eines Zugangs sofort beenden; der Zugang selbst bleibt. */
    public static function end(string $organizationId, string $accessId, Actor $by): bool
    {
        self::assertReady();
        $organizationId = GuestAccess::organization($organizationId);
        $person = self::person($by);
        $stamp = GuestAccess::stamp(CarbonImmutable::now('UTC'));
        if (! Str::isUuid($accessId)) {
            return false;
        }

        return DB::transaction(function () use ($organizationId, $accessId, $by, $person, $stamp): bool {
            $row = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('guest_access_id', strtolower($accessId))->where('state', 'active')->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                return false;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update(['state' => 'ended', 'ended_by_id' => $person, 'ended_at' => $stamp, 'updated_at' => $stamp]);
            self::log('ended', $organizationId, strtolower($accessId), (string) $row->batch_id, array_keys(self::pins($row)), $by);

            return true;
        });
    }

    /**
     * Entscheid für ein gekennzeichnetes Recht eines Gastes (UT9 a bis d, g, h).
     *
     * @internal für {@see AccessCheck}
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  list<ClaimEntry>  $entries  geltende, nicht gesperrte Einträge des Claims
     * @param  list<string>  $records  gültige Referenzen der Anfrage
     * @param  bool  $display  nur für die Anzeige: Die Bestätigung nach (d) gilt als erfolgt
     */
    public static function decide(RoleClaim $claim, AccessRequest $request, array $manifest, array $entries, array $records, bool $stale, bool $display): AccessDecision
    {
        $no = fn (string $reason): AccessDecision => new AccessDecision(false, $reason, $request->ability);
        if (! self::enabled() || ! self::installed()) {
            return $no(AccessDecision::ACTOR);
        }
        if (count($records) !== 1) {
            return $no(AccessDecision::RECORDS_MISSING);
        }
        $session = $claim->sessionId === null ? null : GuestAccess::session($claim->sessionId, $claim->organizationId);
        if ($session === null || $session->functionRole !== self::ROLE || ! isset($session->scopes[self::SCOPE])) {
            return $no(AccessDecision::ACTOR);
        }
        $row = DB::table(self::TABLE)->where('guest_access_id', $session->accessId)->where('organization_id', $session->organizationId)->where('state', 'active')->first();
        $pin = self::pin($manifest, $request->ability);
        if (! $row instanceof stdClass || $pin === null || (self::pins($row)[$request->ability] ?? null) !== $pin) {
            return $no(AccessDecision::GUEST_ENTRY);
        }
        $own = array_values(array_filter($entries, fn (ClaimEntry $entry): bool => $entry->assignment === $session->accessId
            && $entry->sourceRole === self::ROLE && ! $entry->inherited && ! $entry->delegated && $entry->scopes == $session->scopes));
        $decision = AccessResolver::decideGuestEntry($manifest, $own, $request, $stale);
        if ($decision->allowed && ! $display && GuestStep::confirmedUntil($session->id, $session->organizationId, true) === null) {
            return $no(AccessDecision::STEP_UP);
        }

        return $decision;
    }

    /** @internal Aufräumen in {@see GuestAccess::purge()}: unbestätigte Anträge nach ihrer Frist */
    public static function purge(CarbonImmutable $now): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->where('state', 'requested')->where('requested_at', '<=', GuestAccess::stamp($now->subDays(self::REQUEST_DAYS)))->delete();
        }
    }

    private static function pending(CarbonImmutable $now): Builder
    {
        return DB::table(self::TABLE)->where('state', 'requested')->where('requested_at', '>', GuestAccess::stamp($now->subDays(self::REQUEST_DAYS)));
    }

    /**
     * Fingerabdruck eines gekennzeichneten Rechts; null, wenn das Manifest es nicht kennzeichnet oder ungültig ist.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    private static function pin(array $manifest, string $ability): ?string
    {
        return AccessManifest::guestEntry($manifest, $ability) && AccessManifest::structureProblems($manifest) === []
            ? AccessManifest::fingerprint(['ability' => $ability, 'definition' => $manifest['abilities'][$ability]]) : null;
    }

    private static function unchanged(stdClass $row): bool
    {
        $manifest = ReleasedRights::manifest();
        foreach (self::pins($row) as $ability => $pin) {
            if (self::pin($manifest, $ability) !== $pin) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> Recht → Fingerabdruck bei der Freigabe */
    private static function pins(stdClass $row): array
    {
        $pins = json_decode((string) $row->abilities, true);

        return is_array($pins) ? array_filter($pins, is_string(...)) : [];
    }

    /**
     * Hat die Person das Recht in dieser Organisation und in der Klasse jedes Zugangs? Ein Zugang, den es nicht gibt, zählt
     * hier nicht; ihn weisen Antrag und Bestätigung danach selbst ab.
     *
     * @param  array<array-key, string>  $accessIds
     */
    private static function authorize(string $organizationId, array $accessIds, Authenticatable $by): Actor
    {
        [$claim] = AccessGates::claims($by);
        $scopes = DB::table('guest_accesses')->where('organization_id', $organizationId)->whereIn('id', array_filter($accessIds, Str::isUuid(...)))->pluck('scopes')->unique();
        $denied = new AuthorizationException('Dafür fehlt das Recht '.self::RIGHT.'.');
        if (! $claim instanceof RoleClaim || $claim->actor !== RoleClaim::PERSON || strtolower($claim->organizationId) !== $organizationId) {
            throw $denied;
        }
        foreach ($scopes as $own) {
            $own = array_map(fn (mixed $id): array => [(string) $id], (array) json_decode((string) $own, true));
            if (! AccessCheck::decide($claim, new AccessRequest(self::RIGHT, $organizationId, $own))->allowed) {
                throw $denied;
            }
        }

        return new Actor('user', (string) $by->getAuthIdentifier());
    }

    private static function person(Actor $by): string
    {
        $id = trim((string) $by->id);
        if ($id === '' || strlen($id) > 255 || in_array($by->type, ['system', 'console', 'service', 'guest', 'module'], true)) {
            throw new InvalidArgumentException('Einschalten und Bestätigen machen zwei Personen mit eigenem Konto (UT9 g).');
        }

        return $id;
    }

    private static function assertReady(): void
    {
        GuestAccess::assertEnabled();
        if (! self::enabled()) {
            throw new LogicException('Die Erfassung besonders schützenswerter Angaben ohne Konto ist nicht eingeschaltet (eduksx.guest_access.sensitive_entry).');
        }
        if (! self::installed()) {
            throw new LogicException('Es fehlt die Migration 2027_01_01_000400 (vendor:publish --tag=eduksx-guest-access-migrations).');
        }
    }

    /** @param  list<string>  $abilities */
    private static function log(string $step, string $organizationId, string $accessId, string $batch, array $abilities, Actor $by): void
    {
        SecurityLog::record('guest_access.entry_'.$step, $organizationId, ['guest_access_id' => $accessId, 'batch_id' => $batch, 'abilities' => $abilities], null, $by);
    }
}
