<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Rechteübersicht der angemeldeten Person (#506; Architektur KONZEPT-ROLLEN §8l, RO29, RU1 bis RU8; docs/KONZEPT-ROLLEN.md
 * E119): eigene Rollen dieser Sitzung mit ihren wirksamen Rechten, ruhende und nicht wirksame lokale Rollen, dazu
 * ausgegraut die Rollen, die das Manifest dafür kennzeichnet ({@see AccessManifest::OVERVIEW_ROLES}).
 *
 *     RightsOverview::using(new AccessTexts);                    // im Provider des Moduls, {@see DescribesRights}
 *     return Inertia::render('konto/rechte', ['data' => RightsOverview::current()]);
 *
 * Auskunft an die Person, kein Werkzeug der Rechteverwaltung:
 *
 * - Keine Angabe von aussen: Konto, Organisation und Rollen kommen aus der Sitzung und den Quellen der Gates
 *   ({@see AccessGates::register()}). Nicht für Gäste, Servicekonten und Anfragen ohne Sitzung.
 * - Nur Texte, nie ein Schlüssel, eine Version oder eine Zuweisung. Sperre, Halt, eingeschränkte
 *   Bearbeitung und laufende Klärung nennt die Übersicht nie: Eine gesperrte Rolle fehlt, auch unter den ausgegrauten.
 * - Eine geltende Rolle ohne wirksames Recht, z. B. bei veraltetem Sperrstand, steht mit leerer Liste der Rechte.
 * - Der Beginn einer Rolle aus Ident bleibt leer: Der Tag im Token dient nur der Wartefrist (MX22).
 * - Der Aufruf steht nicht im Sicherheitsprotokoll, das Überschreiten der Menge schon (GK9). Es wird nichts gespeichert.
 *
 * Mit Ident (§8m VM12, #509): Eine im Modul vergebene Rolle trägt die Herkunft `module`. Im Modul ausgesetzte Rollen stehen
 * unter `suspended`, nur mit Beginn und Ende, ohne Grund und ohne handelnde Person; sie geben kein Recht.
 *
 * Warum in dieser Sitzung Rollen fehlen, sagt {@see AccessSession::hint()}; das Modul zeigt den Hinweis dazu.
 *
 * @experimental
 */
final class RightsOverview
{
    /** Aufrufe je Konto und Minute. */
    public const PER_MINUTE = 60;

    private const LIMIT = 'eduksx-rights-overview';

    /** Anfrage-Attribut einer Anfrage mit Dienst-Token (`Service\ServiceCaller::ATTRIBUTE`; als Text, weil Service auf Access aufbaut). */
    private const SERVICE_CALLER = 'service_caller';

    private static ?DescribesRights $texts = null;

    /** Texte des Moduls; null hebt die Anmeldung auf (Tests). */
    public static function using(?DescribesRights $texts): void
    {
        self::$texts = $texts;
    }

    /**
     * Übersicht für die laufende Anfrage. Tage als `JJJJ-MM-TT` in der Zeitzone der Anwendung, `valid_until` ist der letzte Tag.
     *
     * @return array{session: 'full'|'local_linked', organization: array{name: string}|null, basic_rights: list<string>, access_role: array{name: string, description: string|null}|null, roles: list<array{name: string, description: string|null, origin: string, valid_from: string|null, valid_until: string|null, rights: list<string>}>, inactive: list<array{name: string, description: string|null, reason: string, since: string|null, valid_from: string|null, valid_until: string|null}>, suspended: list<array{name: string, description: string|null, since: string, until: string}>, available: list<array{name: string, description: string|null}>, assigned_by: array{office: string, contact: array{type: string, value: string}|null}|null}
     *
     * @throws AuthorizationException ohne Sitzung einer Person
     * @throws ThrottleRequestsException bei zu vielen Aufrufen
     */
    public static function current(): array
    {
        $texts = self::$texts ?? throw new LogicException('Rechteübersicht: Das Modul liefert keine Texte (RightsOverview::using()).');
        $request = request();
        $account = Federation::currentAccount();
        $user = call_user_func(Auth::userResolver());   // dieselbe Person wie im Gate
        if ($account === null || ! $user instanceof Authenticatable || (string) $user->getAuthIdentifier() !== $account
            || ! $request->hasSession() || $request->attributes->has(self::SERVICE_CALLER)) {
            throw new AuthorizationException;
        }
        self::limit($account);
        if (AccessState::enabled() && ! AccessGates::registered()) {
            throw new LogicException('Rechteübersicht: Die Quellen der Gates fehlen (AccessGates::register()).');   // sonst stünde dort still «keine Rollen»
        }

        $linked = AccessSession::hint($request) === AccessSession::LINKED;
        [$claim, $platform] = $linked || ! AccessState::enabled() ? [null, null] : AccessGates::claims($user);
        foreach ([$claim, $platform] as $each) {
            if ($each !== null && $each->actor !== RoleClaim::PERSON) {
                throw new AuthorizationException;
            }
        }
        // ein lokaler Claim für ein anderes Konto wäre ein Fehler des Moduls: nie fremde Rollen zeigen (RU7)
        $claim = $claim !== null && AccessState::sourceOf($claim) === AccessState::LOCAL && $claim->subject !== $account ? null : $claim;
        $platform = $platform !== null && AccessState::sourceOf($platform) === AccessState::LOCAL && $platform->subject !== $account ? null : $platform;

        $organization = $claim !== null ? $claim->organizationId : IdentClaims::sessionOrganization($request);
        $name = $organization === null ? null : $texts->organizationName($organization);
        $overview = [
            'session' => $linked ? 'local_linked' : 'full',
            'organization' => $name === null || $name === '' ? null : ['name' => $name],
            'basic_rights' => $texts->basicRights($user),
            'access_role' => null, 'roles' => [], 'inactive' => [], 'suspended' => [], 'available' => [], 'assigned_by' => null,
        ];
        if ($linked || ! AccessState::enabled()) {
            return $overview;   // nur Grundrechte und Hinweis (RU3)
        }

        $rows = self::rows($account, $organization);
        $accessRole = AccessRole::name(ReleasedRights::manifest());
        [$roles, $hasAccessRole] = self::effective($texts, $claim, $platform, $rows, $account, $accessRole);
        $overview['access_role'] = $hasAccessRole ? self::role($texts, (string) $accessRole) : null;
        $overview['roles'] = $roles;
        $overview['inactive'] = self::inactive($texts, $rows, $accessRole);
        if ($claim !== null && ! LocalStanding::isEmergencyAccount($account)) {
            $overview['available'] = self::available($texts, $claim, $rows);
            $overview['suspended'] = self::suspended($texts, $claim);
            $overview['assigned_by'] = $overview['available'] === [] && $overview['suspended'] === [] ? null : [
                'office' => AccessState::sourceOf($claim) === AccessState::IDENT || (AccessState::connected() && IdentTransitions::installed() && IdentTransitions::concerns($claim->organizationId)) ? 'ident' : 'module',
                'contact' => self::contact($texts->assigningContact($claim->organizationId)),
            ];
        }

        return $overview;
    }

    /**
     * Was dem Modul für die Übersicht fehlt, für einen Test im Modul: Modulrollen ohne Bezeichnung.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        if (self::$texts === null) {
            return ['Das Modul liefert keine Texte (RightsOverview::using()).'];
        }
        $problems = [];
        foreach (array_keys((array) (ReleasedRights::manifest()['roles'] ?? [])) as $role) {
            if (self::described(self::$texts, (string) $role) === null) {
                $problems[] = "Modulrolle «{$role}»: Bezeichnung für die Rechteübersicht fehlt.";
            }
        }

        return $problems;
    }

    /** @internal für {@see ModuleRoles}: Liefert das Modul die Texte? */
    public static function configured(): bool
    {
        return self::$texts !== null;
    }

    /**
     * Bezeichnung einer Modulrolle, sonst ein allgemeiner Text.
     *
     * @internal für {@see ModuleRoles}
     *
     * @return array{name: string, description: string|null}
     */
    public static function describe(string $role): array
    {
        return self::role(self::$texts ?? throw new LogicException('Rollen vergeben: Das Modul liefert keine Texte (RightsOverview::using()).'), $role);
    }

    /** @internal für {@see ModuleRoles} */
    public static function organizationName(string $organizationId): ?string
    {
        $name = self::$texts?->organizationName($organizationId);

        return $name === '' ? null : $name;
    }

    /**
     * @internal für {@see ModuleRoles}
     *
     * @return array{type: string, value: string}|null
     */
    public static function assigningContact(string $organizationId): ?array
    {
        return self::contact(self::$texts?->assigningContact($organizationId));
    }

    /**
     * Wirksame Rollen der Sitzung, je Modulrolle ein Eintrag.
     *
     * @param  list<array{row: stdClass, platform: bool, roles: list<string>}>  $rows
     * @return array{list<array{name: string, description: string|null, origin: string, valid_from: string|null, valid_until: string|null, rights: list<string>}>, bool}
     */
    private static function effective(DescribesRights $texts, ?RoleClaim $claim, ?PlatformClaim $platform, array $rows, string $account, ?string $accessRole): array
    {
        $from = [];   // Beginn lokaler Zuweisungen
        foreach ($rows as $row) {
            $from[strtolower((string) $row['row']->id)] = self::time($row['row']->valid_from ?? null);
        }
        $fixed = LocalStanding::isEmergencyAccount($account) ? EmergencyRole::role() : null;
        $found = [];
        foreach ([$claim, $platform] as $each) {
            if ($each === null) {
                continue;
            }
            $origin = AccessState::sourceOf($each);
            foreach (AccessCheck::effectiveRights($each) as [$entry, $rights]) {
                $until = $origin === AccessState::LOCAL && $entry->role === $fixed ? null : $entry->validUntil;   // läuft nicht ab (MX10)
                $begin = $origin === AccessState::LOCAL ? $from[strtolower($entry->assignment)] ?? null : null;   // MX22
                $known = $found[$entry->role] ?? null;
                $found[$entry->role] = [
                    // aus einer Funktion und im Modul vergeben: die Funktion geht vor, sie bleibt nach einem Entzug im Modul
                    'origin' => $entry instanceof ClaimEntry && $entry->origin === ClaimEntry::MODULE && ($known === null || $known['origin'] === ClaimEntry::MODULE) ? ClaimEntry::MODULE : $origin,
                    'from' => $known === null ? $begin : ($known['from'] === null || $begin === null ? null : min($known['from'], $begin)),
                    'until' => $known === null ? $until : ($known['until'] === null || $until === null ? null : max($known['until'], $until)),
                    'rights' => [...$known['rights'] ?? [], ...array_fill_keys($rights, true)],
                ];
            }
        }
        $hasAccessRole = $accessRole !== null && isset($found[$accessRole]);
        unset($found[$accessRole ?? '']);
        $manifest = ReleasedRights::manifest();
        $roles = [];
        foreach (self::ordered($found) as $role => $entry) {
            $rights = [];
            foreach (array_keys((array) ($manifest['abilities'] ?? [])) as $ability) {
                if (isset($entry['rights'][$ability])) {
                    $rights[] = self::ability($texts, (string) $ability, $manifest);
                }
            }
            $roles[] = [...self::role($texts, $role), 'origin' => $entry['origin'], 'valid_from' => self::day($entry['from']),
                'valid_until' => self::lastDay($entry['until']), 'rights' => array_values(array_unique($rights))];
        }

        return [$roles, $hasAccessRole];
    }

    /**
     * Ruhende, abgelaufene und noch nicht gültige lokale Rollen (RU3), solange die Zuweisung gespeichert ist. Anträge
     * fehlen. Der Grund gilt unabhängig von einer Sperre: Verschwände der Eintrag, wäre sie daran erkennbar.
     *
     * @param  list<array{row: stdClass, platform: bool, roles: list<string>}>  $rows
     * @return list<array{name: string, description: string|null, reason: string, since: string|null, valid_from: string|null, valid_until: string|null}>
     */
    private static function inactive(DescribesRights $texts, array $rows, ?string $accessRole): array
    {
        $now = now('UTC')->toDateTimeImmutable();
        $found = [];
        foreach ($rows as ['row' => $row, 'roles' => $roles]) {
            $from = self::time($row->valid_from ?? null);
            $until = self::time($row->valid_until ?? null);
            $since = self::time($row->dormant_at ?? null);
            $reason = match (true) {
                $row->state === Assignments::REQUESTED => null,
                $until !== null && $until <= $now => 'expired',
                $since !== null => self::reason($row),
                $from !== null && $from > $now => 'not_yet_valid',
                default => null,
            };
            if ($reason === null) {
                continue;
            }
            foreach (array_diff($roles, [$accessRole]) as $role) {
                $entry = ['reason' => $reason, 'since' => in_array($reason, ['expired', 'not_yet_valid'], true) ? null : $since, 'from' => $from, 'until' => $until];
                $known = $found[$role][$reason] ?? null;
                // dieselbe Rolle aus demselben Grund einmal, mit dem jüngsten Stand
                $found[$role][$reason] = $known === null || ($entry['since'] ?? $entry['from']) > ($known['since'] ?? $known['from']) ? $entry : $known;
            }
        }
        $out = [];
        foreach (self::ordered($found) as $role => $reasons) {
            foreach ($reasons as $entry) {
                $out[] = [...self::role($texts, $role), 'reason' => $entry['reason'], 'since' => self::day($entry['since']),
                    'valid_from' => self::day($entry['from']), 'valid_until' => self::lastDay($entry['until'])];
            }
        }

        return $out;
    }

    /**
     * Im Modul ausgesetzte Rollen der eigenen Person (VM12): nur aus dem Token von Ident, nur Tage, ohne Grund.
     *
     * @return list<array{name: string, description: string|null, since: string, until: string}>
     */
    private static function suspended(DescribesRights $texts, RoleClaim $claim): array
    {
        if (AccessState::sourceOf($claim) !== AccessState::IDENT || ! AccessSession::accepts($claim)) {
            return [];
        }
        $today = self::day(now('UTC')->toDateTimeImmutable());
        $found = [];
        foreach ($claim->suspended as $each) {
            if ($each['until'] >= $today) {
                $found[$each['role']] = ['since' => $each['since'], 'until' => $each['until']];
            }
        }
        $out = [];
        foreach (self::ordered($found) as $role => $days) {
            $out[] = [...self::role($texts, $role), ...$days];
        }

        return $out;
    }

    /** Grund des Ruhens aus der festen Liste (RU3). */
    private static function reason(stdClass $row): string
    {
        return match ((string) $row->dormant_reason) {
            DormantAssignments::LINKED => 'linked',
            DormantAssignments::ORGANIZATION => 'organization_managed',
            // nach dem Zurückspielen steht der frühere Grund nicht im Register: aus dem heutigen Stand ableiten
            DormantAssignments::REGISTER => match (true) {
                LocalStanding::isLinked((string) $row->subject) => 'linked',
                isset($row->organization_id) && IdentTransitions::installed() && IdentTransitions::concerns((string) $row->organization_id) => 'organization_managed',
                default => 'transition_ended',
            },
            default => 'transition_ended',
        };
    }

    /**
     * Ausgegraute Rollen (RU5): gekennzeichnet, in dieser Organisation vergebbar, nicht schon vorhanden; nur für Mitarbeitende.
     *
     * @param  list<array{row: stdClass, platform: bool, roles: list<string>}>  $rows
     * @return list<array{name: string, description: string|null}>
     */
    private static function available(DescribesRights $texts, RoleClaim $claim, array $rows): array
    {
        $manifest = ReleasedRights::manifest();
        $effective = $manifest;
        if (AccessState::sourceOf($claim) === AccessState::LOCAL) {
            $effective = RoleMappings::manifest($claim->organizationId);
            $manifest = [...$manifest, 'function_roles' => $effective['function_roles'] ?? [], CustomRole::MANIFEST_KEY => CustomRole::of($effective)];
        }
        $now = now('UTC')->toDateTimeImmutable();
        $marked = AccessSession::accepts($claim) && self::staff($claim, $rows, CustomRole::of($effective), $now) ? OverviewRoles::of($manifest) : [];
        if ($marked === []) {
            return [];
        }
        // auch eine gesperrte Rolle hat die Person: Sie darf hier nicht als «nicht zugewiesen» erscheinen
        $held = [...array_map(fn (ClaimEntry $entry): string => $entry->role, $claim->entries), ...array_column($claim->suspended, 'role')];
        foreach ($rows as ['row' => $row, 'roles' => $roles]) {
            $until = self::time($row->valid_until ?? null);
            if ($row->state !== Assignments::REQUESTED && ($row->dormant_at ?? null) === null && ($until === null || $until > $now)) {
                $held = [...$held, ...$roles];
            }
        }
        $mapped = array_merge(...array_values(array_filter((array) ($manifest['function_roles'] ?? []), is_array(...))));
        if (AccessState::sourceOf($claim) === AccessState::IDENT) {
            $mapped = [...$mapped, ...AssignableRoles::released($claim->organizationId)];   // im Modul vergebbar (§8m)
        }
        $released = ReleasedRights::forClaim($claim)['roles'] ?? [];
        $out = [];
        foreach ($marked as $role) {
            $text = self::described($texts, $role);
            if ($text !== null && ! in_array($role, $held, true) && in_array($role, $mapped, true) && is_array($released) && ($released[$role] ?? []) !== []) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Hat die Person hier eine Funktion der Mitarbeitenden? Eine gesperrte Zuweisung zählt mit: Verschwände mit ihr auch die
     * Liste der ausgegrauten Rollen, wäre die Sperre daran erkennbar (RU3).
     *
     * @param  list<array{row: stdClass, platform: bool, roles: list<string>}>  $rows
     * @param  array<string, string>  $own  eigene Rollen → Elternrolle
     */
    private static function staff(RoleClaim $claim, array $rows, array $own, DateTimeImmutable $now): bool
    {
        foreach ($claim->entries as $entry) {
            if (($entry->validUntil === null || $entry->validUntil > $now) && self::isStaff($entry->sourceRole, $own)) {
                return true;
            }
        }
        foreach ($rows as ['row' => $row, 'platform' => $platform]) {
            $from = self::time($row->valid_from ?? null);
            $until = self::time($row->valid_until ?? null);
            if (! $platform && $row->state === Assignments::SUSPENDED && ($row->dormant_at ?? null) === null && ($from === null || $from <= $now)
                && ($until === null || $until > $now) && self::isStaff((string) $row->function_role, $own)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gehört die Funktionsrolle zu den Mitarbeitenden? Eigene Rollen einer Schule in Ident kennt der Core nur am Schlüssel:
     * Der Bereich steht darin (S10).
     *
     * @param  array<string, string>  $own  eigene Rollen → Elternrolle
     */
    private static function isStaff(string $functionRole, array $own): bool
    {
        $base = CustomRole::base($functionRole, $own) ?? $functionRole;
        if (RoleCatalog::isCustomKey($base)) {
            $base = explode('.', $base)[1] ?? '';
        }

        return $base === 'staff' || (RoleCatalog::has($base) && in_array('staff', RoleCatalog::ancestors($base), true));
    }

    /**
     * Eigene lokale Zuweisungen in der Organisation der Sitzung und auf der Plattform, mit ihren Modulrollen.
     *
     * @return list<array{row: stdClass, platform: bool, roles: list<string>}>
     */
    private static function rows(string $account, ?string $organization): array
    {
        $states = [Assignments::REQUESTED, Assignments::ACTIVE, Assignments::SUSPENDED];
        $rows = [];
        if ($organization !== null && Schema::hasTable('access_assignments')) {
            $lineage = [];
            foreach (DB::table('access_assignments')->where('subject', $account)->where('actor', Assignment::PERSON)->whereIn('state', $states)
                ->whereIn('organization_id', IdentTransitions::sameOrganization($organization))->orderBy('id')->get() as $row) {
                $id = (string) $row->organization_id;
                $lineage[$id] ??= RoleMappings::manifest($id);
                $roles = [];
                foreach ($row->function_role === null ? [] : CustomRole::sources((string) $row->function_role, CustomRole::of($lineage[$id]), CustomRole::cut($lineage[$id])) as $source) {
                    $roles = [...$roles, ...array_filter((array) ($lineage[$id]['function_roles'][$source] ?? []), is_string(...))];
                }
                $rows[] = ['row' => $row, 'platform' => false, 'roles' => array_values(array_unique($roles))];
            }
        }
        if (Schema::hasTable(PlatformAssignments::TABLE)) {
            foreach (DB::table(PlatformAssignments::TABLE)->where('subject', $account)->where('actor', Assignment::PERSON)->whereIn('state', $states)->orderBy('id')->get() as $row) {
                $rows[] = ['row' => $row, 'platform' => true, 'roles' => in_array((string) $row->role, PlatformAssignments::roles(), true) ? [(string) $row->role] : []];
            }
        }

        return $rows;
    }

    /** @throws ThrottleRequestsException */
    private static function limit(string $account): void
    {
        $key = self::LIMIT.':'.PseudonymousKey::of(self::LIMIT, $account);
        if (! RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            RateLimiter::hit($key, 60);

            return;
        }
        // einmal je Zeitfenster, sonst füllte ein Skript das Protokoll
        if (SecurityLog::installed() && RateLimiter::attempt($key.':logged', 1, fn (): bool => true, 60)) {
            SecurityLog::step('access.overview.limited', null, 'denied', null, ['per_minute' => self::PER_MINUTE], null, new Actor('user', Str::isUuid($account) ? $account : null));
        }

        throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
    }

    /**
     * In der Reihenfolge des Manifests; was es nicht (mehr) kennt, am Schluss.
     *
     * @template T
     *
     * @param  array<string, T>  $found
     * @return array<string, T>
     */
    private static function ordered(array $found): array
    {
        $order = array_flip(array_map(strval(...), array_keys((array) (ReleasedRights::manifest()['roles'] ?? []))));
        uksort($found, fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return $found;
    }

    /** @return array{name: string, description: string|null} */
    private static function role(DescribesRights $texts, string $role): array
    {
        return self::described($texts, $role) ?? ['name' => (string) __('eduksx::access.overview_unnamed_role'), 'description' => null];
    }

    /** @return array{name: string, description: string|null}|null */
    private static function described(DescribesRights $texts, string $role): ?array
    {
        $text = $texts->describeRole($role) ?? ($role === PlatformAudit::ROLE ? ['name' => PlatformAudit::ROLE_LABEL, 'description' => null] : null);

        return $text === null || trim($text['name']) === '' ? null : ['name' => $text['name'], 'description' => $text['description'] ?? null];
    }

    /** @param  array<array-key, mixed>  $manifest */
    private static function ability(DescribesRights $texts, string $ability, array $manifest): string
    {
        $label = is_array($manifest['abilities'] ?? null) && is_array($manifest['abilities'][$ability] ?? null) ? ($manifest['abilities'][$ability]['label'] ?? null) : null;

        return $texts->describeAbility($ability) ?? (is_string($label) ? $label : (string) __('eduksx::access.overview_unnamed_right'));
    }

    /**
     * Nur eine Adresse oder ein Link mit `https`, sonst nichts (RU6).
     *
     * @param  array<array-key, mixed>|null  $contact
     * @return array{type: string, value: string}|null
     */
    private static function contact(?array $contact): ?array
    {
        $type = $contact['type'] ?? null;
        $value = $contact['value'] ?? null;
        if (! is_string($value) || strlen($value) > 2048) {
            return null;
        }
        $url = $type === 'url' ? parse_url($value) : [];
        $valid = match ($type) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'url' => filter_var($value, FILTER_VALIDATE_URL) !== false && is_array($url) && strtolower($url['scheme'] ?? '') === 'https' && ! isset($url['user']) && ! isset($url['pass']),
            default => false,
        };

        return $valid ? ['type' => $type, 'value' => $value] : null;
    }

    private static function time(mixed $time): ?DateTimeImmutable
    {
        return is_string($time) && $time !== '' ? new DateTimeImmutable(substr($time, 0, 19), new DateTimeZone('UTC')) : null;
    }

    private static function day(?DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new DateTimeZone((string) config('app.timezone', 'UTC')))->format('Y-m-d');
    }

    /** Letzter Tag, an dem die Rolle gilt: Das Ende ist exklusiv (R18). */
    private static function lastDay(?DateTimeImmutable $until): ?string
    {
        return self::day($until?->modify('-1 second'));
    }
}
