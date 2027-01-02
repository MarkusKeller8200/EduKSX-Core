<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Plattformrollen im lokalen Betrieb (docs/KONZEPT-ROLLEN.md E82; Architektur KONZEPT-ROLLEN RO9; #292): Ein Modul im
 * Modus `platform` oder `hybrid` vergibt Plattformrollen ohne Ident nach denselben Regeln wie mit Ident (E41).
 *
 * - Eine Plattformrolle ist eine Modulrolle, deren Rechte im Kontext `platform` liegen. Sie hat keine Organisation und
 *   keinen Geltungsbereich und liegt in einer eigenen Tabelle: Kein Weg führt in den Kontext einer Organisation (R45).
 * - «Plattformbetrieb» ist, wer die Betriebsrolle wirksam hat (`operator_role` im Manifest). Die ersten
 *   Betriebsrollen setzt installOperator() auf schriftlichen Auftrag, solange weniger als zwei wirksam sind.
 * - Jede weitere Vergabe ist ein Antrag und wirkt erst mit der Bestätigung einer zweiten Person des Plattformbetriebs,
 *   nie der antragstellenden und nie der begünstigten; ohne zweite Person bleibt der Antrag offen.
 * - Antrag, Bestätigung, Entsperren und Entzug verlangen eine frische Bestätigung mit dem zweiten Faktor (Step-up).
 * - Jede Plattformrolle gilt höchstens 12 Monate und wird halbjährlich überprüft; 30 Tage nach einer versäumten
 *   Überprüfung ist sie gesperrt. Die letzte wirksame Betriebsrolle wird nicht gesperrt, sondern gemeldet, und lässt
 *   sich nicht entziehen.
 * - Nur Personen und Servicekonten, keine Gäste (E64).
 * - Leichte Stufe (E87, E88; Architektur RO13; #326): Eine im Manifest gekennzeichnete fachliche Plattformrolle
 *   ({@see AccessManifest::functionalPlatformRoles()}) vergibt mit grant() eine Person mit dem Plattformrecht der
 *   Rechteverwaltung (`grant_ability` im Manifest), mit zweitem Faktor, ohne zweite Person; nie an sich
 *   selbst, nur an Personen (Servicekonten immer nach E41, FP8), und nicht, wer ein Kontrollrecht hat, etwa das
 *   Sicherheitsprotokoll lesen darf (`category: governance`, FP3). Höchstens 12 Monate, Überprüfung jährlich, Sperre 30 Tage nach versäumter
 *   Überprüfung (FP5). Jede Vergabe löst {@see PlatformRoleGranted} aus; der Plattformbetrieb sichtet sie mit sight()
 *   (FP6). Überprüfen, Entsperren und Entziehen einer solchen Rolle darf der Plattformbetrieb oder wer vergeben darf.
 * - Sperre, Entsperren und Entzug stehen sofort im Sperrstand der Plattform ({@see AccessState::PLATFORM}, E62).
 * - Jeder Schritt steht im Sicherheitsprotokoll: nur ID der Zuweisung und Schritt. Ohne Protokoll ändert sich nichts.
 *
 * Gilt im lokalen Betrieb (`eduksx.access_state.local`) und, wenn eingeschaltet, neben Ident (E108). Dann vergibt das
 * Modul lokal nur noch fachliche Plattformrollen (MX8), und zwar aus einer Sitzung über Ident, deren Token das Recht der
 * Rechteverwaltung gibt (MX11); Betriebs- und Kontrollrollen kommen aus Ident. Ein Notfallkonto wirkt nur mit seiner
 * Rolle und entscheidet hier nichts (MX10). Tabelle:
 * `php artisan vendor:publish --tag=eduksx-access-assignment-migrations`.
 *
 * @experimental
 */
final class PlatformAssignments
{
    public const REQUESTED = 'requested';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    public const SUSPENDED = 'suspended';

    public const REVOKED = 'revoked';

    public const TABLE = 'access_platform_assignments';

    /** Art des Ziels im Sicherheitsprotokoll; daran hängt die Frist ab dem Ende der Zuweisung. */
    public const TARGET = 'platform_assignment';

    /** Eine Plattformrolle gilt höchstens so viele Monate (E41). */
    public const MAX_MONTHS = 12;

    /** Überprüfung alle so viele Monate (E41). */
    public const REVIEW_MONTHS = 6;

    /** So viele Tage nach einer versäumten Überprüfung wird gesperrt (E41). */
    public const GRACE_DAYS = 30;

    /** Stufe der Vergabe: E41 mit zweiter Person. */
    public const TIER_STANDARD = 'standard';

    /** Stufe der Vergabe: fachliche Plattformrolle ohne zweite Person (E88, RO13). */
    public const TIER_LIGHT = 'light';

    /** Überprüfung der leichten Stufe alle so viele Monate (FP5). */
    public const REVIEW_MONTHS_LIGHT = 12;

    /** Wer ein Plattformrecht dieser Kategorie hat (Kontrolle, darunter das Lesen des Sicherheitsprotokolls), vergibt keine fachlichen Plattformrollen (FP3). */
    public const CONTROL_CATEGORY = 'governance';

    /** Der Installationsbefehl gilt, solange weniger als so viele Betriebsrollen wirksam sind. */
    public const OPERATORS_BY_ORDER = 2;

    /** Auftragsreferenz: Geschäfts- oder Beschlussnummer ohne Leerzeichen und mit mindestens einer Ziffer, damit kein Name hineinpasst. */
    public const REFERENCE_PATTERN = '/^(?=[^0-9]*[0-9])[A-Za-z0-9][A-Za-z0-9.\/_-]{0,49}$/';

    public const REFERENCE_HINT = 'Bitte nur die Geschäfts- oder Beschlussnummer des Auftrags angeben (Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich, ohne Leerzeichen, mit mindestens einer Ziffer; höchstens 50 Zeichen).';

    private const SYSTEM = 'system';

    private const NOT_OPERATOR = 'Für diesen Schritt fehlt die wirksame Betriebsrolle der Plattform (E41).';

    private const NO_FACTOR = 'Dieser Schritt verlangt eine frische Bestätigung mit dem zweiten Faktor (E41).';

    private const NOT_GRANTER = 'Für diesen Schritt fehlt das Plattformrecht der Rechteverwaltung, oder es trifft mit dem Leserecht auf das Sicherheitsprotokoll zusammen (E88, FP3).';

    private const EMERGENCY = 'Ein Notfallkonto erhält seine Plattformrolle nur mit eduksx:notfallkonto-rolle (MX10).';

    private const NOT_LOCAL = 'Neben EduKSX-Ident vergibt das Modul lokal nur fachliche Plattformrollen, und nur an Konten, die nicht mit Ident verknüpft sind (MX5, MX8).';

    private const FIXED = 'Die Rolle eines Notfallkontos ist fest. Setzen und entfernen lässt sie sich nur mit dem Befehl auf dem Server (MX10).';

    private const OWN = 'Niemand vergibt sich selbst eine Rolle (R6, FP3).';

    /** Wer einen Schritt tun darf: der Plattformbetrieb, wer fachliche Plattformrollen vergibt, oder beide. */
    private const BY_OPERATOR = 'operator';

    private const BY_GRANTER = 'granter';

    private const BY_EITHER = 'either';

    /** Ist der Baustein nutzbar: lokaler Betrieb, Modus mit Plattformrechten, Tabelle und Betriebsrolle vorhanden? */
    public static function enabled(): bool
    {
        return AccessState::enabled() && AccessState::local() && AccessState::platformNeeded()
            && self::operatorRole() !== null && Schema::hasTable(self::TABLE);   // fehlt die Spalte `tier`, scheitert der tägliche Lauf laut (assertWritable)
    }

    /**
     * Plattformrollen des Manifests: Modulrollen, deren Rechte im Kontext der Plattform liegen.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $roles = [];
        foreach ((array) ($manifest['roles'] ?? []) as $role => $abilities) {
            if (! is_string($role) || ! is_array($abilities) || $abilities === []) {
                continue;
            }
            foreach ($abilities as $ability) {
                if (! is_string($ability) || AccessManifest::context($manifest, $ability) !== 'platform') {
                    continue 2;   // gemischte oder unklare Rolle: nie eine Plattformrolle (R45)
                }
            }
            $roles[] = $role;
        }
        // Rolle des Core für das Protokoll der Plattform (RO16, PP4): in jedem Modul mit Plattformkontext
        if (PlatformAudit::available() && ! in_array(PlatformAudit::ROLE, $roles, true)) {
            $roles[] = PlatformAudit::ROLE;
        }

        return $roles;
    }

    /** Betriebsrolle: die Plattformrolle, deren Inhaberinnen und Inhaber der Plattformbetrieb sind; null, wenn keine gültige genannt ist. */
    public static function operatorRole(): ?string
    {
        $role = PlatformRoleSource::value(AccessManifest::OPERATOR_ROLE);

        return is_string($role) && $role !== PlatformAudit::ROLE && in_array($role, self::roles(), true) && ! in_array($role, self::lightRoles(), true) ? $role : null;
    }

    /**
     * Fachliche Plattformrollen (E87): im Manifest gekennzeichnet und Plattformrollen. Bei ungültigem Manifest keine,
     * damit die leichte Stufe nie ohne geprüfte Rechte gilt (FP2).
     *
     * @return list<string>
     */
    public static function lightRoles(): array
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $marked = AccessManifest::functionalPlatformRoles($manifest);
        if ($marked === [] || ! AccessManifest::isValid($manifest)) {
            return [];
        }

        return array_values(array_intersect($marked, self::roles()));
    }

    /**
     * Plattformrecht der Rechteverwaltung, das fachliche Plattformrollen vergibt (E88, FP3): ein Recht des Manifests im
     * Kontext der Plattform mit `category: access`, das in keiner fachlichen Plattformrolle steht. Null ohne gültige
     * Angabe; dann gibt es die leichte Stufe nicht.
     */
    public static function grantAbility(): ?string
    {
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $ability = PlatformRoleSource::value(AccessManifest::GRANT_ABILITY);
        $definition = is_string($ability) && is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
        if (! is_string($ability) || ! is_array($definition) || ($definition['category'] ?? null) !== 'access'
            || AccessManifest::context($manifest, $ability) !== 'platform') {
            return null;
        }
        $light = self::lightRoles();
        if ($light === []) {
            return null;
        }
        foreach ($light as $role) {
            if (in_array($ability, (array) ($manifest['roles'][$role] ?? []), true)) {
                return null;
            }
        }

        return $ability;
    }

    /**
     * Darf das Konto jetzt fachliche Plattformrollen vergeben (FP3)? Person mit einer wirksamen Plattformrolle, die das
     * Recht der Rechteverwaltung enthält, und ohne Kontrollrecht (`category: governance`, darunter das Leserecht auf
     * das Sicherheitsprotokoll).
     */
    public static function isGranter(string $subject): bool
    {
        $ability = self::grantAbility();
        if ($ability === null || $subject === '' || $subject === self::SYSTEM) {
            return false;
        }
        /** @var array<array-key, mixed> $manifest */
        $manifest = (array) config('eduksx.access', []);
        $has = false;
        $roles = AccessSession::platformRolesOf($subject);
        if ($roles === null && AccessState::beside()) {
            return false;   // neben Ident nur aus einer Sitzung über Ident (MX8, MX11)
        }
        foreach ($roles ?? self::personRoles($subject) as $role) {
            if ($role === PlatformAudit::ROLE) {
                return false;   // die Rolle des Core liest das Protokoll: Kontrolle, nie zusammen mit Vergabe (FP3, RO16)
            }
            foreach ((array) ($manifest['roles'][$role] ?? []) as $granted) {
                if (! is_string($granted)) {
                    continue;
                }
                if ((($manifest['abilities'][$granted] ?? [])['category'] ?? null) === self::CONTROL_CATEGORY) {
                    return false;   // Vergabe nie zusammen mit Kontrolle und Leserecht auf das Protokoll (FP3)
                }
                $has = $has || $granted === $ability;
            }
        }

        return $has;
    }

    /**
     * Fachliche Plattformrolle in der leichten Stufe vergeben (E88; Architektur RO13 FP3, FP5–FP8): sofort wirksam,
     * ohne zweite Person. Nur an Personen; ein Servicekonto erhält jede Plattformrolle mit request() und approve().
     *
     * @param  DateTimeImmutable  $validUntil  Ende, exklusiv; höchstens 12 Monate ab jetzt
     * @param  string  $by  Konto mit dem Plattformrecht der Rechteverwaltung, das vergibt
     * @param  bool  $freshFactor  Liegt eine frische Bestätigung mit dem zweiten Faktor vor (`StepUp::isFresh()`)?
     * @return string ID der Zuweisung
     *
     * @throws AssignmentRefused
     */
    public static function grant(string $subject, string $role, DateTimeImmutable $validUntil, string $by, bool $freshFactor): string
    {
        self::assertWritable();
        if (self::grantAbility() === null) {
            throw new LogicException('Plattformrollen: Für die leichte Stufe braucht das Manifest mit `grant_ability` ein Plattformrecht der Rechteverwaltung (category access) und mindestens eine fachliche Plattformrolle (E87, E88).');
        }
        $now = self::now();
        $problems = self::subjectProblems($subject);
        if (! in_array($role, self::lightRoles(), true)) {
            $problems[] = 'Die Rolle ist keine fachliche Plattformrolle dieses Moduls; sie wird nach E41 mit zweiter Person vergeben (FP1).';
        }
        if ($validUntil <= $now) {
            $problems[] = 'Das Ende liegt nicht in der Zukunft.';
        } elseif ($validUntil > $now->addMonths(self::MAX_MONTHS)) {
            $problems[] = 'Fachliche Plattformrollen gelten höchstens 12 Monate (FP5).';
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }
        self::authorize($by, $freshFactor, 'access.platform.granted', null, self::BY_GRANTER);
        if ($by === $subject) {
            self::deny('access.platform.granted', null, $by, 'own');
            throw new AssignmentRefused([self::OWN]);
        }
        self::assertAssignable(Assignment::PERSON, $subject, $role);
        LocalStanding::assertNotPaused();

        $id = DB::transaction(function () use ($subject, $role, $validUntil, $by, $now): string {
            AccessState::hold(AccessState::PLATFORM);
            if (! self::isGranter($by)) {
                throw new AssignmentRefused([self::NOT_GRANTER]);
            }
            $taken = self::live()->where('subject', $subject)->where('role', $role)
                ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->where('valid_until', '>', self::store($now))->lockForUpdate()->get()
                ->contains(fn (stdClass $row): bool => ! RequestExpiry::lapsed($row, $now));
            if ($taken) {
                throw new AssignmentRefused(['Dieses Konto hat die Rolle bereits oder ein Antrag dafür ist offen.']);
            }
            $id = self::insert(Assignment::PERSON, $subject, $role, $now, $validUntil, self::ACTIVE, $by, null, self::TIER_LIGHT,
                ['decided_by_id' => $by, 'decided_at' => self::store($now), 'reviewed_at' => self::store($now)]);
            self::log('access.platform.granted', $id, $by);

            return $id;
        });
        event(new PlatformRoleGranted($id));   // Meldung an den Plattformbetrieb (FP6), erst nach dem Speichern

        return $id;
    }

    /**
     * Vergabe der leichten Stufe nachträglich sichten (FP6): nur der Plattformbetrieb, mit zweitem Faktor; nie die
     * Person, die vergeben hat, und nie die begünstigte. Wer etwas beanstandet, entzieht die Rolle mit revoke().
     *
     * @throws AssignmentRefused
     */
    public static function sight(string $id, string $by, bool $freshFactor): void
    {
        self::authorize($by, $freshFactor, 'access.platform.sighted', $id);
        self::change($id, function (stdClass $row) use ($by): array {
            self::recheck($by);
            if (($row->tier ?? self::TIER_STANDARD) !== self::TIER_LIGHT || $row->sighted_at !== null) {
                throw new AssignmentRefused(['Sichten lässt sich nur eine noch nicht gesichtete Vergabe der leichten Stufe (FP6).']);
            }
            if ($by === $row->requested_by_id || $by === $row->subject) {
                throw new AssignmentRefused(['Sichten muss jemand anderes als die Person, die vergeben hat, und die begünstigte (FP6).']);
            }

            return ['sighted_at' => self::store(self::now()), 'sighted_by_id' => $by];
        }, 'access.platform.sighted', $by);
    }

    /**
     * Betriebsrolle auf schriftlichen Auftrag setzen (E82; wie der erste Organisations-Admin, E54). Nur solange weniger
     * als zwei Betriebsrollen wirksam, beantragt oder gesperrt sind; alle weiteren vergibt der Plattformbetrieb selbst.
     * Steht als Schritt des Systems mit der Auftragsreferenz im Sicherheitsprotokoll.
     *
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des schriftlichen Auftrags, keine Namen
     *
     * @throws AssignmentRefused
     */
    public static function installOperator(string $subject, string $reference): string
    {
        self::assertWritable();
        $role = (string) self::operatorRole();
        $reference = trim($reference);
        $problems = self::subjectProblems($subject);
        if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {
            $problems[] = self::REFERENCE_HINT;
        }
        $separation = PlatformAudit::separationProblem($subject, $role);
        if ($separation !== null) {
            $problems[] = $separation;
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }
        // Zwischen dem Anschluss an Ident und dem Stichtag erlaubt, damit keine Lücke entsteht (PE1, #563)
        $transition = AccessState::connected() && ! PlatformCutover::reached() && LocalStanding::allows($subject) && ! LocalStanding::isEmergencyAccount($subject);
        if (! $transition) {
            self::assertAssignable(Assignment::PERSON, $subject, $role);
        }

        return DB::transaction(function () use ($subject, $role, $reference, $transition): string {
            AccessState::hold(AccessState::PLATFORM);
            if ($transition && self::operators(null) >= self::OPERATORS_BY_ORDER) {
                throw new AssignmentRefused(['Der Plattformbetrieb hat bereits zwei Personen. Weitere Rollen kommen aus EduKSX-Ident (PE1).']);
            }
            $now = self::now();
            $open = self::live()->where('role', $role)->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])
                ->where('valid_until', '>', self::store($now))->lockForUpdate()->get()
                ->reject(fn (stdClass $row): bool => $row->actor === Assignment::PERSON && LocalStanding::isEmergencyAccount((string) $row->subject));   // wirken nicht (#544)
            if (! $transition && $open->count() >= self::OPERATORS_BY_ORDER) {
                throw new AssignmentRefused(['Der Plattformbetrieb hat bereits zwei Personen; weitere Rollen vergibt er selbst mit einer zweiten Person (E41).']);
            }
            if ($open->contains(fn (stdClass $row): bool => $row->subject === $subject)) {
                throw new AssignmentRefused(['Dieses Konto hat die Betriebsrolle bereits oder ein Antrag dafür ist offen.']);
            }
            $id = self::insert(Assignment::PERSON, $subject, $role, $now, $now->addMonths(self::MAX_MONTHS), self::ACTIVE, self::SYSTEM, $reference);
            DB::table(self::TABLE)->where('id', $id)->update(['reviewed_at' => self::store($now)]);
            self::log('access.platform.installed', $id, self::SYSTEM, $reference);

            return $id;
        });
    }

    /**
     * Plattformrolle beantragen. Immer ein Antrag: wirksam erst mit approve() durch eine zweite Person (E41).
     *
     * @param  string  $actor  {@see Assignment::PERSON} oder {@see Assignment::SERVICE}
     * @param  DateTimeImmutable  $validUntil  Ende, exklusiv; höchstens 12 Monate ab jetzt
     * @param  string  $by  Konto des Plattformbetriebs, das beantragt
     * @param  bool  $freshFactor  Liegt eine frische Bestätigung mit dem zweiten Faktor vor (`StepUp::isFresh()`)?
     * @return string ID der Zuweisung
     *
     * @throws AssignmentRefused
     */
    public static function request(string $actor, string $subject, string $role, DateTimeImmutable $validUntil, string $by, bool $freshFactor): string
    {
        self::assertWritable();
        $now = self::now();
        $problems = self::subjectProblems($subject);
        if (! in_array($actor, [Assignment::PERSON, Assignment::SERVICE], true)) {
            $problems[] = 'Im Plattformkontext erhalten nur Personen und Servicekonten Rechte, keine Gäste (E64).';
        }
        if (! in_array($role, self::roles(), true)) {
            $problems[] = 'Die Rolle ist keine Plattformrolle dieses Moduls (R45).';
        }
        if ($validUntil <= $now) {
            $problems[] = 'Das Ende liegt nicht in der Zukunft.';
        } elseif ($validUntil > $now->addMonths(self::MAX_MONTHS)) {
            $problems[] = 'Plattformrollen gelten höchstens 12 Monate (E41).';
        }
        if ($role === PlatformAudit::ROLE && $actor !== Assignment::PERSON) {
            $problems[] = 'Die Rolle «'.PlatformAudit::ROLE_LABEL.'» erhalten nur Personen (PP1).';
        }
        $separation = PlatformAudit::separationProblem($subject, $role);
        if ($separation !== null) {
            $problems[] = $separation;
        }
        if ($problems !== []) {
            throw new AssignmentRefused($problems);
        }

        self::authorize($by, $freshFactor, 'access.platform.requested');
        self::assertAssignable($actor, $subject, $role);
        LocalStanding::assertNotPaused();

        return DB::transaction(function () use ($actor, $subject, $role, $validUntil, $by, $now): string {
            AccessState::hold(AccessState::PLATFORM);
            self::recheck($by);
            $taken = self::live()->where('subject', $subject)->where('role', $role)
                ->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])->where('valid_until', '>', self::store($now))->lockForUpdate()->get()
                ->contains(fn (stdClass $row): bool => ! RequestExpiry::lapsed($row, $now));
            if ($taken) {
                throw new AssignmentRefused(['Dieses Konto hat die Rolle bereits oder ein Antrag dafür ist offen.']);
            }
            $id = self::insert($actor, $subject, $role, $now, $validUntil, self::REQUESTED, $by, null);
            self::log('access.platform.requested', $id, $by);

            return $id;
        });
    }

    /**
     * Antrag bestätigen: nur eine zweite Person des Plattformbetriebs, nie die antragstellende, nie die begünstigte.
     *
     * @throws AssignmentRefused
     */
    public static function approve(string $id, string $by, bool $freshFactor): void
    {
        self::authorize($by, $freshFactor, 'access.platform.approved', $id);
        self::change($id, function (stdClass $row) use ($by): array {
            self::recheck($by);
            if ($row->state !== self::REQUESTED) {
                throw new AssignmentRefused(['Der Antrag ist nicht mehr offen.']);
            }
            if (RequestExpiry::lapsed($row, self::now())) {
                throw new AssignmentRefused(['Der Antrag ist nach '.Assignments::REQUEST_DAYS.' Tagen verfallen. Bitte den Antrag neu stellen.']);
            }
            if (self::read((string) $row->valid_until) <= self::now()) {
                throw new AssignmentRefused(['Die beantragte Gültigkeit ist abgelaufen. Bitte den Antrag neu stellen.']);
            }
            if ($by === $row->requested_by_id || $by === $row->subject) {
                throw new AssignmentRefused(['Bestätigen muss eine zweite Person des Plattformbetriebs: nicht die antragstellende und nicht die begünstigte (E41).']);
            }
            if (! in_array((string) $row->role, self::roles(), true)) {
                throw new AssignmentRefused(['Die Rolle ist keine Plattformrolle dieses Moduls mehr (R45).']);
            }
            self::assertAssignable((string) $row->actor, (string) $row->subject, (string) $row->role);
            $separation = PlatformAudit::separationProblem((string) $row->subject, (string) $row->role);
            if ($separation !== null) {
                throw new AssignmentRefused([$separation]);   // Karenz erneut bei der Bestätigung (PP5)
            }
            $now = self::store(self::now());

            return ['state' => self::ACTIVE, 'decided_by_id' => $by, 'decided_at' => $now, 'reviewed_at' => $now];
        }, 'access.platform.approved', $by);
    }

    /**
     * Antrag ablehnen oder zurückziehen. Zurückziehen darf die antragstellende Person; die begünstigte lehnt einen
     * Antrag für sich ebenfalls ab. Alle anderen brauchen die Betriebsrolle.
     *
     * @throws AssignmentRefused
     */
    public static function reject(string $id, string $by): void
    {
        self::change($id, function (stdClass $row) use ($by): array {
            if ($by !== $row->requested_by_id && $by !== $row->subject) {
                self::recheck($by);
            }
            if ($row->state !== self::REQUESTED) {
                throw new AssignmentRefused(['Der Antrag ist nicht mehr offen.']);
            }

            return ['state' => self::REJECTED, 'decided_by_id' => $by, 'decided_at' => self::store(self::now())];
        }, 'access.platform.rejected', $by);
    }

    /**
     * Wirksame Plattformrolle überprüfen und bestätigen (halbjährlich, E41; leichte Stufe jährlich, FP5), mit frischem
     * zweitem Faktor. Nie die begünstigte Person selbst. Eine Rolle der leichten Stufe überprüft auch, wer vergeben darf.
     *
     * @throws AssignmentRefused
     */
    public static function review(string $id, string $by, bool $freshFactor): void
    {
        self::authorize($by, $freshFactor, 'access.platform.reviewed', $id, self::isLight($id) ? self::BY_EITHER : self::BY_OPERATOR);
        self::change($id, function (stdClass $row) use ($by): array {
            self::recheckFor($row, $by);
            if ($row->state !== self::ACTIVE || $by === $row->subject) {
                throw new AssignmentRefused(['Überprüfen lässt sich nur eine wirksame Plattformrolle, und nie die eigene (E41).']);
            }
            if (self::grantedBy($row, $by)) {
                throw new AssignmentRefused(['Eine Vergabe der leichten Stufe überprüft jemand anderes als die Person, die vergeben hat (FP5).']);
            }

            return ['reviewed_at' => self::store(self::now()), 'review_reported_at' => null];
        }, 'access.platform.reviewed', $by);
    }

    /**
     * Gesperrte Plattformrolle wieder freigeben; zählt als Überprüfung. Nie die begünstigte Person selbst.
     *
     * @throws AssignmentRefused
     */
    public static function resume(string $id, string $by, bool $freshFactor): void
    {
        self::authorize($by, $freshFactor, 'access.platform.resumed', $id, self::isLight($id) ? self::BY_EITHER : self::BY_OPERATOR);
        self::change($id, function (stdClass $row) use ($by): array {
            self::recheckFor($row, $by);
            if ($row->state !== self::SUSPENDED || $by === $row->subject) {
                throw new AssignmentRefused(['Entsperren lässt sich nur eine gesperrte Plattformrolle, und nie die eigene (E41).']);
            }
            if (self::grantedBy($row, $by)) {
                throw new AssignmentRefused(['Eine Vergabe der leichten Stufe entsperrt jemand anderes als die Person, die vergeben hat (FP5).']);
            }
            self::assertAssignable((string) $row->actor, (string) $row->subject, (string) $row->role);

            AccessState::record(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'unlocked', (string) $row->id);

            return ['state' => self::ACTIVE, 'reviewed_at' => self::store(self::now()), 'resumed_at' => self::store(self::now()), 'review_reported_at' => null];
        }, 'access.platform.resumed', $by);
    }

    /**
     * Plattformrolle entziehen. Die letzte wirksame Betriebsrolle lässt sich nicht entziehen (E41).
     *
     * @throws AssignmentRefused
     */
    public static function revoke(string $id, string $by, bool $freshFactor): void
    {
        self::authorize($by, $freshFactor, 'access.platform.revoked', $id, self::isLight($id) ? self::BY_EITHER : self::BY_OPERATOR);
        self::change($id, function (stdClass $row) use ($by): array {
            self::recheckFor($row, $by);
            if (! in_array($row->state, [self::ACTIVE, self::SUSPENDED], true)) {
                throw new AssignmentRefused(['Entziehen lässt sich nur eine wirksame oder gesperrte Plattformrolle.']);
            }
            if ($row->dormant_at === null && $row->role === self::operatorRole() && $row->state === self::ACTIVE
                && ! LocalStanding::isEmergencyAccount((string) $row->subject) && self::operators((string) $row->id) === 0) {
                throw new AssignmentRefused(['Die letzte wirksame Betriebsrolle der Plattform lässt sich nicht entziehen (E41).']);
            }
            AccessState::record(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'revoked', (string) $row->id);   // sofort im Sperrstand der Plattform (E62)

            return ['state' => self::REVOKED, 'ended_by_id' => $by, 'ended_at' => self::store(self::now())];
        }, 'access.platform.revoked', $by);
    }

    /**
     * Versäumte Überprüfungen (E41): Was 30 Tage nach der fälligen Überprüfung nicht bestätigt ist, wird gesperrt. Die
     * letzte wirksame Betriebsrolle bleibt und wird stattdessen einmal am Tag gemeldet ({@see PlatformReviewOverdue}).
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @return array{suspended: int, reported: int}
     */
    public static function lockOverdue(?DateTimeImmutable $now = null): array
    {
        self::assertWritable();
        $now = CarbonImmutable::instance($now ?? self::now());
        $limits = [
            self::TIER_STANDARD => self::store($now->subMonths(self::REVIEW_MONTHS)->subDays(self::GRACE_DAYS)),
            self::TIER_LIGHT => self::store($now->subMonths(self::REVIEW_MONTHS_LIGHT)->subDays(self::GRACE_DAYS)),   // FP5
        ];
        $result = ['suspended' => 0, 'reported' => 0];
        $ids = self::live()->where('state', self::ACTIVE)->where('valid_until', '>', self::store($now))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('tier', self::TIER_STANDARD)->where('reviewed_at', '<=', $limits[self::TIER_STANDARD]))
                ->orWhere(fn ($q) => $q->where('tier', self::TIER_LIGHT)->where('reviewed_at', '<=', $limits[self::TIER_LIGHT])))
            ->orderBy('id')->pluck('id')->all();
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $now, $limits, &$result): void {
                AccessState::hold(AccessState::PLATFORM);
                $row = self::live()->where('id', $id)->lockForUpdate()->first();
                if ($row === null || $row->state !== self::ACTIVE || (string) $row->reviewed_at > ($limits[(string) $row->tier] ?? $limits[self::TIER_STANDARD])) {
                    return;
                }
                if ($row->role === self::operatorRole() && self::operators((string) $row->id) === 0) {
                    if ($row->review_reported_at === null || self::read((string) $row->review_reported_at) <= $now->subDay()) {
                        DB::table(self::TABLE)->where('id', $id)->update(['review_reported_at' => self::store($now), 'updated_at' => self::store($now), 'updated_by_id' => self::SYSTEM]);
                        self::log('access.platform.review_overdue', (string) $id, self::SYSTEM);
                        event(new PlatformReviewOverdue((string) $id));
                        $result['reported']++;
                    }

                    return;
                }
                DB::table(self::TABLE)->where('id', $id)->update(['state' => self::SUSPENDED, 'updated_at' => self::store($now), 'updated_by_id' => self::SYSTEM]);
                AccessState::record(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'locked', (string) $id);
                self::log('access.platform.suspended', (string) $id, self::SYSTEM, 'review');
                $result['suspended']++;
            });
        }

        return $result;
    }

    /**
     * Offene Anträge verfallen lassen und verfallene löschen, mit denselben Fristen wie {@see Assignments::expireRequests()} (#678).
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @return array{expired: int, pruned: int}
     */
    public static function expireRequests(?DateTimeImmutable $now = null): array
    {
        return RequestExpiry::run(self::TABLE, self::TARGET, 'access.platform', $now);
    }

    /**
     * Abgelaufene Plattformrollen: einmal je Zuweisung einen Ende-Eintrag ins Sicherheitsprotokoll schreiben; ab ihm
     * läuft die Aufbewahrung der Einträge zu dieser Zuweisung (E40).
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     */
    public static function closeExpired(?DateTimeImmutable $now = null): int
    {
        self::assertWritable();
        $now = CarbonImmutable::instance($now ?? self::now());
        $since = self::store($now->subDays(SecurityRetention::days('roles')));
        $count = 0;
        $ids = DB::table(self::TABLE)->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])
            ->where('valid_until', '<', self::store($now))->where('valid_until', '>', $since)->orderBy('id')->pluck('id')->all();
        foreach (array_chunk($ids, 200) as $chunk) {
            $chunk = array_map(fn (mixed $id): string => strtolower((string) $id), $chunk);
            $known = DB::table(SecurityLog::table())->where('action', 'access.platform.expired')->where('target_type', self::TARGET)
                ->whereIn('target_id', $chunk)->pluck('target_id')->all();
            foreach (array_diff($chunk, $known) as $id) {
                SecurityLog::step('access.platform.expired', ['type' => self::TARGET, 'id' => $id], 'ok', null, [], null, Actor::system());
                $count++;
            }
        }

        return $count;
    }

    /**
     * Beendete Plattformrollen nach der Frist der Zuweisungen löschen (E40; `eduksx.access_assignments.retention_years`).
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     */
    public static function prune(?DateTimeImmutable $now = null): int
    {
        if (! SecurityLog::installed() || ! Schema::hasTable(self::TABLE)) {
            return 0;   // gelöscht wird auch nach dem Wechsel zu Ident, solange die Tabelle besteht
        }
        $years = config('eduksx.access_assignments.retention_years', 5);
        $before = self::store(CarbonImmutable::instance($now ?? self::now())->subYears(is_int($years) && $years >= 1 ? $years : 5));

        return DB::transaction(function () use ($before): int {
            $count = DB::table(self::TABLE)->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('state', self::REVOKED)->where('ended_at', '<', $before))
                ->orWhere(fn ($q) => $q->where('state', self::REJECTED)->where('decided_at', '<', $before))
                ->orWhere(fn ($q) => $q->where('state', '<>', self::REVOKED)->where('valid_until', '<', $before)))->delete();
            if ($count > 0) {
                SecurityLog::record('access.platform.pruned', null, ['count' => $count], null, Actor::system());
            }

            return $count;
        });
    }

    /**
     * Was für dieses Konto jetzt gilt: bestätigt, nicht gesperrt, nicht entzogen, innerhalb der Gültigkeit, und die
     * Rolle ist noch eine Plattformrolle des Manifests. Ist das Konto im Sperrstand der Plattform gesperrt, gilt nichts.
     *
     * `held_since` ist der Beginn, frühestens die Genehmigung oder das letzte Entsperren (MX22).
     * `fixed` ist nur bei der festen Rolle der Notfallkonten true ({@see EmergencyRole}): Sie läuft nicht ab.
     *
     * @return list<array{id: string, actor: string, role: string, valid_until: DateTimeImmutable, held_since: DateTimeImmutable, fixed: bool}>
     */
    public static function effective(string $subject, ?DateTimeImmutable $at = null): array
    {
        self::assertLocal();
        if ($subject === '' || ! Schema::hasTable(self::TABLE) || AccessState::isBlocked(AccessState::PLATFORM, AccessState::ACCOUNT, $subject)) {
            return [];
        }
        $at = self::store($at ?? self::now());
        $roles = self::roles();
        $out = [];
        foreach (self::live()->where('subject', $subject)->where('state', self::ACTIVE)->where('valid_from', '<=', $at)
            ->where('valid_until', '>', $at)->orderBy('id')->get() as $row) {
            if (in_array((string) $row->role, $roles, true) && self::usable($row)
                && ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL)) {
                $out[] = ['id' => (string) $row->id, 'actor' => (string) $row->actor, 'role' => (string) $row->role, 'valid_until' => self::read((string) $row->valid_until),
                    'held_since' => max(self::read((string) $row->valid_from), self::read((string) ($row->decided_at ?? $row->created_at)), self::read((string) ($row->resumed_at ?? $row->created_at))),   // rückdatiert zählt nicht
                    'fixed' => ($row->tier ?? null) === EmergencyRole::TIER];
            }
        }

        return $out;
    }

    /** Zustand einer Zuweisung oder null. Ohne Rechteprüfung: Wer fragen darf, prüft das Modul. */
    public static function state(string $id): ?string
    {
        self::assertLocal();
        $state = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->value('state') : null;

        return is_string($state) ? $state : null;
    }

    /**
     * Übersicht für den Plattformbetrieb: offene Anträge, wirksame und gesperrte Rollen, mit fälliger Überprüfung.
     * Die Abfrage steht im Sicherheitsprotokoll.
     *
     * Wer nur vergeben darf (FP3), sieht nur die Rollen der leichten Stufe. `sighted` ist false, solange der
     * Plattformbetrieb eine Vergabe der leichten Stufe noch nicht gesichtet hat (FP6); bei der Stufe E41 immer true.
     * `dormant` nennt den Grund, wenn die Rolle neben Ident ruht ({@see DormantAssignments}), sonst null.
     *
     * @return list<array{id: string, actor: string, subject: string, role: string, state: string, valid_until: DateTimeImmutable, requested_by: string, review_due: DateTimeImmutable|null, tier: string, sighted: bool, dormant: string|null}>
     *
     * @throws AssignmentRefused
     */
    public static function overview(string $by, bool $freshFactor): array
    {
        self::assertWritable();
        self::authorize($by, $freshFactor, 'access.platform.viewed', null, self::BY_EITHER);
        $lightOnly = ! self::isOperator($by);
        $now = self::now();
        $out = [];
        foreach (DB::table(self::TABLE)->whereIn('state', [self::REQUESTED, self::ACTIVE, self::SUSPENDED])
            ->when($lightOnly, fn ($q) => $q->where('tier', self::TIER_LIGHT))
            ->where('valid_until', '>', self::store($now))->orderBy('role')->orderBy('id')->get() as $row) {
            if (RequestExpiry::lapsed($row, $now)) {
                continue;
            }
            $light = $row->tier === self::TIER_LIGHT;
            $out[] = [
                'id' => (string) $row->id, 'actor' => (string) $row->actor, 'subject' => (string) $row->subject, 'role' => (string) $row->role,
                'state' => (string) $row->state, 'valid_until' => self::read((string) $row->valid_until), 'requested_by' => (string) $row->requested_by_id,
                'review_due' => $row->state === self::ACTIVE && $row->dormant_at === null && $row->reviewed_at !== null
                    ? CarbonImmutable::instance(self::read((string) $row->reviewed_at))->addMonths($light ? self::REVIEW_MONTHS_LIGHT : self::REVIEW_MONTHS) : null,
                'tier' => (string) $row->tier, 'sighted' => ! $light || $row->sighted_at !== null,
                'dormant' => $row->dormant_reason !== null ? (string) $row->dormant_reason : null,
                'dormant_since' => $row->dormant_at !== null ? self::read((string) $row->dormant_at) : null,
            ];
        }
        SecurityLog::step('access.platform.viewed', null, 'ok', null, ['count' => count($out), ...($lightOnly ? ['light_only' => true] : []), ...self::by($by)], null,
            new Actor('user', Str::isUuid($by) ? $by : null));

        return $out;
    }

    /** Hat das Konto jetzt wirksam die Betriebsrolle? */
    public static function isOperator(string $subject): bool
    {
        $role = self::operatorRole();

        return $role !== null && in_array($role, AccessSession::platformRolesOf($subject) ?? self::personRoles($subject), true);
    }

    /**
     * Lokale Plattformrollen, mit denen eine Person in der Rechteverwaltung handelt; ein Notfallkonto mit keiner (MX10).
     *
     * @return list<string>
     */
    private static function personRoles(string $subject): array
    {
        if (LocalStanding::isEmergencyAccount($subject) || ! AccessSession::actsLocally($subject)) {
            return [];
        }

        return array_values(array_map(fn (array $entry): string => $entry['role'],
            array_filter(self::effective($subject), fn (array $entry): bool => $entry['actor'] === Assignment::PERSON)));
    }

    /** Zuweisungen, die nicht ruhen. */
    private static function live(): Builder
    {
        return DB::table(self::TABLE)->whereNull(self::TABLE.'.dormant_at');
    }

    /** Wirkt die Zeile nach den Regeln neben Ident, auch bevor der tägliche Lauf sie ruhen lässt? Ein Notfallkonto wirkt immer nur mit seiner festen Rolle (#544). */
    private static function usable(stdClass $row): bool
    {
        if (($row->tier ?? self::TIER_STANDARD) === EmergencyRole::TIER) {
            return EmergencyRole::works($row);
        }
        if (RestRegister::paused()) {
            return false;   // nach dem Zurückspielen bis zum Pflichtlauf (MX6)
        }

        return $row->actor !== Assignment::PERSON
            ? ! PlatformCutover::reached()   // Servicekonten: mit dem Stichtag (PE6)
            : (! LocalStanding::isEmergencyAccount((string) $row->subject) && LocalStanding::allowsPlatformRole((string) $row->subject, (string) $row->role));
    }

    /**
     * Neben Ident entstehen lokal nur fachliche Plattformrollen für nicht verknüpfte Konten (MX5, MX8). Ein Notfallkonto
     * erhält seine Rolle nur mit {@see EmergencyRole}, mit und ohne Ident (MX10, #544).
     *
     * @throws AssignmentRefused
     */
    private static function assertAssignable(string $actor, string $subject, string $role): void
    {
        if ($actor === Assignment::PERSON && LocalStanding::isEmergencyAccount($subject)) {
            throw new AssignmentRefused([self::EMERGENCY]);
        }
        if (AccessState::connected() && ($actor !== Assignment::PERSON || ! LocalStanding::allows($subject) || ! in_array($role, self::lightRoles(), true))) {
            throw new AssignmentRefused([self::NOT_LOCAL]);
        }
    }

    /**
     * Ruhende Plattformrolle neu vergeben (MX6): mit grant() bzw. request() nach deren Regeln, durch eine andere Person
     * als die begünstigte; die ruhende endet. Nicht für ein verknüpftes Konto und nicht für eine gesperrte Rolle.
     *
     * @return string ID der neuen Zuweisung
     *
     * @throws AssignmentRefused
     */
    public static function reinstate(string $id, string $by, bool $freshFactor): string
    {
        $light = self::isLight($id);
        self::authorize($by, $freshFactor, 'access.platform.reinstated', $id, $light ? self::BY_GRANTER : self::BY_OPERATOR);

        return DB::transaction(function () use ($id, $by, $freshFactor, $light): string {
            AccessState::hold(AccessState::PLATFORM);
            $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->lockForUpdate()->first() : null;
            if ($row === null || $row->dormant_at === null || $row->state !== self::ACTIVE || $by === $row->subject || $row->tier === EmergencyRole::TIER) {
                throw new AssignmentRefused(['Neu vergeben lässt sich nur eine ruhende, nicht gesperrte Plattformrolle, und nie die eigene (MX6).']);
            }
            if (LocalStanding::isLinked((string) $row->subject)) {   // auch, wenn Ident gerade nicht angeschlossen ist (MX6)
                throw new AssignmentRefused([self::NOT_LOCAL]);
            }
            $until = self::read((string) $row->valid_until);
            $new = $light ? self::grant((string) $row->subject, (string) $row->role, $until, $by, $freshFactor)
                : self::request((string) $row->actor, (string) $row->subject, (string) $row->role, $until, $by, $freshFactor);
            DormantAssignments::end(self::TABLE, $row, $by);
            self::log('access.platform.reinstated', (string) $row->id, $by);

            return $new;
        });
    }

    /**
     * Wie viele Servicekonten haben eine Plattformrolle, die noch wirkt?
     *
     * @internal
     */
    public static function serviceAccounts(): int
    {
        return self::live()->where('actor', Assignment::SERVICE)->whereIn('state', [self::ACTIVE, self::SUSPENDED])->where('valid_until', '>', self::store(self::now()))->distinct()->count('subject');
    }

    /**
     * Hat das Konto lokal eine Betriebsrolle, die noch nicht ruht (auch gesperrt oder nach dem Zurückspielen angehalten)? Dann verknüpft es sich erst, wenn Ident sie ihm auch gibt (PE3).
     *
     * @internal
     */
    public static function operatesLocally(string $subject): bool
    {
        $role = self::operatorRole();

        return $role !== null && AccessState::local() && ! PlatformCutover::reached() && KnownTables::has(self::TABLE) && ! LocalStanding::isEmergencyAccount($subject)
            && self::live()->where('role', $role)->where('actor', Assignment::PERSON)->where('subject', $subject)->whereIn('state', [self::ACTIVE, self::SUSPENDED])
                ->where('valid_until', '>', self::store(self::now()))->exists();
    }

    /**
     * Wie viele schon verknüpfte Konten haben die Betriebsrolle nur lokal, bevor Ident angeschlossen ist? Mit dem Anschluss
     * wirkt sie bei ihnen sofort nicht mehr (MX2, PE3).
     *
     * @internal
     */
    public static function linkedOperators(): int
    {
        $role = self::operatorRole();
        if ($role === null || ! AccessState::enabled() || ! AccessState::local() || AccessState::connected() || ! KnownTables::has(self::TABLE)) {
            return 0;
        }

        return self::live()->where('role', $role)->where('actor', Assignment::PERSON)->whereIn('state', [self::ACTIVE, self::SUSPENDED])->where('valid_until', '>', self::store(self::now()))
            ->distinct()->pluck('subject')->filter(fn (mixed $subject): bool => LocalStanding::isLinked((string) $subject))->count();
    }

    /** Wirksame Betriebsrollen ausser der genannten Zuweisung. */
    private static function operators(?string $exceptId): int
    {
        $now = self::store(self::now());
        $count = 0;
        foreach (self::live()->where('role', self::operatorRole())->where('state', self::ACTIVE)->where('actor', Assignment::PERSON)
            ->when($exceptId !== null, fn (Builder $query) => $query->where('id', '<>', $exceptId))->where('valid_from', '<=', $now)->where('valid_until', '>', $now)->get() as $row) {
            if (self::usable($row) && ! LocalStanding::isEmergencyAccount((string) $row->subject) && ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ACCOUNT, (string) $row->subject)
                && ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ASSIGNMENT, (string) $row->id, AccessState::LOCAL)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Betriebsrolle und zweiter Faktor der handelnden Person; ein abgewiesener Versuch steht im Sicherheitsprotokoll.
     * Läuft vor der Transaktion des Schritts, damit der Eintrag bleibt; in der Transaktion prüft recheck() nochmals.
     *
     * @throws AssignmentRefused
     */
    private static function authorize(string $by, bool $freshFactor, string $action, ?string $id = null, string $who = self::BY_OPERATOR): void
    {
        $allowed = $by !== '' && $by !== self::SYSTEM && match ($who) {
            self::BY_GRANTER => self::isGranter($by),
            self::BY_EITHER => self::isOperator($by) || self::isGranter($by),
            default => self::isOperator($by),
        };
        $problem = match (true) {
            ! $allowed => $who === self::BY_OPERATOR ? self::NOT_OPERATOR : self::NOT_GRANTER,
            ! $freshFactor => self::NO_FACTOR,
            default => null,
        };
        if ($problem === null) {
            return;
        }
        self::deny($action, $id, $by, match ($problem) {
            self::NO_FACTOR => 'step_up',
            self::NOT_GRANTER => 'not_granter',
            default => 'not_operator',
        });
        throw new AssignmentRefused([$problem]);
    }

    /** Abgewiesenen Versuch protokollieren: nur ID der Zuweisung, Grund und handelndes Konto. */
    private static function deny(string $action, ?string $id, string $by, string $reason): void
    {
        $known = $id !== null && Str::isUuid($id);
        $details = ['reason' => $reason, ...self::by($by)];
        // ohne Ziel (Aufruf einer Seite): gleiche Ablehnungen desselben Kontos je Zeitfenster ein Eintrag mit Anzahl (F81 d, E91)
        $write = fn () => SecurityLog::step($action, $known ? ['type' => self::TARGET, 'id' => strtolower((string) $id)] : null, 'denied', null, $details, null,
            new Actor('user', Str::isUuid($by) ? $by : null));
        $known ? $write() : AccessAudit::deniedOnce($action, null, ['user', Str::isUuid($by) ? $by : null], $details, $write);
    }

    /** Hat diese Person die Rolle in der leichten Stufe selbst vergeben? Dann überprüft und entsperrt sie sie nicht. */
    private static function grantedBy(stdClass $row, string $by): bool
    {
        return ($row->tier ?? self::TIER_STANDARD) === self::TIER_LIGHT && $by === $row->requested_by_id;
    }

    /** Gehört die Zuweisung zur leichten Stufe? Ohne Sperre gelesen; recheckFor() prüft unter der Sperre nochmals. */
    private static function isLight(string $id): bool
    {
        return Str::isUuid($id) && self::ready()
            && DB::table(self::TABLE)->where('id', strtolower($id))->value('tier') === self::TIER_LIGHT;
    }

    /**
     * Unter der Sperre: Betriebsrolle, bei der leichten Stufe auch das Plattformrecht der Rechteverwaltung (FP5).
     *
     * @throws AssignmentRefused
     */
    private static function recheckFor(stdClass $row, string $by): void
    {
        if (($row->tier ?? self::TIER_STANDARD) === self::TIER_LIGHT && self::isGranter($by)) {
            return;
        }
        self::recheck($by);
    }

    /**
     * Handelndes Konto für die Angaben im Protokoll: nur eine stabile Referenz ohne «@» und Leerzeichen; eine UUID
     * steht schon als Akteur im Eintrag.
     *
     * @internal
     *
     * @return array{by?: string}
     */
    public static function by(string $by): array
    {
        return Str::isUuid($by) || $by === '' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 ? [] : ['by' => $by];
    }

    /**
     * Für {@see RoleProposals}: Betriebsrolle und zweiten Faktor vor einer eigenen Transaktion prüfen, damit ein
     * abgewiesener Versuch im Protokoll bleibt.
     *
     * @internal
     *
     * @throws AssignmentRefused
     */
    public static function assertOperator(string $by, bool $freshFactor, string $action): void
    {
        self::assertWritable();
        self::authorize($by, $freshFactor, $action);
    }

    /**
     * Wie {@see assertOperator()}, auch für Konten, die nur fachliche Plattformrollen vergeben (E88, #507).
     *
     * @internal für die Seite «Plattformbetrieb»
     *
     * @throws AssignmentRefused
     */
    public static function assertManager(string $by, bool $freshFactor, string $action): void
    {
        self::assertWritable();
        self::authorize($by, $freshFactor, $action, null, self::BY_EITHER);
    }

    /**
     * Wie {@see assertOperator()}, für das Vergeben in der leichten Stufe (E88, #507).
     *
     * @internal für die Seite «Plattformbetrieb»
     *
     * @throws AssignmentRefused
     */
    public static function assertGranter(string $by, bool $freshFactor, string $action): void
    {
        self::assertWritable();
        self::authorize($by, $freshFactor, $action, null, self::BY_GRANTER);
    }

    /**
     * Betriebsrolle nochmals unter der Sperre prüfen.
     *
     * @throws AssignmentRefused
     */
    private static function recheck(string $by): void
    {
        if (! self::isOperator($by)) {
            throw new AssignmentRefused([self::NOT_OPERATOR]);
        }
    }

    /**
     * @param  callable(stdClass): array<string, mixed>  $decide  liefert die neuen Werte oder wirft AssignmentRefused
     *
     * @throws AssignmentRefused
     */
    private static function change(string $id, callable $decide, string $action, string $by): void
    {
        self::assertWritable();
        if (! Str::isUuid($id)) {
            throw new AssignmentRefused(['Die Zuweisung gibt es nicht.']);
        }
        $id = strtolower($id);
        try {
            DB::transaction(function () use ($id, $decide, $action, $by): void {
                AccessState::hold(AccessState::PLATFORM);
                $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
                if ($row === null) {
                    throw new AssignmentRefused(['Die Zuweisung gibt es nicht.']);
                }
                if ($row->dormant_at !== null && ! in_array($action, ['access.platform.revoked', 'access.platform.rejected', 'access.platform.sighted'], true)) {
                    throw new AssignmentRefused(['Die Plattformrolle ruht. Sie lässt sich nur entziehen oder neu vergeben (MX6).']);
                }
                if (($row->tier ?? self::TIER_STANDARD) === EmergencyRole::TIER) {
                    throw new AssignmentRefused([self::FIXED]);
                }
                if (! in_array($action, ['access.platform.revoked', 'access.platform.rejected', 'access.platform.sighted'], true)) {
                    LocalStanding::assertNotPaused();
                }
                $values = $decide($row);
                DB::table(self::TABLE)->where('id', $id)->update([...$values, 'updated_at' => self::store(self::now()), 'updated_by_id' => $by]);
                self::log($action, $id, $by);
            });
        } catch (AssignmentRefused $e) {
            // nach dem Zurückrollen festhalten: auch der Versuch, die zweite Person zu umgehen, steht im Protokoll
            SecurityLog::step($action, ['type' => self::TARGET, 'id' => $id], 'denied', null, ['assignment_id' => $id, 'reason' => 'rule', ...self::by($by)], null,
                new Actor('user', Str::isUuid($by) ? $by : null));
            throw $e;
        }
    }

    /** @param  array<string, string>  $extra  weitere Werte derselben Zeile (leichte Stufe: Entscheid und Überprüfung beim Anlegen) */
    private static function insert(string $actor, string $subject, string $role, DateTimeImmutable $from, DateTimeImmutable $until, string $state, string $by, ?string $reference, string $tier = self::TIER_STANDARD, array $extra = []): string
    {
        $id = (string) Str::uuid7();
        $now = self::store(self::now());
        DB::table(self::TABLE)->insert([
            'id' => $id, 'actor' => $actor, 'subject' => $subject, 'role' => $role, 'valid_from' => self::store($from), 'valid_until' => self::store($until),
            'state' => $state, 'reference' => $reference, 'requested_by_id' => $by, 'tier' => $tier,
            'created_at' => $now, 'created_by_id' => $by, 'updated_at' => $now, 'updated_by_id' => $by, ...$extra,
        ]);

        return $id;
    }

    /** @return list<string> */
    private static function subjectProblems(string $subject): array
    {
        return $subject === '' || $subject === self::SYSTEM || strlen($subject) > 255 || preg_match('/[@\s]/', $subject) === 1
            || (Str::isUuid($subject) && $subject !== strtolower($subject))
            ? ['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']
            : [];
    }

    private static function log(string $action, string $id, string $by, ?string $reason = null): void
    {
        if (in_array($action, ['access.platform.granted', 'access.platform.approved', 'access.platform.installed'], true)) {
            AccessAlerts::platformAssigned($id);   // neue Plattformrolle melden (#298)
        }
        // nur IDs: wer, an welcher Zuweisung; Rolle und Konto stehen in der Zuweisung selbst. Keine Organisation (R45)
        $target = ['type' => self::TARGET, 'id' => $id];
        if ($by === self::SYSTEM) {
            SecurityLog::step($action, $target, null, null, ['assignment_id' => $id, ...AccessSession::logSource()], $reason, Actor::system());

            return;
        }
        SecurityLog::step($action, $target, null, null, ['assignment_id' => $id, ...self::by($by), ...AccessSession::logSource()], $reason,
            new Actor('user', Str::isUuid($by) ? $by : null));
    }

    private static function assertLocal(): void
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Plattformrollen: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; sonst führt Ident die Plattformrollen.');
        }
    }

    /** Jeder ändernde Schritt braucht Betriebsrolle, Tabelle und Sicherheitsprotokoll: Was sich nicht protokollieren lässt, geschieht nicht (E33). */
    private static function assertWritable(): void
    {
        self::assertLocal();
        if (! AccessState::platformNeeded() || self::operatorRole() === null) {
            throw new LogicException('Plattformrollen: Das Manifest braucht den Modus platform oder hybrid und mit `operator_role` eine seiner Plattformrollen.');
        }
        if (! SecurityLog::installed() || ! self::ready()) {
            throw new LogicException('Plattformrollen: Tabelle, Spalte `tier` oder `dormant_at` oder Sicherheitsprotokoll fehlen (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, --tag=eduksx-security-migrations, dann php artisan migrate).');
        }
    }

    /** Tabelle samt Stufe der Vergabe (#326) und Ruhen (#442) vorhanden? */
    private static function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, 'tier') && Schema::hasColumn(self::TABLE, 'dormant_at');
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
