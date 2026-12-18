<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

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
 * Nur im lokalen Betrieb; mit Ident prüft das Modul das Recht über {@see AccessCheck} und ruft {@see SecurityHolds}.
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
    public static function request(string $organizationId, string $by, string $step, array $payload): string
    {
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, 'access.audit.hold_requested', null);
        $clean = self::clean($organizationId, $step, $payload);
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
    public static function confirm(string $organizationId, string $requestId, string $by): string
    {
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, 'access.audit.hold_confirmed', self::target($requestId));
        $request = self::open($organizationId, $requestId);
        if ($request['requested_by'] === $by) {
            SecurityLog::step('access.audit.hold_confirmed', self::target($request['id']), 'denied', $organizationId, self::by($by), null, $actor);
            throw new AssignmentRefused(['Den eigenen Antrag bestätigt eine zweite Person (E76).']);
        }
        if ($request['requested_by'] === '' || ! self::holds($organizationId, $request['requested_by'])) {
            // die antragstellende Person hat das Recht nicht mehr (oder ist vergessen): ablehnen und neu beantragen
            SecurityLog::step('access.audit.hold_confirmed', self::target($request['id']), 'denied', $organizationId, [...self::by($by), 'requester' => false], null, $actor);
            throw new AssignmentRefused(['Die antragstellende Person hat das Recht nicht mehr. Den Antrag ablehnen und neu stellen.']);
        }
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
        SecurityLog::step('access.audit.hold_confirmed', self::target($request['id']), 'ok', $organizationId, [...self::by($by), 'step' => $request['step'], 'hold' => $holdId], null, $actor);

        return $holdId;
    }

    /**
     * Antrag ablehnen oder, als antragstellende Person, zurückziehen.
     *
     * @throws AssignmentRefused ohne das Recht oder bei unbekanntem Antrag
     */
    public static function reject(string $organizationId, string $requestId, string $by): void
    {
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, 'access.audit.hold_rejected', self::target($requestId));
        $request = self::open($organizationId, $requestId);
        self::decide($request['id'], 'rejected', $by, $request['hold_id']);
        // ein abgelehnter Antrag hat nichts bewirkt: Seine Einträge folgen ab jetzt der Grundfrist (DB-E25)
        SecurityRetention::end(['type' => SecurityHolds::REQUEST_TARGET, 'id' => $request['id']]);
        SecurityLog::step('access.audit.hold_rejected', self::target($request['id']), 'ok', $organizationId,
            [...self::by($by), 'step' => $request['step'], 'withdrawn' => $request['requested_by'] === $by], null, $actor);
    }

    /**
     * Laufende Halte und offene Anträge der Organisation.
     *
     * @return array{holds: list<array{id: string, kind: string, case_ref: string, review_on: string, entries: int, overdue: bool, pending: bool}>, requests: list<array{id: string, step: string, hold_id: string|null, case_ref: string|null, kind: string|null, review_on: string|null, selection: string|null, requested_at: string, own: bool}>}
     *
     * @throws AssignmentRefused ohne das Recht
     */
    public static function overview(string $organizationId, string $by): array
    {
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, 'access.audit.holds_viewed', null);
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
                'requested_at' => str_replace(' ', 'T', substr((string) $row->created_at, 0, 19)).'Z', 'own' => $row->requested_by_id === $by,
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
     * entschiedenen Anträgen das Konto als antragstellende und entscheidende Person entfernen.
     *
     * @return int Anzahl der verworfenen und bereinigten Anträge
     */
    public static function forget(string $accountId): int
    {
        $id = strtolower($accountId);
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
                if (is_string($value) && strtolower($value) === $id) {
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
    private static function clean(string $organizationId, string $step, array $payload): array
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
            if (is_string($actorId) && $actorId !== '') {
                if (! Str::isUuid($actorId)) {
                    $problems[] = 'Die handelnde Person braucht eine UUID.';
                }
                $clean['actor_id'] = strtolower($actorId);
            } elseif (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null)
                && preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $target['type']) === 1 && $target['id'] !== '' && strlen($target['id']) <= 255 && preg_match('/[@\s]/', $target['id']) !== 1) {
                $clean['target'] = ['type' => $target['type'], 'id' => strtolower($target['id'])];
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
     * @return array{actor_id?: string, target?: array{type: string, id: string}, from?: DateTimeImmutable, to?: DateTimeImmutable}
     */
    private static function select(array $payload): array
    {
        $select = [];
        if (is_string($payload['actor_id'] ?? null)) {
            $select['actor_id'] = $payload['actor_id'];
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
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string}
     */
    private static function authorize(string $organizationId, string $by, string $action, ?array $target): array
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Halt: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; mit Ident prüft das Modul das Recht selbst.');
        }
        if (! SecurityLog::installed() || ! self::installed()) {
            throw new LogicException('Halt: Sicherheitsprotokoll oder Tabellen fehlen (php artisan vendor:publish --tag=eduksx-security-migrations).');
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

        return [$organizationId, $actor, $by];
    }

    /** Hat das Konto das Recht für die ganze Organisation? */
    private static function holds(string $organizationId, string $account): bool
    {
        $whole = new Assignment(Assignment::PERSON, $account, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));

        return GrantAuthority::problems(AccessAdministration::AUDIT_HOLD, Assignments::effective($organizationId, $account), $whole, Module::key()) === [];
    }

    /** @return array<string, string> */
    private static function by(string $by): array
    {
        return Str::isUuid($by) ? [] : ['by' => $by];
    }
}
