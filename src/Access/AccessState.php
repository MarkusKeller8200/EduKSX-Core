<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Module;
use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Lokaler Sperr- und Sicherheitsversionsstand (docs/KONZEPT-ROLLEN.md «Claim und Entzug» und «Abgrenzung Ident und
 * Core»; R18, R38, R39, E52; #148). Ident führt den massgebenden Stand; der Core hält eine Kopie und prüft jeden
 * geschützten Zugriff dagegen, ohne Ident bei jeder Anfrage zu fragen.
 *
 * Der Stand kommt auf drei Wegen:
 *
 * - **Meldung** `ident.access.changed` über S4: `applyEvent()`; Core hängt sich selbst an, wenn der Baustein ein ist
 * - **Abgleich** `GET /api/v1/access/state` bei Ident: `sync()` holt ab (jede Minute und sofort bei einer Lücke) und
 *   übernimmt die Antwort mit `applyState()` (`spec/v2/access-state`)
 * - **Lokaler Betrieb** ohne Ident (`eduksx.access_state.local`, nur ohne Adresse von Ident): `record()` schreibt
 *   unmittelbar
 *
 *     AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $sub);   // bekannte Sperre: nie erlaubt
 *     AccessState::isStale($organizationId);    // true: privilegierte und besonders schützenswerte Rechte verweigern
 *     AccessState::allowed($claim);             // Einträge des Claims ohne gesperrte Konten, Zuweisungen, Rollen
 *
 * Die Plattform hat je Modul einen eigenen Stand (E62): Meldung und Abgleich tragen dann `context: platform` und
 * keine Organisation; lokal liegt er unter {@see PLATFORM}. Die Sperre eines Kontos in einer Organisation sperrt seine
 * Plattformrollen nicht und umgekehrt.
 *
 * Regeln: Eine Sperre wirkt ab Eingang, auch wenn die Versionsfolge eine Lücke hat (die Lücke macht den Stand
 * zusätzlich «veraltet», bis ein Abgleich sie schliesst). Der Stand geht nie zurück: ältere Meldungen und Antworten
 * werden verworfen (R39). Was nicht der Form entspricht, gibt nichts frei (R34). Einschalten mit
 * `eduksx.access_state.enabled`; Tabellen: `php artisan vendor:publish --tag=eduksx-access-state-migrations`.
 *
 * @experimental
 */
final class AccessState
{
    /** Art des S4-Ereignisses (`spec/v2/event`). */
    public const EVENT = 'ident.access.changed';

    /** Der Stand gilt als veraltet, wenn der letzte erfolgreiche Abgleich länger zurückliegt (Sekunden). */
    public const STALE_AFTER = 120;

    /** Zulässige Abweichung der Uhren in Sekunden. */
    public const CLOCK_SKEW = 60;

    /**
     * Sekunden, nach denen vorgemerkte Einträge gelöschter Konten und Organisationen wegfallen (E57): längste
     * Tokenlaufzeit plus Uhrenabweichung, damit eine Sperre nie vor dem letzten gültigen Token wegfällt.
     */
    public const PURGE_AFTER = RoleClaim::MAX_LIFETIME + self::CLOCK_SKEW;

    public const ACCOUNT = 'account';

    public const ASSIGNMENT = 'assignment';

    public const ROLE = 'role';

    public const GUEST_SESSION = 'guest_session';

    public const CONFIGURATION = 'configuration';

    public const MODULE = 'module';

    /**
     * Schlüssel, unter dem der Sperrstand der Plattform für dieses Modul liegt (E62): die Null-UUID an der Stelle der
     * Organisation. Keine Organisation trägt sie; von aussen wird sie als Organisation nie angenommen.
     */
    public const PLATFORM = PlatformClaim::STATE_KEY;

    public const KINDS = [self::ACCOUNT, self::ASSIGNMENT, self::ROLE, self::GUEST_SESSION, self::CONFIGURATION, self::MODULE];

