<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Module;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Eingeschränkte Bearbeitung (docs/KONZEPT-ROLLEN.md E84, DB-Standard B13 EB1–EB8; #318): Setzen, Aufheben und
 * Einsicht mit dem eigenen Recht `<ressource>.restrict_processing` des Moduls.
 *
 *     $id = ProcessingRestrictions::restrict($claim, 'pupils', $schuelerId, ['class' => ['class-3a']], 'DS-2026-031', '2027-03-01');
 *     ProcessingRestrictions::assertWritable($claim, 'pupils', $schuelerId, $bereiche, 'pupils.update');   // EB7, DB-E30
 *     ProcessingRestrictions::requestLift($claimA, $id, $bereiche);                         // Antrag
 *     ProcessingRestrictions::confirmLift($claimB, $id, $bereiche);                         // zweite Person: aufgehoben
 *     $rechte = ProcessingRestrictions::inspect($claim, $id, $bereiche, ProcessingRestrictions::PURPOSE_LIFT);
 *
 * Regeln:
 *
 * - Jeder Schritt prüft das Recht über {@see AccessCheck} im Geltungsbereich des Datensatzes; das Manifest verlangt
 *   dafür den frischen zweiten Faktor (`step_up`, E84 b). Das Recht `<ressource>.read` muss ebenfalls gelten.
 * - Setzen wirkt sofort, mit Geschäftsnummer und Datum der Überprüfung (E84 c). Am Datum meldet der tägliche Lauf
 *   ({@see reviewsDue()}) das Ereignis {@see ProcessingRestrictionReviewDue}; nach {@see ESCALATE_DAYS} Tagen ein
 *   zweites Mal für das Schulpräsidium. Die Einschränkung endet nie von selbst.
 * - Solange sie gilt, wartet die Löschung; danach folgt nach Fristablauf eine Nachfrist (B13 EB6, #523): {@see RestrictedDeletions}. Nach
 *   Ablauf der Löschfrist braucht jede Verlängerung eine zweite Person ({@see review()}).
 * - Aufheben ist ein Antrag; er wirkt erst, wenn eine zweite Person mit demselben Recht bestätigt, nie die
 *   antragstellende (E84 d). Offene Anträge verfallen nach {@see OPEN_DAYS} Tagen ({@see expire()}). Mit der
 *   Aufhebung wird die Zeile gelöscht; der Nachweis steht im Sicherheitsprotokoll.
 * - Fehlt an der Schule eine zweite Person mit dem Recht, bestätigt das Schulpräsidium (E84 h, genehmigende Stelle
 *   nach E26): {@see confirmLiftAsApprovingAuthority()}, nur im lokalen Betrieb, nur ohne andere Person mit dem Recht
 *   und ohne Entzug oder Änderung der Konfiguration in den letzten {@see AUTHORITY_BLOCK_DAYS} Tagen
 *   ({@see RestrictionWithdrawals}). Es sieht nur Antrag und Geschäftsnummer.
 * - Einsicht nur auf ausdrückliche Anfrage mit fester Zweckkategorie (E84 e); {@see inspect()} nennt die Leserechte,
 *   die gelten. Das Modul liefert nur Felder dieser Rechte (`*_sensitive`, `*_protected` nur mit dem jeweiligen Recht).
 * - Schreibzugriffe des Moduls in der Reihenfolge nach B13 EB7 (DB-E30): {@see assertWritable()}; ohne Lese- und
 *   Schreibrecht nie `processing_restricted`.
 * - Jeder Schritt und jede Ablehnung steht im Sicherheitsprotokoll (`access.processing.*`): wer, wann,
 *   Geschäftsnummer, Ressource und Datensatz-ID, bei der Einsicht der Zweck; nie Freitext (E84 g). Fristen gestuft
 *   ({@see SecurityRetention::SHORT_WHEN_REFUSED}): die Schritte 5 Jahre, abgewiesene Versuche, Erinnerungen und die
 *   Übersicht des Schulpräsidiums 12 Monate.
 *
 * Tabelle: php artisan vendor:publish --tag=eduksx-processing-restriction-migrations
 *
 * @experimental
 */
final class ProcessingRestrictions
{
    public const TABLE = 'processing_restrictions';

    /** Ziel im Sicherheitsprotokoll. */
    public const TARGET = 'processing_restriction';

    /** Abgewiesener Schreibversuch auf einen eingeschränkten Datensatz (DB-E33, Core #373). */
    public const WRITE_REFUSED = 'access.processing.write_refused';

    private const ACTION_PREFIX = 'access.processing.';

    private const ABILITY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D';

    private static bool $actorWarned = false;

    /** Tage, nach denen ein offener Antrag auf Aufhebung verfällt (E84 d, wie F83). */
    public const OPEN_DAYS = 30;

    /** Tage nach dem Datum der Überprüfung, nach denen das Schulpräsidium benachrichtigt wird (wie F78 b). */
    public const ESCALATE_DAYS = 30;

    /** Tage, in denen ein Entzug des Rechts den Weg über das Schulpräsidium sperrt (E84 h). */
    public const AUTHORITY_BLOCK_DAYS = 30;

    /** Prüfung, ob die Einschränkung aufgehoben werden kann. */
    public const PURPOSE_LIFT = 'lift_review';

    /** Auskunft an die betroffene Person (B13 EB6). */
    public const PURPOSE_SUBJECT = 'subject_request';

    /** Berichtigung der Angaben, deren Richtigkeit bestritten ist. */
    public const PURPOSE_CORRECTION = 'correction';

    /** Gründe, eine Einschränkung nach der Überprüfung zu verlängern (EB6 d): Richtigkeit strittig, Berichtigung läuft, Verfahren hängig, Auskunft offen. */
    public const REVIEW_REASONS = ['dispute_open', 'correction_pending', 'proceedings_pending', 'information_pending'];

    private const NO_EXTENSION = ['extension_on' => null, 'extension_reason' => null, 'extension_requested_by_id' => null, 'extension_requested_at' => null];

    public const PURPOSES = [self::PURPOSE_LIFT, self::PURPOSE_SUBJECT, self::PURPOSE_CORRECTION];

    /** Geschäftsnummer: Aktenzeichen ohne Leerzeichen und ohne `@`, keine Namen (wie F78). */
    public const CASE_PATTERN = '/^(?=[^0-9]*[0-9])[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}$/D';

    private const RESOURCE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/D';

    /** Tabelle angelegt? */
    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Einschränkung setzen; wirkt sofort.
     *
     * @param  array<string, list<string>>  $scopes  Geltungsbereiche des Datensatzes (Typ → IDs), wie bei {@see AccessRequest}
     * @param  string  $reviewOn  Datum der Überprüfung (JJJJ-MM-TT), in der Zukunft, höchstens ein Jahr voraus
     * @return string ID der Einschränkung
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function restrict(RoleClaim $claim, string $resource, string $recordId, array $scopes, string $caseRef, string $reviewOn): string
    {
        self::ready();
        $details = self::record($resource, $recordId);
        self::authorize($claim, $resource, $recordId, $scopes, 'access.processing.restricted', null, $details);
        $problems = [];
        if (! self::validRecord($resource, $recordId)) {
            $problems[] = 'Ressource oder Datensatz ist ungültig: Der Datensatz wird mit seiner technischen ID (UUID oder Zahl) genannt.';
        }
        if (preg_match(self::CASE_PATTERN, $caseRef) !== 1) {
            $problems[] = 'Die Geschäftsnummer besteht aus Buchstaben, Ziffern, Punkt, Strich und Schrägstrich, enthält mindestens eine Ziffer (höchstens 100 Zeichen, keine Namen).';
        }
        $review = self::reviewDate($reviewOn);
        if ($review === null) {
            $problems[] = 'Das Datum der Überprüfung liegt in der Zukunft und höchstens ein Jahr voraus.';
        }
        if (self::validRecord($resource, $recordId)) {
            $problems = [...$problems, ...RestrictedDeletions::problems($claim->organizationId, $resource, $recordId, $caseRef, $review)];   // nach Fristablauf (EB6 c, e)
        }
        if ($problems !== []) {
            self::log('access.processing.restricted', null, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused($problems);
        }

        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        // eigener Sicherungspunkt: PostgreSQL bricht sonst die Transaktion des Aufrufers beim doppelten Eintrag ab
        $inserted = DB::transaction(function () use ($id, $claim, $resource, $recordId, $caseRef, $review, $now): bool {
            RestrictedDeletions::lockRecord($claim->organizationId, $resource, $recordId);   // wartet auf eine laufende Löschung

            return DB::table(self::TABLE)->insertOrIgnore([
                'id' => $id, 'organization_id' => $claim->organizationId, 'resource' => $resource, 'record_id' => $recordId,
                'case_ref' => $caseRef, 'review_on' => $review, 'review_reported_at' => null, 'escalated_at' => null,
                'restricted_by_id' => self::account($claim), 'lift_requested_by_id' => null, 'lift_requested_at' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]) === 1;
        });
        if (! $inserted) {
            self::log('access.processing.restricted', null, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Für diesen Datensatz besteht bereits eine Einschränkung.']);
        }
        RestrictedDeletions::paused($id, $claim->organizationId, $resource, $recordId);
        self::log('access.processing.restricted', $id, 'ok', $claim, [...$details, 'case_ref' => $caseRef, 'review_on' => $review]);
        self::dispatch(new ProcessingRestricted($claim->organizationId, $id, $resource, $recordId));

        return $id;
    }

    /**
     * Ist die Bearbeitung des Datensatzes eingeschränkt? Für Schreibzugriffe die Reihenfolge nach B13 EB7 (DB-E30)
     * mit {@see assertWritable()} oder {@see assertWritableFor()} einhalten, nicht diese Abfrage allein.
     */
    public static function isRestricted(string $organizationId, string $resource, string $recordId): bool
    {
        return self::restricted($organizationId, $resource, [$recordId]) !== [];
    }

    /**
     * Welche dieser Datensätze sind eingeschränkt (für Listen, B13 EB4)?
     *
     * @param  list<string>  $recordIds
     * @return list<string>
     */
    public static function restricted(string $organizationId, string $resource, array $recordIds): array
    {
        if ($recordIds === [] || ! Str::isUuid($organizationId) || ! self::installed()) {
            return [];
        }

        return array_values(array_map(strval(...), DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))
            ->where('resource', $resource)->whereIn('record_id', $recordIds)->pluck('record_id')->all()));
    }

    /**
     * Antwort für einen Schreibzugriff auf einen eingeschränkten Datensatz (B13 EB3): 403 mit dem gemeinsamen Code
     * `processing_restricted`, ohne Geschäftsnummer und ohne Grund. Nur über {@see assertWritable()} bzw.
     * {@see assertWritableFor()}: Wer den Datensatz nicht sehen darf, erhält sie nie (EB7, DB-E30).
     */
    public static function problem(): ProblemException
    {
        return ProblemException::common(403, 'processing_restricted', (string) __('eduksx::problems.processing_restricted'));
    }

    /**
     * Reihenfolge der Prüfung für einen Schreibzugriff (B13 EB7, DB-E30, #338). Aufrufen, nachdem das Modul die
     * Anmeldung geprüft und den Datensatz in der eigenen Organisation gefunden hat (sonst `404` wie immer), und vor
     * Sperre, Schreibrecht, Validierung (`422`), `If-Match` (`412`) und Eindeutigkeit (`409`):
     *
     * - Ohne Leserecht und ohne Schreibrecht kehrt der Aufruf zurück; das Modul antwortet wie ohne Einschränkung
     *   (`403` bzw. `404`). So lässt sich an der Antwort nicht erkennen, dass ein Datensatz eingeschränkt ist.
     * - Sonst ist ein eingeschränkter Datensatz nie beschreibbar: `processing_restricted`, auch mit Schreibrecht ohne
     *   Leserecht (Import, Servicekonto) und auch bei ungültigen Angaben.
     *
     * Bei abhängigen Einträgen (z. B. eine Note zu Lernenden) nennt das Modul den eingeschränkten Datensatz und das
     * Leserecht darauf; bei Sammelaufrufen je Element {@see refusedForWrite()}. Das Modul fragt die Einschränkung
     * vorher nicht selbst ab (etwa mit {@see isRestricted()}) und protokolliert sie nicht anders: Sonst verrieten
     * Zeitverhalten oder Protokoll, was die Antwort verbirgt.
     *
     * @param  array<string, list<string>>  $scopes  Geltungsbereiche des Datensatzes, wie bei {@see AccessRequest}
     * @param  string  $writeRight  Recht des Schreibzugriffs, z. B. `pupils.update`
     *
     * @throws ProblemException
     */
    public static function assertWritable(RoleClaim $claim, string $resource, string $recordId, array $scopes, string $writeRight): void
    {
        $read = AccessCheck::decide($claim, new AccessRequest($resource.'.read', $claim->organizationId, $scopes, [$recordId]))->allowed;
        $write = $read || AccessCheck::decide($claim, new AccessRequest($writeRight, $claim->organizationId, $scopes, [$recordId]))->allowed;
        self::refuseWrite($claim->organizationId, $resource, $recordId, $read, $write, new Actor('user', self::uuidOrNull($claim->subject)), self::by($claim->subject), $writeRight);
    }

    /**
     * Wie {@see assertWritable()}, mit den Ergebnissen der Rechteprüfung des Moduls (z. B. für ein Servicekonto oder
     * einen Import ohne Claim). `$canRead` und `$canWrite` gelten für genau diesen Datensatz. `$actor` (Konto bzw.
     * Servicekonto) und `$ability` (Recht des Schreibzugriffs) gehen in den Eintrag `access.processing.write_refused`;
     * fehlt der Akteur, nimmt das Protokoll den angemeldeten Akteur der Anfrage und warnt einmal im Log.
     *
     * @throws ProblemException
     */
    public static function assertWritableFor(string $organizationId, string $resource, string $recordId, bool $canRead, bool $canWrite, ?Actor $actor = null, ?string $ability = null): void
    {
        self::refuseWrite($organizationId, $resource, $recordId, $canRead, $canWrite, $actor, [], $ability);
    }

    /**
     * Sammelaufruf (B13 EB7): Welche Elemente antworten mit `processing_restricted`? Massgebend ist je Element das
     * Leserecht auf den eingeschränkten Datensatz; Elemente ohne Lese- und ohne Schreibrecht behandelt das Modul wie
     * ohne Einschränkung.
     *
     * Gibt es abgewiesene Elemente, steht der Aufruf einmal als `access.processing.write_refused` im Protokoll, mit
     * der Anzahl (`count`), ohne Datensatz-IDs (DB-E33, Core #373); das Modul schreibt keinen eigenen Eintrag.
     *
     * @param  array<string, bool>  $readable  Datensatz-ID → darf die Person ihn sehen?
     * @param  bool  $canWrite  Schreibrecht für den Sammelaufruf (Import, Servicekonto)
     * @param  Actor|null  $actor  Konto bzw. Servicekonto; fehlt er, nimmt das Protokoll den angemeldeten Akteur
     * @param  string|null  $ability  Recht des Schreibzugriffs, z. B. `pupils.import`
     * @return list<string>
     */
    public static function refusedForWrite(string $organizationId, string $resource, array $readable, bool $canWrite, ?Actor $actor = null, ?string $ability = null): array
    {
        $ids = [];
        foreach ($readable as $id => $read) {
            if ($read || $canWrite) {
                $ids[] = (string) $id;
            }
        }
        $refused = self::restricted($organizationId, $resource, $ids);
        if ($refused !== []) {
            self::logRefused($organizationId, $resource, null, null, count($refused), $actor, [], $ability);
        }

        return $refused;
    }

    /**
     * Gemeinsamer Weg der Einzelprüfung: Nur wenn wirklich abgewiesen wird, entsteht der Eintrag (Auflage 11).
     *
     * @param  array<string, string>  $by
     *
     * @throws ProblemException
     */
    private static function refuseWrite(string $organizationId, string $resource, string $recordId, bool $canRead, bool $canWrite, ?Actor $actor, array $by, ?string $ability): void
    {
        if (! $canRead && ! $canWrite) {
            return;
        }
        $restriction = self::find($organizationId, $resource, $recordId);
        if ($restriction === null) {
            return;
        }
        self::logRefused($organizationId, $resource, $recordId, $restriction, null, $actor, $by, $ability);

        throw self::problem();
    }

    /**
     * Abgewiesener Schreibversuch (DB-Standard B13 EB8, DB-E33; Core #373): Akteur, Ressource, Einschränkung als Ziel,
     * Recht; die Datensatz-Referenz nur im Einzelfall und als leerbare Angabe (A7a Regel 10). Keine Nutzdaten, kein
     * Freitext. Gleiche Versuche (Organisation, Akteur, Recht, Einschränkung) stehen je Zeitfenster einmal im Protokoll,
     * die Wiederholungen als Anzahl ({@see AccessAudit::deniedOnce()}); der Zähler kennt den Datensatz nicht. Zweck ist
     * der Nachweis, dass die Einschränkung gewirkt hat, keine Auswertung von Verhalten oder Leistung. Ein Fehler beim
     * Schreiben ändert die Antwort nicht.
     *
     * @param  array<string, string>  $by
     */
    private static function logRefused(string $organizationId, string $resource, ?string $recordId, ?string $restriction, ?int $count, ?Actor $actor, array $by, ?string $ability): void
    {
        if (! SecurityLog::installed() || ! Str::isUuid($organizationId)) {
            return;
        }
        if ($actor === null && ! self::$actorWarned) {
            self::$actorWarned = true;
            Log::warning('Eingeschränkte Bearbeitung: abgewiesener Schreibversuch ohne Akteur; bitte Konto bzw. Servicekonto übergeben.');
        }
        $actor ??= DataChanges::actor();
        $organization = strtolower($organizationId);
        $details = [
            ...(preg_match(self::RESOURCE_PATTERN, $resource) === 1 && strlen($resource) <= 100 ? ['resource' => $resource] : []),
            ...($restriction !== null ? ['restriction' => $restriction] : []),
            ...($ability !== null && preg_match(self::ABILITY_PATTERN, $ability) === 1 ? ['ability' => $ability] : []),
            ...($count !== null ? ['count' => $count] : []),
            ...$by,
        ];
        $target = $restriction !== null ? ['type' => self::TARGET, 'id' => $restriction] : null;
        $record = $recordId !== null ? self::record($resource, $recordId) : [];
        try {
            AccessAudit::deniedOnce(self::WRITE_REFUSED, $organization, [$actor->type, $actor->id !== null ? strtolower($actor->id) : null], $details,
                fn () => self::step(self::WRITE_REFUSED, $target, 'denied', $organization, [...$details, ...$record], null, $actor));
        } catch (Throwable $e) {
            Log::warning('Eingeschränkte Bearbeitung: Schreibversuch nicht protokolliert', ['error' => $e::class]);
        }
    }

    /**
     * Wie {@see SecurityLog::step()}; eine Datensatz-Referenz in den Angaben (`record_id`) wird zur leerbaren Angabe
     * «<ressource>/<id>» (A7a Regel 10, DB-E34), damit {@see forgetRecord()} sie leeren kann, ohne die Kette zu brechen.
     *
     * @internal für {@see RestrictedDeletions}
     *
     * @param  array{type: string, id: string}|null  $target
     * @param  array<string, mixed>  $details
     */
    public static function step(string $action, ?array $target, ?string $result, ?string $organizationId, array $details, ?string $reason, ?Actor $actor): string
    {
        $erasable = null;
        if (is_string($details['record_id'] ?? null) && is_string($details['resource'] ?? null) && SecurityLog::erasableInstalled()) {
            $erasable = ['name' => 'record', 'value' => $details['resource'].'/'.$details['record_id']];
            unset($details['record_id']);
        }

        return SecurityLog::step($action, $target, $result, $organizationId, $details, $reason, $actor, $erasable);
    }

    /**
     * ID der Einschränkung eines Datensatzes, sonst null.
     */
    public static function find(string $organizationId, string $resource, string $recordId): ?string
    {
        if (! Str::isUuid($organizationId) || ! self::installed()) {
            return null;
        }
        $id = DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->where('resource', $resource)->where('record_id', $recordId)->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Überprüft und weiterhin nötig: neues Datum der Überprüfung mit einem Grund aus der festen Liste (EB6 d); die Meldungen beginnen neu.
     *
     * Ist die Löschfrist abgelaufen ({@see RestrictedDeletions}), bestehen die Daten nur noch wegen der Einschränkung: Dann liegt das Datum höchstens
     * {@see RestrictedDeletions::REVIEW_DAYS} Tage voraus, und die Verlängerung wirkt erst, wenn eine zweite Person sie bestätigt
     * ({@see confirmReview()}, EB6 e). Bis dahin bleibt das bisherige Datum.
     *
     * @param  array<string, list<string>>  $scopes
     * @param  string  $reason  aus {@see REVIEW_REASONS}
     * @return bool true: gilt sofort; false: wartet auf die zweite Person
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function review(RoleClaim $claim, string $restrictionId, array $scopes, string $reviewOn, string $reason): bool
    {
        $row = self::row($claim, $restrictionId, 'access.processing.reviewed');
        $details = self::record($row->resource, $row->record_id);
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.reviewed', $row->id, $details);
        $review = self::reviewDate($reviewOn);
        $due = self::deletionDue($row->id);
        $problem = match (true) {
            $review === null => 'Das Datum der Überprüfung liegt in der Zukunft und höchstens ein Jahr voraus.',
            ! in_array($reason, self::REVIEW_REASONS, true) => 'Die Verlängerung nennt einen Grund aus der Liste.',
            $due && $review > RestrictedDeletions::latestReview() => 'Die Löschfrist ist abgelaufen: Die nächste Überprüfung liegt höchstens '.RestrictedDeletions::REVIEW_DAYS.' Tage voraus.',
            default => null,
        };
        if ($problem !== null) {
            self::log('access.processing.reviewed', $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused([$problem]);
        }
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $logged = [...$details, 'case_ref' => $row->case_ref, 'review_on' => $review, 'reason' => $reason];
        if ($due) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['extension_on' => $review, 'extension_reason' => $reason, 'extension_requested_by_id' => self::account($claim), 'extension_requested_at' => $now, 'updated_at' => $now]);
            self::log('access.processing.extension_requested', $row->id, 'ok', $claim, $logged);

            return false;
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['review_on' => $review, 'review_reported_at' => null, 'escalated_at' => null, 'updated_at' => $now]);
        self::log('access.processing.reviewed', $row->id, 'ok', $claim, $logged);

        return true;
    }

    /**
     * Verlängerung nach Fristablauf bestätigen (EB6 e): zweite Person mit demselben Recht, nie die antragstellende.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function confirmReview(RoleClaim $claim, string $restrictionId, array $scopes): void
    {
        [$row, $details, $open] = self::extension($claim, $restrictionId, $scopes, 'access.processing.extension_confirmed');
        $by = is_string($open->extension_requested_by_id) ? $open->extension_requested_by_id : '';
        $review = substr((string) $open->extension_on, 0, 10);
        $problem = match (true) {
            self::samePerson($by, self::account($claim)) => 'Die eigene Verlängerung bestätigt eine zweite Person.',
            // ohne Verknüpfung wäre nicht erkennbar, dass beide dieselbe Person sind (#478)
            AccessState::sourceOf($claim) === AccessState::IDENT && self::requestedLocally($row->organization_id, $by) => 'Der Antrag stammt aus der Zeit vor der Anmeldung über Ident. Den Antrag neu stellen.',
            self::reviewDate($review) === null => 'Das vorgeschlagene Datum ist vorbei. Den Antrag neu stellen.',
            default => null,
        };
        $changed = $problem === null ? DB::table(self::TABLE)->where('id', $row->id)->where('extension_requested_at', $open->extension_requested_at)->where('extension_on', $open->extension_on)
            ->update(['review_on' => $review, 'review_reported_at' => null, 'escalated_at' => null, ...self::NO_EXTENSION, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]) : 0;
        if ($changed === 0) {
            self::log('access.processing.extension_confirmed', $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused([$problem ?? 'Für diese Einschränkung ist keine Verlängerung beantragt.']);
        }
        self::log('access.processing.extension_confirmed', $row->id, 'ok', $claim, [...$details, 'case_ref' => $row->case_ref, 'review_on' => $review, 'reason' => (string) $open->extension_reason]);
    }

    /**
     * Verlängerung ablehnen (zweite Person) oder zurückziehen (antragstellende Person). Einschränkung und bisheriges Datum bleiben.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function rejectReview(RoleClaim $claim, string $restrictionId, array $scopes): void
    {
        [$row, $details, $open] = self::extension($claim, $restrictionId, $scopes, 'access.processing.extension_rejected');
        DB::table(self::TABLE)->where('id', $row->id)->update([...self::NO_EXTENSION, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
        self::log('access.processing.extension_rejected', $row->id, 'ok', $claim, [...$details, 'case_ref' => $row->case_ref,
            'withdrawn' => self::samePerson(is_string($open->extension_requested_by_id) ? $open->extension_requested_by_id : null, self::account($claim))]);
    }

    /**
     * Stand der Überprüfung für die Seite der zuständigen Stelle (EB6 d, e), ohne Angaben aus dem Datensatz.
     *
     * @param  array<string, list<string>>  $scopes
     * @return array{case_ref: string, review_on: string, only_restricted: bool, latest_review_on: string|null, extension: array{review_on: string, reason: string, own: bool}|null} `only_restricted`: Die Löschfrist ist abgelaufen, die Daten bestehen nur noch wegen der Einschränkung; das zeigt die Seite an
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function reviewState(RoleClaim $claim, string $restrictionId, array $scopes): array
    {
        $row = self::row($claim, $restrictionId, 'access.processing.reviewed');
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.reviewed', $row->id, self::record($row->resource, $row->record_id));
        $data = DB::table(self::TABLE)->where('id', $row->id)->first();
        $due = self::deletionDue($row->id);

        return [
            'case_ref' => $row->case_ref, 'review_on' => substr((string) $data?->review_on, 0, 10), 'only_restricted' => $due, 'latest_review_on' => $due ? RestrictedDeletions::latestReview() : null,
            'extension' => $data !== null && is_string($data->extension_on ?? null) ? ['review_on' => substr($data->extension_on, 0, 10), 'reason' => (string) $data->extension_reason,
                'own' => self::samePerson(is_string($data->extension_requested_by_id) ? $data->extension_requested_by_id : null, self::account($claim))] : null,
        ];
    }

    /**
     * Die betroffene Person verlangt die Löschung (EB6 f): Nach dem Aufheben entfällt die Nachfrist. Das Modul löscht danach innert 10 Arbeitstagen.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function waiveGrace(RoleClaim $claim, string $resource, string $recordId, array $scopes): void
    {
        self::ready();
        $details = self::record($resource, $recordId);
        self::authorize($claim, $resource, $recordId, $scopes, 'access.processing.grace_waived', null, $details);
        $problem = match (true) {
            self::isRestricted($claim->organizationId, $resource, $recordId) => 'Zuerst die Einschränkung aufheben.',
            ! RestrictedDeletions::installed() || ! RestrictedDeletions::waived($claim->organizationId, $resource, $recordId) => 'Für diesen Datensatz läuft keine Nachfrist.',
            default => null,
        };
        self::log('access.processing.grace_waived', null, $problem === null ? 'ok' : 'denied', $claim, $details);
        if ($problem !== null) {
            throw new ProcessingRestrictionRefused([$problem]);
        }
    }

    /** Ist die Löschfrist des Datensatzes nachweislich abgelaufen? */
    private static function deletionDue(string $restrictionId): bool
    {
        return RestrictedDeletions::installed() && DB::table(self::TABLE)->where('id', $restrictionId)->whereNotNull('deletion_due_on')->exists();
    }

    /**
     * Offene Verlängerung laden; Recht wie bei jedem Schritt.
     *
     * @param  array<string, list<string>>  $scopes
     * @return array{0: object{id: string, organization_id: string, resource: string, record_id: string, case_ref: string, lift_requested_by_id: string|null, lift_requested_at: string|null}, 1: array<string, string>, 2: \stdClass}
     */
    private static function extension(RoleClaim $claim, string $restrictionId, array $scopes, string $action): array
    {
        $row = self::row($claim, $restrictionId, $action);
        $details = self::record($row->resource, $row->record_id);
        self::authorize($claim, $row->resource, $row->record_id, $scopes, $action, $row->id, $details);
        $open = RestrictedDeletions::installed() ? DB::table(self::TABLE)->where('id', $row->id)->whereNotNull('extension_requested_at')->first() : null;
        if ($open === null) {
            self::log($action, $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Für diese Einschränkung ist keine Verlängerung beantragt.']);
        }

        return [$row, $details, $open];
    }

    /**
     * Aufhebung beantragen; wirkt erst mit der Bestätigung einer zweiten Person.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function requestLift(RoleClaim $claim, string $restrictionId, array $scopes): void
    {
        $row = self::row($claim, $restrictionId, 'access.processing.lift_requested');
        $details = self::record($row->resource, $row->record_id);
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.lift_requested', $row->id, $details);
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $changed = DB::table(self::TABLE)->where('id', $row->id)->whereNull('lift_requested_at')
            ->update(['lift_requested_by_id' => self::account($claim), 'lift_requested_at' => $now, 'updated_at' => $now]);
        if ($changed === 0) {
            self::log('access.processing.lift_requested', $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Für diese Einschränkung ist die Aufhebung bereits beantragt.']);
        }
        self::log('access.processing.lift_requested', $row->id, 'ok', $claim, [...$details, 'case_ref' => $row->case_ref]);
    }

    /**
     * Aufhebung bestätigen: zweite Person mit demselben Recht für den Datensatz, nie die antragstellende.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function confirmLift(RoleClaim $claim, string $restrictionId, array $scopes): void
    {
        $row = self::row($claim, $restrictionId, 'access.processing.lift_confirmed');
        $details = self::record($row->resource, $row->record_id);
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.lift_confirmed', $row->id, $details);
        self::requireOpen($row, $claim, 'access.processing.lift_confirmed', $details);
        if (self::samePerson($row->lift_requested_by_id, self::account($claim))) {
            self::log('access.processing.lift_confirmed', $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Den eigenen Antrag bestätigt eine zweite Person.']);
        }
        if (AccessState::sourceOf($claim) === AccessState::IDENT && self::requestedLocally($row->organization_id, $row->lift_requested_by_id)) {
            // ohne Verknüpfung wäre nicht erkennbar, dass beide dieselbe Person sind: ablehnen und neu beantragen (#478)
            self::log('access.processing.lift_confirmed', $row->id, 'denied', $claim, [...$details, 'requester' => false]);

            throw new ProcessingRestrictionRefused(['Der Antrag stammt aus der Zeit vor der Anmeldung über Ident. Den Antrag ablehnen und neu stellen.']);
        }
        self::lift($row, $claim, 'access.processing.lift_confirmed', new Actor('user', self::uuidOrNull($claim->subject)), $details);
    }

    /**
     * Antrag ablehnen (zweite Person) oder zurückziehen (antragstellende Person). Die Einschränkung bleibt.
     *
     * @param  array<string, list<string>>  $scopes
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function rejectLift(RoleClaim $claim, string $restrictionId, array $scopes): void
    {
        $row = self::row($claim, $restrictionId, 'access.processing.lift_rejected');
        $details = self::record($row->resource, $row->record_id);
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.lift_rejected', $row->id, $details);
        self::requireOpen($row, $claim, 'access.processing.lift_rejected', $details);
        self::clearRequest($row->id);
        self::log('access.processing.lift_rejected', $row->id, 'ok', $claim, [...$details, 'case_ref' => $row->case_ref,
            'withdrawn' => self::samePerson($row->lift_requested_by_id, self::account($claim))]);
    }

    /**
     * Ausgeblendete Angaben ansehen, nur auf ausdrückliche Anfrage und mit fester Zweckkategorie (E84 e). Gibt die
     * Leserechte der Ressource zurück, die für den Datensatz gelten (`<ressource>.read`, `.read_sensitive`,
     * `.read_protected`, soweit im Manifest); das Modul liefert nur deren Felder.
     *
     * @param  array<string, list<string>>  $scopes
     * @return list<string>
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function inspect(RoleClaim $claim, string $restrictionId, array $scopes, string $purpose): array
    {
        $row = self::row($claim, $restrictionId, 'access.processing.inspected');
        $details = self::record($row->resource, $row->record_id);
        if (! in_array($purpose, self::PURPOSES, true)) {
            self::log('access.processing.inspected', $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Der Zweck der Einsicht ist Prüfung der Aufhebung, Auskunft an die Person oder Berichtigung.']);
        }
        self::authorize($claim, $row->resource, $row->record_id, $scopes, 'access.processing.inspected', $row->id, [...$details, 'purpose' => $purpose]);
        $abilities = (array) config('eduksx.access.abilities', []);
        $rights = [];
        foreach (['read', 'read_sensitive', 'read_protected'] as $action) {
            $ability = $row->resource.'.'.$action;
            if (array_key_exists($ability, $abilities)
                && AccessCheck::decide($claim, new AccessRequest($ability, $claim->organizationId, $scopes, [$row->record_id]))->allowed) {
                $rights[] = $ability;
            }
        }
        self::log('access.processing.inspected', $row->id, 'ok', $claim, [...$details, 'case_ref' => $row->case_ref, 'purpose' => $purpose, 'rights' => $rights]);

        return $rights;
    }

    /**
     * Offene Anträge für das Schulpräsidium (E84 h): nur ID, Geschäftsnummer und Datum des Antrags, weder Ressource
     * noch Datensatz, und nur, wenn es zuständig ist (F130 b): nie der eigene, lokal nur ohne zweite Person mit dem Recht
     * und ausserhalb der Sperrfrist. Mit Ident steht die Besetzung erst beim Bestätigen fest (IA8). Die Abfrage steht im Protokoll.
     *
     * @return list<array{id: string, case_ref: string, requested_at: string}>
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function openForAuthority(string $organizationId, string|RoleClaim $by): array
    {
        $ident = $by instanceof RoleClaim;
        [$organizationId, $actor, $by] = self::authority($organizationId, $by, 'access.processing.authority_viewed', null);
        $out = [];
        foreach (DB::table(self::TABLE)->where('organization_id', $organizationId)->whereNotNull('lift_requested_at')->orderBy('lift_requested_at')->get() as $row) {
            $requester = is_string($row->lift_requested_by_id) ? $row->lift_requested_by_id : '';
            $right = $row->resource.'.'.AccessManifest::RESTRICT_ACTION;
            if (self::samePerson($requester, $by) || (! $ident && (self::othersHold($organizationId, $right, [$requester, $by]) || self::withdrawalReason($organizationId, $right) !== null))) {
                continue;
            }
            $out[] = ['id' => (string) $row->id, 'case_ref' => (string) $row->case_ref, 'requested_at' => (string) $row->lift_requested_at];
        }
        self::step('access.processing.authority_viewed', null, 'ok', $organizationId, ['count' => count($out), ...self::by($by)], null, $actor);

        return $out;
    }

    /**
     * Aufhebung durch das Schulpräsidium bestätigen (E84 h): nur im lokalen Betrieb, mit frischem zweitem Faktor, nie
     * den eigenen Antrag, und nur, wenn ausser der antragstellenden Person niemand das Recht hat und in den letzten
     * {@see AUTHORITY_BLOCK_DAYS} Tagen keiner Person das Recht entzogen oder gesperrt wurde, weder über die Zuweisung
     * noch über eine Änderung der Zuordnung (F87 b).
     *
     * Den zweiten Faktor liest der Core selbst aus der Sitzung der übergebenen Anfrage ({@see StepUp::isFresh()}, F87 a);
     * angemeldet sein muss dort die bestätigende Person `$by`. Ein Zeitpunkt genügt nicht mehr (F100 e, #418).
     *
     * Gesperrt ist der Weg auch nach einem Entzug über die Freigabe des Manifests, nach einem Wechsel des Schalters
     * `eduksx.access_mappings.enabled` oder einer Änderung der Rechte im Manifest und nach dem Ablauf einer Zuweisung
     * ({@see RestrictionWithdrawals}, F100). Der technische Sperrgrund steht nur im Protokoll (`block`).
     *
     * **Mit Ident (RO15, EA2–EA10, #339):** `$by` ist der geprüfte Claim der laufenden Anfrage. Als Schulpräsidium gilt
     * der Eintrag mit der Quellrolle `board.president` ({@see ClaimAuthority::president()}); der zweite Faktor kommt aus
     * dem Token. Statt der lokalen Zählung fragt der Baustein Ident in einem Schritt mit der Bestätigung nach der
     * Besetzung der Modulrollen mit dem Recht (KONZEPT-IDENT IA8) und bestätigt nur bei «eine» ohne Entzug in 30 Tagen;
     * jede andere Antwort, ein Fehler oder keine Antwort lässt die Einschränkung bestehen. Hat das Schulpräsidium selbst
     * das Recht, bestätigt es als zweite Person ({@see confirmLift()}), nicht hier (EA5).
     *
     * @param  Request|null  $secondFactorAt  Anfrage mit der Sitzung der bestätigenden Person; mit Ident null
     *
     * @throws ProcessingRestrictionRefused
     */
    public static function confirmLiftAsApprovingAuthority(string $organizationId, string $restrictionId, string|RoleClaim $by, ?Request $secondFactorAt = null): void
    {
        $target = Str::isUuid($restrictionId) ? ['type' => self::TARGET, 'id' => strtolower($restrictionId)] : null;
        $claim = $by instanceof RoleClaim ? $by : null;
        [$organizationId, $actor, $by] = self::authority($organizationId, $by, 'access.processing.lift_confirmed', $target);
        if ($claim !== null) {
            self::confirmWithIdent($organizationId, $target, $claim, $actor);

            return;
        }
        if (! self::freshFactor($secondFactorAt, $by)) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Dafür ist eine frische Bestätigung mit dem zweiten Faktor nötig.');
        }
        $row = $target === null ? null : DB::table(self::TABLE)->where('id', $target['id'])->where('organization_id', $organizationId)->first();
        if ($row === null || $row->lift_requested_at === null) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Für diese Einschränkung ist keine Aufhebung beantragt.');
        }
        $details = self::record((string) $row->resource, (string) $row->record_id);
        if (self::samePerson($row->lift_requested_by_id, $by)) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Den eigenen Antrag bestätigt eine zweite Person.', $details);
        }
        $right = $row->resource.'.'.AccessManifest::RESTRICT_ACTION;
        if (self::othersHold($organizationId, $right, [(string) $row->lift_requested_by_id, $by])) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Eine zweite Person mit dem Recht bestätigt die Aufhebung; das Schulpräsidium nur, wenn es sie nicht gibt.', $details);
        }
        $reason = self::withdrawalReason($organizationId, $right);
        if ($reason !== null) {
            // neutral, ohne Datum und ohne Weg, mit Ausweg (A5); der Grund steht nur im Protokoll
            $problem = $reason === RestrictionWithdrawals::UNOBSERVED
                ? 'Die Bestätigung durch das Schulpräsidium ist zurzeit nicht möglich; bitte den Betrieb benachrichtigen. Eine zweite Person mit dem Recht kann die Aufhebung bestätigen.'
                : 'Das Recht oder die Konfiguration der Rechte hat sich in den letzten '.self::AUTHORITY_BLOCK_DAYS.' Tagen geändert; so lange bestätigt das Schulpräsidium nicht. Eine zweite Person mit dem Recht kann die Aufhebung bestätigen, sonst später erneut versuchen.';
            self::refuseAuthority($organizationId, $target, $actor, $by, $problem, [...$details, 'block' => $reason]);
        }
        self::lift(self::typed($row), null, 'access.processing.lift_confirmed', $actor, [...$details, 'authority' => true, ...self::by($by)]);
    }

    /**
     * Bestätigung des Schulpräsidiums mit Ident (EA4–EA7, EA10).
     *
     * @param  array{type: string, id: string}|null  $target
     */
    private static function confirmWithIdent(string $organizationId, ?array $target, RoleClaim $claim, Actor $actor): void
    {
        $by = $claim->subject;
        if (! $claim->hasFreshSecondFactor(CarbonImmutable::now('UTC'))) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Dafür ist eine frische Bestätigung mit dem zweiten Faktor nötig.');
        }
        $row = $target === null ? null : DB::table(self::TABLE)->where('id', $target['id'])->where('organization_id', $organizationId)->first();
        if ($row === null || $row->lift_requested_at === null) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Für diese Einschränkung ist keine Aufhebung beantragt.');
        }
        $details = self::record((string) $row->resource, (string) $row->record_id);
        $requester = is_string($row->lift_requested_by_id) ? $row->lift_requested_by_id : '';
        if (self::samePerson($requester, $by)) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Den eigenen Antrag bestätigt eine zweite Person.', $details);
        }
        $right = $row->resource.'.'.AccessManifest::RESTRICT_ACTION;
        $roles = self::moduleRolesWith($right);
        if (self::claimGives($claim, $roles)) {
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Mit dem Recht für die eingeschränkte Bearbeitung bestätigt das Schulpräsidium als zweite Person.', $details);
        }
        // die antragstellende Person hat das Recht noch (EA6): kein gesperrtes Konto; ein Entzug zeigt sich in EA7
        // auch kein Antrag aus einer lokalen Sitzung: Die Besetzung in Ident zählt diese Person nicht (#478)
        $level = $requester === '' || self::requestedLocally($organizationId, $requester) || AccessState::isBlocked($organizationId, AccessState::ACCOUNT, $requester) ? 'requester'
            : ($roles === [] || count($roles) > 20 ? ClaimAuthority::UNAVAILABLE : ClaimAuthority::staffing($organizationId, ['roles' => $roles]));
        if ($level !== ClaimAuthority::ONE) {
            // neutral, ohne Stufe und ohne Entzug (A5); der Grund steht nur im Protokoll
            self::refuseAuthority($organizationId, $target, $actor, $by, 'Die Bestätigung durch das Schulpräsidium ist zurzeit nicht möglich. Eine zweite Person mit dem Recht kann die Aufhebung bestätigen.', [...$details, 'staffing' => $level]);
        }
        self::lift(self::typed($row), null, 'access.processing.lift_confirmed', $actor, [...$details, 'authority' => true, 'staffing' => ClaimAuthority::ONE, ...self::by($by)]);
    }

    /**
     * Modulrollen dieses Moduls, die das Recht geben (für die Abfrage der Besetzung, EA6).
     *
     * @return list<string>
     */
    private static function moduleRolesWith(string $right): array
    {
        $out = [];
        foreach ((array) config('eduksx.access.roles', []) as $role => $abilities) {
            if (is_string($role) && is_array($abilities) && in_array($right, $abilities, true)) {
                $out[] = $role;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Gibt der Claim eine dieser Modulrollen (nach dem Sperrstand)? Ein Eintrag per Verweis zählt mit: Ein Ja schliesst hier aus.
     *
     * @param  list<string>  $roles
     */
    private static function claimGives(RoleClaim $claim, array $roles): bool
    {
        foreach (AccessState::allowed($claim) as $entry) {
            if (in_array($entry->role, $roles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Der Datensatz wird gelöscht; ob er schon gelöscht werden darf, sagt vorher {@see RestrictedDeletions::check()} (B13 EB6): Einschränkung entfernen, ohne Ereignis an
     * Fremdsysteme. Ruft das Modul beim Löschen auf, auch wenn keine Einschränkung (mehr) gilt. Der Eintrag
     * `access.processing.removed` nennt nur die Einschränkung und die Ressource, nicht den gelöschten Datensatz (#338).
     *
     * Danach nennt kein Eintrag `access.processing.*` den Datensatz mehr (DB-E32, Core #372): Die Datensatz-Referenz
     * wird geleert, auch in Einträgen früher aufgehobener Einschränkungen und abgewiesener Versuche; Geschäftsnummer,
     * wer und wann bleiben bis zum Fristende. Die Kette bleibt prüfbar (A7a Regel 10). Ein Halt geht vor: geleert wird
     * beim Aufheben. Ältere Einträge mit der Referenz im verketteten Inhalt werden zur Hülle. Sicherungen und bereits
     * erstellte Exporte folgen ihren eigenen Fristen; nach einer Wiederherstellung holt das Löschregister das Leeren
     * nach, sofern das Modul die Löschung dort eingetragen hat.
     *
     * @return bool ob eine Einschränkung galt
     */
    public static function forgetRecord(string $organizationId, string $resource, string $recordId): bool
    {
        $id = self::find($organizationId, $resource, $recordId);
        if ($id !== null) {
            DB::table(self::TABLE)->where('id', $id)->delete();
            if (SecurityLog::installed()) {
                self::step('access.processing.removed', ['type' => self::TARGET, 'id' => $id], 'ok', strtolower($organizationId), preg_match(self::RESOURCE_PATTERN, $resource) === 1 ? ['resource' => $resource] : [], null, Actor::system());   // ohne Datensatz (#338)
            }
        }
        RestrictedDeletions::forget($organizationId, $resource, $recordId);
        if (Str::isUuid($organizationId) && self::validRecord($resource, $recordId) && SecurityLog::installed()) {
            SecurityLog::clearErasable(self::ACTION_PREFIX, $organizationId, [$resource.'/'.$recordId]);
            self::eraseLegacy(strtolower($organizationId), $resource, $recordId);
        }

        return $id !== null;
    }

    /** Ältere Einträge mit `record_id` in den verketteten Angaben (vor A7a Regel 10): zur Hülle (Regel 10 h). */
    private static function eraseLegacy(string $organizationId, string $resource, string $recordId): void
    {
        if (! SecurityRetention::installed()) {
            return;   // ohne Löschmarke gibt es keine Hüllen (#404)
        }
        $table = SecurityLog::table();
        $like = '%'.addcslashes('"record_id":"'.strtolower($recordId).'"', '%_\\').'%';
        $ids = [];
        foreach (DB::table($table)->whereNull('erased_at')->where('organization_id', $organizationId)
            ->whereRaw("action like ? escape '\\'", [addcslashes(self::ACTION_PREFIX, '%_\\').'%'])
            ->whereRaw("lower(cast(details as text)) like ? escape '\\'", [$like])->get(['id', 'details']) as $row) {
            $details = is_string($row->details) ? json_decode($row->details, true) : null;
            if (is_array($details) && is_string($details['record_id'] ?? null) && strtolower($details['record_id']) === strtolower($recordId) && ($details['resource'] ?? null) === $resource) {
                $ids[] = (int) $row->id;
            }
        }
        SecurityLog::eraseOrDefer($ids);
    }

    /**
     * Kontolöschung: das Konto als setzende Person entfernen; offene Anträge, die es gestellt hat, verfallen. Mit
     * `$exact` (Kennung aus Ident, E102 b) nur in genau dieser Schreibweise.
     *
     * @return int Anzahl der bereinigten Einschränkungen
     */
    public static function forget(string $accountId, bool $exact = false): int
    {
        if ($accountId === '' || ! self::installed()) {
            return 0;
        }
        $ids = $exact ? [$accountId] : array_values(array_unique([$accountId, strtolower($accountId)]));
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $count = 0;
        // offene Anträge des Kontos verfallen; das Protokoll nennt den Antrag, nie das Konto
        foreach (DB::table(self::TABLE)->whereIn('lift_requested_by_id', $ids)->get() as $row) {
            if (self::clearRequest((string) $row->id) > 0) {
                $count++;
                if (SecurityLog::installed()) {
                    self::step('access.processing.lift_expired', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', (string) $row->organization_id,
                        [...self::record((string) $row->resource, (string) $row->record_id), 'account_deleted' => true], null, Actor::system());
                }
            }
        }

        if (RestrictedDeletions::installed()) {
            $count += self::dropExtensions(DB::table(self::TABLE)->whereIn('extension_requested_by_id', $ids)->get()->all(), ['account_deleted' => true]);
        }

        return $count + DB::table(self::TABLE)->whereIn('restricted_by_id', $ids)->update(['restricted_by_id' => null, 'updated_at' => $now]);
    }

    /**
     * Täglicher Lauf: offene Anträge, die seit {@see OPEN_DAYS} Tagen niemand bestätigt hat, verfallen.
     *
     * @return int Anzahl der verfallenen Anträge
     */
    public static function expire(): int
    {
        RestrictionWithdrawals::observe(true);   // Schalter und Manifest beobachten, auch ohne Einschränkungen (F100 c)
        if (! self::installed()) {
            return 0;
        }
        $limit = CarbonImmutable::now('UTC')->subDays(self::OPEN_DAYS)->toDateTimeString();
        $count = 0;
        foreach (DB::table(self::TABLE)->whereNotNull('lift_requested_at')->where('lift_requested_at', '<', $limit)->get() as $row) {
            if (self::clearRequest((string) $row->id) > 0) {
                $count++;
                if (SecurityLog::installed()) {
                    self::step('access.processing.lift_expired', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', (string) $row->organization_id,
                        [...self::record((string) $row->resource, (string) $row->record_id), 'case_ref' => (string) $row->case_ref], null, Actor::system());
                }
            }
        }

        if (RestrictedDeletions::installed()) {
            $count += self::dropExtensions(DB::table(self::TABLE)->whereNotNull('extension_requested_at')->where('extension_requested_at', '<', $limit)->get()->all());
            RestrictedDeletions::prune();
        }

        return $count;
    }

    /**
     * Offene Verlängerungen verfallen lassen; die Einschränkung und ihr bisheriges Datum bleiben.
     *
     * @param  array<int, \stdClass>  $rows
     * @param  array<string, bool>  $extra
     */
    private static function dropExtensions(array $rows, array $extra = []): int
    {
        foreach ($rows as $row) {
            DB::table(self::TABLE)->where('id', $row->id)->update([...self::NO_EXTENSION, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
            if (SecurityLog::installed()) {
                self::step('access.processing.extension_expired', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', (string) $row->organization_id,
                    [...self::record((string) $row->resource, (string) $row->record_id), 'case_ref' => (string) $row->case_ref, ...$extra], null, Actor::system());
            }
        }

        return count($rows);
    }

    /**
     * Täglicher Lauf: Überprüfung fällig melden (einmal je Datum), und nach {@see ESCALATE_DAYS} Tagen ein zweites Mal
     * für das Schulpräsidium. Schlägt ein Ereignis fehl, versucht es der nächste Lauf wieder.
     *
     * @return int Anzahl der Meldungen
     */
    public static function reviewsDue(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $count = 0;
        $rows = DB::table(self::TABLE)->where('review_on', '<=', $today->toDateString())
            ->where(fn ($q) => $q->whereNull('review_reported_at')->orWhere(fn ($q) => $q->whereNull('escalated_at')
                ->where('review_on', '<=', $today->subDays(self::ESCALATE_DAYS)->toDateString())))
            ->orderBy('review_on')->get();
        foreach ($rows as $row) {
            $reviewOn = substr((string) $row->review_on, 0, 10);
            $escalate = $row->review_reported_at !== null;
            if (! self::dispatch(new ProcessingRestrictionReviewDue((string) $row->organization_id, (string) $row->id, $reviewOn, $escalate, (string) $row->case_ref, isset($row->deletion_due_on)))) {
                continue;
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([$escalate ? 'escalated_at' : 'review_reported_at' => $now, 'updated_at' => $now]);
            if (SecurityLog::installed()) {
                self::step($escalate ? 'access.processing.review_escalated' : 'access.processing.review_due', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok',
                    (string) $row->organization_id, ['review_on' => $reviewOn], null, Actor::system());
            }
            $count++;
        }

        return $count;
    }

    // ---------- Regeln ----------

    private static function ready(): void
    {
        if (! SecurityLog::installed() || ! self::installed()) {
            throw new LogicException('Eingeschränkte Bearbeitung: Sicherheitsprotokoll oder Tabelle fehlen (php artisan vendor:publish --tag=eduksx-processing-restriction-migrations).');
        }
    }

    /**
     * Einschränkung der Organisation des Claims laden; sonst abweisen und protokollieren.
     *
     * @return object{id: string, organization_id: string, resource: string, record_id: string, case_ref: string, lift_requested_by_id: string|null, lift_requested_at: string|null}
     */
    private static function row(RoleClaim $claim, string $restrictionId, string $action): object
    {
        self::ready();
        $row = Str::isUuid($restrictionId)
            ? DB::table(self::TABLE)->where('id', strtolower($restrictionId))->where('organization_id', $claim->organizationId)->first()
            : null;
        if ($row === null) {
            self::log($action, null, 'denied', $claim, []);

            throw new ProcessingRestrictionRefused(['Die Einschränkung ist unbekannt oder bereits aufgehoben.']);
        }

        return self::typed($row);
    }

    /** @return object{id: string, organization_id: string, resource: string, record_id: string, case_ref: string, lift_requested_by_id: string|null, lift_requested_at: string|null} */
    private static function typed(object $row): object
    {
        return (object) [
            'id' => (string) ($row->id ?? ''), 'organization_id' => (string) ($row->organization_id ?? ''), 'resource' => (string) ($row->resource ?? ''),
            'record_id' => (string) ($row->record_id ?? ''), 'case_ref' => (string) ($row->case_ref ?? ''),
            'lift_requested_by_id' => is_string($row->lift_requested_by_id ?? null) ? $row->lift_requested_by_id : null,
            'lift_requested_at' => is_string($row->lift_requested_at ?? null) ? $row->lift_requested_at : null,
        ];
    }

    /**
     * @param  object{id: string, lift_requested_at: string|null}  $row
     * @param  array<string, string>  $details
     */
    private static function requireOpen(object $row, RoleClaim $claim, string $action, array $details): void
    {
        if ($row->lift_requested_at === null) {
            self::log($action, $row->id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Für diese Einschränkung ist keine Aufhebung beantragt.']);
        }
    }

    /**
     * Recht für die eingeschränkte Bearbeitung und Leserecht der Ressource im Geltungsbereich des Datensatzes.
     *
     * @param  array<string, list<string>>  $scopes
     * @param  array<string, mixed>  $details
     */
    private static function authorize(RoleClaim $claim, string $resource, string $recordId, array $scopes, string $action, ?string $id, array $details): void
    {
        $right = $resource.'.'.AccessManifest::RESTRICT_ACTION;
        $abilities = (array) config('eduksx.access.abilities', []);
        $allowed = array_key_exists($right, $abilities) && $claim->actor === RoleClaim::PERSON
            && AccessCheck::decide($claim, new AccessRequest($right, $claim->organizationId, $scopes, [$recordId]))->allowed
            && AccessCheck::decide($claim, new AccessRequest($resource.'.read', $claim->organizationId, $scopes, [$recordId]))->allowed;
        if (! $allowed) {
            self::log($action, $id, 'denied', $claim, $details);

            throw new ProcessingRestrictionRefused(['Dafür fehlt das Recht für die eingeschränkte Bearbeitung dieses Datensatzes, oder der zweite Faktor ist nicht frisch.']);
        }
    }

    /**
     * Schulpräsidium (E26, E84 h): nur im lokalen Betrieb, Funktionsrolle `board.president` für die ganze Organisation,
     * nicht delegiert, mit dem Recht, Anträge zu genehmigen.
     *
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string}
     */
    private static function authority(string $organizationId, string|RoleClaim $by, string $action, ?array $target): array
    {
        self::ready();
        $claim = $by instanceof RoleClaim ? $by : null;
        $by = $by instanceof RoleClaim ? $by->subject : $by;
        $validBy = $by !== '' && strlen($by) <= 255 && preg_match('/[@\s]/', $by) !== 1;
        // jede Ablehnung steht im Protokoll (E84 g); ein ungültiges Konto nie
        $refuse = function (string $problem) use ($organizationId, $by, $validBy, $action, $target): never {
            if (Str::isUuid($organizationId)) {
                self::step($action, $target, 'denied', strtolower($organizationId), ['authority' => true, ...($validBy ? self::by($by) : [])], null,
                    new Actor('user', $validBy ? self::uuidOrNull($by) : null));
            }

            throw new ProcessingRestrictionRefused([$problem]);
        };
        if ($claim === null && (! AccessState::enabled() || ! AccessState::local())) {
            $refuse('Mit Ident nimmt die Bestätigung durch das Schulpräsidium nur den geprüften Claim der Anfrage.');
        }
        if (! Str::isUuid($organizationId) || ! $validBy) {
            $refuse('Organisation oder handelndes Konto fehlt.');
        }
        $organizationId = strtolower($organizationId);
        if ($claim !== null) {
            $actor = new Actor('user', ClaimAuthority::uuidOrNull($by));
            if (! ClaimAuthority::usable($claim, $organizationId) || ClaimAuthority::president($claim) === null) {
                self::step($action, $target, 'denied', $organizationId, ['authority' => true, ...self::by($by)], null, $actor);

                throw new ProcessingRestrictionRefused(['Das kann nur das Schulpräsidium für die ganze Organisation.']);
            }
            if (! $claim->secondFactor) {
                // auch die Übersicht nur nach einer Anmeldung mit zweitem Faktor (wie beim Halt, E102 f)
                self::step($action, $target, 'failed', $organizationId, ['authority' => true, 'step_up' => false, ...self::by($by)], null, $actor);

                throw new ProcessingRestrictionRefused(['Dafür ist eine Anmeldung mit dem zweiten Faktor nötig.']);
            }

            return [$organizationId, $actor, $by];
        }
        $actor = new Actor('user', self::uuidOrNull($by));
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new \DateTimeImmutable('@0'));
        $president = false;
        foreach (Assignments::own($organizationId, $by) as $assignment) {
            if ($assignment->functionRole === Assignments::PRESIDENT && $assignment->delegatedFrom === null && ($assignment->scopes['organization'] ?? null) === $organizationId) {
                $president = true;
            }
        }
        if (! $president || GrantAuthority::problems(AccessAdministration::APPROVALS_APPROVE, Assignments::own($organizationId, $by), $whole, Module::key()) !== []) {
            self::step($action, $target, 'denied', $organizationId, ['authority' => true, ...self::by($by)], null, $actor);

            throw new ProcessingRestrictionRefused(['Das kann nur das Schulpräsidium für die ganze Organisation.']);
        }

        return [$organizationId, $actor, $by];
    }

    /**
     * Schritt des Schulpräsidiums abweisen: protokollieren und ablehnen.
     *
     * @param  array{type: string, id: string}|null  $target
     * @param  array<string, mixed>  $details
     *
     * @throws ProcessingRestrictionRefused
     */
    private static function refuseAuthority(string $organizationId, ?array $target, Actor $actor, string $by, string $problem, array $details = []): never
    {
        self::step('access.processing.lift_confirmed', $target, 'denied', $organizationId, ['authority' => true, ...$details, ...self::by($by)], null, $actor);

        throw new ProcessingRestrictionRefused([$problem]);
    }

    /**
     * Hat ausser den genannten Konten jemand das Recht (wirksame, nicht gesperrte Zuweisung einer Funktionsrolle,
     * deren Zuordnung es enthält)? Im Zweifel ja.
     *
     * @param  list<string>  $except
     */
    private static function othersHold(string $organizationId, string $right, array $except): bool
    {
        $roles = self::rolesWith(RoleMappings::manifest($organizationId), $right);
        foreach (Assignments::holders($organizationId, $roles) as $holder) {
            if (! self::inList($holder['subject'], $except)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Frischer zweiter Faktor (F87 a): aus der Sitzung der Anfrage, die der bestätigenden Person gehören muss.
     */
    private static function freshFactor(?Request $secondFactor, string $by): bool
    {
        $user = $secondFactor?->user();

        return $secondFactor !== null && $user !== null && self::same((string) $user->getAuthIdentifier(), $by) && StepUp::isFresh($secondFactor);
    }

    /**
     * Grund, aus dem der Weg über das Schulpräsidium in den letzten {@see AUTHORITY_BLOCK_DAYS} Tagen gesperrt ist
     * ({@see RestrictionWithdrawals}); null, wenn keiner.
     */
    private static function withdrawalReason(string $organizationId, string $right): ?string
    {
        $since = CarbonImmutable::now('UTC')->subDays(self::AUTHORITY_BLOCK_DAYS)->toDateTimeString();

        return RestrictionWithdrawals::reason($organizationId, $right, self::rolesWith(RoleMappings::manifest($organizationId), $right), $since);
    }

    /**
     * Funktionsrollen, die nach diesem Manifest das Recht geben.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    private static function rolesWith(array $manifest, string $right): array
    {
        return RestrictionWithdrawals::rolesWith($manifest, $right);
    }

    /**
     * Aufhebung ausführen: Zeile löschen, protokollieren, Ereignis.
     *
     * @param  object{id: string, organization_id: string, resource: string, record_id: string, case_ref: string, lift_requested_at: string|null}  $row
     * @param  array<string, mixed>  $details
     */
    private static function lift(object $row, ?RoleClaim $claim, string $action, Actor $actor, array $details): void
    {
        $ends = null;
        $deleted = DB::transaction(function () use ($row, &$ends): int {
            $due = self::deletionDue($row->id) ? substr((string) DB::table(self::TABLE)->where('id', $row->id)->value('deletion_due_on'), 0, 10) : null;
            // nur genau den gelesenen Antrag bestätigen, nie einen inzwischen neu gestellten
            $deleted = DB::table(self::TABLE)->where('id', $row->id)->where('lift_requested_at', $row->lift_requested_at)->delete();
            if ($deleted > 0 && RestrictedDeletions::installed()) {
                $ends = RestrictedDeletions::lifted($row->organization_id, $row->resource, $row->record_id, $row->case_ref, $due);
            }

            return $deleted;
        });
        if ($deleted === 0) {
            self::step($action, ['type' => self::TARGET, 'id' => $row->id], 'denied', $row->organization_id, $details, null, $actor);

            throw new ProcessingRestrictionRefused(['Für diese Einschränkung ist keine Aufhebung beantragt.']);
        }
        self::step($action, ['type' => self::TARGET, 'id' => $row->id], 'ok', $row->organization_id, [...$details, 'case_ref' => $row->case_ref], null, $actor);
        self::dispatch(new ProcessingRestrictionLifted($row->organization_id, $row->id, $row->resource, $row->record_id));
        if ($ends !== null) {
            RestrictedDeletions::started($row->organization_id, $row->resource, $row->record_id, $ends);   // Nachfrist (EB6 c)
        }
    }

    private static function clearRequest(string $id): int
    {
        return DB::table(self::TABLE)->where('id', $id)->whereNotNull('lift_requested_at')
            ->update(['lift_requested_by_id' => null, 'lift_requested_at' => null, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
    }

    /** @param  array<string, mixed>  $details */
    private static function log(string $action, ?string $id, string $result, RoleClaim $claim, array $details): void
    {
        $target = $id !== null ? ['type' => self::TARGET, 'id' => $id] : null;
        self::step($action, $target, $result, $claim->organizationId, [...$details, ...self::by($claim->subject)], null, new Actor('user', self::uuidOrNull($claim->subject)));
    }

    /**
     * Stabile Referenz des Datensatzes für das Protokoll (DB-Standard B11); ungültige Angaben nie (Freitext).
     *
     * @return array<string, string>
     */
    private static function record(string $resource, string $recordId): array
    {
        return self::validRecord($resource, $recordId) ? ['resource' => $resource, 'record_id' => $recordId] : [];
    }

    /** @internal für {@see RestrictedDeletions} */
    public static function validRecord(string $resource, string $recordId): bool
    {
        return strlen($resource) <= 100 && preg_match(self::RESOURCE_PATTERN, $resource) === 1
            && (Str::isUuid($recordId) || preg_match('/^[1-9][0-9]{0,18}$/D', $recordId) === 1);
    }

    private static function reviewDate(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        } catch (Throwable) {
            return null;
        }
        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $value) {
            return null;
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return $date > $today && $date <= $today->addYear() ? $value : null;
    }

    private static function account(RoleClaim $claim): string
    {
        // mit Ident zeichengenau (EA3); lokal, auch neben Ident, eine UUID in Kleinschrift
        return AccessState::sourceOf($claim) === AccessState::LOCAL && Str::isUuid($claim->subject) ? strtolower($claim->subject) : $claim->subject;
    }

    /** Dieselbe Person? Mit Ident zeichengenau (EA3, E58), lokal ohne Unterschied der Schreibweise. */
    private static function same(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        return ClaimAuthority::identMode() ? $a === $b : strtolower($a) === strtolower($b);
    }

    /**
     * Wie {@see same()}, auch wenn die Person inzwischen in der anderen Quelle handelt (#478): Konto im Modul und
     * verknüpfte Kennung aus Ident sind dieselbe Person.
     */
    private static function samePerson(?string $requester, string $by): bool
    {
        if ($requester === null || $requester === '') {
            return false;
        }

        return self::same($requester, $by) || (Str::isUuid($by) && strtolower($requester) === strtolower($by))
            || array_filter(LocalStanding::references($by), fn (string $id): bool => self::same($requester, $id)) !== [];   // auch, wenn Ident nicht mehr angeschlossen ist
    }

    /** Stammt der Antrag aus einer lokalen Sitzung? Dafür brauchte die Person hier eine Zuweisung; mit Ident nennt er ihre Kennung. */
    private static function requestedLocally(string $organizationId, ?string $requester): bool
    {
        return $requester !== null && $requester !== '' && KnownTables::has('access_assignments')
            && DB::table('access_assignments')->where('organization_id', $organizationId)->whereRaw('lower(subject) = ?', [strtolower($requester)])->exists();
    }

    /** @param  list<string>  $list */
    private static function inList(string $value, array $list): bool
    {
        foreach ($list as $item) {
            if (self::same($value, $item)) {
                return true;
            }
        }

        return false;
    }

    private static function uuidOrNull(string $id): ?string
    {
        return Str::isUuid($id) ? strtolower($id) : null;
    }

    /** @return array<string, string> */
    private static function by(string $subject): array
    {
        return Str::isUuid($subject) ? [] : ['by' => $subject];
    }

    /** Ereignis senden; ein Fehler darf den Schritt nicht rückgängig machen. */
    private static function dispatch(object $event): bool
    {
        try {
            event($event);

            return true;
        } catch (Throwable $e) {
            Log::warning('Eingeschränkte Bearbeitung: Ereignis nicht zugestellt', ['event' => $event::class, 'error' => $e::class]);

            return false;
        }
    }
}
