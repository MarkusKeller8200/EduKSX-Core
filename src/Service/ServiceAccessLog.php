<?php

namespace EduKSX\Core\Service;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Security\ServiceAuditReader;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Zugelassene Zugriffe von Diensten im Protokoll `service_account_audit` (Rollenkonzept E33, E47, E118; #446), gleich für
 * Servicekonten des Moduls und Dienste mit Token von Ident:
 *
 * - Fachrecht: jeder Zugriff ein Eintrag mit Dienst, Organisation und Scope ({@see ACCESS}; mit einem besonders
 *   schützenswerten Recht {@see SENSITIVE}).
 * - Technisches Recht: höchstens ein Eintrag je Dienst, Organisation und Stunde ({@see USED}).
 *
 * - Besonders schützenswertes Recht: dazu die internen Referenzen der Datensätze, bei Massenabrufen Auswahl und Anzahl ({@see RECORDS},
 *   Architektur KONZEPT-ROLLEN §8i DT7, #558). Das Modul nennt sie mit {@see records()} vor der Antwort; fehlt die Angabe, gibt die
 *   Middleware keine Daten heraus.
 *
 * Geschrieben wird vor der Antwort: Lässt sich der Eintrag nicht schreiben, gibt es keinen Zugriff. Nie Token, Adresse,
 * Pfad oder Inhalte. Die Schule liest die Einträge ihrer Organisation mit {@see ServiceAuditReader}. Nach Ablauf der Frist (E40, E81)
 * entfernt sie der tägliche Lauf, ausser ein Halt schützt sie.
 *
 * @experimental
 */
final class ServiceAccessLog
{
    public const ACCESS = 'service.access';

    public const SENSITIVE = 'service.access_sensitive';

    public const USED = 'service.used';

    /** Referenzen bzw. Auswahl und Anzahl der Datensätze zu einem Zugriff mit einem besonders schützenswerten Recht. */
    public const RECORDS = ServiceAuditReader::RECORDS;

    /** Höchstens so viele Referenzen je Eintrag; darüber nennt das Modul Auswahl und Anzahl. */
    public const MAX_RECORDS = AccessCheck::MAX_RECORDS;

    public const HOLDS = 'service_account_audit_holds';

    /** Einträge, die ein Halt erfasst (DT7): nur jene zu besonders schützenswerten Daten. */
    public const HELD = [self::SENSITIVE, self::RECORDS];

    /** Verwaltung der Servicekonten: Frist wie Rollenentscheide, ab dem Ende des Tokens bzw. des Servicekontos (DT7, DB-Standard B9). */
    public const ADMINISTRATION = ['service.created', 'service.scopes', 'service.enabled', 'service.disabled', 'service.responsible_proposed', 'service.responsible_accepted',
        'service.responsible_lost', 'service.responsible_restored', 'service.responsible_suspended', 'service.responsible_deleted', 'service.deputy_proposed',
        'service.deputy_accepted', 'service.deputy_removed', 'service.platform_ending', 'service.platform_tokens_revoked', 'token.created', 'token.rotated', 'token.revoked'];

    /** Einträge des Moduls ({@see ServiceAccounts::logUse()}) ohne Angabe unter `eduksx.service_accounts.audit_months`. */
    public const MODULE_MONTHS = 12;

    /** Frist je Art in Monaten, wie im Sicherheitsprotokoll. */
    public const KEEP_MONTHS = [self::ACCESS => 12, self::USED => 12, 'token.used' => 12, self::SENSITIVE => 60, self::RECORDS => 60, 'ident_token.used' => 12, 'ident_token.rejected' => 12,
        'service.responsible_locked' => 12, 'service.rests' => 12, 'service.resumed' => 12, 'service.responsible_unlocked' => 12];

    private const RECORDED = 'eduksx.service_access_recorded';

    private const PENDING = 'eduksx.service_records_pending';

    private const SELECTION_PATTERN = '/^[a-z][a-z0-9_.:-]{0,79}$/D';

    /**
     * Gibt dieser Scope nur technische Rechte? Massgebend ist das Manifest (Schema 2): Alle Rechte hinter dem Scope, auch die
     * in `scope_abilities` genannten, haben `category: technical` und weder `sensitive` noch `elevated` noch `audit`.
     * Kennt das Manifest keines davon, zählt die Liste `eduksx.service_accounts.technical_scopes`. Alles andere gilt als
     * Fachrecht.
     */
    public static function isTechnical(string $scope): bool
    {
        $abilities = config('eduksx.access.schema') !== null ? self::abilities($scope) : [];
        if ($abilities === []) {
            return in_array($scope, array_map(strval(...), (array) config('eduksx.service_accounts.technical_scopes', [])), true);
        }
        foreach ($abilities as $definition) {
            if (($definition['category'] ?? null) !== 'technical' || array_filter([$definition['sensitive'] ?? false, $definition['elevated'] ?? false, $definition['audit'] ?? false]) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Zugelassenen Zugriff festhalten. Durchläuft eine Anfrage die Middleware mehrmals (Gruppe und Route), steht derselbe
     * Scope nur einmal im Protokoll.
     *
     * @param  string|null  $needed  verlangter Scope; ohne Angabe zählen alle Scopes des Aufrufers
     *
     * @internal für die Middleware `eduksx.service-token`
     */
    public static function record(Request $request, ServiceCaller $caller, ?string $needed, ?ServiceAccountToken $token = null): void
    {
        $ident = $caller->kind === ServiceCaller::IDENT;
        $who = array_filter(['service' => $ident ? $caller->id : null, 'organization' => $caller->organizationId], fn (?string $value): bool => $value !== null);
        $write = fn (string $action, array $details) => ServiceAccounts::auditModel()::query()->create([
            'service_account_id' => $token?->service_account_id, 'token_id' => $token?->id,
            'actor_label' => $ident ? IdentServiceTokens::LABEL : 'Token', 'action' => $action, 'details' => $details, 'result' => 'ok',
        ] + self::organization($caller->organizationId));

        $functional = array_values(array_filter($needed !== null ? [$needed] : $caller->scopes, fn (string $scope): bool => ! self::isTechnical($scope)));
        if ($functional !== []) {
            $recorded = (array) $request->attributes->get(self::RECORDED, []);
            $new = array_values(array_diff($functional, $recorded));
            if ($new !== []) {
                $sensitive = array_values(array_filter($new, self::isSensitive(...)));
                $write($sensitive !== [] ? self::SENSITIVE : self::ACCESS, $who + ['scopes' => $new]);
                if ($sensitive !== []) {
                    // offen, bis das Modul mit records() sagt, welche Datensätze es herausgibt
                    $request->attributes->set(self::PENDING, ['write' => $write, 'who' => $who + ['scopes' => $sensitive]]);
                }
                $request->attributes->set(self::RECORDED, [...$recorded, ...$new]);
            }

            return;
        }
        $key = 'eduksx.service_access.'.hash('sha256', $caller->kind.'|'.$caller->id.'|'.$caller->organizationId);
        if (! Cache::add($key, 1, 3600)) {
            return;
        }
        try {
            $write(self::USED, $who);
        } catch (Throwable $e) {
            Cache::forget($key);   // sonst bliebe die ganze Stunde ohne Eintrag

            throw $e;
        }
    }

    /**
     * Welche Datensätze diese Anfrage mit einem besonders schützenswerten Recht liest oder ändert (DT7, DB-Standard B11). Aufruf vor der
     * Antwort, je Anfrage einmal oder mehrmals (z. B. in Blöcken); jeder Aufruf gibt einen Eintrag. Ohne Zugriff mit einem solchen Recht geschieht nichts.
     *
     *     ServiceAccessLog::records($request, [$dossier->id]);
     *     ServiceAccessLog::records($request, [], count: 420, selection: 'dossiers.changed_since');   // Massenabruf
     *     ServiceAccessLog::records($request, []);                                                    // nichts gefunden
     *
     * @param  list<string>  $references  interne Referenzen, UUID oder ULID, höchstens {@see MAX_RECORDS}; nie ein Name oder Inhalt
     * @param  int|null  $count  Anzahl bei einem Massenabruf
     * @param  string|null  $selection  fester Name der Auswahl (Kleinbuchstaben, Ziffern, `_.:-`), nie Suchwerte
     *
     * @throws InvalidArgumentException bei ungültigen Angaben: dann wird nichts herausgegeben
     */
    public static function records(Request $request, array $references, ?int $count = null, ?string $selection = null): void
    {
        $pending = $request->attributes->get(self::PENDING);
        if (! is_array($pending)) {
            return;
        }
        if ($count === null && $selection === null) {
            $valid = $references === [] ? [] : AccessCheck::recordRefs($references);
            if ($references !== [] && $valid === []) {
                throw new InvalidArgumentException('Protokoll der Servicekonten: 1 bis '.self::MAX_RECORDS.' Referenzen (UUID oder ULID), darüber Auswahl und Anzahl.');
            }
            $what = ['records' => array_map(strtolower(...), $valid), 'count' => count($valid)];
        } elseif ($references === [] && $count !== null && $count >= 0 && $selection !== null && preg_match(self::SELECTION_PATTERN, $selection) === 1) {
            $what = ['selection' => $selection, 'count' => $count];
        } else {
            throw new InvalidArgumentException('Protokoll der Servicekonten: Ein Massenabruf nennt Auswahl und Anzahl, keine Referenzen.');
        }
        ($pending['write'])(self::RECORDS, $pending['who'] + $what);
        $request->attributes->set(self::PENDING, ['named' => true] + $pending);   // bleibt offen: Jeder weitere Aufruf schreibt seinen Eintrag
    }

    /**
     * Vor der Herausgabe: Zu einem gelungenen Zugriff mit einem besonders schützenswerten Recht muss die Angabe der Datensätze stehen.
     *
     * @internal für die Middleware `eduksx.service-token`
     *
     * @throws LogicException
     */
    public static function assertRecorded(Request $request, Response $response): void
    {
        $pending = $request->attributes->get(self::PENDING);
        if (is_array($pending) && ! isset($pending['named']) && $response->isSuccessful()) {
            throw new LogicException('Zugriff mit besonders schützenswertem Recht ohne Angabe der Datensätze: vor der Antwort ServiceAccessLog::records() aufrufen (DT7, #558).');
        }
    }

    /**
     * Läuft diese Anfrage mit einem besonders schützenswerten Recht?
     *
     * @internal für die Middleware `eduksx.idempotency`: Eine solche Antwort wird nie aufbewahrt
     */
    public static function sensitiveAccess(Request $request): bool
    {
        return is_array($request->attributes->get(self::PENDING));
    }

    /**
     * Feld für die Organisation, sobald die Migration ausgeführt ist.
     *
     * @return array{organization_id?: string}
     *
     * @internal
     */
    public static function organization(?string $organizationId): array
    {
        return $organizationId !== null && Str::isUuid($organizationId) && ServiceAuditReader::installed() ? ['organization_id' => strtolower($organizationId)] : [];
    }

    private static function table(): string
    {
        return ServiceAuditReader::table();
    }

    /**
     * Einträge unter einen neuen Halt nehmen (DT7), gerufen von {@see SecurityHolds::place()}: zu einem Datensatz (Ziel `record`) die
     * Einträge mit seiner Referenz und alle Massenabrufe im Zeitraum, weil er darin enthalten sein kann; zu einem Servicekonto (Ziel
     * `service_account`) alle seine Zugriffe mit besonders schützenswerten Rechten. Andere Auswahlen treffen nichts: Die Einträge
     * nennen keine Person.
     *
     * @param  array<string, mixed>  $select
     * @return int Anzahl der erfassten Einträge
     *
     * @internal
     */
    public static function hold(string $organizationId, string $holdId, array $select): int
    {
        $target = is_array($select['target'] ?? null) ? $select['target'] : [];
        $id = is_string($target['id'] ?? null) ? strtolower($target['id']) : '';
        if ($id === '' || ! in_array($target['type'] ?? null, ['record', 'service_account'], true) || ! Schema::hasTable(self::HOLDS) || ! ServiceAuditReader::installed()) {
            return 0;
        }
        $query = DB::table(self::table())->where('organization_id', $organizationId)->whereIn('action', self::HELD);
        if ($target['type'] === 'record') {
            $query->where('action', self::RECORDS)->where(fn (Builder $q) => SecurityLogReader::whereRecord($q, $id)->orWhere(fn (Builder $bulk) => ServiceAuditReader::whereBulk($bulk)));
        } elseif (Str::isUuid($id)) {
            $query->where('service_account_id', $id);
        } else {
            return 0;
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (($select[$key] ?? null) instanceof DateTimeInterface) {
                $query->where('created_at', $operator, CarbonImmutable::instance($select[$key])->setTimezone((string) config('app.timezone', 'UTC'))->toDateTimeString());
            }
        }
        $now = CarbonImmutable::now()->toDateTimeString();
        $count = 0;
        foreach (array_chunk($query->orderBy('id')->lockForUpdate()->pluck('id')->all(), 200) as $chunk) {
            DB::table(self::HOLDS)->insert(array_map(fn (mixed $audit): array => [
                'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'security_hold_id' => $holdId, 'service_account_audit_id' => (int) $audit, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
            $count += count($chunk);
        }

        return $count;
    }

    /**
     * Abgelaufene Einträge entfernen; läuft täglich (#301, DT7). Einträge unter einem Halt bleiben.
     *
     * - Zugriffe, abgewiesene Aufrufe und vorübergehende Sperren: {@see KEEP_MONTHS}.
     * - Verwaltung ({@see ADMINISTRATION}): wie Rollenentscheide (`SecurityRetention::days('roles')`) ab dem Ende des Tokens bzw. des
     *   Servicekontos, solange beides läuft höchstens `eduksx.security_log.max_days`; abgewiesene Versuche ab dem Eintrag.
     * - Einträge des Moduls: `eduksx.service_accounts.audit_months` (Aktion → Monate), sonst {@see MODULE_MONTHS}.
     */
    public static function prune(): int
    {
        if (! Schema::hasTable(self::table())) {
            return 0;
        }
        $now = CarbonImmutable::now();
        $months = self::KEEP_MONTHS;
        foreach ((array) config('eduksx.service_accounts.audit_months', []) as $action => $value) {
            if (is_int($value) && $value >= 1 && ! isset($months[$action]) && ! in_array($action, self::ADMINISTRATION, true)) {
                $months[(string) $action] = min(120, $value);
            }
        }
        $count = 0;
        foreach ($months as $action => $keep) {
            $count += self::removable()->where('action', $action)->where('created_at', '<', $now->subMonthsNoOverflow($keep))->delete();
        }
        $count += self::removable()->whereNotIn('action', [...array_keys($months), ...self::ADMINISTRATION])->where('created_at', '<', $now->subMonthsNoOverflow(self::MODULE_MONTHS))->delete();

        return $count + self::pruneAdministration($now);
    }

    /**
     * Organisation gelöscht, Weisung «löschen» (AI8): Einträge der Organisation löschen; ein Halt geht vor.
     *
     * @internal für `Security\ClosedAudits`
     */
    public static function forgetOrganization(string $organizationId): int
    {
        return Schema::hasTable(self::table()) && Schema::hasColumn(self::table(), 'organization_id') ? self::removable()->where('organization_id', $organizationId)->delete() : 0;
    }

    private static function removable(): Builder
    {
        return DB::table(self::table())->when(Schema::hasTable(self::HOLDS), fn (Builder $q) => $q->whereNotIn('id', DB::table(self::HOLDS)->select('service_account_audit_id')));
    }

    private static function pruneAdministration(CarbonImmutable $now): int
    {
        $days = SecurityRetention::days('roles');
        $max = config('eduksx.security_log.max_days', SecurityRetention::MAX_DAYS);
        $max = max($days, is_int($max) && $max >= 1 ? min($max, SecurityRetention::MAX_DAYS) : SecurityRetention::MAX_DAYS);
        $limit = $now->subDays($days);
        $count = self::removable()->whereIn('action', self::ADMINISTRATION)
            ->where(fn (Builder $q) => $q->where('created_at', '<', $now->subDays($max))->orWhere(fn (Builder $denied) => $denied->where('result', 'denied')->where('created_at', '<', $limit)))->delete();
        $tokens = ServiceAccounts::tokenModel()::query()->getModel()->getTable();
        $accounts = ServiceAccounts::accountModel()::query()->getModel()->getTable();
        $due = [];
        /** @var array<string, bool> $ended */
        $ended = [];
        foreach (self::removable()->whereIn('action', self::ADMINISTRATION)->where('created_at', '<', $limit)->orderBy('id')->get(['id', 'action', 'token_id', 'service_account_id', 'details', 'created_at']) as $row) {
            $details = json_decode((string) $row->details, true);
            $days = is_array($details) ? ($details['days'] ?? null) : null;
            $token = str_starts_with((string) $row->action, 'token.') && $row->token_id !== null ? DB::table($tokens)->where('id', $row->token_id)->first(['revoked_at', 'expires_at']) : null;
            if ($token !== null) {
                $end = min(array_filter([$token->revoked_at, $token->expires_at]) ?: [$now->toDateTimeString()]);
                if (CarbonImmutable::parse((string) $end) < $limit) {
                    $due[] = (int) $row->id;
                }

                continue;
            }
            if ($row->action === 'token.created' && is_int($days)) {
                // der Eintrag nennt kein Token, aber dessen Gültigkeit: Spätestens dann war es zu Ende
                if (CarbonImmutable::parse((string) $row->created_at)->addDays($days) < $limit) {
                    $due[] = (int) $row->id;
                }

                continue;
            }
            $account = (string) $row->service_account_id;
            $ended[$account] ??= self::accountEnded($accounts, $account, $limit);
            if ($ended[$account]) {
                $due[] = (int) $row->id;
            }
        }
        foreach (array_chunk($due, 500) as $chunk) {
            $count += self::removable()->whereIn('id', $chunk)->delete();
        }

        return $count;
    }

    /** Ist das Servicekonto seit mindestens der Frist beendet (gelöscht oder gesperrt)? Massgebend ist sein letzter Eintrag der Verwaltung. */
    private static function accountEnded(string $table, string $account, CarbonImmutable $limit): bool
    {
        if ($account !== '' && DB::table($table)->where('id', $account)->where('status', '!=', 'disabled')->exists()) {
            return false;
        }

        return $account === '' || ! DB::table(self::table())->where('service_account_id', $account)->whereIn('action', self::ADMINISTRATION)->where('result', 'ok')->where('created_at', '>=', $limit)->exists();
    }

    /** @internal auch für lesende MCP-Werkzeuge (#651) */
    public static function isSensitive(string $scope): bool
    {
        return array_filter(self::abilities($scope), fn (array $definition): bool => ($definition['sensitive'] ?? false) !== false) !== [];
    }

    /**
     * Rechte hinter einem Scope: jene mit passender Ressource und `scope_action` und jene aus `scope_abilities`. Ein dort
     * genanntes, im Manifest unbekanntes Recht steht als leere Angabe darin und gilt damit nie als technisch.
     *
     * @return list<array<mixed>>
     */
    private static function abilities(string $scope): array
    {
        $manifest = (array) config('eduksx.access.abilities', []);
        [$resource, $action] = array_pad(explode('.', substr((string) strstr($scope, ':'), 1), 2), 2, '');
        $found = [];
        foreach ($manifest as $name => $definition) {
            if (is_array($definition) && explode('.', (string) $name)[0] === $resource && ($definition['scope_action'] ?? null) === $action) {
                $found[(string) $name] = $definition;
            }
        }
        foreach ((array) (((array) config('eduksx.service_accounts.scope_abilities', []))[$scope] ?? []) as $name) {
            $found[(string) $name] = (array) ($manifest[(string) $name] ?? []);
        }

        return array_values($found);
    }
}