    /** Wirkungen, die einen Zugriff verhindern. */
    public const BLOCKING = ['locked', 'revoked'];

    public const EFFECTS = ['locked', 'unlocked', 'revoked', 'replaced'];

    /** Ergebnis von applyEvent(): angewandt, lückenlos. */
    public const APPLIED = 'applied';

    /** Angewandt, aber die Versionsfolge hat eine Lücke: sofort abgleichen. */
    public const GAP = 'gap';

    /** Alt, doppelt oder für ein anderes Modul: nichts geändert. */
    public const IGNORED = 'ignored';

    /** Nicht lesbar: nichts übernommen, Stand als lückenhaft vermerkt, sofern die Organisation erkennbar ist. */
    public const INVALID = 'invalid';

    private const STATES = 'access_states';

    private const ENTRIES = 'access_state_entries';

    public static function enabled(): bool
    {
        return (bool) config('eduksx.access_state.enabled', false);
    }

    /**
     * Lokaler Betrieb ohne Ident: Der lokale Zustand gilt unmittelbar und veraltet nie. In Produktion gilt er nur,
     * wenn er eigens bestätigt ist (`eduksx.access_state.local_production`, E59).
     */
    public static function local(): bool
    {
        return self::localRequested() && ! self::localUnconfirmed();
    }

    /**
     * Lokaler Betrieb ist in Produktion verlangt, aber nicht eigens bestätigt (E59): Die Zugriffsprüfung verweigert
     * alles, bis `local_production` gesetzt oder Ident angeschlossen ist. Schützt davor, dass eine vergessene Adresse
     * von Ident den Schutz vor einem veralteten Stand (R38) still aufhebt.
     */
    public static function localUnconfirmed(): bool
    {
        return self::localRequested() && app()->environment('production') && ! (bool) config('eduksx.access_state.local_production', false);
    }

    private static function localRequested(): bool
    {
        // mit einer Adresse von Ident führt immer Ident den Stand: ein versehentlich gesetzter Schalter ändert das nicht
        return (bool) config('eduksx.access_state.local', false) && ! is_string(config('eduksx.access_state.ident_url'));
    }

    /**
     * Meldung von Ident übernehmen (Daten des Ereignisses `ident.access.changed`).
     *
     * @param  array<array-key, mixed>  $data
     * @return self::APPLIED|self::GAP|self::IGNORED|self::INVALID
     */
    public static function applyEvent(array $data): string
    {
        $organizationId = self::keyOf($data);
        if ($organizationId === self::PLATFORM && ! self::platformNeeded()) {
            return self::IGNORED;   // ein Modul ohne Rechte der Plattform führt ihren Stand nicht (Datenminimierung)
        }
        $version = $data['security_version'] ?? null;
        $changes = self::changes($data['changes'] ?? null);
        if ($organizationId === null || ! is_string($data['module'] ?? null) || ! is_int($version) || $version < 1 || $changes === null) {
            Log::warning('eduksx.access_state.invalid_event', ['organization_known' => $organizationId !== null]);
            if ($organizationId !== null) {
                DB::transaction(function () use ($organizationId): void {
                    self::lock($organizationId);
                    self::markGap($organizationId);
                });
            }

            return self::INVALID;
        }
        if ($data['module'] !== Module::key()) {
            return self::IGNORED;
        }

        return DB::transaction(function () use ($organizationId, $version, $changes): string {
            $state = self::lock($organizationId);
            $known = $state['security_version'];
            if ($version <= $known) {
                return self::IGNORED;
            }
            foreach ($changes as $change) {
                self::put($organizationId, $change['kind'], $change['id'], $change['effect'], $version, null);
            }
            if ($version === $known + 1) {
                DB::table(self::STATES)->where('organization_id', $organizationId)->update(['security_version' => $version, 'updated_at' => self::now()]);
                self::prune($organizationId);

                return $state['gap'] ? self::GAP : self::APPLIED;
            }
            self::markGap($organizationId);

            return self::GAP;
        });
    }

