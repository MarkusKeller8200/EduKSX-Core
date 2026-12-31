<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\SecurityLog;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Lokal geführte Rollen als Vorschläge an Ident übergeben (Architektur KONZEPT-ROLLEN §8n UE1 bis UE13, KONZEPT-IDENT IA12;
 * docs/KONZEPT-ROLLEN.md F135; #528). Für Organisationen, die Ident führt, in einer Sitzung über Ident:
 *
 *     RoleHandover::using(fn (string $organisation, array $konten): array => [...]);   // Namen der Mitarbeitenden: Konto → Name
 *
 *     $seite = RoleHandover::overview($request);              // was übergeben würde und was nicht, mit Grund
 *     $schritt = RoleHandover::start($request, $auswahl);     // Adresse bei Ident oder ein Problem
 *
 * Der Core bringt die Seite `eduksx.access.handover` mit; ein Modul mit eigener Oberfläche ruft diese Klasse selbst auf.
 *
 * - **Gibt keine Rechte (UE1).** Aus der Übergabe werden erst Vorschläge, wenn die Person sie auf der Seite von Ident mit
 *   Passkey bestätigt; über jeden entscheidet die Schule in Ident. Das Modul erfährt den Entscheid nicht. Die lokale
 *   Zuweisung ändert sich nie (UE8).
 * - **Wer (UE2):** nur mit dem Recht zum Zuweisen für die ganze Organisation aus dem Token, nie aus einer lokalen Sitzung und nie
 *   mit einem Notfallkonto.
 * - **Was (UE4, UE5):** Kennung in Ident, Modulrolle, Geltungsbereich «ganze Organisation» und Enddatum. Nur verknüpfte Konten, die das
 *   Modul nennt; nie Notfall- und Servicekonten, nie Gesperrtes, Abgelaufenes, Entzogenes, Beantragtes oder Delegiertes. Ruhendes nur
 *   {@see DORMANT_DAYS} Tage lang.
 * - **Protokoll (UE10):** handelndes Konto, Anzahl, Ergebnis und Referenz der Übergabe; nie die betroffenen Personen oder Rollen.
 *
 * @experimental
 */
final class RoleHandover
{
    /** So lange nach Beginn des Ruhens lässt sich eine Zuweisung übergeben (UE5; Dauer ZU PRÜFEN). */
    public const DORMANT_DAYS = 90;

    /** Einträge je Übergabe (IA12). */
    public const MAX_ENTRIES = 200;

    /** Gründe, warum etwas nicht übergeben wird. */
    public const REASONS = ['not_linked', 'emergency', 'blocked', 'too_old', 'ending', 'scope', 'no_role', 'not_released'];

    /** Tage zählt Ident in dieser Zeitzone; das Enddatum dort gilt bis Mitternacht. */
    private const TIMEZONE = 'Europe/Zurich';

    public const NOT_POSSIBLE = 'not_possible';

    /** Nichts ausgewählt, zu viel ausgewählt oder die Auswahl gilt nicht mehr. */
    public const SELECTION = 'selection';

    public const LIMIT_REACHED = 'limit_reached';

    public const UNAVAILABLE = 'unavailable';

    private const TABLE = 'access_assignments';

    private const ACTION = 'access.handover.started';

    /** @var (Closure(string, list<string>): array<array-key, string|null>)|null */
    private static ?Closure $names = null;

    /**
     * Namen der Mitarbeitenden an dieser Schule. `$organisation` ist die Kennung in Ident. Konten ohne Namen erscheinen nicht und werden
     * nie übergeben: So bleiben Lernende, Erziehungsberechtigte und Ausgetretene draussen. Auch Konten weglassen, deren Bearbeitung
     * eingeschränkt ist ({@see ProcessingRestrictions}); der Core kennt die Bezeichnung der Personen im Modul nicht. null hebt die Anmeldung auf (Tests).
     *
     * @param  (Closure(string, list<string>): array<array-key, string|null>)|null  $names
     */
    public static function using(?Closure $names): void
    {
        self::$names = $names;
    }

    /**
     * Hat das Modul die Übergabe eingerichtet: Schule eingeschaltet (UE13), Namen, eigenes Dienst-Token, Verbindung zu Ident und Sicherheitsprotokoll?
     * Nie in einem Modul, das die Schule nicht beim Konto speichert (GR6, BA17; #633): Dort lässt sich die Schule erst nach der ersten Anmeldung
     * über Ident belegen, und dann ruhen die lokalen Rollen schon. Die Schule vergibt sie in Ident neu (UE5).
     */
    public static function available(): bool
    {
        return ! self::perAccount() && self::$names !== null && self::enabledFor() !== [] && self::token() !== null && AccessState::enabled() && AccessState::connected()
            && IdentAccessClient::configured() && IdentTransitions::installed() && KnownTables::has(self::TABLE)
            && Schema::hasColumn(self::TABLE, 'dormant_at') && SecurityLog::installed();
    }

    /**
     * Soll die Rechteverwaltung vor dem Anschluss der Schule an Ident wissen, dass die Schule die Rollen dort neu vergibt (UE5, #633)? Nur in
     * Modulen ohne Schule beim Konto, mit eingetragenem Ident und solange Ident diese Organisation noch nicht führt.
     */
    public static function reassignmentNotice(string $organizationId): bool
    {
        return self::perAccount() && IdentAccounts::issuer() !== null && ! IdentTransitions::concerns($organizationId);
    }

    /** Den Einstieg zeigen? */
    public static function offered(Request $request): bool
    {
        return self::available() && self::who($request) !== null;
    }

    /**
     * Was übergeben würde und was nicht (UE2). Prüft das Recht; null, wenn die Person es nicht hat oder die Schule nicht übergibt.
     * Je Konto und Rolle ein Eintrag; `key` ist die Auswahl für {@see start()}, `until` der letzte Tag.
     *
     * @return array{ready: list<array{key: string, name: string, role: string, until: string|null, dormant: bool}>, held: list<array{name: string, role: string, reason: string}>}|null
     */
    public static function overview(Request $request): ?array
    {
        $who = self::available() ? self::who($request) : null;
        if ($who === null) {
            return null;
        }
        [$ready, $held] = self::collect($who['organization']);
        $order = fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['role']] <=> [mb_strtolower($b['name']), $b['role']];
        $shown = array_map(fn (string $key, array $each): array => ['key' => $key, 'name' => $each['name'], 'role' => $each['role'], 'until' => $each['until'], 'dormant' => $each['dormant']], array_keys($ready), $ready);
        usort($shown, $order);
        usort($held, $order);

        return ['ready' => $shown, 'held' => $held];
    }

    /**
     * Ausgewähltes übergeben. Es gilt der Stand von jetzt: Was inzwischen nicht mehr übergeben werden darf, bricht die Übergabe
     * ab, damit die Person nie etwas anderes bestätigt, als sie gesehen hat. Danach auf `url` weiterleiten; dort bestätigt sie
     * innert 10 Minuten (`form-action` in der Content-Security-Policy für Ident öffnen).
     *
     * @param  array<array-key, mixed>  $selected  Werte `key` aus {@see overview()}
     * @return array{url: string|null, problem: string|null} genau eines ist gesetzt
     */
    public static function start(Request $request, array $selected): array
    {
        $who = self::available() ? self::who($request) : null;
        if ($who === null) {
            $person = self::available() ? ModuleRoles::who($request) : null;
            if ($person !== null) {
                self::log($person, null, ['reason' => self::NOT_POSSIBLE], 'denied');
            }

            return ['url' => null, 'problem' => self::NOT_POSSIBLE];
        }
        $selected = array_values(array_unique(array_filter($selected, is_string(...))));
        [$ready] = self::collect($who['organization']);
        if ($selected === [] || count($selected) > self::MAX_ENTRIES || array_diff($selected, array_keys($ready)) !== []) {
            self::log($who, null, ['count' => count($selected), 'reason' => self::SELECTION], 'denied');

            return ['url' => null, 'problem' => self::SELECTION];
        }
        $proposals = array_map(function (string $key) use ($ready, $who): array {
            $each = $ready[$key];

            return ['sub' => $each['subject'], 'role' => $each['role_key'], 'scopes' => ['organization' => $who['organization']]] + ($each['until'] === null ? [] : ['valid_until' => $each['until']]);
        }, $selected);
        try {
            $sent = IdentAccessClient::handOver($who['organization'], JWT::urlsafeB64Encode(random_bytes(24)), $proposals, (string) self::token());
        } catch (IdentAccessFailed $e) {
            $problem = match (true) {
                $e->status === 429 => self::LIMIT_REACHED,
                in_array($e->status, [403, 404, 422], true) => self::NOT_POSSIBLE,
                default => self::UNAVAILABLE,
            };
            Log::warning('eduksx.access.handover_failed', ['reason' => $e->getMessage()]);
            self::log($who, null, ['count' => count($proposals), 'reason' => $problem], $problem === self::UNAVAILABLE ? 'failed' : 'denied');

            return ['url' => null, 'problem' => $problem];
        }
        self::log($who, $sent['id'], ['count' => count($proposals)], 'ok');

        return ['url' => $sent['url'], 'problem' => null];
    }

    /**
     * Handelnde Person mit dem Recht zum Zuweisen für die ganze Organisation (UE2), und die Schule übergibt.
     *
     * @return array{account: string, subject: string, organization: string}|null
     */
    private static function who(Request $request): ?array
    {
        $who = ModuleRoles::who($request);
        $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);
        if ($who === null || ! $claim instanceof RoleClaim || ! $claim->secondFactor || ! AccessState::versionMatches($claim) || AccessState::isStale($who['organization'], AccessState::IDENT) || RestRegister::paused()   // zurückgespielter Stand: Entzogenes könnte wieder da sein
            || ClaimAuthority::templateEntry($claim, AccessAdministration::ASSIGNMENTS_CREATE) === null) {
            return null;
        }

        return array_intersect(IdentTransitions::sameOrganization($who['organization']), self::enabledFor()) !== [] && self::organization($who['organization']) !== null ? $who : null;
    }

    /**
     * Die Organisation im Modul, die dieser in Ident zugeordnet ist und die Ident führt (MX9, MX19). Null auch, wenn es mehrere sind:
     * Aus einer Rolle für eine davon würde in Ident eine Rolle für alle (UE5).
     */
    private static function organization(string $identOrganization): ?string
    {
        $found = array_values(array_filter(IdentTransitions::sameOrganization($identOrganization),
            fn (string $id): bool => IdentTransitions::ledSince($id) !== null && IdentTransitions::identOrganization($id) === $identOrganization));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Beginn des Ruhens (UE5). Hat der tägliche Lauf ihn noch nicht vermerkt, zählt der Tag, ab dem die Zuweisung nach MX9 nicht mehr
     * wirkt; so verlängert ein ausgefallener Lauf die Frist nie.
     */
    private static function dormantSince(stdClass $row): CarbonImmutable
    {
        if ($row->dormant_at !== null) {
            return CarbonImmutable::parse((string) $row->dormant_at, 'UTC');
        }
        $led = IdentTransitions::ledSince((string) $row->organization_id) ?? CarbonImmutable::createFromTimestampUTC(0);

        return Assignments::sharp($row) ? $led : $led->addDays(LocalStanding::TRANSITION_DAYS);
    }

    /** Letzter ganzer Tag bis zum bisherigen Ende, nie länger (UE5); ein Ende um 23:59:59 zählt als Tagesende. */
    private static function lastDay(CarbonImmutable $end): string
    {
        return $end->addSecond()->setTimezone(self::TIMEZONE)->startOfDay()->subDay()->format('Y-m-d');
    }

    /**
     * @return array{0: array<string, array{subject: string, name: string, role: string, role_key: string, until: string|null, dormant: bool}>, 1: list<array{name: string, role: string, reason: string}>}
     */
    private static function collect(string $identOrganization): array
    {
        $organization = self::organization($identOrganization);
        if ($organization === null) {
            return [[], []];
        }
        $now = CarbonImmutable::now('UTC');
        $today = $now->setTimezone(self::TIMEZONE)->format('Y-m-d');
        $time = $now->format('Y-m-d H:i:s');
        $rows = DB::table(self::TABLE)->where('organization_id', $organization)->where('actor', Assignment::PERSON)
            ->whereIn('state', [Assignments::ACTIVE, Assignments::SUSPENDED])->whereNull('delegated_from')->whereNotNull('function_role')
            ->where('valid_from', '<=', $time)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $time))
            ->orderBy('id')->get()->all();
        $accounts = array_values(array_unique(array_map(fn (stdClass $row): string => (string) $row->subject, $rows)));
        $names = $accounts === [] ? [] : (self::$names ?? throw new LogicException('Rollen übergeben: Das Modul nennt keine Personen (RoleHandover::using()).'))($identOrganization, $accounts);
        $names = array_intersect_key(array_filter($names, fn (mixed $name): bool => is_string($name) && $name !== ''), array_flip($accounts));
        $subjects = [];
        foreach (array_chunk(array_map(strval(...), array_keys($names)), 200) as $some) {
            $subjects += ModuleRoles::subjects($some);
        }
        $known = (array) (ReleasedRights::manifest()['roles'] ?? []);
        $labels = array_map(fn (string $role): string => self::roleName($role), array_combine($keys = array_map(strval(...), array_keys($known)), $keys));
        [$mapping] = LocalClaim::lineage($organization);
        $effective = (array) (RoleMappings::manifest($organization)['roles'] ?? []);
        $emergency = [];
        $ready = $held = $best = [];
        foreach ($rows as $row) {
            $account = (string) $row->subject;
            if (! isset($names[$account])) {
                continue;
            }
            $role = (string) $row->function_role;
            $emergency[$account] ??= LocalStanding::isEmergencyAccount($account);
            $subject = $subjects[$account] ?? '';
            $scopes = json_decode((string) $row->scopes, true);
            // nur direkt zugeordnete Rollen: Eine geerbte gab lokal weniger, als ihr Name in Ident vermuten liesse (UE5)
            $given = array_values(array_intersect(array_filter((array) ($mapping[$role] ?? []), is_string(...)), $keys));
            $since = self::dormantSince($row);
            $until = $row->valid_until === null ? null : CarbonImmutable::parse((string) $row->valid_until, 'UTC');
            $reason = match (true) {
                $emergency[$account] => 'emergency',
                preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $subject) !== 1 => 'not_linked',
                $row->state === Assignments::SUSPENDED || AccessState::isBlocked($organization, AccessState::ACCOUNT, $account) || AccessState::isBlocked($identOrganization, AccessState::ACCOUNT, $subject)
                    || AccessState::isBlocked($organization, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL) || AccessLocks::roleBlocked($organization, $role) => 'blocked',
                $since->addDays(self::DORMANT_DAYS)->lessThanOrEqualTo($now) => 'too_old',
                $until !== null && self::lastDay($until) < $today => 'ending',
                // Ident kennt nur die Schule selbst, keine Klassen oder Standorte des Moduls (UE4, UE12)
                ! is_array($scopes) || array_keys($scopes) !== ['organization'] || ! is_string($scopes['organization']) || strtolower($scopes['organization']) !== $organization => 'scope',
                $given === [] => 'no_role',
                default => null,
            };
            if ($reason !== null) {
                foreach ($given === [] ? [$role] : $given as $each) {
                    $held["{$account}|{$each}|{$reason}"] = ['name' => $names[$account], 'role' => $labels[$each] ?? $each, 'reason' => $reason];
                }

                continue;
            }
            foreach ($given as $each) {
                // Wartet hier noch ein Recht der Rolle auf die Freigabe, gäbe Ident mehr als bisher (UE5)
                if (self::abilities($effective, $each) !== self::abilities($known, $each)) {
                    $held["{$account}|{$each}|not_released"] = ['name' => $names[$account], 'role' => $labels[$each], 'reason' => 'not_released'];

                    continue;
                }
                $current = $best["{$account}|{$each}"] ?? null;
                // je Konto und Rolle ein Eintrag (UE7): die am längsten gültige Zuweisung
                if ($current !== null && ($current['until'] === null || ($until !== null && $until->lessThanOrEqualTo($current['until'])))) {
                    continue;
                }
                $best["{$account}|{$each}"] = ['until' => $until, 'key' => $row->id.'.'.$each, 'entry' => ['subject' => $subject, 'name' => $names[$account], 'role' => $labels[$each], 'role_key' => $each,
                    'until' => $until === null ? null : self::lastDay($until), 'dormant' => $since->lessThanOrEqualTo($now)]];
            }
        }
        foreach ($best as $each) {
            $ready[$each['key']] = $each['entry'];
        }

        return [$ready, array_values($held)];
    }

    /**
     * @param  array<array-key, mixed>  $roles
     * @return list<string>
     */
    private static function abilities(array $roles, string $role): array
    {
        $abilities = array_values(array_unique(array_filter((array) ($roles[$role] ?? []), is_string(...))));
        sort($abilities);

        return $abilities;
    }

    private static function roleName(string $role): string
    {
        return RightsOverview::configured() ? RightsOverview::describe($role)['name'] : $role;
    }

    /**
     * Eingeschaltete Schulen (UE13): Kennungen im Modul oder in Ident.
     *
     * @return list<string>
     */
    private static function enabledFor(): array
    {
        $given = config('eduksx.access_handover.organizations', []);

        return array_values(array_map(strtolower(...), array_filter(array_map(trim(...), array_filter(is_string($given) ? explode(',', $given) : (array) $given, is_string(...))), Str::isUuid(...))));
    }

    /** Eigenes Dienst-Token nur für diese Übergabe (UE3): Mit dem allgemeinen Token des Moduls geht nichts. */
    private static function token(): ?string
    {
        $token = config('eduksx.access_handover.token');

        return is_string($token) && $token !== '' && $token !== config('eduksx.access_state.token') ? $token : null;
    }

    /**
     * @param  array{account: string, subject: string, organization: string}  $who
     * @param  array<string, int|string>  $details  nie die betroffenen Personen oder Rollen (UE10)
     */
    private static function log(#[\SensitiveParameter] array $who, ?string $transfer, array $details, string $result): void
    {
        SecurityLog::step(self::ACTION, $transfer === null ? null : ['type' => 'ident_transfer', 'id' => $transfer], $result, $who['organization'],
            ['source' => AccessState::LOCAL, ...$details, ...PlatformAssignments::by($who['account'])], null, new Actor('user', Str::isUuid($who['account']) ? $who['account'] : null));
    }

    /** Führt das Modul seine Konten ohne Schule (BA17)? Direkt aus der Einstellung: Der Abgleich gehört zu `Events`, das seinerseits auf `Access` baut. */
    private static function perAccount(): bool
    {
        return config('eduksx.ident_reconciliation.per_account', false) === true;
    }
}
