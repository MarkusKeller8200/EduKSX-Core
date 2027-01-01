<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\ClosedAudits;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\ServiceAuditReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Gelöschte Organisation ohne Weisung (#437, Architektur KONZEPT-ROLLEN §8g AI8): Als ausdrückliche Ausnahme zu PP3 gibt die Rolle
 * {@see PlatformAudit::ROLE} einer betroffenen Person Auskunft oder der Rechtsnachfolge die Einträge heraus, zu zweit, mit Geschäftsnummer
 * und frischem zweitem Faktor. Beide Personen haben die Rolle; Funktionstrennung und Schalter gelten wie in {@see AuditLog} (PP5, PP12).
 *
 *     $id = AuditSuccession::requestDisclosure($ersteClaim, $organizationId, $konto, 'ISV-2027-0007');
 *     $auskunft = AuditSuccession::confirm($zweiteClaim, $id);
 *
 * @experimental
 */
final class AuditSuccession
{
    public const REQUESTS = 'access_closed_audit_requests';

    public const DISCLOSURE = 'disclosure';

    public const HANDOVER = 'handover';

    private const HOURS = 24;

    /**
     * Auskunft an eine betroffene Person beantragen.
     *
     * @throws AssignmentRefused
     */
    public static function requestDisclosure(PlatformClaim $claim, string $organizationId, string $account, string $case): string
    {
        $account = trim($account);
        if ($account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new AssignmentRefused(['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }

        return self::request($claim, $organizationId, self::DISCLOSURE, $account, $case);
    }

    /**
     * Herausgabe aller Einträge an die Rechtsnachfolge beantragen. Wer sie ist, belegt der Vorgang mit der Geschäftsnummer, nie ein Name hier.
     *
     * @throws AssignmentRefused
     */
    public static function requestHandover(PlatformClaim $claim, string $organizationId, string $case): string
    {
        return self::request($claim, $organizationId, self::HANDOVER, null, $case);
    }

    /**
     * Zweite Person bestätigt und erhält das Ergebnis; der Antrag ist damit gelöscht.
     *
     * @return array{kind: 'disclosure', entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, unlinked: bool, ambiguous: bool}|array{kind: 'handover', rows: list<list<string>>, services: list<list<string>>} `rows` mit Kopf {@see AuditLog::HEADER}, `services` mit {@see AuditLog::SERVICE_HEADER}
     *
     * @throws AssignmentRefused
     */
    public static function confirm(PlatformClaim $claim, string $id): array
    {
        self::prune();
        $row = self::installed() && Str::isUuid($id) ? DB::table(self::REQUESTS)->where('id', strtolower($id))->first() : null;
        if ($row === null) {
            throw new AssignmentRefused(['Der Antrag ist abgelaufen oder erledigt. Bitte neu stellen.']);
        }
        $organizationId = (string) $row->organization_id;
        $case = (string) $row->case_number;
        $disclosure = $row->kind === self::DISCLOSURE;
        $action = $disclosure ? 'access.audit.disclosed' : 'access.audit.handed_over';
        $target = $disclosure ? ['type' => 'account', 'id' => strtolower((string) $row->account)] : ['type' => 'organization', 'id' => $organizationId];
        [$actor, $by] = self::authorize($claim, $row->kind, $action, $target, $case);
        if (strtolower($by) === strtolower((string) $row->requested_by)) {
            SecurityLog::step($action, $target, 'denied', null, [...PlatformAssignments::by($by), 'platform' => true, 'cause' => 'same_person'], null, $actor);
            throw new AssignmentRefused(['Die zweite Person muss eine andere sein (AI8).']);
        }

        return DB::transaction(function () use ($row, $organizationId, $case, $disclosure, $action, $target, $actor, $by): array {
            if (DB::table(self::REQUESTS)->where('id', $row->id)->delete() !== 1) {
                throw new AssignmentRefused(['Der Antrag ist bereits erledigt.']);
            }
            $result = ClosedAudits::opened($organizationId, fn (): array => $disclosure ? self::disclosure($organizationId, (string) $row->account, $case) : ['kind' => self::HANDOVER, ...self::everything($organizationId)]);
            $entries = $result['kind'] === self::HANDOVER ? count($result['rows']) + count($result['services']) : count($result['entries']);
            SecurityLog::step($action, $target, 'ok', null, [...PlatformAssignments::by($by), 'platform' => true, 'closed_organization' => $organizationId, 'request_id' => (string) $row->id,
                'purpose' => $disclosure ? PlatformAudit::SUBJECT_ACCESS : 'succession', 'case' => $case, 'entries' => $entries], null, $actor);
            DB::afterCommit(fn () => PlatformAudit::report($disclosure ? 'disclosure' : 'export', $disclosure ? PlatformAudit::SUBJECT_ACCESS : 'succession', $entries));

            return $result;
        });
    }

    /**
     * Antrag ablehnen oder zurückziehen.
     *
     * @throws AssignmentRefused
     */
    public static function reject(PlatformClaim $claim, string $id): void
    {
        $row = self::installed() && Str::isUuid($id) ? DB::table(self::REQUESTS)->where('id', strtolower($id))->first() : null;
        if ($row === null) {
            throw new AssignmentRefused(['Der Antrag ist abgelaufen oder erledigt.']);
        }
        $target = ['type' => 'organization', 'id' => (string) $row->organization_id];
        [$actor, $by] = self::authorize($claim, $row->kind, 'access.audit.closed_rejected', $target, (string) $row->case_number);
        DB::table(self::REQUESTS)->where('id', $row->id)->delete();
        SecurityLog::step('access.audit.closed_rejected', $target, 'ok', null, [...PlatformAssignments::by($by), 'platform' => true, 'request_id' => (string) $row->id], null, $actor);
    }

    /** Abgelaufene Anträge löschen. */
    public static function prune(): int
    {
        return self::installed() ? DB::table(self::REQUESTS)->where('expires_at', '<=', now())->delete() : 0;
    }

    /**
     * Alle Einträge einer Organisation für die Herausgabe, älteste zuerst, auch An- und Abmeldungen.
     *
     * @return array{rows: list<list<string>>, services: list<list<string>>}
     *
     * @internal auch für `eduksx:schulprotokoll herausgeben` nach der Weisung der Schule
     */
    public static function everything(string $organizationId): array
    {
        return ['rows' => AuditLog::rows(SecurityLogReader::whole($organizationId)), 'services' => ServiceAuditReader::installed() ? AuditLog::serviceRows(ServiceAuditReader::whole($organizationId)) : []];
    }

    private static function installed(): bool
    {
        return Schema::hasTable(self::REQUESTS);
    }

    private static function request(PlatformClaim $claim, string $organizationId, string $kind, ?string $account, string $case): string
    {
        $organizationId = strtolower($organizationId);
        $target = $account !== null ? ['type' => 'account', 'id' => strtolower($account)] : ['type' => 'organization', 'id' => $organizationId];
        [$actor, $by] = self::authorize($claim, $kind, 'access.audit.closed_requested', $target, $case);
        $status = ClosedAudits::status($organizationId);
        if (! self::installed() || $status === null || ! $status['closed']) {
            throw new AssignmentRefused(['Diese Organisation ist nicht gelöscht. Ihr Protokoll liest sie selbst.']);
        }
        if ($status['instruction'] !== null) {
            throw new AssignmentRefused(['Für diese Organisation liegt eine Weisung der Schule vor. Sie wird mit eduksx:schulprotokoll ausgeführt.']);
        }
        self::prune();
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now();
        DB::transaction(function () use ($id, $organizationId, $kind, $account, $case, $by, $now, $target, $actor): void {
            DB::table(self::REQUESTS)->insert(['id' => $id, 'organization_id' => $organizationId, 'kind' => $kind, 'account' => $account, 'case_number' => $case, 'requested_by' => $by,
                'created_at' => $now, 'expires_at' => $now->addHours(self::HOURS)]);
            SecurityLog::step('access.audit.closed_requested', $target, 'ok', null,
                [...PlatformAssignments::by($by), 'platform' => true, 'closed_organization' => $organizationId, 'request_id' => $id, 'kind' => $kind, 'case' => $case], null, $actor);
        });

        return $id;
    }

    /** @return array{kind: 'disclosure', entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, unlinked: bool, ambiguous: bool} */
    private static function disclosure(string $organizationId, string $account, string $case): array
    {
        $who = IdentAccounts::of($account);
        $result = SecurityLogReader::subject($organizationId, new AuditPurpose(AuditPurpose::SUBJECT_ACCESS, $case), $who['account'], $who['subjects']);

        return ['kind' => self::DISCLOSURE, 'entries' => $result['entries'], 'complete' => $result['complete'], 'unlinked' => $who['linked'] === false, 'ambiguous' => $who['ambiguous']];
    }

    /**
     * Zweck der Herausgabe ist fest (Rechtsnachfolge); geprüft werden Form der Geschäftsnummer, Rolle, Recht und Funktionstrennung.
     *
     * @param  array{type: string, id: string}  $target
     * @return array{0: Actor, 1: string}
     */
    private static function authorize(PlatformClaim $claim, string $kind, string $action, array $target, string $case): array
    {
        return AuditLog::authorizePlatform($claim, $kind === self::HANDOVER ? PlatformAudit::EXPORT : PlatformAudit::DISCLOSE, $action, $target, PlatformAudit::SUBJECT_ACCESS, $case);
    }
}