    /**
     * Antwort des Abgleichs übernehmen (`spec/v2/access-state`). false: Die Antwort ist älter als der lokale Stand oder
     * schliesst nicht an ihn an – dann den vollständigen Stand holen. Nur eine übernommene Antwort gilt als Abgleich.
     *
     * @throws InvalidSchemaData wenn die Antwort nicht der Form entspricht
     * @throws InvalidArgumentException wenn die Antwort für ein anderes Modul gilt
     */
    public static function applyState(mixed $state): bool
    {
        Schemas::assertValid('access-state', $state, 'v2');
        /** @var array{organization_id?: string, context?: string, module: string, security_version: int, configuration_version: string, generated_at: string, complete: bool, since?: int, entries: list<array{kind: string, effect: string, id: string, security_version: int, effective_at: string}>} $state */
        $state = json_decode((string) json_encode($state), true, flags: JSON_THROW_ON_ERROR);
        if ($state['module'] !== Module::key()) {
            throw new InvalidArgumentException("Sperrstand gilt für das Modul «{$state['module']}», nicht für dieses.");
        }
        $organizationId = self::keyOf($state);
        if ($organizationId === null) {
            throw new InvalidArgumentException('Sperrstand: Organisation und Kontext passen nicht zusammen.');
        }
        if ($organizationId === self::PLATFORM && ! self::platformNeeded()) {
            throw new InvalidArgumentException('Sperrstand: Dieses Modul kennt keine Rechte der Plattform und führt ihren Stand nicht.');
        }

        return DB::transaction(function () use ($organizationId, $state): bool {
            $known = self::lock($organizationId)['security_version'];
            if ($state['security_version'] < $known || (! $state['complete'] && ($state['since'] ?? 0) > $known)) {
                return false;
            }
            // eine alte (zwischengespeicherte) oder vordatierte Antwort gilt nicht als Abgleich
            $age = self::now()->getTimestamp() - CarbonImmutable::parse($state['generated_at'])->getTimestamp();
            if ($age > self::STALE_AFTER || $age < -self::CLOCK_SKEW) {
                return false;
            }
            if ($state['complete']) {
                // was eine Meldung schon mit höherer Version gebracht hat, kennt diese Antwort noch nicht: es bleibt
                DB::table(self::ENTRIES)->where('organization_id', $organizationId)->where('security_version', '<=', $state['security_version'])->delete();
            }
            foreach ($state['entries'] as $entry) {
                self::put($organizationId, $entry['kind'], $entry['id'], $entry['effect'], $entry['security_version'], CarbonImmutable::parse($entry['effective_at'])->utc());
            }
            $now = self::now();
            DB::table(self::STATES)->where('organization_id', $organizationId)->update([
                'security_version' => $state['security_version'],
                'configuration_version' => $state['configuration_version'],
                'updated_at' => $now,
            ]);
            // kennt der lokale Stand schon Neueres als diese Antwort, bleibt die Lücke offen (R39)
            if (DB::table(self::ENTRIES)->where('organization_id', $organizationId)->where('security_version', '>', $state['security_version'])->exists()) {
                self::markGap($organizationId);

                return false;
            }
            DB::table(self::STATES)->where('organization_id', $organizationId)->update(['synced_at' => $now, 'gap_at' => null]);
            self::prune($organizationId);

            return true;
        });
    }

