<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Halt im Sicherheitsprotokoll mit eigenem Recht und zweiter Person (docs/KONZEPT-ROLLEN.md E76, F78 a, F83; #188):
 * Setzen, Verlängern und Aufheben eines Halts ({@see SecurityHolds}) werden beantragt und wirken erst, wenn eine
 * zweite Person mit demselben Recht bestätigt hat.
 *
 *     $antrag = AuditHolds::request($organizationId, $wer, AuditHolds::PLACE, ['case_ref' => 'ISV-2026-014',
 *         'kind' => SecurityHolds::INCIDENT, 'actor_id' => $konto, 'review_on' => '2027-03-01']);
 *     $halt = AuditHolds::confirm($organizationId, $antrag, $zweitePerson);
 *     AuditHolds::request($organizationId, $wer, AuditHolds::RELEASE, ['hold_id' => $halt]);
 *
 * Regeln:
 *
 * - Jeder Schritt verlangt `access.audit.hold` für die ganze Organisation ({@see GrantAuthority}). Niemand bestätigt
 *   den eigenen Antrag; zurückziehen darf ihn auch, wer ihn gestellt hat.
 * - Antrag, Bestätigung, Ablehnung und Einsicht stehen im Sicherheitsprotokoll, auch als abgewiesener Versuch, ohne
 *   Geschäftsnummer und ohne Auswahl.
 * - Die Angaben eines Antrags (Geschäftsnummer, Auswahl) stehen nur, solange er offen ist. Offene Anträge verfallen
 *   nach {@see OPEN_DAYS} Tagen, entschiedene bleiben ein Jahr als Nachweis, bestätigte mindestens so lange, wie ihr
 *   Halt läuft ({@see prune()}; DB-Standard A7a Regel 8).
 * - Ein privilegierter Schritt: Die aufrufende Seite verlangt davor den zweiten Faktor (`Auth\StepUp`).
 *
 * **Beide Betriebsarten (R44; EduKSX-Architektur KONZEPT-ROLLEN §8a HI2–HI10, #320).** Lokal ist `$by` die Konto-ID
 * und das Recht kommt aus den lokalen Zuweisungen. Mit Ident ist `$by` der geprüfte Claim der laufenden Anfrage
 * ({@see AccessGates::ROLE_CLAIM}); das Recht kommt aus einem Eintrag nach der Vorlage ({@see ClaimAuthority}), bei
 * aktuellem Sperrstand. Die Kennung ist dann `sub`, zeichengenau, in Antrag, Auswahl, Protokoll und beim Vergessen.
 * Jeder Schritt verlangt den frischen zweiten Faktor aus dem Token (`amr`, `auth_time`, höchstens 15 Minuten, HI7), die
 * Übersicht eine Anmeldung mit zweitem Faktor. Hat die antragstellende Person das Recht nicht mehr (Sperrstand,
 * Version, Ablauf) oder wurde der Antrag in der anderen Betriebsart gestellt, lässt er sich nur noch ablehnen (HI8).
 * Oberflächen gehen in beiden Betriebsarten nur über diese Klasse; {@see SecurityHolds} bleibt dem Core und dem
 * täglichen Befehl vorbehalten (HI10).
 * - Hat ausser der antragstellenden Person niemand das Recht, bestätigt das Schulpräsidium
 *   ({@see confirmAsApprovingAuthority()}, HI6): ohne Einsicht in die Einträge, nur ohne Entzug in den letzten 30 Tagen,
 *   mit Ident nur, wenn Ident die Besetzung «eine» meldet (KONZEPT-IDENT IA8).
 * - Wer in der Auswahl eines Antrags auf Setzen steht, entscheidet ihn nicht.
 *
 * @experimental
 */
final class AuditHolds
{
    public const PLACE = 'place';

    public const EXTEND = 'extend';

    public const RELEASE = 'release';

    public const STEPS = [self::PLACE, self::EXTEND, self::RELEASE];

    public const TABLE = SecurityHolds::REQUESTS;

    /** Tage, nach denen ein offener Antrag verfällt. */
    public const OPEN_DAYS = 30;

    /** Tage, die ein entschiedener Antrag als Nachweis bleibt. */
    public const DECIDED_DAYS = 365;

    /** Tage, in denen ein Entzug des Rechts den Weg über das Schulpräsidium sperrt (HI6, wie E84 h). */
    public const AUTHORITY_BLOCK_DAYS = 30;

    /** Neutrale Antwort an das Schulpräsidium; der Grund steht nur im Protokoll. */
    private const CLOSED = 'Die Bestätigung durch das Schulpräsidium ist zurzeit nicht möglich. Eine zweite Person mit dem Recht kann den Antrag bestätigen.';

    /** Merker im offenen Antrag mit Ident: Zuweisung, Quellrolle, Version, Ablauf ({@see ClaimAuthority::mark()}). */
    private const MARK = '_by';

    /** Tabelle angelegt (Migration 2026_12_18_000900)? */
    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE) && SecurityHolds::installed();
    }

    /**
     * Schritt beantragen.
     *
     * @param  array<string, mixed>  $payload  `place`: `case_ref`, `kind`, `review_on` (JJJJ-MM-TT) und als Auswahl `actor_id` oder `target` (`type`, `id`), wahlweise `from`, `to` (JJJJ-MM-TT); `extend`: `hold_id`, `review_on`; `release`: `hold_id`
     * @return string ID des Antrags
     *
     * @throws AssignmentRefused ohne das Recht oder bei ungültigen Angaben
     */
    public static function request(string $organizationId, string|RoleClaim $by, string $step, array $payload): string
    {
        [$organizationId, $actor, $by, $mark] = self::authorize($organizationId, $by, 'access.audit.hold_requested', null);
        $clean = self::clean($organizationId, $step, $payload, $mark !== null);
        if ($mark !== null) {
            $clean[self::MARK] = $mark;   // nur solange offen, nie angezeigt (HI8, P3)
        }
        $holdId = is_string($clean['hold_id'] ?? null) ? $clean['hold_id'] : null;
        if ($holdId !== null && DB::table(self::TABLE)->where('organization_id', $organizationId)->where('security_hold_id', $holdId)->where('state', 'open')->exists()) {
            throw new AssignmentRefused(['Zu diesem Halt ist schon ein Antrag offen.']);
        }
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'organization_id' => $organizationId, 'security_hold_id' => $holdId, 'step' => $step, 'state' => 'open',
                'payload' => json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'requested_by_id' => $by,
                'decided_by_id' => null, 'decided_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // gleichzeitiger zweiter Antrag: Der eindeutige Index lässt je Halt nur einen offenen zu
            throw new AssignmentRefused(['Zu diesem Halt ist schon ein Antrag offen.']);
        }
        SecurityLog::step('access.audit.hold_requested', self::target($id), 'ok', $organizationId, [...self::by($by), 'step' => $step], null, $actor);

        return $id;
    }

    /**
     * Antrag als zweite Person bestätigen: Der Schritt wird ausgeführt.
     *
     * @return string ID des Halts
     *
     * @throws AssignmentRefused ohne das Recht, beim eigenen Antrag oder wenn der Schritt nicht mehr möglich ist
     */
    public static function confirm(string $organizationId, string $requestId, string|RoleClaim $by): string
    {
        [$organizationId, $actor, $by, $mark] = self::authorize($organizationId, $by, 'access.audit.hold_confirmed', self::target($requestId));
        $request = self::open($organizationId, $requestId);
        self::assertDecidable($organizationId, $request, $by, $mark !== null, $actor, []);

        return self::execute($organizationId, $request, $by, $actor, []);
    }

    /**
     * Antrag als Schulpräsidium bestätigen (HI6, wie E84 h), wenn ausser der antragstellenden Person niemand das Recht
     * `access.audit.hold` hat: in beiden Betriebsarten, mit frischem zweitem Faktor, nie den eigenen Antrag, nie wenn das
     * Schulpräsidium das Recht selbst hat (dann bestätigt es als zweite Person, {@see confirm()}), und nur ohne Entzug
     * des Rechts in den letzten {@see AUTHORITY_BLOCK_DAYS} Tagen. Lokal zählt der Core die Zuweisungen; mit Ident fragt
     * er die Besetzung ab (IA8, `rights: access.audit.hold`) und bestätigt nur bei «eine» ohne Entzug. Ablehnungen
     * nennen keine Stufe und keinen Entzug; der Grund steht nur im Protokoll.
     *
     * @param  Request|null  $request  lokal: Anfrage mit Sitzung der bestätigenden Person für den zweiten Faktor
     * @return string ID des Halts
     *
     * @throws AssignmentRefused
     */
    public static function confirmAsApprovingAuthority(string $organizationId, string $requestId, string|RoleClaim $by, ?Request $request = null): string
    {
        $action = 'access.audit.hold_confirmed';
        $target = self::target($requestId);
        [$organizationId, $actor, $by, $ident] = self::authority($organizationId, $by, $action, $target, $request, true);
        $open = self::open($organizationId, $requestId);
        $details = ['authority' => true];
        self::assertDecidable($organizationId, $open, $by, $ident, $actor, $details);
        if ($ident) {
            $level = ClaimAuthority::staffing($organizationId, ['rights' => [AccessAdministration::AUDIT_HOLD]]);
            if ($level !== ClaimAuthority::ONE) {
                self::deny($action, $open['id'], $organizationId, $by, $actor, [...$details, 'staffing' => $level], self::CLOSED);
            }
            $details['staffing'] = ClaimAuthority::ONE;
        } else {
            $block = self::authorityBlock($organizationId, $open['requested_by']);
            if ($block !== []) {
                self::deny($action, $open['id'], $organizationId, $by, $actor, [...$details, ...$block], self::CLOSED);
            }
        }

        return self::execute($organizationId, $open, $by, $actor, $details);
    }

    /**
     * Warum das Schulpräsidium lokal nicht bestätigt (HI6): Jemand anderes hat das Recht, oder es gab in der Sperrfrist
     * einen Entzug. Angaben für das Protokoll; leer = zuständig.
     *
     * @return array<string, string>
     */
    private static function authorityBlock(string $organizationId, string $requester): array
    {
        if (self::othersHold($organizationId, $requester)) {
            return ['staffing' => 'many'];
        }
        $since = CarbonImmutable::now('UTC')->subDays(self::AUTHORITY_BLOCK_DAYS)->toDateTimeString();
        $reason = RestrictionWithdrawals::reason($organizationId, AccessAdministration::AUDIT_HOLD, self::holdRoles(), $since);

        return $reason === null ? [] : ['block' => $reason];
    }

    /**
     * Offene Anträge für das Schulpräsidium (HI6), nur wenn es zuständig ist (F130 b): nie der eigene, nie einer, in dessen
     * Auswahl es steht (es soll nichts über eine Abklärung zu sich erfahren), lokal nur ohne zweite Person mit dem Recht und
     * ausserhalb der Sperrfrist. Mit Ident steht die Besetzung erst beim Bestätigen fest (IA8). Gezeigt werden Schritt, Anlass, Art der Auswahl (ohne ID) und Datum der Überprüfung,
     * nie Geschäftsnummer, Auswahl oder Einträge. Steht im Protokoll (`access.audit.holds_authority_viewed`, 12 Monate).
     *
     * @return list<array{id: string, step: string, kind: string|null, selection: string|null, review_on: string|null, requested_at: string}>
     *
     * @throws AssignmentRefused
     */
    public static function openForAuthority(string $organizationId, string|RoleClaim $by): array
    {
        [$organizationId, $actor, $by, $ident] = self::authority($organizationId, $by, 'access.audit.holds_authority_viewed', null, null, false);
        $known = array_column(SecurityHolds::open($organizationId), null, 'id');
        $out = [];
        foreach (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', 'open')->orderBy('created_at')->orderBy('id')->get() as $row) {
            $request = self::fromRow($row);
            $payload = $request['payload'];
            $holdId = $request['hold_id'] ?? '';
            if (self::same($request['requested_by'], $by, $ident) || self::involved($organizationId, $request, $by, $ident)
                || (! $ident && self::authorityBlock($organizationId, $request['requested_by']) !== [])) {
                continue;
            }
            $out[] = [
                'id' => $request['id'], 'step' => $request['step'],
                'kind' => is_string($payload['kind'] ?? null) ? $payload['kind'] : ($known[$holdId]['kind'] ?? null),
                'selection' => match (true) {
                    is_string($payload['actor_id'] ?? null) => 'actor',
                    is_array($payload['target'] ?? null) => 'target',
                    default => null,
                },
                'review_on' => is_string($payload['review_on'] ?? null) ? $payload['review_on'] : null,
                'requested_at' => str_replace(' ', 'T', substr((string) $row->created_at, 0, 19)).'Z',
            ];
        }
        SecurityLog::step('access.audit.holds_authority_viewed', null, 'ok', $organizationId, ['authority' => true, 'requests' => count($out), ...self::by($by)], null, $actor);

        return $out;
    }

    /**
     * Ist der Antrag für diese Person noch zu bestätigen? Nicht der eigene, nicht wenn sie in der Auswahl steht, nicht
     * wenn die antragstellende Person das Recht verloren hat oder der Antrag aus der anderen Betriebsart stammt.
     *
     * @param  array{id: string, step: string, hold_id: string|null, requested_by: string, payload: array<array-key, mixed>}  $request
     * @param  array<string, mixed>  $details
     */
    private static function assertDecidable(string $organizationId, array $request, string $by, bool $ident, Actor $actor, array $details): void
    {
        $action = 'access.audit.hold_confirmed';
        if (self::same($request['requested_by'], $by, $ident)) {
            self::deny($action, $request['id'], $organizationId, $by, $actor, $details, 'Den eigenen Antrag bestätigt eine zweite Person (E76).');
        }
        if (self::involved($organizationId, $request, $by, $ident)) {
            self::deny($action, $request['id'], $organizationId, $by, $actor, [...$details, 'selected' => true], ($details['authority'] ?? false) === true
                ? self::CLOSED   // das Schulpräsidium erfährt nicht, dass es in der Auswahl steht (F130 b)
                : 'Wer in der Auswahl steht, entscheidet den Antrag nicht.');
        }
        $mark = $request['payload'][self::MARK] ?? null;
        $holds = $request['requested_by'] !== '' && ($ident
            ? is_array($mark) && ClaimAuthority::stillHolds($organizationId, $request['requested_by'], $mark)
            : $mark === null && self::holds($organizationId, $request['requested_by']));
        if (! $holds) {
            // die antragstellende Person hat das Recht nicht mehr (oder ist vergessen, oder der Antrag stammt aus der
            // anderen Betriebsart): ablehnen und neu beantragen
            // dem Schulpräsidium dieselbe neutrale Meldung wie bei der Besetzung: Es erfährt nichts über einen Entzug
            self::deny($action, $request['id'], $organizationId, $by, $actor, [...$details, 'requester' => false], ($details['authority'] ?? false) === true
                ? self::CLOSED
                : 'Die antragstellende Person hat das Recht nicht mehr. Den Antrag ablehnen und neu stellen.');
        }
    }

    /**
     * Steht die Person in der Auswahl (P10, E102 f)? Beim Setzen die handelnde Person oder das Ziel des Antrags, beim
     * Verschieben und Aufheben ein Eintrag unter dem Halt, den sie ausgelöst hat, der sie als Ziel nennt oder dessen
     * Angaben sie mit `by` nennen. Ziele ohne Unterschied der Schreibweise (im Zweifel ausgewählt).
     *
     * @param  array{id: string, step: string, hold_id: string|null, requested_by: string, payload: array<array-key, mixed>}  $request
     */
    private static function involved(string $organizationId, array $request, string $by, bool $ident): bool
    {
        $payload = $request['payload'];
        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        if ((is_string($payload['actor_id'] ?? null) && self::same($payload['actor_id'], $by, $ident))
            || (is_string($target['id'] ?? null) && self::same($target['id'], $by, false))) {
            return true;
        }
        $account = $ident ? self::accountOf($by) : null;
        if ($account !== null && in_array($account, array_map(strtolower(...), array_filter([$payload['actor_id'] ?? null, $target['id'] ?? null], is_string(...))), true)) {
            return true;   // über ihr Konto im Modul ausgewählt (#428)
        }
        $holdId = $request['hold_id'] ?? (is_string($payload['hold_id'] ?? null) ? $payload['hold_id'] : null);
        if ($request['step'] === self::PLACE || ! is_string($holdId) || $holdId === '') {
            return false;
        }
        $events = DB::table(SecurityHolds::ENTRIES)->where('security_hold_id', $holdId)->select('security_event_id');
        $rows = DB::table(SecurityLog::table())->where('organization_id', $organizationId)->whereIn('id', $events);
        $uuid = Str::isUuid($by) ? strtolower($by) : null;
        $ids = array_values(array_filter([$uuid, $account]));
        if ($ids !== [] && (clone $rows)->where(fn ($q) => $q->whereIn('actor_id', $ids)->orWhereIn('target_id', $ids))->exists()) {
            return true;
        }
        if ($uuid === null && (clone $rows)->whereRaw('lower(target_id) = ?', [strtolower($by)])->exists()) {
            return true;
        }
        $like = '%'.addcslashes(strtolower(trim((string) json_encode($by, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"')), '%_\\').'%';
        foreach ($rows->whereRaw("lower(cast(details as text)) like ? escape '\\'", [$like])->pluck('details') as $details) {
            $decoded = is_string($details) ? json_decode($details, true) : null;
            if (is_array($decoded) && is_string($decoded['by'] ?? null) && self::same($decoded['by'], $by, $ident)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Konto im Modul zur Kennung aus Ident (#428): Anmeldungen über Ident nennen im Protokoll das Konto, nicht die Kennung.
     * Null ohne Verknüpfung oder ohne Anmeldung über Ident.
     */
    private static function accountOf(string $subject): ?string
    {
        $issuer = IdentAccounts::issuer();
        $account = $issuer !== null ? IdentityLinks::accountForSubject($issuer, $subject) : null;

        return $account !== null && Str::isUuid($account) ? strtolower($account) : null;
    }

    /**
     * Fehlt zur ausgewählten Person die Verknüpfung zwischen Kennung aus Ident und Konto im Modul? Dann erfasst der Halt
     * nur Einträge mit genau dieser Angabe. Falsch, wenn das Modul keine Anmeldung über Ident hat.
     */
    private static function unlinked(string $actorId): bool
    {
        return (IdentAccounts::issuer() !== null || IdentAccounts::misconfigured()) && self::accountOf($actorId) === null && self::subjectOf($actorId) === null;
    }

    /** Kennung aus Ident zu einem Konto im Modul, wenn die Auswahl das Konto nennt. */
    private static function subjectOf(string $account): ?string
    {
        $issuer = IdentAccounts::issuer();

        return $issuer !== null && Str::isUuid($account) ? IdentityLinks::subjectForAccount($issuer, $account) : null;
    }

    /**
     * Bestätigten Antrag ausführen.
     *
     * @param  array{id: string, step: string, hold_id: string|null, requested_by: string, payload: array<array-key, mixed>}  $request
     * @param  array<string, mixed>  $details
     */
    private static function execute(string $organizationId, array $request, string $by, Actor $actor, array $details): string
    {
        $payload = $request['payload'];
        try {
            $holdId = DB::transaction(function () use ($organizationId, $request, $payload, $by, $actor): string {
                $holdId = match ($request['step']) {
                    self::PLACE => SecurityHolds::place($organizationId, self::text($payload, 'case_ref'), self::text($payload, 'kind'), self::select($payload),
                        new DateTimeImmutable(self::text($payload, 'review_on').'T00:00:00Z'), Str::isUuid($request['requested_by']) ? $request['requested_by'] : null, $actor),
                    self::EXTEND => self::extended($organizationId, self::text($payload, 'hold_id'), self::text($payload, 'review_on'), $actor),
                    default => self::released($organizationId, self::text($payload, 'hold_id'), $actor),
                };
                self::decide($request['id'], 'confirmed', $by, $holdId);
                if ($request['step'] === self::RELEASE) {
                    // der Halt ist damit beendet: Auch die Frist der Einträge zu diesem Antrag läuft (DB-E25)
                    SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => $request['id']]);
                }

                return $holdId;
            });
        } catch (InvalidArgumentException $e) {
            throw new AssignmentRefused([$e->getMessage()]);
        }
        SecurityLog::step('access.audit.hold_confirmed', self::target($request['id']), 'ok', $organizationId, [...$details, ...self::by($by), 'step' => $request['step'], 'hold' => $holdId], null, $actor);

        return $holdId;
    }

    /**
     * Abgewiesenen Schritt protokollieren und ablehnen.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws AssignmentRefused
     */
    private static function deny(string $action, string $requestId, string $organizationId, string $by, Actor $actor, array $details, string $problem): never
    {
        SecurityLog::step($action, self::target($requestId), 'denied', $organizationId, [...$details, ...self::by($by)], null, $actor);

        throw new AssignmentRefused([$problem]);
    }

    /**
     * Antrag ablehnen oder, als antragstellende Person, zurückziehen.
     *
     * @throws AssignmentRefused ohne das Recht oder bei unbekanntem Antrag
     */
    public static function reject(string $organizationId, string $requestId, string|RoleClaim $by): void
    {
        [$organizationId, $actor, $by, $mark] = self::authorize($organizationId, $by, 'access.audit.hold_rejected', self::target($requestId));
        $request = self::open($organizationId, $requestId);
        // zurückziehen darf die antragstellende Person immer; sonst entscheidet nicht, wer in der Auswahl steht (P10)
        if (! self::same($request['requested_by'], $by, $mark !== null) && self::involved($organizationId, $request, $by, $mark !== null)) {
            self::deny('access.audit.hold_rejected', $request['id'], $organizationId, $by, $actor, ['selected' => true], 'Wer in der Auswahl steht, entscheidet den Antrag nicht.');
        }
        self::decide($request['id'], 'rejected', $by, $request['hold_id']);
        // ein abgelehnter Antrag hat nichts bewirkt: Seine Einträge folgen ab jetzt der Grundfrist (DB-E25)
        SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => $request['id']]);
        SecurityLog::step('access.audit.hold_rejected', self::target($request['id']), 'ok', $organizationId,
            [...self::by($by), 'step' => $request['step'], 'withdrawn' => self::same($request['requested_by'], $by, $mark !== null)], null, $actor);
    }

    /**
     * Laufende Halte und offene Anträge der Organisation. `unlinked`: Im Betrieb mit Ident fehlt zur ausgewählten Person
     * die Verknüpfung zwischen Kennung und Konto; das Modul weist darauf hin, dass der Halt Anmeldungen
     * nicht erfasst (#434). Lokal nur, solange Ident ungültig eingetragen ist.
     *
     * @return array{holds: list<array{id: string, kind: string, case_ref: string, review_on: string, entries: int, overdue: bool, pending: bool}>, requests: list<array{id: string, step: string, hold_id: string|null, case_ref: string|null, kind: string|null, review_on: string|null, selection: string|null, unlinked: bool, requested_at: string, own: bool}>}
     *
     * @throws AssignmentRefused ohne das Recht
     */
    public static function overview(string $organizationId, string|RoleClaim $by): array
    {
        [$organizationId, $actor, $by, $mark] = self::authorize($organizationId, $by, 'access.audit.holds_viewed', null);
        $requests = [];
        $pending = [];
        $open = SecurityHolds::open($organizationId);
        $known = array_column($open, null, 'id');
        foreach (DB::table(self::TABLE)->where('organization_id', $organizationId)->where('state', 'open')->orderBy('created_at')->orderBy('id')->get() as $row) {
            $payload = self::decode($row->payload);
            $target = is_array($payload['target'] ?? null) ? $payload['target'] : null;
            $holdId = is_string($row->security_hold_id) ? $row->security_hold_id : null;
            if ($holdId !== null) {
                $pending[$holdId] = true;
            }
            $requests[] = [
                'id' => (string) $row->id, 'step' => (string) $row->step, 'hold_id' => $holdId,
                // beim Verschieben und Aufheben nennt die Übersicht den Halt, damit die zweite Person weiss, was sie bestätigt
                'case_ref' => is_string($payload['case_ref'] ?? null) ? $payload['case_ref'] : ($known[$holdId ?? '']['case_ref'] ?? null),
                'kind' => is_string($payload['kind'] ?? null) ? $payload['kind'] : ($known[$holdId ?? '']['kind'] ?? null),
                'review_on' => is_string($payload['review_on'] ?? null) ? $payload['review_on'] : null,
                'selection' => match (true) {
                    is_string($payload['actor_id'] ?? null) => 'actor: '.$payload['actor_id'],
                    $target !== null && is_string($target['type'] ?? null) && is_string($target['id'] ?? null) => $target['type'].': '.$target['id'],
                    default => null,
                },
                // ohne Verknüpfung zwischen Kennung und Konto fehlen dem Halt die Einträge der anderen Seite (#434)
                'unlinked' => ($mark !== null || IdentAccounts::misconfigured()) && $row->step === self::PLACE && is_string($payload['actor_id'] ?? null) && self::unlinked($payload['actor_id']),
                'requested_at' => str_replace(' ', 'T', substr((string) $row->created_at, 0, 19)).'Z', 'own' => is_string($row->requested_by_id) && self::same($row->requested_by_id, $by, $mark !== null),
            ];
        }
        $holds = array_map(fn (array $hold): array => [...$hold, 'pending' => isset($pending[$hold['id']])], $open);
        SecurityLog::step('access.audit.holds_viewed', null, 'ok', $organizationId, [...self::by($by), 'holds' => count($holds), 'requests' => count($requests)], null, $actor);

        return ['holds' => $holds, 'requests' => $requests];
    }

    /**
     * Offene Anträge nach {@see OPEN_DAYS} Tagen und entschiedene nach {@see DECIDED_DAYS} Tagen löschen (für den
     * täglichen Befehl); bestätigte Anträge bleiben, solange ihr Halt läuft.
     *
     * @return int Anzahl der gelöschten Anträge
     */
    public static function prune(): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC');

        $expired = DB::table(self::TABLE)->where('state', 'open')->where('created_at', '<', $now->subDays(self::OPEN_DAYS)->toDateTimeString())->pluck('id')->all();
        foreach ($expired as $id) {
            // verfallen: Die Einträge zum Antrag folgen ab jetzt der Grundfrist (DB-E25)
            SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => (string) $id], $now->toDateTimeString());
        }

        // bestätigte Anträge bleiben, solange ihr Halt läuft: Mit seinem Ende beginnt die Frist ihrer Einträge
        return ($expired === [] ? 0 : DB::table(self::TABLE)->whereIn('id', $expired)->where('state', 'open')->delete())
            + DB::table(self::TABLE)->where('state', '<>', 'open')->where('decided_at', '<', $now->subDays(self::DECIDED_DAYS)->toDateTimeString())
                ->where(fn ($q) => $q->where('state', '<>', 'confirmed')->orWhereNull('security_hold_id')
                    ->orWhereNotIn('security_hold_id', fn ($sub) => $sub->select('id')->from(SecurityHolds::TABLE)->whereNull('released_at')))
                ->delete();
    }

    /**
     * Kontolöschung: offene Anträge verwerfen, die das Konto gestellt hat oder die es als Auswahl nennen; in
     * entschiedenen Anträgen das Konto als antragstellende und entscheidende Person entfernen. Mit `$exact` (Kennung aus
     * Ident, E102 b) nur in genau dieser Schreibweise.
     *
     * @return int Anzahl der verworfenen und bereinigten Anträge
     */
    public static function forget(string $accountId, bool $exact = false): int
    {
        $id = $exact ? $accountId : strtolower($accountId);
        if ($id === '' || ! Schema::hasTable(self::TABLE)) {
            return 0;
        }
        $ids = array_values(array_unique([$accountId, $id]));
        $drop = function (mixed $requestId): int {
            // auch ein verworfener Antrag endet: Die Frist seiner Einträge läuft ab jetzt
            SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => (string) $requestId]);

            return DB::table(self::TABLE)->where('id', $requestId)->delete();
        };
        $dropped = 0;
        foreach (DB::table(self::TABLE)->where('state', 'open')->whereIn('requested_by_id', $ids)->pluck('id')->all() as $own) {
            $dropped += $drop($own);
        }
        $dropped += DB::table(self::TABLE)->whereIn('requested_by_id', $ids)->update(['requested_by_id' => null])
            + DB::table(self::TABLE)->whereIn('decided_by_id', $ids)->update(['decided_by_id' => null]);
        foreach (DB::table(self::TABLE)->where('state', 'open')->get(['id', 'payload']) as $row) {
            $payload = self::decode($row->payload);
            $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
            foreach ([$payload['actor_id'] ?? null, $target['id'] ?? null] as $value) {
                if (is_string($value) && ($exact ? $value : strtolower($value)) === $id) {
                    $dropped += $drop($row->id);
                    break;
                }
            }
        }

        return $dropped;
    }

    /**
     * Angaben prüfen und auf die bekannten Felder kürzen.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function clean(string $organizationId, string $step, array $payload, bool $ident = false): array
    {
        if (! in_array($step, self::STEPS, true)) {
            throw new AssignmentRefused(['Unbekannter Schritt: setzen, verlängern oder aufheben.']);
        }
        $problems = [];
        $clean = [];
        $date = function (string $key, bool $required) use ($payload, &$problems, &$clean): void {
            $value = $payload[$key] ?? null;
            if ($value === null || $value === '') {
                if ($required) {
                    $problems[] = 'Das Datum der Überprüfung fehlt.';
                }

                return;
            }
            $parsed = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $problems[] = 'Ein Datum hat die Form JJJJ-MM-TT.';

                return;
            }
            $clean[$key] = $value;
        };
        if ($step === self::PLACE) {
            $case = is_string($payload['case_ref'] ?? null) ? trim($payload['case_ref']) : '';
            if (preg_match(SecurityHolds::CASE_PATTERN, $case) !== 1) {
                $problems[] = 'Die Geschäftsnummer besteht aus Buchstaben, Ziffern, Punkt, Strich und Schrägstrich (höchstens 100 Zeichen, keine Namen).';
            }
            $kind = $payload['kind'] ?? null;
            if (! is_string($kind) || ! in_array($kind, SecurityHolds::KINDS, true)) {
                $problems[] = 'Der Anlass ist Vorfall, Gesuch oder Verfahren.';
            }
            $clean += ['case_ref' => $case, 'kind' => $kind];
            $actorId = $payload['actor_id'] ?? null;
            $target = $payload['target'] ?? null;
            if (is_string($actorId) && $actorId !== '' && $ident) {
                // mit Ident die Kennung aus Ident zeichengenau (HI3, P1): ohne Leerzeichen und `@`, keine Namen
                if (strlen($actorId) > 255 || preg_match('/[@\s]/', $actorId) === 1) {
                    $problems[] = 'Die handelnde Person wird mit ihrer Kennung aus Ident genannt (ohne Leerzeichen und @).';
                } elseif (Str::isUuid($actorId) && $actorId !== strtolower($actorId)) {
                    // eine UUID steht im Protokoll in Kleinschrift; in anderer Schreibweise träfe der Halt die Einträge nicht (S2)
                    $problems[] = 'Eine Kennung in Form einer UUID wird in Kleinbuchstaben genannt.';
                }
                $clean['actor_id'] = $actorId;
            } elseif (is_string($actorId) && $actorId !== '') {
                if (! Str::isUuid($actorId)) {
                    $problems[] = 'Die handelnde Person braucht eine UUID.';
                }
                $clean['actor_id'] = strtolower($actorId);
            } elseif (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null)
                && preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $target['type']) === 1 && $target['id'] !== '' && strlen($target['id']) <= 255 && preg_match('/[@\s]/', $target['id']) !== 1) {
                $clean['target'] = ['type' => $target['type'], 'id' => strtolower($target['id'])];
                if ($target['type'] === SecurityLogReader::RECORD && ! Str::isUuid($target['id']) && ! Str::isUlid($target['id'])) {
                    $problems[] = 'Ein Datensatz wird mit seiner internen Referenz genannt (UUID oder ULID).';
                }
            } else {
                $problems[] = 'Die Auswahl fehlt: eine handelnde Person oder ein Ziel mit Art und ID. Einen Halt für die ganze Organisation gibt es nicht.';
            }
            $date('from', false);
            $date('to', false);
            $date('review_on', true);
        } else {
            $holdId = $payload['hold_id'] ?? null;
            $known = is_string($holdId) && Str::isUuid($holdId)
                && DB::table(SecurityHolds::TABLE)->where('id', strtolower($holdId))->where('organization_id', $organizationId)->whereNull('released_at')->exists();
            if (! $known) {
                throw new AssignmentRefused(['Der Halt ist unbekannt oder bereits aufgehoben.']);
            }
            $clean['hold_id'] = strtolower((string) $holdId);
            if ($step === self::EXTEND) {
                $date('review_on', true);
            }
        }
        if (isset($clean['review_on']) && is_string($clean['review_on'])) {
            $today = CarbonImmutable::now('UTC')->startOfDay();
            $review = CarbonImmutable::parse($clean['review_on'], 'UTC');
            if ($review <= $today || $review > $today->addYear()) {
                $problems[] = 'Das Datum der Überprüfung liegt in der Zukunft und höchstens ein Jahr voraus.';
            }
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        return $clean;
    }

    /**
     * @return array{id: string, step: string, hold_id: string|null, requested_by: string, payload: array<array-key, mixed>}
     */
    private static function open(string $organizationId, string $requestId): array
    {
        $row = Str::isUuid($requestId)
            ? DB::table(self::TABLE)->where('id', strtolower($requestId))->where('organization_id', $organizationId)->where('state', 'open')->first()
            : null;
        if ($row === null) {
            throw new AssignmentRefused(['Der Antrag ist unbekannt oder bereits entschieden.']);
        }

        return self::fromRow($row);
    }

    /** @return array{id: string, step: string, hold_id: string|null, requested_by: string, payload: array<array-key, mixed>} */
    private static function fromRow(stdClass $row): array
    {
        return [
            'id' => (string) $row->id, 'step' => (string) $row->step, 'hold_id' => is_string($row->security_hold_id) ? $row->security_hold_id : null,
            'requested_by' => is_string($row->requested_by_id) ? $row->requested_by_id : '', 'payload' => self::decode($row->payload),
        ];
    }

    private static function decide(string $requestId, string $state, string $by, ?string $holdId): void
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $changed = DB::table(self::TABLE)->where('id', $requestId)->where('state', 'open')->update([
            'state' => $state, 'payload' => null, 'decided_by_id' => $by, 'decided_at' => $now, 'security_hold_id' => $holdId, 'updated_at' => $now,
        ]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Der Antrag ist inzwischen entschieden.');
        }
    }

    private static function extended(string $organizationId, string $holdId, string $reviewOn, Actor $actor): string
    {
        SecurityHolds::extend($organizationId, $holdId, new DateTimeImmutable($reviewOn.'T00:00:00Z'), $actor);

        return $holdId;
    }

    private static function released(string $organizationId, string $holdId, Actor $actor): string
    {
        SecurityHolds::release($organizationId, $holdId, $actor);

        return $holdId;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array{actor_id?: string, account_id?: string, target?: array{type: string, id: string}, from?: DateTimeImmutable, to?: DateTimeImmutable}
     */
    private static function select(array $payload): array
    {
        $select = [];
        if (is_string($payload['actor_id'] ?? null)) {
            $select['actor_id'] = $payload['actor_id'];
            // Konto und Kennung einer verknüpften Person gehören zusammen, auch bei einem Antrag aus einer lokalen Sitzung (#478)
            $account = self::accountOf($payload['actor_id']);
            $subject = $account === null ? self::subjectOf($payload['actor_id']) : null;
            if ($account !== null) {
                $select['account_id'] = $account;
            } elseif ($subject !== null) {
                $select = ['actor_id' => $subject, 'account_id' => $payload['actor_id']];   // gewählt war das Konto im Modul
            }
        }
        $target = $payload['target'] ?? null;
        if (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null)) {
            $select['target'] = ['type' => $target['type'], 'id' => $target['id']];
        }
        if (is_string($payload['from'] ?? null)) {
            $select['from'] = new DateTimeImmutable($payload['from'].'T00:00:00Z');
        }
        if (is_string($payload['to'] ?? null)) {
            $select['to'] = new DateTimeImmutable($payload['to'].'T23:59:59Z');
        }

        return $select;
    }

    /** @param  array<array-key, mixed>  $payload */
    private static function text(array $payload, string $key): string
    {
        return is_string($payload[$key] ?? null) ? $payload[$key] : '';
    }

    /** @return array<array-key, mixed> */
    private static function decode(mixed $payload): array
    {
        $decoded = is_string($payload) ? json_decode($payload, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{type: string, id: string}|null */
    private static function target(string $requestId): ?array
    {
        return Str::isUuid($requestId) ? ['type' => SecurityHolds::REQUEST_TARGET, 'id' => strtolower($requestId)] : null;
    }

    /**
     * Wer handelt, mit dem Recht `access.audit.hold` für die ganze Organisation. Lokal die Konto-ID; mit Ident der Claim
     * der Anfrage ({@see ClaimAuthority}), für Schritte mit frischem zweitem Faktor, für die Übersicht mit zweitem
     * Faktor bei der Anmeldung (HI7, P6). Das vierte Element ist mit Ident der Merker für den Antrag, lokal null.
     *
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string, 3: array{assignment: string, role: string, version: string, until: string|null}|null}
     */
    private static function authorize(string $organizationId, string|RoleClaim $by, string $action, ?array $target): array
    {
        if (! SecurityLog::installed() || ! self::installed()) {
            throw new LogicException('Halt: Sicherheitsprotokoll oder Tabellen fehlen (php artisan vendor:publish --tag=eduksx-security-migrations).');
        }
        if ($by instanceof RoleClaim) {
            return self::authorizeClaim($organizationId, $by, $action, $target);
        }
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Halt: Mit Ident nimmt der Baustein nur den geprüften Claim der Anfrage (RoleClaim), keine Konto-ID.');
        }
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1
            || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        if (! self::holds($organizationId, $by)) {
            SecurityLog::step($action, $target, 'denied', $organizationId, self::by($by), null, $actor);
            throw new AssignmentRefused(['Für diesen Schritt fehlt das Recht für die ganze Organisation (R26).']);
        }

        return [$organizationId, $actor, $by, null];
    }

    /**
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string, 3: array{assignment: string, role: string, version: string, until: string|null}}
     */
    private static function authorizeClaim(string $organizationId, RoleClaim $claim, string $action, ?array $target): array
    {
        if (! ClaimAuthority::identMode()) {
            throw new LogicException('Halt: Ein Claim gilt nur im Betrieb mit Ident; lokal die Konto-ID übergeben.');
        }
        if (! Str::isUuid($organizationId)) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);
        $by = $claim->subject;
        $actor = new Actor('user', ClaimAuthority::uuidOrNull($by));
        $entry = ClaimAuthority::usable($claim, $organizationId) ? ClaimAuthority::templateEntry($claim, AccessAdministration::AUDIT_HOLD) : null;
        if ($entry === null) {
            SecurityLog::step($action, $target, 'denied', $organizationId, self::by($by), null, $actor);
            throw new AssignmentRefused(['Für diesen Schritt fehlt das Recht für die ganze Organisation (R26), oder der Stand der Rechte ist nicht aktuell.']);
        }
        $overview = $action === 'access.audit.holds_viewed';
        if ($overview ? ! $claim->secondFactor : ! $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC'))) {
            SecurityLog::step($action, $target, 'failed', $organizationId, [...self::by($by), 'step_up' => false], null, $actor);
            throw new AssignmentRefused(['Dafür ist eine frische Bestätigung mit dem zweiten Faktor nötig.']);
        }

        return [$organizationId, $actor, $by, ClaimAuthority::mark($claim, $entry)];
    }

    /**
     * Schulpräsidium (HI6, E26): lokal Zuweisung `board.president` für die ganze Organisation, nicht delegiert, mit
     * `access.approvals.approve`; mit Ident der Eintrag nach {@see ClaimAuthority::president()}. Wer selbst
     * `access.audit.hold` hat, bestätigt als zweite Person, nicht auf diesem Weg. Das vierte Element: mit Ident?
     *
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string, 3: bool}
     */
    private static function authority(string $organizationId, string|RoleClaim $by, string $action, ?array $target, ?Request $request, bool $step): array
    {
        if (! SecurityLog::installed() || ! self::installed()) {
            throw new LogicException('Halt: Sicherheitsprotokoll oder Tabellen fehlen (php artisan vendor:publish --tag=eduksx-security-migrations).');
        }
        $ident = $by instanceof RoleClaim;
        $subject = $by instanceof RoleClaim ? $by->subject : $by;
        $valid = $subject !== '' && $subject !== 'system' && strlen($subject) <= 255 && preg_match('/[@\s]/', $subject) !== 1;
        if (! Str::isUuid($organizationId) || ! $valid || ($ident ? ! ClaimAuthority::identMode() : ! AccessState::enabled() || ! AccessState::local())) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);
        $actor = new Actor('user', $ident ? ClaimAuthority::uuidOrNull($subject) : (Str::isUuid($subject) ? $subject : null));
        $details = ['authority' => true, ...self::by($subject)];
        if ($by instanceof RoleClaim) {
            $president = ClaimAuthority::usable($by, $organizationId) && ClaimAuthority::president($by) !== null;
            $ownRight = $president && ClaimAuthority::templateEntry($by, AccessAdministration::AUDIT_HOLD) !== null;
            $fresh = $step ? $by->hasFreshSecondFactor(CarbonImmutable::now('UTC')) : $by->secondFactor;
        } else {
            $president = ApprovingAuthority::is($organizationId, $subject);
            $ownRight = $president && self::holds($organizationId, $subject);
            $fresh = ! $step || ($request !== null && $request->user() !== null && (string) $request->user()->getAuthIdentifier() === $subject && StepUp::isFresh($request));
        }
        if (! $president || $ownRight) {
            SecurityLog::step($action, $target, 'denied', $organizationId, $details, null, $actor);
            throw new AssignmentRefused([$ownRight
                ? 'Mit dem Recht für den Halt bestätigt das Schulpräsidium als zweite Person.'
                : 'Das kann nur das Schulpräsidium für die ganze Organisation.']);
        }
        if (! $fresh) {
            SecurityLog::step($action, $target, 'failed', $organizationId, [...$details, 'step_up' => false], null, $actor);
            throw new AssignmentRefused(['Dafür ist eine frische Bestätigung mit dem zweiten Faktor nötig.']);
        }

        return [$organizationId, $actor, $subject, $ident];
    }

    /** Hat ausser der antragstellenden Person jemand das Recht für die ganze Organisation (lokal)? Im Zweifel ja. */
    private static function othersHold(string $organizationId, string $requester): bool
    {
        foreach (Assignments::holders($organizationId, self::holdRoles()) as $holder) {
            if (! self::same($holder['subject'], $requester, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Funktionsrollen, die das Recht nach der festen Vorlage haben (E27).
     *
     * @return list<string>
     */
    private static function holdRoles(): array
    {
        return array_values(array_filter(AccessAdministration::roles(), fn (string $role): bool => AccessAdministration::grants($role, AccessAdministration::AUDIT_HOLD)));
    }

    /** Dieselbe Person? Mit Ident zeichengenau (HI3), lokal ohne Unterschied der Schreibweise. */
    private static function same(string $a, string $b, bool $ident): bool
    {
        return $a !== '' && ($ident ? $a === $b : strtolower($a) === strtolower($b));
    }

    /** Hat das Konto das Recht für die ganze Organisation? */
    private static function holds(string $organizationId, string $account): bool
    {
        $whole = new Assignment(Assignment::PERSON, $account, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));

        return GrantAuthority::problems(AccessAdministration::AUDIT_HOLD, Assignments::own($organizationId, $account), $whole, Module::key()) === [];
    }

    /** @return array<string, string> */
    private static function by(string $by): array
    {
        return ClaimAuthority::uuidOrNull($by) !== null ? [] : ['by' => $by];
    }
}
