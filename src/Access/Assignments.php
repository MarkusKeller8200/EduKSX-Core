<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Lokale Zuweisungen für Module ohne Ident (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», «Rechte der
 * Rechteverwaltung», «Funktionstrennung»; Etappe 2b, #156): erfassen, genehmigen, ablehnen, sperren, entsperren und
 * entziehen. Die Regeln kommen aus {@see AssignmentRules}; hier kommt der Bestand dazu.
 *
 *     $id = Assignments::request($assignment, $vergibt, $sensibel);   // wirksam oder Antrag, je nach Vier-Augen
 *     Assignments::approve($id, $zweitePerson);                       // nie die antragstellende oder begünstigte Person
 *     Assignments::suspend($id, $wer);                                // sofort, steht im Sperrstand (R37)
 *     Assignments::review($id, $zweitePerson);                        // zum Schuljahreswechsel bestätigt (E28)
 *     Assignments::effective($organizationId, $konto);                // was jetzt gilt: ID → Assignment
 *
 * Regeln:
 *
 * - Eine Zuweisung an die eigene Person, jede sensible Zuweisung (E43) und jede Zuweisung an ein Servicekonto wird
 *   als Antrag gespeichert und erst mit der Genehmigung einer unabhängigen zweiten Person wirksam (E36, R32, E67).
 * - Funktionstrennung (E47) wird bei der Erfassung und nochmals bei der Genehmigung gegen den Bestand geprüft.
 * - Die letzte wirksame `org_admin`-Zuweisung einer Organisation lässt sich nicht entziehen (E37), aber sofort
 *   sperren; die Sperre wird gemeldet (E69).
 * - Sperren, Entsperren und Entziehen stehen sofort im lokalen Sperrstand ({@see AccessState}); entsperren darf nie
 *   die begünstigte Person.
 * - Jeder Schritt steht im Sicherheitsprotokoll, sofern es eingerichtet ist: nur Zuweisungs-ID und Schritt.
 * - Jeder Schritt braucht das passende Recht der Rechteverwaltung und die Befugnis für Organisation und
 *   Geltungsbereich ({@see GrantAuthority}, R26): erfassen `access.assignments.create`, genehmigen und fremde Anträge
 *   ablehnen `access.approvals.approve`, sperren und entsperren `access.assignments.suspend`, entziehen
 *   `access.assignments.revoke`. Den ersten Organisations-Admin setzt installFirstAdmin() (E25).
 *
 * - Unbefristete Zuweisungen werden zum Schuljahreswechsel bestätigt (review(), R9); was offen bleibt, sperrt
 *   {@see AssignmentReview} (E28). Rollen und Konten sperrt {@see AccessLocks}.
 *
 * - Sensibel ist eine Zuweisung auch, wenn die Zuordnung des eigenen Moduls ihrer Rolle ein Recht mit `sensitive`
 *   oder `approval` gibt (E43); das leitet der Core aus dem Manifest ab.
 * - Eine Delegation erfasst die Inhaberin bzw. der Inhaber mit delegate(); sie gilt erst nach der Bestätigung einer
 *   zweiten Person mit `access.delegations.manage` und endet mit der Quellzuweisung (R36, E73).
 *
 * Gilt im lokalen Betrieb (`eduksx.access_state.local`) und, wenn eingeschaltet, neben Ident (E108): dann nur für
 * Konten und Organisationen nach {@see LocalStanding}. Ruhende Zuweisungen ({@see DormantAssignments}) wirken nicht,
 * zählen nirgends mit und kommen nur als neue Vergabe zurück (reinstate()). Tabelle:
 * `php artisan vendor:publish --tag=eduksx-access-assignment-migrations`.
 *
 * @experimental
 */
final class Assignments
{
    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    public const SUSPENDED = 'suspended';

    public const REVOKED = 'revoked';

    /** So viele Tage zeigt der Inspektor entzogene und abgelaufene Zuweisungen noch. */
    public const OVERVIEW_DAYS = 90;

    /** Nach so vielen Tagen verfällt ein offener Antrag; ebenso lange bleibt er danach noch stehen (#678, KONZEPT-ADMINSEITEN E2-3). */
    public const REQUEST_DAYS = 30;

    public const ORG_ADMIN = 'org_admin';

    public const PRESIDENT = 'board.president';

    private const TABLE = 'access_assignments';

    private const SYSTEM = 'system';

    private const LED = 'Diese Organisation führt EduKSX-Ident; Rollen werden dort vergeben (MX9).';

    private const EMERGENCY = 'Ein Notfallkonto erhält keine Zuweisung; es wirkt nur mit der festen Rolle der Notfallkonten (MX10).';

    private const NOT_LOCAL = 'Dieses Konto erhält hier keine lokale Rolle; seine Rollen kommen aus EduKSX-Ident (MX5, MX8).';

    private const DORMANT = 'Die Zuweisung ruht. Sie lässt sich nur entziehen oder neu vergeben (MX6).';

    private const NOT_ALLOWED = 'Für diesen Schritt fehlt das Recht oder die Befugnis für diese Organisation und diesen Geltungsbereich (R26).';

    /**
     * Zuweisung erfassen. Zulässig und ohne zweite Person erlaubt: sofort wirksam. Braucht sie eine zweite Person:
     * als Antrag gespeichert.
     *
     * @param  string  $grantor  Konto, das die Zuweisung erfasst (stabile Referenz)
     * @param  bool  $sensitive  Sensibel wegen der Zuordnung eines anderen Moduls (E43). Ob die Zuordnung des eigenen Moduls
     *                           ein Recht mit `sensitive` oder `approval` gibt, prüft der Core selbst; Servicekonten
     *                           gelten immer als sensibel
     * @return string ID der Zuweisung; ihren Zustand liefert state()
     *
     * @throws AssignmentRefused
     */
    public static function request(Assignment $assignment, string $grantor, bool $sensitive = false): string
    {
        self::assertWritable();
        LocalStanding::assertNotPaused();
        $sensitive = $sensitive || $assignment->actor !== Assignment::PERSON || AssignmentRules::sensitive($assignment, self::manifest($assignment->organizationId));
        $problems = [...AssignmentRules::problems($assignment, self::parentsFor($assignment->organizationId, [$assignment->functionRole])), ...self::idProblems($grantor)];
        if ($assignment->delegatedFrom !== null) {
            $problems[] = 'Eine Delegation erfasst die Inhaberin bzw. der Inhaber selbst (delegate()).';
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems, AssignmentRules::reason($assignment, $problems, self::parentsFor($assignment->organizationId, [$assignment->functionRole])));
        }
        $organizationId = strtolower($assignment->organizationId);

        return DB::transaction(function () use ($assignment, $grantor, $sensitive, $organizationId): string {
            AccessState::hold($organizationId);
            self::authorize($grantor, AccessAdministration::ASSIGNMENTS_CREATE, $assignment);
            self::assertAssignable($assignment);
            self::assertRoleOpen($assignment);
            if (SupplementaryRoles::isBase($assignment->functionRole)) {
                self::endUnsupported($organizationId, $assignment->subject, self::SYSTEM);   // eine beendete Zusatzrolle lebt mit der neuen Grundrolle nicht auf
            }
            if (SupplementaryRoles::is($assignment->functionRole) && self::same($grantor, $assignment->subject)) {
                throw new AssignmentRefused(['Eine Zusatzrolle beantragt niemand für sich selbst (E133).'], StepReason::OwnAccount);
            }
            self::assertSupported($assignment);
            $held = self::heldRoles($organizationId, $assignment->subject, null);
            $problems = self::combination($assignment, $held);
            if ($problems !== []) {
                throw new AssignmentRefused($problems, StepReason::Combination);
            }
            $state = AssignmentRules::grantProblems($assignment, self::same($grantor, $assignment->subject) ? $assignment->subject : $grantor, null, $sensitive) === [] ? self::ACTIVE : self::REQUESTED;
            $id = self::insert($assignment, $grantor, $state, $sensitive);
            self::log($state === self::ACTIVE ? 'access.assignment.granted' : 'access.assignment.requested', $organizationId, $id, $grantor);

            return $id;
        });
    }

    /**
     * Eigene wirksame Zuweisung für eine befristete Zeit an eine andere Person delegieren (E30, R36, R7; E73). Die
     * Delegation trägt dieselbe Funktionsrolle und dieselben Geltungsbereiche, liegt in der Laufzeit der Quelle und
     * gibt nur die delegierbaren Rechte weiter. Sie ist immer ein Antrag: wirksam wird sie erst, wenn eine zweite
     * Person mit `access.delegations.manage` sie mit approve() bestätigt. Eine Delegation lässt sich nicht
     * weiterdelegieren.
     *
     * @param  string  $sourceId  Eigene Zuweisung, die delegiert wird
     * @param  string  $to  Konto, das vertritt (stabile Referenz)
     * @param  string  $by  Inhaberin bzw. Inhaber der Quellzuweisung
     * @return string ID der Delegation
     *
     * @throws AssignmentRefused
     */
    public static function delegate(string $sourceId, string $to, DateTimeImmutable $from, DateTimeImmutable $until, string $by): string
    {
        self::assertWritable();
        LocalStanding::assertNotPaused();
        $problems = self::idProblems($by);
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        return DB::transaction(function () use ($sourceId, $to, $from, $until, $by): string {
            $row = Str::isUuid($sourceId) ? DB::table(self::TABLE)->where('id', strtolower($sourceId))->lockForUpdate()->first() : null;
            $source = $row !== null ? self::assignment($row) : null;
            // nur die eigene, jetzt wirksame Zuweisung; nach aussen dieselbe Meldung, ob es sie gibt oder nicht
            if ($row === null || $source->subject !== $by || $source->actor !== Assignment::PERSON
                || ! isset(self::own($source->organizationId, $by)[(string) $row->id])) {
                throw new AssignmentRefused(['Delegieren lässt sich nur eine eigene, jetzt wirksame Zuweisung (R7).']);
            }
            if ($source->delegatedFrom !== null) {
                throw new AssignmentRefused(['Eine Delegation lässt sich nicht weiterdelegieren (R36).']);
            }
            if ($to === $by) {
                throw new AssignmentRefused(['Niemand delegiert an sich selbst.']);
            }
            AccessState::hold($source->organizationId);
            $delegation = new Assignment(Assignment::PERSON, $to, $source->organizationId, $source->functionRole, [], $source->scopes,
                $from, $until, $source->basis, null, (string) $row->id);
            self::assertAssignable($delegation);
            self::assertRoleOpen($delegation);
            $problems = AssignmentRules::problems($delegation);
            if ($from < $source->validFrom || ($source->validUntil !== null && $until > $source->validUntil)) {
                $problems[] = 'Die Delegation liegt innerhalb der Laufzeit der eigenen Zuweisung (R7).';
            }
            if ($until <= self::now()) {
                $problems[] = 'Das Ende der Delegation liegt in der Vergangenheit.';
            }
            if (! AssignmentRules::delegable($delegation, self::manifest($source->organizationId))) {
                $problems[] = 'Diese Rolle gibt in diesem Modul kein delegierbares Recht (R36).';
            }
            $problems = [...$problems, ...self::combination($delegation, self::heldRoles($source->organizationId, $to, null))];
            if ($problems !== []) {
                throw new AssignmentRefused($problems);
            }
            $id = self::insert($delegation, $by, self::REQUESTED, AssignmentRules::sensitive($delegation, self::manifest($source->organizationId)));
            self::log('access.delegation.requested', $source->organizationId, $id, $by);

            return $id;
        });
    }

    /**
     * Antrag genehmigen: nur eine unabhängige zweite Person (R32, E26). Die Zuweisung wird wirksam. Eine Delegation
     * bestätigt, wer `access.delegations.manage` hat; ist sie sensibel, braucht es zusätzlich
     * `access.approvals.approve` (E30, E73). Die Quellzuweisung muss dann noch wirksam sein.
     *
     * @throws AssignmentRefused
     */
    public static function approve(string $id, string $approver, ?int $version = null): void
    {
        self::change($id, $approver, function (stdClass $row, Assignment $assignment) use ($approver): array {
            if ($row->state !== self::REQUESTED) {
                throw new AssignmentRefused(['Der Antrag ist nicht mehr offen.'], StepReason::NotPossible);
            }
            if (self::lapsed($row)) {
                throw new AssignmentRefused(['Der Antrag ist nach '.self::REQUEST_DAYS.' Tagen verfallen. Bitte den Antrag neu stellen.'], StepReason::NotPossible);
            }
            if ($assignment->validUntil !== null && $assignment->validUntil <= self::now()) {
                throw new AssignmentRefused(['Die beantragte Gültigkeit ist abgelaufen. Bitte den Antrag neu stellen.'], StepReason::NotPossible);
            }
            // ein Antrag aus der Zeit vor der Regel wird nicht ohne Enddatum wirksam (F125)
            if ($assignment->validUntil === null && AssignmentRules::expiryRequired($assignment, self::parentsFor((string) $row->organization_id, [$assignment->functionRole]))) {
                throw new AssignmentRefused(['Diese Zuweisung braucht ein Enddatum (R9). Bitte den Antrag neu stellen.'], StepReason::ExpiryRequired);
            }
            self::assertAssignable($assignment);
            self::assertRoleOpen($assignment);
            if ($assignment->delegatedFrom !== null) {
                self::authorize($approver, AccessAdministration::DELEGATIONS_MANAGE, $assignment);
                if (! self::sourceEffective($assignment, self::now())) {
                    throw new AssignmentRefused(['Die Quellzuweisung der Delegation ist nicht mehr wirksam.'], StepReason::NotPossible);
                }
            }
            if ($assignment->delegatedFrom === null || (bool) $row->sensitive) {
                self::authorize($approver, AccessAdministration::APPROVALS_APPROVE, $assignment);
            }
            self::assertSupported($assignment);
            $second = $approver;
            foreach ([(string) $row->requested_by_id, $assignment->subject, $assignment->substituteFor] as $party) {
                $second = $party !== null && self::same($approver, $party) ? $party : $second;
            }
            $independent = AssignmentRules::grantProblems($assignment, (string) $row->requested_by_id, $second, (bool) $row->sensitive);
            $problems = [
                ...$independent,
                ...self::combination($assignment, self::heldRoles((string) $row->organization_id, $assignment->subject, (string) $row->id)),
            ];
            if ($problems !== []) {
                throw new AssignmentRefused($problems, match (true) {
                    $independent === [] => StepReason::Combination,
                    self::same($approver, $assignment->subject) => StepReason::OwnAccount,
                    default => StepReason::SecondPerson,
                });
            }

            return ['state' => self::ACTIVE, 'decided_by_id' => $approver, 'decided_at' => self::now()];
        }, self::isDelegation($id) ? 'access.delegation.approved' : 'access.assignment.approved', $version);
    }

    /**
     * Antrag ablehnen oder zurückziehen. Zurückziehen darf auch die antragstellende Person; die begünstigte Person
     * lehnt einen fremden Antrag für sich ebenfalls ab (niemand muss eine Rolle annehmen).
     *
     * @throws AssignmentRefused
     */
    public static function reject(string $id, string $by, ?int $version = null): void
    {
        self::change($id, $by, function (stdClass $row, Assignment $assignment) use ($by): array {
            if ($row->state !== self::REQUESTED) {
                throw new AssignmentRefused(['Der Antrag ist nicht mehr offen.'], StepReason::NotPossible);
            }
            if ($by !== $row->requested_by_id && $by !== $assignment->subject) {
                self::authorize($by, $assignment->delegatedFrom !== null ? AccessAdministration::DELEGATIONS_MANAGE : AccessAdministration::APPROVALS_APPROVE, $assignment);
            }

            return ['state' => self::REJECTED, 'decided_by_id' => $by, 'decided_at' => self::now()];
        }, 'access.assignment.rejected', $version);
    }

    /**
     * Wirksame Zuweisung sofort sperren (R37). Sie bleibt bestehen und lässt sich kontrolliert entsperren. Auch die
     * letzte wirksame Zuweisung des Organisations-Admins lässt sich sperren (E69): Das steht eigens im
     * Sicherheitsprotokoll und löst {@see LastOrgAdminSuspended} aus, damit das Modul die Meldung verschickt.
     *
     * @throws AssignmentRefused
     */
    public static function suspend(string $id, string $by, ?int $version = null): void
    {
        $last = false;
        self::change($id, $by, function (stdClass $row, Assignment $assignment) use (&$last, $by): array {
            if ($row->state !== self::ACTIVE) {
                throw new AssignmentRefused(['Nur eine wirksame Zuweisung lässt sich sperren.'], StepReason::NotPossible);
            }
            self::authorize($by, AccessAdministration::ASSIGNMENTS_SUSPEND, $assignment);
            $last = $assignment->functionRole === self::ORG_ADMIN && $assignment->validAt(self::now())
                && self::otherAdmins((string) $row->organization_id, (string) $row->id) === 0;
            AccessState::record((string) $row->organization_id, AccessState::ASSIGNMENT, 'locked', (string) $row->id);
            if ($last) {
                self::log('access.assignment.last_admin_suspended', (string) $row->organization_id, (string) $row->id, self::SYSTEM);
            }

            return ['state' => self::SUSPENDED];
        }, 'access.assignment.suspended', $version);
        if ($last) {
            $assignment = self::find($id);
            if ($assignment !== null) {
                LastOrgAdminSuspended::dispatch(strtolower($assignment->organizationId), strtolower($id));
            }
        }
    }

    /**
     * Sperre aufheben: nie durch die begünstigte Person (R37 «Reaktivierung ist kontrolliert», R32). Die Sperre eines
     * Organisations-Admins hebt auch das Schulpräsidium auf (E72).
     *
     * @throws AssignmentRefused
     */
    public static function resume(string $id, string $by, ?int $version = null): void
    {
        self::change($id, $by, function (stdClass $row, Assignment $assignment) use ($by): array {
            if ($row->state !== self::SUSPENDED) {
                throw new AssignmentRefused(['Die Zuweisung ist nicht gesperrt.'], StepReason::NotPossible);
            }
            if (self::same($by, $assignment->subject)) {
                throw new AssignmentRefused(['Die eigene Sperre hebt niemand selbst auf (R32, R37).'], StepReason::OwnAccount);
            }
            if (! self::presidentFor($by, $assignment, (string) $row->id)) {
                self::authorize($by, AccessAdministration::ASSIGNMENTS_SUSPEND, $assignment);
            }
            self::assertAssignable($assignment);
            self::assertSupported($assignment);
            AccessState::record((string) $row->organization_id, AccessState::ASSIGNMENT, 'unlocked', (string) $row->id);

            // kontrolliert reaktiviert heisst auch überprüft (F28): sonst sperrt der nächste Lauf sie wieder
            return ['state' => self::ACTIVE, 'reviewed_at' => self::now(), 'resumed_at' => self::now()];
        }, 'access.assignment.resumed', $version);
    }

    /**
     * Zuweisung zum Schuljahreswechsel bestätigen (R9, E28): nie durch die begünstigte Person. Braucht
     * `access.reviews.manage`; die Zuweisung eines Organisations-Admins oder einer genehmigenden Stelle bestätigt
     * auch das Schulpräsidium (E48: lokal entscheidet das Schulpräsidium). Gilt für wirksame und gesperrte
     * Zuweisungen; eine gesperrte bleibt gesperrt, bis jemand sie entsperrt.
     *
     * @throws AssignmentRefused
     */
    public static function review(string $id, string $by, ?int $version = null): void
    {
        self::change($id, $by, function (stdClass $row, Assignment $assignment) use ($by): array {
            if (! in_array($row->state, [self::ACTIVE, self::SUSPENDED], true)) {
                throw new AssignmentRefused(['Nur eine wirksame oder gesperrte Zuweisung lässt sich bestätigen.'], StepReason::NotPossible);
            }
            if (self::same($by, $assignment->subject)) {
                throw new AssignmentRefused(['Die eigene Zuweisung bestätigt niemand selbst (R32).'], StepReason::OwnAccount);
            }
            if (! self::presidentFor($by, $assignment, (string) $row->id, ReviewCycle::APPROVING_ROLES)) {
                self::authorize($by, AccessAdministration::REVIEWS_MANAGE, $assignment);
            }

            return ['reviewed_at' => self::now()];
        }, 'access.assignment.reviewed', $version);
    }

    /**
     * Letzter Weg (E72): die Sperre eines Organisations-Admins (Zuweisung, Konto oder beides) auf schriftlichen Auftrag
     * der Schule aufheben, wenn die Organisation keinen wirksamen Organisations-Admin mehr hat. Für den Betrieb (Befehl `eduksx:admin-entsperren`),
     * nie aus der Anwendung; steht mit der Auftragsreferenz als Schritt des Systems im Sicherheitsprotokoll.
     *
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des Auftrags, keine Namen
     *
     * @throws AssignmentRefused
     */
    public static function resumeByOrder(string $id, string $reference): void
    {
        self::assertWritable();
        $reference = trim($reference);
        if (preg_match(RoleRequest::REFERENCE_PATTERN, $reference) !== 1) {
            throw new AssignmentRefused(['Bitte nur die Geschäfts- oder Beschlussnummer des Auftrags angeben (Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich; höchstens 50 Zeichen).']);
        }
        DB::transaction(function () use ($id, $reference): void {
            $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->lockForUpdate()->first() : null;
            $account = $row !== null && AccessState::isLockedHere((string) $row->organization_id, AccessState::ACCOUNT, (string) $row->subject, true);
            if ($row === null || $row->dormant_at !== null || $row->function_role !== self::ORG_ADMIN || ! in_array($row->state, [self::ACTIVE, self::SUSPENDED], true)
                || ($row->state === self::ACTIVE && ! $account)) {
                throw new AssignmentRefused(['Nur die gesperrte Zuweisung oder das gesperrte Konto eines Organisations-Admins lässt sich so entsperren.']);
            }
            if (self::otherAdmins((string) $row->organization_id, (string) $row->id) > 0) {
                throw new AssignmentRefused(['Die Organisation hat einen wirksamen Organisations-Admin; er oder die ISV hebt die Sperre auf.']);
            }
            self::assertAssignable(self::assignment($row));
            if ($account) {
                AccessState::record((string) $row->organization_id, AccessState::ACCOUNT, 'unlocked', (string) $row->subject);
            }
            if ($row->state === self::SUSPENDED) {
                AccessState::record((string) $row->organization_id, AccessState::ASSIGNMENT, 'unlocked', (string) $row->id);
            }
            $now = self::now();
            DB::table(self::TABLE)->where('id', $row->id)->update([
                ...($row->state === self::SUSPENDED ? ['resumed_at' => $now] : []),   // eine Sperre des Kontos allein setzt die Wartefrist nicht neu (MX22)
                'state' => self::ACTIVE, 'reviewed_at' => $now, 'updated_at' => $now, 'updated_by_id' => self::SYSTEM, 'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log('access.assignment.resumed_by_order', (string) $row->organization_id, (string) $row->id, self::SYSTEM, $reference);
        });
    }

    /**
     * Zuweisung endgültig entziehen (wirksam oder gesperrt); abhängige Delegationen enden mit ihr (R36). Nicht möglich für die letzte wirksame
     * `org_admin`-Zuweisung der Organisation (E37) und für die letzte Rolle der Schulverwaltung, solange das Konto
     * `governance.subject_access` hat (F13).
     *
     * @throws AssignmentRefused
     */
    public static function revoke(string $id, string $by, ?int $version = null): void
    {
        self::change($id, $by, function (stdClass $row, Assignment $assignment) use ($by): array {
            if (! in_array($row->state, [self::ACTIVE, self::SUSPENDED], true)) {
                throw new AssignmentRefused(['Nur eine wirksame oder gesperrte Zuweisung lässt sich entziehen.'], StepReason::NotPossible);
            }
            // die eigene Delegation beendet die Inhaberin bzw. der Inhaber selbst; sonst braucht es das Recht
            if ($assignment->delegatedFrom === null || $by !== $row->requested_by_id) {
                self::authorize($by, AccessAdministration::ASSIGNMENTS_REVOKE, $assignment);
            }
            $organizationId = (string) $row->organization_id;
            $dormant = $row->dormant_at !== null || self::forEmergency($row);   // wirkt nicht und schützt nichts mehr
            if (! $dormant && $assignment->functionRole === self::ORG_ADMIN && $row->state === self::ACTIVE && $assignment->validAt(self::now())
                && self::otherAdmins($organizationId, (string) $row->id) === 0) {
                throw new AssignmentRefused(['Die letzte wirksame Zuweisung des Organisations-Admins lässt sich nicht entziehen (E37).'], StepReason::LastAdmin);
            }
            if (! $dormant && $assignment->functionRole !== null && AssignmentRules::areaOf($assignment->functionRole) === 'administration') {
                $id = (string) $row->id;
                $held = self::heldRoles($organizationId, $assignment->subject, $id, withRequested: true);
                $parents = self::parentsFor($organizationId, $held);
                if (array_filter($held, fn (string $role): bool => in_array(AssignmentRules::SUBJECT_ACCESS, CustomRole::sources($role, $parents), true)) !== []
                    && self::combination(self::probe($assignment), self::heldRoles($organizationId, $assignment->subject, $id)) !== []) {
                    throw new AssignmentRefused(['Zuerst die Rolle für Auskunftsbegehren entziehen: Sie setzt eine Rolle der Schulverwaltung voraus.'], StepReason::Combination);
                }
            }
            AccessState::record($organizationId, AccessState::ASSIGNMENT, 'revoked', (string) $row->id);
            self::endDelegations($organizationId, (string) $row->id, $by);

            return ['state' => self::REVOKED, 'ended_by_id' => $by, 'ended_at' => self::now()];
        }, 'access.assignment.revoked', $version);
    }

    /**
     * Ersten Organisations-Admin einer Organisation setzen (E25, E54: lokal ein Installationsbefehl). Nur solange die
     * Organisation keine beantragte, wirksame oder gesperrte `org_admin`-Zuweisung hat; alle weiteren vergibt die
     * Schule selbst. Steht als Schritt des Systems im Sicherheitsprotokoll, mit der Auftragsreferenz, wenn eine genannt ist.
     *
     * @param  string|null  $reference  Geschäfts- oder Beschlussnummer des schriftlichen Auftrags der Schule, keine Namen
     *
     * @throws AssignmentRefused
     */
    public static function installFirstAdmin(string $organizationId, string $subject, ?string $reference = null): string
    {
        self::assertWritable();
        $organizationId = strtolower($organizationId);
        $reference = $reference !== null ? trim($reference) : null;
        if ($reference !== null && preg_match(PlatformAssignments::REFERENCE_PATTERN, $reference) !== 1) {
            throw new AssignmentRefused([PlatformAssignments::REFERENCE_HINT]);   // ohne Leerzeichen, damit kein Name hineinpasst (F85 b, #365)
        }
        $assignment = new Assignment(Assignment::PERSON, $subject, $organizationId, self::ORG_ADMIN, [], ['organization' => $organizationId],
            new DateTimeImmutable(self::store(self::now()), new DateTimeZone('UTC')));
        $problems = [...AssignmentRules::problems($assignment), ...self::idProblems($subject)];
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        return DB::transaction(function () use ($assignment, $organizationId, $reference): string {
            AccessState::hold($organizationId);
            self::assertAssignable($assignment);
            $now = self::now();
            $rows = self::live()->where('organization_id', $organizationId)->where('function_role', self::ORG_ADMIN)
                ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->lockForUpdate()->get();
            foreach ($rows as $row) {
                if (! self::forEmergency($row) && ($row->valid_until === null || $now < self::read((string) $row->valid_until))) {
                    throw new AssignmentRefused(['Die Organisation hat bereits einen Organisations-Admin; weitere vergibt die Schule selbst (E25).']);
                }
            }
            $problems = self::combination($assignment, self::heldRoles($organizationId, $assignment->subject, null));
            if ($problems !== []) {
                throw new AssignmentRefused($problems);
            }
            $id = (string) Str::uuid7();
            DB::table(self::TABLE)->insert([
                'id' => $id,
                'organization_id' => $organizationId,
                'actor' => Assignment::PERSON,
                'subject' => $assignment->subject,
                'function_role' => self::ORG_ADMIN,
                'scopes' => json_encode((object) $assignment->scopes),
                'valid_from' => self::store($assignment->validFrom),
                'state' => self::ACTIVE,
                'sensitive' => false,
                'requested_by_id' => self::SYSTEM,
                'created_at' => $now,
                'created_by_id' => self::SYSTEM,
                'updated_at' => $now,
                'updated_by_id' => self::SYSTEM,
            ]);
            self::log('access.assignment.installed', $organizationId, $id, self::SYSTEM, $reference);
            if (RoleMappings::enabled() && ! ManifestReleases::installed($organizationId)) {
                ManifestReleases::baseline($organizationId, $reference);   // Installation: Stand des Manifests festhalten (R28)
            }

            return $id;
        });
    }

    /**
     * Zustand einer Zuweisung oder null, wenn es sie nicht gibt. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.assignments.read`).
     */
    public static function state(string $id): ?string
    {
        self::assertLocal();
        $state = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->value('state') : null;

        return is_string($state) ? $state : null;
    }

    /**
     * Zeitpunkt der Genehmigung durch die zweite Person; null, wenn die Zuweisung ohne Antrag wirksam wurde, noch
     * offen ist oder es sie nicht gibt. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.assignments.read`).
     */
    public static function approvedAt(string $id): ?DateTimeImmutable
    {
        self::assertLocal();
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first(['state', 'decided_at']) : null;

        return $row !== null && $row->decided_at !== null && $row->state !== self::REJECTED ? self::read((string) $row->decided_at) : null;
    }

    /**
     * Zeitpunkt des Entzugs; null, wenn die Zuweisung nicht entzogen ist.
     *
     * @internal für {@see LocalClaim::origin()}
     */
    public static function endedAt(string $id): ?DateTimeImmutable
    {
        self::assertLocal();
        $ended = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->value('ended_at') : null;

        return $ended === null ? null : self::read((string) $ended);
    }

    /**
     * Die Zuweisung als Wertobjekt oder null, wenn es sie nicht gibt. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul (`access.assignments.read`).
     */
    public static function find(string $id): ?Assignment
    {
        self::assertLocal();
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first() : null;

        return $row !== null ? self::assignment($row) : null;
    }

    /**
     * Was für dieses Konto in dieser Organisation jetzt gilt: genehmigt, nicht gesperrt, nicht entzogen, innerhalb der
     * Gültigkeit (Beginn inklusiv, Ende exklusiv). Ist das Konto im Sperrstand gesperrt, gilt nichts; ist die Rolle oder
     * eine Rolle darüber gesperrt, gilt die Zuweisung nicht ({@see AccessLocks}). Eine Delegation gilt nur, solange
     * ihre Quellzuweisung gilt und das Konto der Inhaberin bzw. des Inhabers nicht gesperrt ist, eine Zusatzrolle nur neben
     * ihrer Grundzuweisung ({@see SupplementaryRoles}).
     *
     * @return array<string, Assignment> ID der Zuweisung → Zuweisung
     */
    public static function effective(string $organizationId, string $subject, ?DateTimeImmutable $at = null): array
    {
        self::assertLocal();
        if (! Str::isUuid($organizationId) || $subject === '') {
            return [];
        }
        $organizationId = strtolower($organizationId);
        if (AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $subject)) {
            return [];
        }
        $at ??= self::now();
        $out = [];
        $rows = self::live()->where('organization_id', $organizationId)->where('subject', $subject)
            ->where('state', self::ACTIVE)->orderBy('id')->get();
        foreach ($rows as $row) {
            $assignment = self::assignment($row);
            if ($assignment->validAt($at) && self::usable($row) && ! AccessState::isBlocked($organizationId, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL)
                && ($assignment->functionRole === null || ! AccessLocks::roleBlocked($organizationId, $assignment->functionRole))
                && self::sourceEffective($assignment, $at)) {
                $out[(string) $row->id] = $assignment;
            }
        }

        // eine Zusatzrolle gilt nur, solange ihre Grundzuweisung gilt (E133)
        return array_filter($out, fn (Assignment $assignment): bool => SupplementaryRoles::supported($assignment, $out));
    }

    /** Gilt die Quellzuweisung einer Delegation zu diesem Zeitpunkt (wirksam, nicht gesperrt, Konto nicht gesperrt)? Ohne Delegation: ja. */
    private static function sourceEffective(Assignment $assignment, DateTimeImmutable $at): bool
    {
        if ($assignment->delegatedFrom === null) {
            return true;
        }
        $organizationId = strtolower($assignment->organizationId);
        $row = DB::table(self::TABLE)->where('id', strtolower($assignment->delegatedFrom))->where('organization_id', $organizationId)->first();
        if ($row === null || $row->state !== self::ACTIVE || $row->delegated_from !== null || $row->dormant_at !== null || ! self::usable($row)) {
            return false;
        }
        $source = self::assignment($row);

        return $source->validAt($at)
            && ! AccessState::isBlocked($organizationId, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL)
            && ! AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $source->subject);
    }

    /** Abhängige Delegationen beenden: wirksame und gesperrte werden entzogen, offene Anträge abgelehnt (R36). */
    private static function endDelegations(string $organizationId, string $sourceId, string $by): void
    {
        self::endDelegationRows($organizationId, DB::table(self::TABLE)->where('delegated_from', $sourceId), $by);
    }

    /**
     * Delegationen dieser Funktionsrollen beenden, die Zuweisungen bleiben (E77 p, #297): Ihr Recht `*_protected` ist
     * weggefallen, und der Nachfolger `*_sensitive` soll nicht über eine Delegation dazukommen.
     *
     * @internal für {@see ManifestReleases::approve()}, das die Befugnis prüft und die Sperre der Organisation hält
     *
     * @param  list<string>  $roles
     */
    public static function endDelegationsOf(string $organizationId, array $roles, string $by): void
    {
        self::endDelegationRows($organizationId, DB::table(self::TABLE)->whereNotNull('delegated_from')->whereIn('function_role', $roles), $by);
    }

    private static function endDelegationRows(string $organizationId, Builder $query, string $by): void
    {
        $now = self::now();
        $rows = $query->where('organization_id', $organizationId)
            ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->lockForUpdate()->get();
        foreach ($rows as $row) {
            $open = $row->state === self::REQUESTED;
            if (! $open) {
                AccessState::record($organizationId, AccessState::ASSIGNMENT, 'revoked', (string) $row->id);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                ...($open ? ['state' => self::REJECTED, 'decided_by_id' => $by, 'decided_at' => $now]
                    : ['state' => self::REVOKED, 'ended_by_id' => $by, 'ended_at' => $now]),
                'updated_at' => $now, 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1,
            ]);
            self::log('access.delegation.ended', $organizationId, (string) $row->id, $by);
        }
    }

    /**
     * Zusatzrolle zu einer bestehenden Grundzuweisung beantragen (E133, {@see SupplementaryRoles}): Konto, Organisation und
     * Geltungsbereich kommen aus der Grundzuweisung. Immer ein Antrag; wirksam wird er mit approve() durch eine zweite Person.
     *
     * @param  string  $baseId  wirksame Grundzuweisung, z. B. `transition.administration`
     * @param  DateTimeImmutable  $until  Ende, höchstens das Ende der Grundzuweisung
     * @return string ID des Antrags
     *
     * @throws AssignmentRefused
     */
    public static function requestSupplement(string $baseId, string $role, DateTimeImmutable $until, string $basis, string $grantor): string
    {
        self::assertWritable();
        $base = self::find($baseId);
        if ($base === null || ! SupplementaryRoles::is($role) || ! SupplementaryRoles::isBase($base->functionRole)) {
            throw new AssignmentRefused([self::NOT_ALLOWED], StepReason::MissingRight);   // dieselbe Meldung, ob es die Zuweisung gibt oder nicht
        }
        $organizationId = strtolower($base->organizationId);

        return self::request(new Assignment(Assignment::PERSON, $base->subject, $organizationId, $role, [], ['organization' => $organizationId, ...$base->scopes],
            self::read(self::store(self::now())), $until, $basis), $grantor);
    }

    /**
     * Zusatzrolle nur neben einer wirksamen Grundzuweisung, die mindestens so lange läuft, und an ein Konto mit zweitem
     * Faktor (E133). Jede andere Rolle: ohne Wirkung.
     *
     * @throws AssignmentRefused
     */
    private static function assertSupported(Assignment $assignment): void
    {
        if (! SupplementaryRoles::is($assignment->functionRole)) {
            return;
        }
        $organizationId = strtolower($assignment->organizationId);
        if (! SupplementaryRoles::supported($assignment, self::held($organizationId, $assignment->subject), $assignment->validUntil)) {
            throw new AssignmentRefused(['Diese Zusatzrolle gibt es nur neben einer wirksamen Zuweisung der Grundrolle mit gleichem Geltungsbereich, die mindestens so lange läuft (E133).'], StepReason::Combination);
        }
        if (! SupplementaryRoles::hasSecondFactor($organizationId, $assignment->subject)) {
            throw new AssignmentRefused(['Diese Zusatzrolle erhält nur ein Konto mit eingerichtetem zweitem Faktor (RS12 d).'], StepReason::SecondFactorMissing);
        }
    }

    /**
     * Zusatzrollen beenden, deren Grundzuweisung nicht mehr gilt: wirksame und gesperrte werden entzogen, offene Anträge
     * abgelehnt (E133). Trägt nur noch eine Grundzuweisung mit früherem Ende, endet die Zusatzrolle mit ihr. Ruhende bleiben; sie kommen ohnehin nur als neuer Antrag zurück.
     *
     * @internal nach jedem Schritt an einer Grundrolle, bei Sperren ({@see AccessLocks}) und täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @param  string|null  $organizationId  null = alle
     * @param  string|null  $subject  null = alle Konten
     * @return int Anzahl beendeter Zusatzrollen
     */
    public static function endUnsupported(?string $organizationId, ?string $subject, string $by): int
    {
        return DB::transaction(function () use ($organizationId, $subject, $by): int {
            $rows = self::live()->whereIn('function_role', SupplementaryRoles::keys())->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])
                ->when($organizationId !== null, fn (Builder $query): Builder => $query->where('organization_id', strtolower((string) $organizationId)))
                ->when($subject !== null, fn (Builder $query): Builder => $query->where('subject', $subject))->orderBy('id')->lockForUpdate()->get();
            $now = self::now();
            $ended = 0;
            foreach ($rows as $row) {
                $assignment = self::assignment($row);
                $organization = (string) $row->organization_id;
                $until = SupplementaryRoles::carriedUntil($assignment, self::held($organization, $assignment->subject));
                if ($assignment->validUntil !== null && $assignment->validUntil <= $now) {
                    continue;
                }
                if ($until !== null) {
                    if ($assignment->validUntil === null || $until < $assignment->validUntil) {
                        // trägt nur noch eine kürzere Grundzuweisung, endet sie mit dieser: Nach einer Lücke lebt nichts auf
                        DB::table(self::TABLE)->where('id', $row->id)->update(['valid_until' => self::store($until), 'updated_at' => $now, 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1]);
                        self::log('access.supplement.shortened', $organization, (string) $row->id, $by);
                    }

                    continue;
                }
                $open = $row->state === self::REQUESTED;
                if (! $open) {
                    AccessState::record($organization, AccessState::ASSIGNMENT, 'revoked', (string) $row->id);
                }
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    ...($open ? ['state' => self::REJECTED, 'decided_by_id' => $by, 'decided_at' => $now]
                        : ['state' => self::REVOKED, 'ended_by_id' => $by, 'ended_at' => $now]),
                    'updated_at' => $now, 'updated_by_id' => $by, 'lock_version' => (int) $row->lock_version + 1,
                ]);
                self::log('access.supplement.ended', $organization, (string) $row->id, $by);   // eigener Eintrag: Folge der Grundrolle, kein bewusster Entzug
                $ended++;
            }

            return $ended;
        });
    }

    private static function isDelegation(string $id): bool
    {
        return Str::isUuid($id) && DB::table(self::TABLE)->where('id', strtolower($id))->whereNotNull('delegated_from')->exists();
    }

    /** @return array<array-key, mixed> */
    private static function manifest(string $organizationId): array
    {
        return RoleMappings::manifest($organizationId);
    }

    /** Zeile schreiben; die Regeln hat der Aufrufer geprüft. */
    private static function insert(Assignment $assignment, string $by, string $state, bool $sensitive): string
    {
        $id = (string) Str::uuid7();
        $now = self::now();
        DB::table(self::TABLE)->insert([
            'id' => $id,
            'organization_id' => strtolower($assignment->organizationId),
            'actor' => $assignment->actor,
            'subject' => $assignment->subject,
            'function_role' => $assignment->functionRole,
            'module_roles' => $assignment->actor === Assignment::PERSON ? null : json_encode($assignment->moduleRoles),
            'scopes' => json_encode((object) $assignment->scopes),
            'valid_from' => self::store($assignment->validFrom),
            'valid_until' => $assignment->validUntil !== null ? self::store($assignment->validUntil) : null,
            'basis' => $assignment->basis !== null ? trim($assignment->basis) : null,
            'substitute_for' => $assignment->substituteFor,
            'delegated_from' => $assignment->delegatedFrom,
            'state' => $state,
            'sensitive' => $sensitive,
            'requested_by_id' => $by,
            'created_at' => $now,
            'created_by_id' => $by,
            'updated_at' => $now,
            'updated_by_id' => $by,
        ]);

        return $id;
    }

    /**
     * Zeile gesperrt lesen, Schritt prüfen, Zeile ändern, protokollieren – in einer Transaktion.
     *
     * @param  callable(stdClass, Assignment): array<string, mixed>  $step  liefert die geänderten Spalten
     */
    private static function change(string $id, string $by, callable $step, string $action, ?int $version = null): void
    {
        self::assertWritable();
        $problems = self::idProblems($by);
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::InvalidInput);
        }
        DB::transaction(function () use ($id, $by, $step, $action, $version): void {
            $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->lockForUpdate()->first() : null;
            if ($row === null || ! self::involved($row, $by)) {
                // dieselbe Meldung, ob es die Zuweisung gibt oder nicht
                throw new AssignmentRefused([self::NOT_ALLOWED], StepReason::MissingRight);
            }
            self::assertVersion($row, $version);
            AccessState::hold((string) $row->organization_id);
            if ($row->dormant_at !== null && ! in_array($action, ['access.assignment.revoked', 'access.assignment.rejected'], true)) {
                throw new AssignmentRefused([self::DORMANT], StepReason::NotPossible);
            }
            if (! in_array($action, ['access.assignment.revoked', 'access.assignment.rejected', 'access.assignment.suspended'], true)) {
                LocalStanding::assertNotPaused();
            }
            $base = SupplementaryRoles::isBase($row->function_role !== null ? (string) $row->function_role : null);
            if ($base) {
                self::endUnsupported((string) $row->organization_id, (string) $row->subject, self::SYSTEM);   // vor dem Aufheben oder Genehmigen: nichts lebt wieder auf
            }
            $update = $step($row, self::assignment($row));
            $updated = DB::table(self::TABLE)->where('id', $row->id)->where('lock_version', $row->lock_version)->update([
                ...$update,
                'updated_at' => self::now(),
                'updated_by_id' => $by,
                'lock_version' => (int) $row->lock_version + 1,
            ]);
            if ($updated !== 1) {
                throw new AssignmentRefused(['Die Zuweisung wurde inzwischen geändert. Bitte neu laden.'], StepReason::Changed);
            }
            self::log($action, (string) $row->organization_id, (string) $row->id, $by);
            if ($base) {
                self::endUnsupported((string) $row->organization_id, (string) $row->subject, $by);
            }
        });
    }

    /**
     * Hat jemand anderes die Zuweisung seit der Anzeige geändert (GV7)? Ohne genannten Stand gilt der jetzige.
     *
     * @throws AssignmentRefused
     */
    private static function assertVersion(stdClass $row, ?int $version): void
    {
        if ($version !== null && (int) $row->lock_version !== $version) {
            throw new AssignmentRefused(['Die Zuweisung wurde inzwischen geändert. Bitte neu laden.'], StepReason::Changed);
        }
    }

    /**
     * Stand je Zuweisung (`lock_version`), für die Prüfung auf gleichzeitige Änderungen (GV7): eines Kontos oder aller
     * offenen der Organisation. Vor der Liste lesen, damit eine Änderung dazwischen auffällt.
     *
     * @internal
     *
     * @return array<string, int>
     */
    public static function versions(string $organizationId, ?string $subject = null): array
    {
        return array_map(intval(...), DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))
            ->when($subject !== null, fn (Builder $query): Builder => $query->where('subject', $subject), fn (Builder $query): Builder => $query->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED]))
            ->pluck('lock_version', 'id')->all());
    }

    /**
     * Funktionsrollen, die das Konto in der Organisation sonst hat: wirksam oder gesperrt und nicht abgelaufen (auch
     * mit Beginn in der Zukunft). Gesperrte zählen mit, weil sie sich entsperren lassen.
     *
     * @return list<string>
     */
    private static function heldRoles(string $organizationId, string $subject, ?string $exceptId, bool $withRequested = false): array
    {
        $now = self::now();
        $states = $withRequested ? [self::ACTIVE, self::SUSPENDED, self::REQUESTED] : [self::ACTIVE, self::SUSPENDED];
        $rows = self::live()->where('organization_id', $organizationId)->where('subject', $subject)
            ->whereIn('state', $states)->whereNotNull('function_role')->lockForUpdate()->get();
        $roles = [];
        foreach ($rows as $row) {
            $until = $row->valid_until !== null ? self::read((string) $row->valid_until) : null;
            if ($row->id !== $exceptId && ($until === null || $now < $until)) {
                $roles[] = (string) $row->function_role;
            }
        }

        return array_values(array_unique($roles));
    }

    /** Anzahl anderer jetzt wirksamer `org_admin`-Zuweisungen der Organisation (Konto nicht gesperrt). */
    private static function otherAdmins(string $organizationId, string $exceptId): int
    {
        return self::others($organizationId, $exceptId, [self::ORG_ADMIN]);
    }

    /**
     * Anzahl anderer jetzt wirksamer Zuweisungen an eine dieser Funktionsrollen für die ganze Organisation (Konto und
     * Rolle nicht gesperrt, keine Delegation). Innerhalb einer Transaktion aufrufen.
     *
     * @internal
     *
     * @param  list<string>  $roles
     */
    public static function others(string $organizationId, string $exceptId, array $roles): int
    {
        $now = self::now();
        $rows = self::live()->where('organization_id', $organizationId)->whereIn('function_role', $roles)
            ->where('state', self::ACTIVE)->lockForUpdate()->get();
        $count = 0;
        foreach ($rows as $row) {
            $assignment = self::assignment($row);
            // eine Delegation und eine Zuweisung mit engerem Geltungsbereich ersetzen keine Stelle der ganzen Organisation
            if ($row->id !== $exceptId && $assignment->validAt($now) && self::usable($row) && $assignment->delegatedFrom === null
                && array_keys($assignment->scopes) === ['organization']
                && ! AccessState::isBlocked($organizationId, AccessState::ACCOUNT, (string) $row->subject)
                && ! AccessLocks::roleBlocked($organizationId, (string) $row->function_role)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Zuweisungen des Kontos in der Organisation mit dem Grund, warum sie jetzt gelten oder nicht, für den
     * Inspektor ({@see AccessInspector}). Abgelehnte Anträge fehlen; entzogene und abgelaufene erscheinen nur
     * {@see self::OVERVIEW_DAYS} Tage lang. Nur wirksame Zuweisungen nennen ihre Geltungsbereiche, die übrigen nur
     * deren Typen; Verweise auf einzelne Lernende oder Beziehungen ({@see ScopeTypes::HIDDEN}) erscheinen nie.
     * Prüft kein Recht und protokolliert nichts: nur über den Inspektor aufrufen. `dormant` nennt bei einer ruhenden
     * Zuweisung (Zustand `dormant`) Grund und Beginn (MX6).
     *
     * @internal
     *
     * @return list<array{id: string, function_role: string|null, scopes: array<string, string>, valid_until: string|null, status: string, dormant?: array{reason: string, since: string}}>
     */
    public static function overview(string $organizationId, string $subject): array
    {
        self::assertLocal();
        if (! Str::isUuid($organizationId) || $subject === '') {
            return [];
        }
        $organizationId = strtolower($organizationId);
        $now = self::now();
        $accountLocked = AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $subject);
        $out = [];
        $rows = DB::table(self::TABLE)->where('organization_id', $organizationId)->where('subject', $subject)
            ->where('state', '<>', self::REJECTED)->orderBy('id')->get();
        foreach ($rows as $row) {
            $assignment = self::assignment($row);
            $status = match (true) {
                $row->state === self::REVOKED => 'revoked',
                $assignment->validUntil !== null && $assignment->validUntil <= $now && $row->state !== self::REQUESTED => 'expired',
                $row->dormant_at !== null, ! self::usable($row) => 'dormant',
                $row->state === self::REQUESTED => 'requested',
                $assignment->validFrom > $now => 'not_yet_valid',
                $row->state === self::SUSPENDED, AccessState::isBlocked($organizationId, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL) => 'assignment_locked',
                $accountLocked => 'account_locked',
                $assignment->functionRole !== null && AccessLocks::roleBlocked($organizationId, $assignment->functionRole) => 'role_locked',
                ! self::sourceEffective($assignment, $now),
                SupplementaryRoles::is($assignment->functionRole) && ! SupplementaryRoles::supported($assignment, self::held($organizationId, $assignment->subject, $now)) => 'source_not_effective',
                default => 'effective',
            };
            $ended = $status === 'revoked' ? ($row->ended_at !== null ? self::read((string) $row->ended_at) : null) : ($status === 'expired' ? $assignment->validUntil : null);
            if ($ended !== null && $ended < $now->modify('-'.self::OVERVIEW_DAYS.' days')) {
                continue;
            }
            $out[] = [
                'id' => (string) $row->id, 'function_role' => $assignment->functionRole, 'scopes' => self::shown($assignment->scopes, $status === 'effective'),
                'valid_until' => $assignment->validUntil?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), 'status' => $status,
                ...($status === 'dormant' && $row->dormant_at !== null
                    ? ['dormant' => ['reason' => (string) $row->dormant_reason, 'since' => self::read((string) $row->dormant_at)->format('Y-m-d\TH:i:s\Z')]] : []),
            ];
        }

        return $out;
    }

    /**
     * Zuweisungen eines Kontos ansehen, für die Rechteverwaltung ({@see AccessAdmin}): Inhalt wie {@see overview()}.
     * Verlangt `access.assignments.read` für die ganze Organisation und steht mit dem Konto als Ziel im
     * Sicherheitsprotokoll (E33), auch als abgewiesener Versuch.
     *
     * @return list<array{id: string, function_role: string|null, scopes: array<string, string>, valid_until: string|null, status: string, dormant?: array{reason: string, since: string}}>
     *
     * @throws AssignmentRefused
     */
    public static function listFor(string $organizationId, string $subject, string $by): array
    {
        self::assertWritable();
        $problems = [...self::idProblems($by), ...(Str::isUuid($organizationId) ? [] : ['Die Organisation fehlt.'])];
        if ($subject === '' || strlen($subject) > 255 || preg_match('/[@\s]/', $subject) === 1) {
            $problems[] = 'Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».';
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::InvalidInput);
        }
        $organizationId = strtolower($organizationId);
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        try {
            self::authorize($by, AccessAdministration::ASSIGNMENTS_READ, self::whole($organizationId, $by));
        } catch (AssignmentRefused $e) {
            SecurityLog::step('access.assignments.viewed', ['type' => 'account', 'id' => $subject], 'denied', $organizationId,
                [...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null, $actor);
            throw $e;
        }
        SecurityLog::step('access.assignments.viewed', ['type' => 'account', 'id' => $subject], 'ok', $organizationId,
            [...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null, $actor);

        return self::overview($organizationId, $subject);
    }

    /**
     * Offene Anträge der Organisation, älteste zuerst, für die Person, die genehmigt ({@see AccessAdmin}). Verlangt
     * `access.approvals.review` oder `access.approvals.approve` für die ganze Organisation; im Protokoll steht die
     * Anzahl. Verweise auf einzelne Lernende oder Beziehungen erscheinen nicht.
     *
     * @return list<array{id: string, subject: string, function_role: string|null, scopes: array<string, string>, valid_until: string|null, sensitive: bool, delegation: bool, own: bool}> `own`: selbst beantragt oder selbst begünstigt
     *
     * @throws AssignmentRefused
     */
    public static function pending(string $organizationId, string $by): array
    {
        self::assertWritable();
        $problems = [...self::idProblems($by), ...(Str::isUuid($organizationId) ? [] : ['Die Organisation fehlt.'])];
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::InvalidInput);
        }
        $organizationId = strtolower($organizationId);
        try {
            self::authorize($by, AccessAdministration::APPROVALS_APPROVE, self::whole($organizationId, $by));
        } catch (AssignmentRefused) {
            try {
                self::authorize($by, AccessAdministration::APPROVALS_REVIEW, self::whole($organizationId, $by));
            } catch (AssignmentRefused $e) {
                SecurityLog::step('access.approvals.viewed', null, 'denied', $organizationId, [...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null,
                    new Actor('user', Str::isUuid($by) ? $by : null));
                throw $e;
            }
        }
        $now = self::now();
        $own = self::references($by);
        $out = [];
        foreach (self::live()->where('organization_id', $organizationId)->where('state', self::REQUESTED)->orderBy('id')->get() as $row) {
            $assignment = self::assignment($row);
            if (self::lapsed($row) || ($assignment->validUntil !== null && $assignment->validUntil <= $now)) {
                continue;
            }
            $out[] = [
                'id' => (string) $row->id, 'subject' => $assignment->subject, 'function_role' => $assignment->functionRole,
                'scopes' => self::shown($assignment->scopes, true),
                'valid_until' => $assignment->validUntil?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'sensitive' => (bool) $row->sensitive, 'delegation' => $assignment->delegatedFrom !== null, 'own' => in_array($row->requested_by_id, $own, true) || in_array($assignment->subject, $own, true),
            ];
        }
        SecurityLog::step('access.approvals.viewed', null, 'ok', $organizationId,
            ['requests' => count($out), ...(Str::isUuid($by) ? [] : ['by' => $by])], null, new Actor('user', Str::isUuid($by) ? $by : null));

        return $out;
    }

    /**
     * Zuweisungen, die in diesem Durchgang der jährlichen Überprüfung noch zu bestätigen sind ({@see AssignmentReview},
     * R9), für die Rechteverwaltung ({@see AccessAdmin}). Verlangt `access.reviews.manage` für die ganze Organisation;
     * im Protokoll steht die Anzahl, auch der abgewiesene Versuch. Verweise auf einzelne Lernende oder Beziehungen
     * erscheinen nicht.
     *
     * @return list<array{id: string, subject: string, function_role: string|null, scopes: array<string, string>, state: string, own: bool}> `own`: selbst begünstigt
     *
     * @throws AssignmentRefused
     */
    public static function reviewsDue(string $organizationId, string $by): array
    {
        self::assertWritable();
        $problems = [...self::idProblems($by), ...(Str::isUuid($organizationId) ? [] : ['Die Organisation fehlt.'])];
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::InvalidInput);
        }
        $organizationId = strtolower($organizationId);
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        try {
            self::authorize($by, AccessAdministration::REVIEWS_MANAGE, self::whole($organizationId, $by));
        } catch (AssignmentRefused $e) {
            SecurityLog::step('access.reviews.viewed', null, 'denied', $organizationId, [...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null, $actor);
            throw $e;
        }
        $own = self::references($by);
        $out = [];
        $ids = AssignmentReview::due($organizationId);
        foreach ($ids === [] ? [] : DB::table(self::TABLE)->where('organization_id', $organizationId)->whereIn('id', $ids)->orderBy('id')->get() as $row) {
            $assignment = self::assignment($row);
            $out[] = [
                'id' => (string) $row->id, 'subject' => $assignment->subject, 'function_role' => $assignment->functionRole,
                'scopes' => self::shown($assignment->scopes, true), 'state' => (string) $row->state, 'own' => in_array($assignment->subject, $own, true),
            ];
        }
        SecurityLog::step('access.reviews.viewed', null, 'ok', $organizationId, ['assignments' => count($out), ...(Str::isUuid($by) ? [] : ['by' => $by])], null, $actor);

        return $out;
    }

    /** Die ganze Organisation als Ziel einer Rechteprüfung (R26). */
    private static function whole(string $organizationId, string $by): Assignment
    {
        return new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
    }

    /**
     * Wirksame Zuweisungen an diese Funktionsrollen, für die Vorschau einer Änderung ({@see AccessInspector}).
     * Prüft kein Recht und protokolliert nichts: nur über den Inspektor aufrufen.
     *
     * @internal
     *
     * @param  list<string>  $roles
     * @return list<array{id: string, subject: string, function_role: string, scopes: array<string, string>}>
     */
    public static function holders(string $organizationId, array $roles): array
    {
        self::assertLocal();
        if (! Str::isUuid($organizationId) || $roles === []) {
            return [];
        }
        $organizationId = strtolower($organizationId);
        $now = self::now();
        $out = [];
        $rows = self::live()->where('organization_id', $organizationId)->whereIn('function_role', $roles)
            ->where('state', self::ACTIVE)->orderBy('id')->get();
        foreach ($rows as $row) {
            $assignment = self::assignment($row);
            if ($assignment->functionRole !== null && $assignment->validAt($now) && self::usable($row)) {
                $out[] = ['id' => (string) $row->id, 'subject' => $assignment->subject, 'function_role' => $assignment->functionRole, 'scopes' => self::shown($assignment->scopes, true)];
            }
        }

        return $out;
    }

    /**
     * Geltungsbereiche für die Anzeige im Inspektor: Verweise auf einzelne Lernende oder Beziehungen nie, die
     * übrigen Werte nur, wenn die Zuweisung wirkt.
     *
     * @param  array<string, string>  $scopes
     * @return array<string, string>
     */
    private static function shown(array $scopes, bool $values): array
    {
        $out = [];
        foreach ($scopes as $type => $value) {
            $out[$type] = $values && ! in_array($type, ScopeTypes::HIDDEN, true) ? $value : '*';
        }

        return $out;
    }

    /**
     * Funktionsrolle je Zuweisung, für die Sperrprüfung eines schon ausgestellten Claims.
     *
     * @internal
     *
     * @param  list<string>  $ids
     * @return array<string, string> ID der Zuweisung → Funktionsrolle
     */
    public static function functionRoles(string $organizationId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));
        if ($ids === [] || ! Str::isUuid($organizationId)) {
            return [];
        }
        $roles = [];
        foreach (DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->whereIn('id', $ids)->whereNotNull('function_role')->get(['id', 'function_role']) as $row) {
            $roles[(string) $row->id] = (string) $row->function_role;
        }

        return $roles;
    }

    /**
     * Geführte Migration (R24) für {@see CustomRoles::migrate()}: wirksame Zuweisungen an `$from` an `$to` neu
     * beantragen und die alte entziehen, sobald die neue wirkt. Prüft selbst kein Recht an der Rolle; jede einzelne
     * Vergabe und jeder Entzug folgt den Regeln von request() und revoke().
     *
     * @internal
     *
     * @return array{moved: int, pending: int, refused: int, left: int}
     */
    public static function migrate(string $organizationId, string $from, string $to, string $by): array
    {
        self::assertWritable();
        $organizationId = strtolower($organizationId);
        if (! CustomRoles::retired($organizationId, $from)) {
            throw new LogicException('Geführte Migration: nur für eine abgelöste eigene Rolle, über CustomRoles::migrate() (R24).');
        }
        $now = self::now();
        $result = ['moved' => 0, 'pending' => 0, 'refused' => 0, 'left' => 0];
        $rows = self::live()->where('organization_id', $organizationId)->where('function_role', $from)
            ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->orderBy('id')->get();
        foreach ($rows as $row) {
            $old = self::assignment($row);
            if ($old->validUntil !== null && $old->validUntil <= $now) {
                continue;
            }
            if ($row->state !== self::ACTIVE || $old->delegatedFrom !== null) {
                $result['left'] += $old->delegatedFrom === null ? 1 : 0;   // Delegationen enden mit ihrer Quelle

                continue;
            }
            $twin = null;
            $twins = self::live()->where('organization_id', $organizationId)->where('function_role', $to)->where('subject', $old->subject)
                ->whereIn('state', [self::REQUESTED, self::ACTIVE])->get();
            foreach ($twins as $candidate) {
                $other = self::assignment($candidate);
                // Zwilling nur, wenn er die alte Zuweisung ganz deckt: gleiche Bereiche, gilt schon und läuft mindestens so lange
                if ($other->scopes == $old->scopes && $other->delegatedFrom === null && $other->validFrom <= $now
                    && ($other->validUntil === null || ($old->validUntil !== null && $other->validUntil >= $old->validUntil))) {
                    $twin = (string) $candidate->state;
                    break;
                }
            }
            try {
                // eine Teiltransaktion je Zuweisung: Scheitert der Entzug, entsteht auch die neue Zuweisung nicht
                $moved = DB::transaction(function () use ($old, $row, $organizationId, $to, $by, $twin): bool {
                    if ($twin === null) {
                        // «sensibel» bleibt (E43), ebenso das Datum, ab dem die jährliche Bestätigung zählt (R9)
                        $id = self::request(new Assignment($old->actor, $old->subject, $organizationId, $to,
                            $old->moduleRoles, $old->scopes, $old->validFrom, $old->validUntil, $old->basis, $old->substituteFor), $by, (bool) $row->sensitive);
                        DB::table(self::TABLE)->where('id', $id)->update(['reviewed_at' => $row->reviewed_at ?? $row->decided_at ?? $row->created_at]);
                        $twin = (string) DB::table(self::TABLE)->where('id', $id)->value('state');
                    }
                    if ($twin !== self::ACTIVE) {
                        return false;
                    }
                    self::revoke((string) $row->id, $by);

                    return true;
                });
                $result[$moved ? 'moved' : 'pending']++;
            } catch (AssignmentRefused) {
                $result['refused']++;
            }
        }

        return $result;
    }

    /**
     * Anzahl offener Zuweisungen an diese Rolle: beantragt, aktiv oder gesperrt und nicht abgelaufen.
     *
     * @internal
     */
    public static function openFor(string $organizationId, string $role): int
    {
        $now = self::now();
        $count = 0;
        $rows = self::live()->where('organization_id', strtolower($organizationId))->where('function_role', $role)
            ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->get(['valid_until']);
        foreach ($rows as $row) {
            if ($row->valid_until === null || $now < self::read((string) $row->valid_until)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Funktionsrollen, die das Konto in der Organisation hat: wirksam oder gesperrt und nicht abgelaufen. Innerhalb
     * einer Transaktion aufrufen.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function rolesOf(string $organizationId, string $subject): array
    {
        return self::heldRoles(strtolower($organizationId), $subject, null);
    }

    /**
     * Bestehende Zuweisungen der Organisation, die gegen die Pflicht zum Enddatum (R9) oder die feste Funktionstrennung
     * (E47) verstossen, zum Beispiel aus der Zeit, bevor eigene Rollen ihrer Elternkette folgten (F125). Wirksame und
     * gesperrte, nicht abgelaufene Zuweisungen an Personen; geändert wird nichts. Bei einer unzulässigen Kombination
     * stehen beide Zuweisungen in der Liste. Wer sie sehen darf, prüft das Modul (`access.assignments.read`).
     *
     * @return array<string, list<string>> ID der Zuweisung → Gründe ({@see AssignmentRuleViolated})
     */
    public static function violations(string $organizationId): array
    {
        self::assertLocal();
        if (! Str::isUuid($organizationId)) {
            return [];
        }
        $organizationId = strtolower($organizationId);
        $now = self::now();
        $accounts = [];
        $rows = self::live()->where('organization_id', $organizationId)->where('actor', Assignment::PERSON)->whereNotNull('function_role')
            ->whereIn('state', [self::ACTIVE, self::SUSPENDED])->orderBy('id')->get();
        foreach ($rows as $row) {
            $assignment = self::assignment($row);
            if (($assignment->validUntil === null || $now < $assignment->validUntil) && ! self::forEmergency($row)) {
                $accounts[$assignment->subject][(string) $row->id] = $assignment;
            }
        }
        $parents = CustomRoles::parents($organizationId);
        $out = [];
        foreach ($accounts as $assignments) {
            foreach ($assignments as $id => $assignment) {
                $held = array_values(array_filter(array_map(fn (Assignment $other): ?string => $other->functionRole, array_diff_key($assignments, [$id => true]))));
                $reasons = [
                    ...($assignment->validUntil === null && AssignmentRules::expiryRequired($assignment, $parents) ? [AssignmentRuleViolated::EXPIRY] : []),
                    ...(AssignmentRules::combinationProblems($assignment, $held, $parents) !== [] ? [AssignmentRuleViolated::COMBINATION] : []),
                ];
                if ($reasons !== []) {
                    $out[$id] = $reasons;
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Elternrollen der eigenen Rollen der Organisation; ohne Abfrage, wenn keine der Rollen eine eigene ist.
     *
     * @param  list<string|null>  $roles
     * @return array<string, string>
     */
    private static function parentsFor(string $organizationId, array $roles): array
    {
        foreach ($roles as $role) {
            if ($role !== null && RoleCatalog::isCustomKey($role)) {
                return CustomRoles::parents($organizationId);
            }
        }

        return [];
    }

    /**
     * Funktionstrennung bei der Vergabe: die feste Trennung ab Werk (E47) und die vorbereiteten Kombinationsverbote
     * (`eduksx.access_combinations`). Eigene Rollen zählen mit ihrer Elternkette.
     *
     * @param  list<string>  $held
     * @return list<string>
     */
    private static function combination(Assignment $assignment, array $held): array
    {
        $problems = AssignmentRules::combinationProblems($assignment, $held, self::parentsFor($assignment->organizationId, [$assignment->functionRole, ...$held]));
        $pairs = config('eduksx.access_combinations') ?? [];
        if ($assignment->functionRole === null || $pairs === []) {
            return $problems;
        }
        if (! is_array($pairs)) {
            $pairs = [$pairs];   // falscher Typ: gilt als ungültiger Eintrag und weist ab
        }
        $organizationId = strtolower($assignment->organizationId);
        $others = [];
        foreach ($held as $other) {
            $others = [...$others, ...CustomRoles::sources($organizationId, $other)];
        }

        return [...$problems, ...AssignmentRules::pairProblems($assignment->actor, CustomRoles::sources($organizationId, $assignment->functionRole), $others, $pairs)];
    }

    /** Gedachte Zuweisung von `governance.subject_access` an dasselbe Konto: gilt ihre Voraussetzung noch? */
    private static function probe(Assignment $like): Assignment
    {
        return new Assignment(Assignment::PERSON, $like->subject, $like->organizationId, AssignmentRules::SUBJECT_ACCESS, [], [], $like->validFrom);
    }

    private static function assignment(stdClass $row): Assignment
    {
        $roles = is_string($row->module_roles) ? json_decode($row->module_roles, true) : [];
        $scopes = [];
        $decoded = is_string($row->scopes) ? json_decode($row->scopes, true) : [];
        foreach (is_array($decoded) ? $decoded : [] as $type => $value) {
            if (is_string($value)) {
                $scopes[(string) $type] = $value;
            }
        }

        return new Assignment(
            (string) $row->actor,
            (string) $row->subject,
            (string) $row->organization_id,
            $row->function_role !== null ? (string) $row->function_role : null,
            is_array($roles) ? array_values(array_filter($roles, is_string(...))) : [],
            $scopes,
            self::read((string) $row->valid_from),
            $row->valid_until !== null ? self::read((string) $row->valid_until) : null,
            $row->basis !== null ? (string) $row->basis : null,
            $row->substitute_for !== null ? (string) $row->substitute_for : null,
            $row->delegated_from !== null ? (string) $row->delegated_from : null,
            max(self::read((string) $row->valid_from), self::read((string) ($row->decided_at ?? $row->created_at)), self::read((string) ($row->resumed_at ?? $row->created_at))),   // rückdatiert zählt nicht (MX22)
        );
    }

    /**
     * Ruhende Zuweisung neu vergeben (MX6): eine neue Zuweisung mit demselben Inhalt nach den Regeln von request(),
     * durch eine andere Person als die begünstigte; die ruhende endet. Nur wenn das Konto nicht mit Ident verknüpft ist
     * und Ident die Organisation nicht führt. Delegationen und gesperrte Zuweisungen kommen so nicht zurück.
     *
     * @return string ID der neuen Zuweisung; je nach Vier-Augen wirksam oder Antrag
     *
     * @throws AssignmentRefused
     */
    public static function reinstate(string $id, string $by, ?int $version = null): string
    {
        self::assertWritable();
        $problems = self::idProblems($by);
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::InvalidInput);
        }

        return DB::transaction(function () use ($id, $by, $version): string {
            $organizationId = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->value('organization_id') : null;
            if (is_string($organizationId)) {
                AccessState::hold($organizationId);   // zuerst der Stand, wie bei jeder Vergabe
            }
            $row = is_string($organizationId) ? DB::table(self::TABLE)->where('id', strtolower($id))->lockForUpdate()->first() : null;
            if ($row === null || ! self::involved($row, $by)) {
                throw new AssignmentRefused([self::NOT_ALLOWED], StepReason::MissingRight);
            }
            self::assertVersion($row, $version);
            $old = self::assignment($row);
            self::authorize($by, AccessAdministration::ASSIGNMENTS_CREATE, $old);
            // gilt auch, wenn Ident gerade nicht angeschlossen ist: Das Ruhen überdauert das Ausschalten (MX6)
            if (LocalStanding::isLinked($old->subject) || IdentTransitions::ledSince($old->organizationId) !== null) {
                throw new AssignmentRefused(['Neu vergeben lässt sich die Zuweisung erst, wenn das Konto nicht mehr verknüpft ist und Ident die Organisation nicht mehr führt (MX6, MX9).'], StepReason::ManagedElsewhere);
            }
            if (self::same($by, $old->subject)) {
                throw new AssignmentRefused(['Die eigene ruhende Zuweisung vergibt niemand selbst neu (MX6).'], StepReason::OwnAccount);
            }
            if ($row->dormant_at === null || $row->state !== self::ACTIVE || $old->delegatedFrom !== null || ($old->validUntil !== null && $old->validUntil <= self::now())) {
                throw new AssignmentRefused(['Neu vergeben lässt sich nur eine ruhende, nicht gesperrte und nicht abgelaufene Zuweisung; sonst neu erfassen.'], StepReason::NotPossible);
            }
            $new = self::request(new Assignment($old->actor, $old->subject, $old->organizationId, $old->functionRole, $old->moduleRoles, $old->scopes,
                max($old->validFrom, self::read(self::store(self::now()))), $old->validUntil, $old->basis, $old->substituteFor), $by, (bool) $row->sensitive);
            DormantAssignments::end(self::TABLE, $row, $by);
            self::log('access.assignment.reinstated', (string) $row->organization_id, (string) $row->id, $by);

            return $new;
        });
    }

    /**
     * Gibt die Zuweisung besonders geschützte Rechte (MX9): sensibel, mit Freigabe, privilegiert oder ein Recht der
     * Rechteverwaltung? Solche ruhen sofort, sobald Ident die Organisation führt.
     *
     * @internal
     */
    public static function sharp(stdClass $row): bool
    {
        $assignment = self::assignment($row);
        if ((bool) $row->sensitive || $assignment->actor !== Assignment::PERSON) {
            return true;
        }
        foreach ($assignment->functionRole === null ? [] : [$assignment->functionRole, ...CustomRoles::sources((string) $row->organization_id, $assignment->functionRole)] as $role) {
            if (AccessAdministration::rights($role) !== []) {
                return true;
            }
        }

        return AssignmentRules::privileged($assignment, self::manifest((string) $row->organization_id));
    }

    /**
     * Was die Kennungen seit `$since` in irgendeiner Organisation hatten, haben, bekommen oder beantragt haben, auch ruhend
     * oder gesperrt, mit den Zuordnungen, die in dieser Zeit galten. Nur abgelehnte Anträge zählen nie. Eine eigene Rolle, deren
     * Elternkette sich nicht mehr auflösen lässt (archiviert), gilt als `sensitive`.
     *
     * @internal Rang eines Kontos (KONZEPT-ANMELDUNG ZF8, #554)
     *
     * @param  list<string>  $subjects
     * @return list<array{organization: string, roles: list<string>, sensitive: bool, abilities: array<string, array<array-key, mixed>>}>
     */
    public static function heldSince(array $subjects, DateTimeImmutable $since): array
    {
        if (! KnownTables::has(self::TABLE)) {
            return [];
        }
        $from = self::store($since);
        $rows = DB::table(self::TABLE)->where('actor', Assignment::PERSON)->whereIn(DB::raw('lower(subject)'), array_map(strtolower(...), $subjects))
            ->where('state', '<>', self::REJECTED)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $from))->orderBy('id')->get();
        $held = [];
        $manifests = [];
        foreach ($rows as $row) {
            $organizationId = (string) $row->organization_id;
            $manifests[$organizationId] ??= [self::manifest($organizationId), ...RoleMappings::formerManifests($organizationId, $from)];
            $assignment = self::assignment($row);
            $role = (string) $assignment->functionRole;
            $abilities = [];
            foreach ($manifests[$organizationId] as $manifest) {
                $abilities += AssignmentRules::abilities($assignment, $manifest);
            }
            $held[] = ['organization' => $organizationId, 'roles' => array_values(array_unique([$role, ...CustomRoles::sources($organizationId, $role)])),
                'sensitive' => (bool) $row->sensitive || (RoleCatalog::isCustomKey($role) && ! isset(CustomRoles::parents($organizationId)[$role])), 'abilities' => $abilities];
        }

        return $held;
    }

    /** Zuweisungen, die nicht ruhen. */
    private static function live(): Builder
    {
        return DB::table(self::TABLE)->whereNull(self::TABLE.'.dormant_at');   // mit Tabellenname: Fehlt die Spalte, scheitert die Abfrage auch auf SQLite
    }

    /**
     * Wirkt die Zeile nach den Regeln neben Ident, auch bevor der tägliche Lauf sie ruhen lässt? Ohne Ident: ja, ausser
     * beim Notfallkonto (#544).
     */
    private static function usable(stdClass $row): bool
    {
        if (self::forEmergency($row)) {
            return false;
        }
        if ($row->actor === Assignment::PERSON && RestRegister::paused()) {
            return false;   // nach dem Zurückspielen bis zum Pflichtlauf, auch wenn Ident inzwischen ausgeschaltet ist (MX6)
        }
        if (! AccessState::connected()) {
            return true;
        }
        $subject = (string) $row->subject;

        return ($row->actor !== Assignment::PERSON || LocalStanding::allows($subject))
            && (! IdentTransitions::concerns((string) $row->organization_id) || LocalStanding::allowsOrganization((string) $row->organization_id, self::sharp($row)));
    }

    /** Zuweisung an ein Notfallkonto? Sie wirkt nie, mit und ohne Ident, und schützt darum auch nichts (MX10, #544). */
    private static function forEmergency(stdClass $row): bool
    {
        return $row->actor === Assignment::PERSON && LocalStanding::isEmergencyAccount((string) $row->subject);
    }

    /**
     * Nie an ein Notfallkonto, mit und ohne Ident (MX10, #544). Neben Ident dazu keine neue lokale Zuweisung in einer
     * Organisation, die Ident führt (MX9), und keine an ein Konto, das hier keine lokalen Rollen nutzt (MX5, MX8).
     *
     * @throws AssignmentRefused
     */
    private static function assertAssignable(Assignment $assignment): void
    {
        if ($assignment->actor === Assignment::PERSON && LocalStanding::isEmergencyAccount($assignment->subject)) {
            throw new AssignmentRefused([self::EMERGENCY], StepReason::AccountUnsuitable);
        }
        if (! AccessState::connected()) {
            return;
        }
        if (IdentTransitions::ledSince($assignment->organizationId) !== null) {
            throw new AssignmentRefused([self::LED], StepReason::ManagedElsewhere);
        }
        if ($assignment->actor === Assignment::PERSON && ! LocalStanding::allows($assignment->subject)) {
            throw new AssignmentRefused([self::NOT_LOCAL], StepReason::ManagedElsewhere);
        }
    }

    /**
     * Hat das handelnde Konto das Recht und die Befugnis für diesen Schritt an dieser Zuweisung (R26)?
     *
     * @throws AssignmentRefused
     */
    private static function authorize(string $by, string $right, Assignment $target): void
    {
        $problems = GrantAuthority::problems($right, self::authority($target->organizationId, $by), $target, Module::key());
        if ($problems !== []) {
            throw new AssignmentRefused($problems, StepReason::MissingRight);
        }
    }

    /**
     * Eine gesperrte Rolle nimmt keine neuen Zuweisungen an («Lebenszyklus einer Rolle»).
     *
     * @throws AssignmentRefused
     */
    private static function assertRoleOpen(Assignment $assignment): void
    {
        $role = $assignment->functionRole;
        if ($role !== null && RoleCatalog::isCustomKey($role) && CustomRoles::enabled() && ! CustomRoles::has($assignment->organizationId, $role)) {
            throw new AssignmentRefused(['Diese eigene Rolle führt die Organisation nicht oder sie ist archiviert (R4).'], StepReason::RoleUnavailable);
        }
        if ($role !== null && RoleCatalog::isCustomKey($role) && CustomRoles::retired($assignment->organizationId, $role)) {
            throw new AssignmentRefused(['Die Rolle ist abgelöst und nimmt keine neuen Zuweisungen an (R23).'], StepReason::RoleUnavailable);
        }
        if ($assignment->functionRole !== null && AccessLocks::roleBlocked(strtolower($assignment->organizationId), $assignment->functionRole)) {
            throw new AssignmentRefused(['Die Rolle ist gesperrt und nimmt keine neuen Zuweisungen an (R37).'], StepReason::RoleUnavailable);
        }
    }

    /**
     * Beendete Zuweisungen nach der Aufbewahrungsfrist löschen (E40: «Rollenverwaltung und Zuordnungen», ab Werk
     * 5 Jahre ab Ende der Zuweisung; `eduksx.access_assignments.retention_years`). Beendet ist eine Zuweisung mit
     * dem Entzug, der Ablehnung oder dem Ablauf. Vermerkt wird nur die Anzahl. Läuft täglich mit
     * `eduksx:zuweisungen-pruefen`.
     *
     * @return int Anzahl gelöschter Zuweisungen
     */
    public static function prune(?DateTimeImmutable $now = null): int
    {
        self::assertWritable();
        $years = config('eduksx.access_assignments.retention_years', 5);
        $years = is_int($years) && $years >= 1 ? $years : 5;
        $before = self::store(CarbonImmutable::instance($now ?? self::now())->subYears($years));

        return DB::transaction(function () use ($before): int {
            $ids = DB::table(self::TABLE)->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('state', self::REVOKED)->where('ended_at', '<', $before))
                ->orWhere(fn ($q) => $q->where('state', self::REJECTED)->where('decided_at', '<', $before))
                ->orWhere(fn ($q) => $q->where('state', '<>', self::REVOKED)->whereNotNull('valid_until')->where('valid_until', '<', $before)))
                ->lockForUpdate()->pluck('id')->all();
            if ($ids === []) {
                return 0;
            }
            DB::table(self::TABLE)->whereIn('id', $ids)->delete();
            SecurityLog::record('access.assignment.pruned', null, ['count' => count($ids)], null, Actor::system());

            return count($ids);
        });
    }

    /**
     * Offene Anträge verfallen {@see REQUEST_DAYS} Tage nach dem Stellen; verfallene werden nach weiteren {@see REQUEST_DAYS}
     * Tagen gelöscht (#678). Gilt auch für ruhende Anträge und nach dem Wechsel zu Ident. Der Verfall steht im
     * Sicherheitsprotokoll, die Löschung nur als Anzahl.
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @return array{expired: int, pruned: int}
     */
    public static function expireRequests(?DateTimeImmutable $now = null): array
    {
        return RequestExpiry::run(self::TABLE, 'assignment', 'access.assignment', $now);
    }

    private static function lapsed(stdClass $row): bool
    {
        return RequestExpiry::lapsed($row, self::now());
    }

    /**
     * Abgelaufene Zuweisungen: einmal je Zuweisung einen Ende-Eintrag ins Sicherheitsprotokoll schreiben. Ab ihm läuft
     * die Aufbewahrung der Einträge zu dieser Zuweisung (#188, E40). Entzug und Ablehnung schreiben ihr Ende selbst.
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     */
    public static function closeExpired(?DateTimeImmutable $now = null): int
    {
        if (! SecurityLog::installed() || ! Schema::hasColumn(SecurityLog::table(), 'hash_version')) {
            return 0;
        }
        $now = CarbonImmutable::instance($now ?? self::now());
        // ältere Abläufe nicht nachtragen: Ihr Ende-Eintrag wäre schon wieder abgelaufen
        $since = self::store($now->subDays(SecurityRetention::days('roles')));
        $count = 0;
        DB::table(self::TABLE)->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])
            ->whereNotNull('valid_until')->where('valid_until', '<', self::store($now))->where('valid_until', '>', $since)
            ->orderBy('id')->chunkById(200, function ($rows) use (&$count): void {
                $known = DB::table(SecurityLog::table())->where('action', 'access.assignment.expired')->where('target_type', 'assignment')
                    ->whereIn('target_id', $rows->pluck('id')->map(fn (mixed $id): string => strtolower((string) $id))->all())->pluck('target_id')->all();
                foreach ($rows as $row) {
                    if (in_array(strtolower((string) $row->id), $known, true)) {
                        continue;
                    }
                    SecurityLog::step('access.assignment.expired', ['type' => 'assignment', 'id' => (string) $row->id], 'ok',
                        (string) $row->organization_id, [], null, Actor::system());
                    $count++;
                }
            });

        return $count;
    }

    /** @return list<string> */
    private static function idProblems(string $account): array
    {
        return $account === '' || $account === self::SYSTEM || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1
            || (Str::isUuid($account) && $account !== strtolower($account))
            ? ['Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']
            : [];
    }

    private static function assertLocal(): void
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Zuweisungen: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; sonst führt Ident die Zuweisungen.');
        }
    }

    /** Jeder ändernde Schritt braucht das Sicherheitsprotokoll: Was sich nicht protokollieren lässt, geschieht nicht (E33). */
    private static function assertWritable(): void
    {
        self::assertLocal();
        if (! SecurityLog::installed()) {
            throw new LogicException('Zuweisungen: Das Sicherheitsprotokoll ist nicht eingerichtet (php artisan vendor:publish --tag=eduksx-security-migrations); ohne Protokoll ändert der Baustein nichts (E33).');
        }
    }

    /**
     * Wirksame Zuweisungen der handelnden Person. In einer Sitzung ohne lokale Rollen (über Ident, Entra ID oder Google)
     * keine: Sie handelt dort auch in der Rechteverwaltung nicht mit lokalen Rechten (MX3, MX11). Jede Prüfung, ob die
     * handelnde Person etwas darf, geht über diese Stelle, nie über {@see effective()}.
     *
     * @internal
     *
     * @return array<string, Assignment>
     */
    public static function own(string $organizationId, string $by): array
    {
        return AccessSession::actsLocally($by) ? self::effective($organizationId, $by) : [];
    }

    /**
     * Wirksame Zuweisungen des Kontos, das eine Zusatzrolle trägt oder erhalten soll (E133). Nie für die handelnde Person: Was
     * sie darf, sagen {@see own()} und {@see authority()}.
     *
     * @return array<string, Assignment>
     */
    private static function held(string $organizationId, string $subject, ?DateTimeImmutable $at = null): array
    {
        return self::effective($organizationId, $subject, $at);
    }

    /**
     * Zuweisungen, mit denen die handelnde Person an Zuweisungen etwas tun darf (MX11): in einer lokalen Sitzung die
     * eigenen wirksamen ({@see own()}), in einer Sitzung über Ident die aus dem geprüften Token dieser Anfrage
     * ({@see ClaimAuthority::assignments()}), nie beide. Nur für Schritte an Zuweisungen; eigene Rollen, Zuordnung,
     * Freigaben des Manifests, Sperren von Konten und Halte behalten ihre eigenen Regeln.
     *
     * @internal
     *
     * @return array<string, Assignment>
     */
    public static function authority(string $organizationId, string $by): array
    {
        return AccessSession::actsLocally($by) ? self::own($organizationId, $by) : ClaimAuthority::assignments($organizationId, $by);
    }

    /**
     * Ist das dieselbe Person, auch unter einer Kennung aus Ident? Für die Regeln der zweiten Person (R32, E26, E36):
     * Eine andere Kennung macht aus einer Person keine zweite.
     */
    private static function same(string $by, ?string $other): bool
    {
        return $other !== null && ($by === $other || in_array($other, self::references($by), true));
    }

    /**
     * Ist das dieselbe Person ({@see same()})? Für die Anzeige der möglichen Schritte.
     *
     * @internal
     */
    public static function isSame(string $by, string $other): bool
    {
        return self::same($by, $other);
    }

    /** @return non-empty-list<string> */
    private static function references(string $by): array
    {
        return AccessState::connected() ? LocalStanding::references($by) : [$by];
    }

    /**
     * Hat das Konto mit dieser Zuweisung zu tun: begünstigt, antragstellend oder in der Organisation mit einem Recht
     * der Rechteverwaltung? Alle anderen erfahren nicht, ob es die Zuweisung gibt und in welchem Zustand sie ist.
     */
    private static function involved(stdClass $row, string $by): bool
    {
        if ($by === $row->subject || $by === $row->requested_by_id) {
            return true;
        }
        foreach (self::authority((string) $row->organization_id, $by) as $own) {
            if ($own->delegatedFrom === null && $own->functionRole !== null
                && (AccessAdministration::rights($own->functionRole) !== [] || $own->functionRole === AccessAdministration::SERVICE_ACCOUNT_MANAGER)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Das Schulpräsidium hebt die Sperre eines Organisations-Admins auf, wenn die Organisation sonst keinen wirksamen
     * hat (E72); sperren darf es damit nicht. Ebenso bestätigt es die letzte genehmigende Stelle (E48).
     *
     * @param  string  $id  ID der Zuweisung, um die es geht
     * @param  list<string>  $roles  Funktionsrollen, bei denen das Schulpräsidium entscheiden darf, solange kein anderer Organisations-Admin wirksam ist
     */
    private static function presidentFor(string $by, Assignment $target, string $id, array $roles = [self::ORG_ADMIN]): bool
    {
        if (! in_array($target->functionRole, $roles, true) || self::others(strtolower($target->organizationId), $id, [self::ORG_ADMIN]) > 0) {
            return false;
        }
        foreach (self::own($target->organizationId, $by) as $own) {
            if ($own->functionRole === self::PRESIDENT && $own->delegatedFrom === null && GrantAuthority::covers($own, $target, Module::key())) {
                return true;
            }
        }

        return false;
    }

    private static function log(string $action, string $organizationId, string $id, string $by, ?string $reason = null): void
    {
        if (in_array($action, ['access.assignment.granted', 'access.assignment.approved', 'access.assignment.installed', 'access.delegation.approved'], true)) {
            AccessAlerts::assigned($id);   // neue erhöhte Rechte melden (#298)
        }
        if (! SecurityLog::installed()) {
            return;
        }
        // nur IDs: wer, an welcher Zuweisung; Rolle, Konto und Grundlage stehen in der Zuweisung selbst
        // die Zuweisung ist zugleich das Ziel: Daran hängt die Frist ab dem Ende der Zuweisung (#188, E40)
        $target = ['type' => 'assignment', 'id' => $id];
        if ($by === self::SYSTEM) {
            SecurityLog::step($action, $target, null, $organizationId, ['assignment_id' => $id, ...AccessSession::logSource()], $reason, Actor::system());

            return;
        }
        SecurityLog::step($action, $target, null, $organizationId, ['assignment_id' => $id, ...(Str::isUuid($by) ? [] : ['by' => $by]), ...AccessSession::logSource()], null,
            new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function store(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function read(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($time, 0, 19), new DateTimeZone('UTC'));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