    /**
     * Lokaler Betrieb ohne Ident: Sperre, Entzug oder Aufhebung unmittelbar schreiben. Gibt die neue Sicherheitsversion
     * zurück. Für den Stand der Plattform {@see PLATFORM} nennen; das gilt nur, wenn das Modul Rechte der Plattform kennt.
     */
    public static function record(string $organizationId, string $kind, string $effect, string $id): int
    {
        if (! self::local()) {
            throw new LogicException('Sperrstand: record() gilt nur im lokalen Betrieb; sonst führt Ident den Stand.');
        }
        $change = self::changes([['kind' => $kind, 'effect' => $effect, 'id' => $id]]);
        if (! Str::isUuid($organizationId) || $change === null || (strtolower($organizationId) === self::PLATFORM && ! self::platformNeeded())) {
            throw new InvalidArgumentException('Sperrstand: Organisation, Art, Wirkung oder ID ungültig.');
        }
        $organizationId = strtolower($organizationId);

        return DB::transaction(function () use ($organizationId, $change): int {
            $version = self::lock($organizationId)['security_version'] + 1;
            $now = self::now();
            self::put($organizationId, $change[0]['kind'], $change[0]['id'], $change[0]['effect'], $version, $now);
            $update = ['security_version' => $version, 'synced_at' => $now, 'updated_at' => $now];
            if ($change[0]['kind'] === self::CONFIGURATION) {
                $update['configuration_version'] = $change[0]['id'];
            }
            DB::table(self::STATES)->where('organization_id', $organizationId)->update($update);
            self::prune($organizationId);

            return $version;
        });
    }

    /**
     * Organisation in den Abgleich aufnehmen (z. B. bei der ersten Anmeldung in dieser Organisation). Ohne Abgleich
     * bleibt ihr Stand veraltet.
     */
    public static function track(string $organizationId): void
    {
        if (! Str::isUuid($organizationId) || strtolower($organizationId) === self::PLATFORM) {
            throw new InvalidArgumentException('Sperrstand: Organisation ungültig.');
        }
        DB::transaction(fn () => self::lock(strtolower($organizationId)));
    }

    /**
     * Organisationen im Abgleich: alle mit lokalem Stand, ohne den Stand der Plattform ({@see platformNeeded()}).
     *
     * @return list<string>
     */
    public static function organizations(): array
    {
        return array_values(array_map(strval(...), DB::table(self::STATES)->whereNull('purge_at')->where('organization_id', '<>', self::PLATFORM)->orderBy('organization_id')->pluck('organization_id')->all()));
    }

    /**
     * Braucht das Modul den Sperrstand der Plattform (E62)? Ja, sobald sein Manifest Rechte im Plattformkontext kennt
     * (Modus `platform` oder `hybrid`). Dann gleicht `eduksx:zugriffsstand` auch {@see PLATFORM} ab.
     */
    public static function platformNeeded(): bool
    {
        return in_array(config('eduksx.access.mode'), ['platform', 'hybrid'], true);
    }

    /**
     * Abgleich mit Ident für eine Organisation (E52) oder, mit {@see PLATFORM}, für die Plattform (E62): holt die Änderungen seit der bekannten Sicherheitsversion und,
     * wenn sie nicht anschliessen, eine Lücke offen ist oder `$complete` gesetzt ist (täglich, E57), den vollständigen
     * Stand. false: nicht gelungen – der
     * Stand veraltet dann von selbst (R38), es wird nichts freigegeben. Im lokalen Betrieb gibt es keinen Abgleich.
     */
    public static function sync(string $organizationId, bool $complete = false): bool
    {
        if (self::local() || ! Str::isUuid($organizationId) || (strtolower($organizationId) === self::PLATFORM && ! self::platformNeeded())) {
            return false;
        }
        $organizationId = strtolower($organizationId);
        try {
            $state = (array) DB::table(self::STATES)->where('organization_id', $organizationId)->first(['security_version', 'synced_at', 'gap_at']);
            $partial = ! $complete && is_string($state['synced_at'] ?? null) && ($state['gap_at'] ?? null) === null;
            $fetch = fn (?int $since = null): array => $organizationId === self::PLATFORM ? IdentAccessClient::platformState($since) : IdentAccessClient::state($organizationId, $since);
            if ($partial && self::applyState($fetch((int) ($state['security_version'] ?? 0)))) {
                return true;
            }

            if (self::applyState($fetch())) {
                return true;
            }
            Log::warning('eduksx.access_state.sync_failed', ['reason' => 'Antwort älter als der lokale Stand oder nicht aktuell.']);

            return false;
        } catch (Throwable $e) {
            // nur die Meldungen des eigenen Clients sind frei von IDs; alles andere (z. B. Datenbankfehler) nur als Art
            Log::warning('eduksx.access_state.sync_failed', ['reason' => $e instanceof IdentAccessFailed ? $e->getMessage() : class_basename($e)]);

            return false;
        }
    }

    /** Letzte lückenlos bekannte Sicherheitsversion; null, solange es keinen lokalen Stand gibt. */
    public static function securityVersion(string $organizationId): ?int
    {
        $version = DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->value('security_version');

        return is_numeric($version) ? (int) $version : null;
    }

    /** Freigegebene Version der Berechtigungskonfiguration laut letztem Stand (R30). */
    public static function configurationVersion(string $organizationId): ?string
    {
        $version = DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->value('configuration_version');

        return is_string($version) ? $version : null;
    }

    /**
     * Veraltet (R38): kein Stand, keine bekannte Konfigurationsversion (E56), letzter erfolgreicher Abgleich älter als
     * 2 Minuten oder eine offene Lücke in der Versionsfolge. Dann privilegierte und besonders schützenswerte Rechte, Notfallzugriff und Vergabe von Rechten
     * verweigern; übrige Rechte bleiben bis zum Ablauf des Tokens nutzbar. Im lokalen Betrieb nie veraltet.
     */
    public static function isStale(string $organizationId): bool
    {
        if (self::local()) {
            return false;
        }
        $state = (array) DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->first(['synced_at', 'gap_at', 'configuration_version']);
        if (($state['gap_at'] ?? null) !== null || ! is_string($state['synced_at'] ?? null) || ($state['configuration_version'] ?? null) === null) {
            return true;
        }

        $synced = CarbonImmutable::parse($state['synced_at'], 'UTC');

        return $synced->lessThan(self::now()->subSeconds(self::STALE_AFTER)) || $synced->greaterThan(self::now()->addSeconds(self::CLOCK_SKEW));
    }

    /** Bekannte Sperre oder bekannter Entzug? Gilt immer, auch bei veraltetem Stand. */
    public static function isBlocked(string $organizationId, string $kind, string $id): bool
    {
        return DB::table(self::ENTRIES)
            ->where('organization_id', strtolower($organizationId))
            ->where('kind', $kind)
            ->where('entry_id', $id)
            ->whereIn('effect', self::BLOCKING)
            ->exists();
    }

    /**
     * Einträge des Claims, die jetzt gelten und nicht gesperrt sind. Leer, wenn das Konto, das Modul oder die
     * Gastsitzung (`sid`) gesperrt ist oder die Version im Claim nicht der bekannten Konfigurationsversion entspricht (E56);
     * sonst ohne Einträge, deren Zuweisung, Quellrolle (lokal auch eine Rolle darüber) oder (bei einer Delegation)
     * Quellzuweisung gesperrt oder entzogen ist.
     *
     * @return list<ClaimEntry>
     */
    public static function allowed(RoleClaim $claim): array
    {
        $entries = $claim->entriesAt(self::now());
        if ($entries === [] || ! self::versionMatches($claim)) {
            return [];
        }
        $blocked = self::blocked($claim->organizationId);
        if ($blocked === []) {
            return $entries;
        }
        if (isset($blocked[self::ACCOUNT.' '.$claim->subject]) || isset($blocked[self::MODULE.' '.Module::key()])
            || ($claim->sessionId !== null && isset($blocked[self::GUEST_SESSION.' '.$claim->sessionId]))) {
            return [];
        }

        $parents = null;
        // lokal: Ist die zugewiesene Rolle selbst oder eine Rolle darüber gesperrt, fallen auch ihre geerbten Einträge weg
        $assigned = [];
        if (self::local() && array_filter(array_keys($blocked), fn (string $key): bool => str_starts_with($key, self::ROLE.' ')) !== []) {
            $assigned = Assignments::functionRoles($claim->organizationId, array_map(fn (ClaimEntry $entry): string => $entry->assignment, $entries));
            $parents = CustomRoles::parents($claim->organizationId);
        }

        return array_values(array_filter($entries, function (ClaimEntry $entry) use ($blocked, $claim, $assigned, &$parents): bool {
            foreach (isset($assigned[$entry->assignment]) ? CustomRole::sources($assigned[$entry->assignment], $parents ?? []) : [] as $role) {
                if (isset($blocked[self::ROLE.' '.$role])) {
                    return false;
                }
            }

            return ! isset($blocked[self::ASSIGNMENT.' '.$entry->assignment])
                && ! isset($blocked[self::ROLE.' '.$entry->sourceRole]) && ! self::ancestorBlocked($blocked, $claim->organizationId, $entry->sourceRole, $parents)
                && ($entry->delegatedFrom === null || ! isset($blocked[self::ASSIGNMENT.' '.$entry->delegatedFrom]));
        }));
    }

    /**
     * Ist eine Rolle über der Quellrolle gesperrt («Lebenszyklus einer Rolle»: Die Sperre einer Elternrolle gilt auch
     * für die abgeleiteten Rollen)? Nur im lokalen Betrieb: Mit Ident gilt, was Ident im Sperrstand nennt. Eigene
     * Rollen der Organisation folgen ihrer Elternkette ({@see CustomRoles}); sie wird höchstens einmal je Prüfung gelesen.
     *
     * @param  array<string, true>  $blocked
     * @param  array<string, string>|null  $parents  eigene Rollen der Organisation, bei Bedarf geladen
     */
    private static function ancestorBlocked(array $blocked, string $organizationId, string $role, ?array &$parents): bool
    {
        if (! self::local()) {
            return false;
        }
        if (RoleCatalog::isCustomKey($role)) {
            $parents ??= CustomRoles::parents($organizationId);
        }
        foreach (array_slice(CustomRole::sources($role, $parents ?? []), 1) as $parent) {
            if (isset($blocked[self::ROLE.' '.$parent])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Einträge des Claims der Plattform, die jetzt gelten und im Sperrstand der Plattform nicht gesperrt sind (E62).
     * Leer, wenn das Konto, das Modul oder die Gastsitzung gesperrt ist oder die Version im Claim nicht der bekannten
     * Konfigurationsversion der Plattform entspricht (E56); sonst ohne Einträge, deren Zuweisung oder Modulrolle
     * gesperrt oder entzogen ist. Sperren aus einer Organisation zählen hier nicht.
     *
     * @return list<PlatformEntry>
     */
    public static function allowedPlatform(PlatformClaim $claim): array
    {
        $entries = $claim->entriesAt(self::now());
        $known = self::configurationVersion(self::PLATFORM);
        if ($entries === [] || ($known !== null && $known !== $claim->version)) {
            return [];
        }
        $blocked = self::blocked(self::PLATFORM);
        if (isset($blocked[self::ACCOUNT.' '.$claim->subject]) || isset($blocked[self::MODULE.' '.Module::key()])
            || ($claim->sessionId !== null && isset($blocked[self::GUEST_SESSION.' '.$claim->sessionId]))) {
            return [];
        }

        return array_values(array_filter($entries, fn (PlatformEntry $entry): bool => ! isset($blocked[self::ASSIGNMENT.' '.$entry->assignment])
            && ! isset($blocked[self::ROLE.' '.$entry->role])));
    }

    /**
     * Bekannte Sperren und Entzüge eines Stands als Menge «Art ID».
     *
     * @return array<string, true>
     */
    private static function blocked(string $key): array
    {
        $blocked = [];
        $rows = DB::table(self::ENTRIES)
            ->where('organization_id', $key)
            ->whereIn('kind', [self::ACCOUNT, self::MODULE, self::ASSIGNMENT, self::ROLE, self::GUEST_SESSION])
            ->whereIn('effect', self::BLOCKING)
            ->get(['kind', 'entry_id']);
        foreach ($rows as $row) {
            $row = (array) $row;
            $blocked[$row['kind'].' '.$row['entry_id']] = true;
        }

        return $blocked;
    }

    /**
     * Schlüssel des Stands aus Meldung oder Antwort: die Organisation oder, mit `context: platform` und ohne
     * Organisation, {@see PLATFORM}. null, wenn beides nicht zusammenpasst oder die Organisation fehlt.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function keyOf(array $data): ?string
    {
        $context = $data['context'] ?? 'organization';
        $organizationId = $data['organization_id'] ?? null;
        if ($context === 'platform') {
            return $organizationId === null ? self::PLATFORM : null;
        }
        if ($context !== 'organization' || ! is_string($organizationId) || ! Str::isUuid($organizationId) || strtolower($organizationId) === self::PLATFORM) {
            return null;
        }

        return strtolower($organizationId);
    }

    /**
     * Entspricht die Version im Claim der bekannten Konfigurationsversion (E56, R29)? Bei einer Abweichung gilt das
     * Token nicht mehr; der Client holt ein neues. Ohne bekannte Version gibt es nichts zu vergleichen – dann ist der
     * Stand veraltet (`isStale()`), ausser im lokalen Betrieb.
     */
    public static function versionMatches(RoleClaim $claim): bool
    {
        $known = self::configurationVersion($claim->organizationId);

        return $known === null || $known === $claim->version;
    }

    /**
     * Ident meldet ein Konto als gelöscht (`ident.user.deleted`): seine Einträge in allen Organisationen zur Löschung
     * vormerken (E57). Gibt die Anzahl zurück.
     */
    public static function forgetAccount(string $subject): int
    {
        return DB::table(self::ENTRIES)->where('kind', self::ACCOUNT)->where('entry_id', $subject)->whereNull('purge_at')
            ->update(['purge_at' => self::now()->addSeconds(self::PURGE_AFTER)]);
    }

    /**
     * Ident meldet eine Organisation als gelöscht (`ident.organization.deleted`): ihren ganzen Stand zur Löschung
     * vormerken (E57); sie fällt aus dem Abgleich.
     */
    public static function forgetOrganization(string $organizationId): void
    {
        if (strtolower($organizationId) === self::PLATFORM) {
            return;
        }
        $at = self::now()->addSeconds(self::PURGE_AFTER);
        DB::table(self::STATES)->where('organization_id', strtolower($organizationId))->whereNull('purge_at')->update(['purge_at' => $at]);
        DB::table(self::ENTRIES)->where('organization_id', strtolower($organizationId))->whereNull('purge_at')->update(['purge_at' => $at]);
    }

    /**
     * Vorgemerktes löschen, dessen Frist abgelaufen ist (E57); dazu den Stand der Plattform, wenn das Modul keine
     * Rechte der Plattform (mehr) kennt. Gibt die Anzahl gelöschter Zeilen zurück.
     */
    public static function purge(): int
    {
        $now = self::now();
        $platform = self::platformNeeded() ? 0 : DB::table(self::ENTRIES)->where('organization_id', self::PLATFORM)->delete() + DB::table(self::STATES)->where('organization_id', self::PLATFORM)->delete();

        return $platform + DB::table(self::ENTRIES)->where('purge_at', '<=', $now)->delete() + DB::table(self::STATES)->where('purge_at', '<=', $now)->delete();
    }

    /**
     * Nicht mehr Gebrauchtes löschen (E57): aufgehobene Sperren und abgelöste Konfigurationsversionen, sobald die
     * lückenlos bekannte Sicherheitsversion sie erreicht hat. Ältere Meldungen dazu werden ohnehin verworfen.
     */
    private static function prune(string $organizationId): void
    {
        $state = (array) DB::table(self::STATES)->where('organization_id', $organizationId)->first(['security_version', 'configuration_version']);
        $current = is_string($state['configuration_version'] ?? null) ? $state['configuration_version'] : '';
        DB::table(self::ENTRIES)
            ->where('organization_id', $organizationId)
            ->where('security_version', '<=', (int) ($state['security_version'] ?? 0))
            ->where(fn (Builder $query) => $query->where('effect', 'unlocked')->orWhere(fn (Builder $inner) => $inner->where('kind', self::CONFIGURATION)->where('entry_id', '<>', $current)))
            ->delete();
    }

    /**
     * @return list<array{kind: string, effect: string, id: string}>|null null = nicht lesbar
     */
    private static function changes(mixed $changes): ?array
    {
        if (! is_array($changes) || $changes === [] || ! array_is_list($changes)) {
            return null;
        }
        $out = [];
        foreach ($changes as $change) {
            $kind = is_array($change) ? ($change['kind'] ?? null) : null;
            $effect = is_array($change) ? ($change['effect'] ?? null) : null;
            $id = is_array($change) ? ($change['id'] ?? null) : null;
            if (! is_string($kind) || ! is_string($effect) || ! is_string($id)
                || ! in_array($kind, self::KINDS, true) || ! in_array($effect, self::EFFECTS, true)
                || ($kind === self::CONFIGURATION) !== ($effect === 'replaced')
                || $id === '' || strlen($id) > 255 || preg_match('/[@\s]/', $id) === 1) {
                return null;
            }
            $out[] = ['kind' => $kind, 'effect' => $effect, 'id' => $id];
        }

        return $out;
    }

    /**
     * Zeile der Organisation für diese Transaktion sperren, damit Schritte der Vergabe nacheinander laufen.
     *
     * @internal
     */
    public static function hold(string $organizationId): void
    {
        self::lock(strtolower($organizationId));
    }

    /**
     * Zeile der Organisation sperren; legt sie an, wenn sie fehlt. Nur in einer Transaktion.
     *
     * @return array{security_version: int, gap: bool}
     */
    private static function lock(string $organizationId): array
    {
        $now = self::now();
        DB::table(self::STATES)->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'security_version' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $row = (array) DB::table(self::STATES)->where('organization_id', $organizationId)->lockForUpdate()->first(['security_version', 'gap_at']);

        return ['security_version' => (int) ($row['security_version'] ?? 0), 'gap' => ($row['gap_at'] ?? null) !== null];
    }

    private static function markGap(string $organizationId): void
    {
        $now = self::now();
        DB::table(self::STATES)->where('organization_id', $organizationId)->whereNull('gap_at')->update(['gap_at' => $now, 'updated_at' => $now]);
    }

    /** Eintrag schreiben, wenn er neuer ist als der bekannte: Je ID gilt die Änderung mit der höchsten Version. */
    private static function put(string $organizationId, string $kind, string $id, string $effect, int $version, ?CarbonImmutable $effectiveAt): void
    {
        $now = self::now();
        $key = ['organization_id' => $organizationId, 'kind' => $kind, 'entry_id' => $id];
        $known = DB::table(self::ENTRIES)->where($key)->value('security_version');
        if ($known === null) {
            DB::table(self::ENTRIES)->insert($key + [
                'id' => (string) Str::uuid7(), 'effect' => $effect, 'security_version' => $version, 'effective_at' => $effectiveAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } elseif (is_numeric($known) && $version > (int) $known) {
            DB::table(self::ENTRIES)->where($key)->update(['effect' => $effect, 'security_version' => $version, 'effective_at' => $effectiveAt, 'updated_at' => $now]);
        }
        if ($kind === self::CONFIGURATION && ($known === null || (is_numeric($known) && $version > (int) $known))) {
            DB::table(self::STATES)->where('organization_id', $organizationId)->update(['configuration_version' => $id, 'updated_at' => $now]);
        }
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }
}
