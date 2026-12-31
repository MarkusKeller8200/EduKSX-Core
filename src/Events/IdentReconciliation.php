<?php

namespace EduKSX\Core\Events;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AccountReconciliation;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\IgnoresDepartures;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\RestsAccounts;
use EduKSX\Core\Federation\SuspensionDeclined;
use EduKSX\Core\Federation\WakesMemberships;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Bestandsabgleich mit Ident (EduKSX-Architektur `docs/KONZEPT-BESTANDSABGLEICH.md`, BA1–BA16; Core #310): holt verpasste
 * Löschungen und Entzüge nach. Der Lauf fragt mit den eigenen Paaren (Subjekt aus `identity_links`, nur Aussteller Ident,
 * und Organisation aus {@see AccountReconciliation::memberships()}) in Blöcken zu 500 bei Ident nach, prüft alle
 * Antworten und wendet erst danach an:
 *
 * - **Schritt 1 sofort:** `unknown` sperrt das Konto, `removed` und `unassigned` ohne lokale Zuweisung lassen die
 *   Zugehörigkeit ruhen. Vermerk in `ident_reconciliation_marks`; das Modul beendet die Sitzungen ({@see AccountReconciliation::suspend()}).
 *   Meldet ein Lauf mit gleicher Stand-Kennung wieder `active`, hebt er nur diesen Vermerk auf.
 * - **Schritt 2 nach Bestätigung** (Vermerk mindestens 24 Stunden alt, gleiche Stand-Kennung, gleicher Status, BA6):
 *   Löschung bzw. Entzug auf demselben Weg wie die Ereignisse ({@see IdentAccountEvents::deleted()},
 *   {@see IdentAccountEvents::membershipGone()}) mit der Herkunft `reconciliation` im Sicherheitsprotokoll.
 * - **Notbremse (BA7):** zählt nur neue Abweichungen; hält Schritt 2 zurück, bis der Betrieb freigibt oder verwirft
 *   (BA16). Schritt 1 gilt immer.
 * - **Stand-Kennung (BA15):** Wechselt sie, wendet der Lauf nichts an, hebt keine Sperre auf und beginnt die
 *   Bestätigungen neu.
 * - **Ungültige Antwort, Ident nicht erreichbar (BA12):** Der Lauf ändert nichts; die Fristen 3 und 7 Tage meldet
 *   {@see health()}.
 * - **Pflichtlauf nach dem Zurückspielen (§4.2):** {@see markRestored()}; bis ein Lauf Schritt 1 angewendet hat, gilt
 *   {@see loginBlocked()} für alle Konten aus Ident.
 *
 * **Je Konto ohne Organisation (BA17, #488):** Mit `eduksx.ident_reconciliation.per_account` ist die Quelle allein die Verknüpfung.
 * `removed` und `unassigned` lassen ein aus Ident entstandenes Konto ruhen und löschen es frühestens nach {@see REST_DAYS} Tagen;
 * ein vorbestehendes verliert dann nur die Verknüpfung ({@see RestsAccounts}). Der Vermerk nennt keine Organisation. Ist die
 * Installation «nur Anmeldung» ({@see Federation::loginOnly()}), wirkt in beiden Formen nur `unknown`.
 *
 * **Nach Schritt 2 gesperrte Konten (GR11, #502):** Nennt das Modul solche ({@see WakesMemberships}), fragt der Lauf sie mit an und weckt sie
 * bei `active`. Ausser bei `unknown` entsteht daraus kein Vermerk, und in Zahlen und Notbremse zählen sie nicht.
 *
 * **Ausnahmen des Moduls:** Für Zugehörigkeiten nach {@see IgnoresDepartures} zählt nur `unknown` (BA19, #484). Lehnt das Modul Schritt 1 mit
 * {@see SuspensionDeclined} ab, bleibt das Konto offen, ohne Vermerk und ohne Schritt 2 (BA20, #496); bei `unknown` nur das letzte Konto der
 * Verwaltung (#623). Beides nennen Lauf und Systemprüfung als Anzahl.
 *
 * Protokolle, Fehlertexte und Kennzahlen nennen nie ein Subjekt (BA11). Schritt 2 für `unknown` führt der Lauf nur aus,
 * wenn `eduksx.ident_reconciliation.delete_unknown` eingeschaltet ist (Auflage C10: erst, wenn die Stabilität der
 * Subjekte in Zitadel geklärt ist, Konzept §4.4); bis dahin bleibt das Konto gesperrt.
 *
 * @experimental
 */
final class IdentReconciliation
{
    public const MARKS = 'ident_reconciliation_marks';

    public const RUNS = 'ident_reconciliation_runs';

    public const SETTINGS = 'ident_reconciliation_settings';

    /** Organisation eines Vermerks, der das ganze Konto betrifft (Status `unknown`). */
    public const ACCOUNT_SCOPE = '00000000-0000-0000-0000-000000000000';

    /** Vermerk ohne Organisation: Konto aus Ident ruht (BA17, GR8). */
    public const REST_SCOPE = '00000000-0000-0000-0000-000000000001';

    /** Vermerk ohne Organisation: vorbestehendes Konto, das nach der Frist nur die Verknüpfung verliert (BA17, GR8). */
    public const LINK_SCOPE = '00000000-0000-0000-0000-000000000002';

    /** Tage im Ruhen bis zu Schritt 2 (GR8). */
    public const REST_DAYS = 30;

    /** Vorgabe in Tagen, ab denen ein ungeklärt gesperrtes Konto gemeldet wird (#494). */
    public const UNRESOLVED_DAYS = 60;

    /** Frühestens so viele Sekunden nach Schritt 1 folgt Schritt 2 (BA6). */
    public const CONFIRM_AFTER = 86400;

    /** Schwellen der Notbremse (BA7): Paare und Prozent neuer Abweichungen eines Laufs. */
    public const DEFAULT_THRESHOLDS = ['unknown_count' => 2, 'unknown_percent' => 1.0, 'removed_count' => 5, 'removed_percent' => 5.0];

    /** Höchstens das Vierfache der Vorgabe (BA7); abschalten lässt sich die Notbremse nicht. */
    public const MAX_FACTOR = 4;

    /** Tage ohne erfolgreichen Lauf bis zur Warnung bzw. bis zur Eskalation (BA12), Tage bis zur Eskalation einer gehaltenen Notbremse (BA16). */
    public const WARN_DAYS = 3;

    public const ESCALATE_DAYS = 7;

    /** Läufe ohne Personendaten werden nach einem Jahr gelöscht. */
    public const RUN_RETENTION_DAYS = 365;

    public const STATUSES = ['active', 'unassigned', 'removed', 'unknown'];

    private const LOCK = 'eduksx:ident-reconciliation';

    /** Höchstdauer eines Laufs unter der Sperre (Auflage D5); der Zeitplan verhindert Überschneidungen zusätzlich. */
    private const LOCK_SECONDS = 6 * 3600;

    /** Eingeschaltet: Schalter an und Anbieter für Ident genannt. */
    public static function enabled(): bool
    {
        return (bool) config('eduksx.ident_reconciliation.enabled', false) && IdentAccountEvents::enabled();
    }

    /** Fragt dieses Modul je Konto ohne Organisation (BA17)? */
    public static function perAccount(): bool
    {
        return config('eduksx.ident_reconciliation.per_account', false) === true;
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::MARKS) && Schema::hasTable(self::RUNS) && Schema::hasTable(self::SETTINGS);
    }

    /**
     * Einrichtung prüfen: null, wenn alles bereit ist, sonst ein Hinweis ohne Personendaten. Ist die Anmeldung über
     * Ident eingeschaltet, der Abgleich aber nicht, meldet das die Systemprüfung (§4.2).
     */
    public static function misconfiguration(): ?string
    {
        if (! IdentAccountEvents::enabled()) {
            return null;
        }
        if (! config('eduksx.ident_reconciliation.enabled', false)) {
            return 'Anmeldung über Ident ist eingeschaltet, der Bestandsabgleich nicht (eduksx.ident_reconciliation.enabled).';
        }
        $events = IdentAccountEvents::misconfiguration();
        if ($events !== null) {
            return $events;
        }
        if (! Federation::accounts() instanceof AccountReconciliation) {
            return 'Das Kontomodell des Moduls setzt Federation\\AccountReconciliation nicht um.';
        }
        if (self::perAccount() && ! Federation::accounts() instanceof RestsAccounts) {
            return 'Bestandsabgleich je Konto: Das Kontomodell des Moduls setzt Federation\\RestsAccounts nicht um.';
        }
        if (self::perAccount() && ! Federation::accounts() instanceof ManagesIdentityLinks) {
            return 'Bestandsabgleich je Konto: Das Kontomodell des Moduls setzt Federation\\ManagesIdentityLinks nicht um; ohne es lassen sich Sitzungen aus Ident nicht beenden und gelöste Verknüpfungen nicht wieder freigeben.';
        }
        if (Federation::accounts() instanceof IgnoresDepartures && self::installed() && ! self::countsExceptions()) {
            return 'Spalten des Bestandsabgleichs fehlen (#484, #623): vendor:publish --tag=eduksx-ident-reconciliation-migrations und migrieren.';
        }
        if (! IdentAccountStatusClient::configured()) {
            return 'Adresse (https) oder Dienst-Token für den Bestandsabgleich fehlt (eduksx.ident_reconciliation).';
        }
        if (! self::installed()) {
            return 'Tabellen des Bestandsabgleichs fehlen: vendor:publish --tag=eduksx-ident-reconciliation-migrations und migrieren.';
        }

        return null;
    }

    // ── Abfragen für das Modul ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Gilt ein Vermerk aus Schritt 1? Ohne Organisation: Ist das Konto gesperrt? Mit Organisation: Ist das Konto oder die
     * Zugehörigkeit zu dieser Organisation gesperrt bzw. ruhend? Für die Prüfung bei Anmeldung, Sitzung und Zugriff.
     */
    public static function isSuspended(string $accountId, ?string $organizationId = null): bool
    {
        if (! self::tablesReady()) {
            return false;
        }
        $scopes = [self::ACCOUNT_SCOPE];
        if ($organizationId !== null && Str::isUuid($organizationId)) {
            $scopes[] = strtolower($organizationId);
        }

        return DB::table(self::MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->whereIn('organization_id', $scopes)->exists();
    }

    /** Ruht das Konto nach dem Abgleich je Konto (GR8)? Ein Ruhen aus einem Ereignis führt das Modul selbst. */
    public static function isResting(string $accountId): bool
    {
        return self::tablesReady() && DB::table(self::MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('organization_id', self::REST_SCOPE)->exists();
    }

    /**
     * Darf sich das Konto über Ident anmelden oder mit «Angemeldet bleiben» zurückkehren? Nein bei einem Vermerk
     * `unknown` und solange der Pflichtlauf nach dem Zurückspielen offen ist (§4.2, Auflage C2). Notfallkonten und
     * lokale Anmeldung prüft das Modul selbst; sie bleiben.
     */
    public static function loginBlocked(string $accountId): bool
    {
        return self::restorePending() || self::isSuspended($accountId);
    }

    /** Ist der Pflichtlauf nach dem Zurückspielen einer Sicherung offen? */
    public static function restorePending(): bool
    {
        return self::tablesReady() && DB::table(self::SETTINGS)->where('id', 1)->whereNotNull('restore_pending_at')->exists();
    }

    // ── Wege von aussen ─────────────────────────────────────────────────────────────────────────────────────────────

    /** Konto gelöscht (Ereignis, Abgleich oder Modul): alle Vermerke des Kontos entfernen (Auflage C1). */
    public static function forgetAccount(string $accountId): int
    {
        return self::tablesReady() ? DB::table(self::MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->delete() : 0;
    }

    /**
     * Konto einer Person im Betrieb gelöscht: Sie steht in keinem Vermerk mehr als bestätigende Person (#497).
     *
     * @internal
     */
    public static function forgetConfirmation(string $accountId): void
    {
        if (! self::tablesReady() || ! Schema::hasColumn(self::MARKS, 'confirmed_by_ids')) {
            return;
        }
        DB::transaction(function () use ($accountId): void {
            foreach (DB::table(self::MARKS)->whereNotNull('confirmed_by_ids')->orderBy('id')->lockForUpdate()->get(['id', 'confirmed_by_ids']) as $mark) {
                $people = self::people($mark->confirmed_by_ids);
                $left = array_values(array_diff($people, [strtolower($accountId)]));
                if ($left !== $people) {
                    DB::table(self::MARKS)->where('id', $mark->id)->update(['confirmed_by_ids' => json_encode($left, JSON_THROW_ON_ERROR)]);   // leer: bestätigt hat eine Person, nicht der Folgelauf
                }
            }
        });
    }

    /** @return list<string> */
    private static function people(mixed $json): array
    {
        $people = is_string($json) ? json_decode($json, true) : null;

        return is_array($people) ? array_values(array_filter($people, is_string(...))) : [];
    }

    /**
     * Wie wurde Schritt 2 bestätigt (VK4 h, #517): vom Folgelauf, von einer Person oder nicht feststellbar?
     *
     * @return 'automatic'|'person'|'unknown'
     */
    private static function confirmation(stdClass $mark): string
    {
        if (! property_exists($mark, 'confirmed_by_ids')) {
            return FederationAudit::UNKNOWN;
        }

        return $mark->confirmed_by_ids === null ? FederationAudit::AUTOMATIC : FederationAudit::PERSON;
    }

    /**
     * Zählt ein Vermerk für die Notbremse neu, gilt eine frühere Bestätigung nicht mehr: Hält sie wieder, bestätigt erneut eine Person.
     *
     * @return array<string, null>
     */
    private static function withoutConfirmation(): array
    {
        return Schema::hasColumn(self::MARKS, 'confirmed_by_ids') ? ['confirmed_by_ids' => null] : [];
    }

    /**
     * Wer gehaltene Läufe freigibt, bestätigt Schritt 2 für jedes schon angekündigte Lösen (VK14 d), ausser aus Läufen, über die noch
     * nicht entschieden ist (Auflage D2).
     */
    private static function rememberConfirmation(string $personId): void
    {
        $marks = DB::table(self::MARKS)->where('organization_id', self::LINK_SCOPE)
            ->whereNotIn('run_id', DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->pluck('id')->all())->orderBy('id')->lockForUpdate()->get();
        if ($marks->isNotEmpty() && ! Schema::hasColumn(self::MARKS, 'confirmed_by_ids')) {
            throw new RuntimeException('Spalte confirmed_by_ids fehlt in '.self::MARKS.': php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations, dann php artisan migrate.');
        }
        foreach ($marks as $mark) {
            $people = array_values(array_unique([...self::people($mark->confirmed_by_ids ?? null), $personId]));
            DB::table(self::MARKS)->where('id', $mark->id)->update(['confirmed_by_ids' => json_encode($people, JSON_THROW_ON_ERROR)]);
        }
    }

    /** Zugehörigkeit entfernt: Vermerk dieser Zugehörigkeit entfernen (Auflage C1). */
    public static function forgetMembership(string $accountId, string $organizationId): int
    {
        return self::tablesReady() ? DB::table(self::MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('organization_id', strtolower($organizationId))->delete() : 0;
    }

    /**
     * Nach dem Zurückspielen einer Datensicherung (BackupRestore::after, nach dem Löschregister): Pflichtlauf offen,
     * Fristen beginnen neu (Auflage C8), dann ein erster Versuch. Scheitert er, bleibt die Anmeldung über Ident
     * gesperrt, bis ein späterer Lauf gelingt; das Zurückspielen selbst scheitert daran nicht.
     */
    public static function markRestored(): void
    {
        if (! self::enabled() || ! self::installed()) {
            return;
        }
        $now = self::now();
        self::settings();
        DB::table(self::SETTINGS)->where('id', 1)->update(['restore_pending_at' => $now, 'updated_at' => $now]);
        // wer schon bestätigt hat, bleibt vermerkt: Die Notbremse zählt diese Vermerke nicht noch einmal (VK4 h)
        DB::table(self::MARKS)->update(['first_seen_at' => $now, 'updated_at' => $now]);
        if (SecurityLog::installed()) {
            SecurityLog::record('ident_reconciliation.restore_pending', null, [], null, Actor::system());
        }
        try {
            self::run(true);
        } catch (Throwable $e) {
            Log::warning('eduksx.ident_reconciliation.mandatory_failed', ['error' => $e instanceof IdentReconciliationFailed ? $e->reason : class_basename($e)]);
        }
    }

    // ── Zeitplan ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ist ein Lauf fällig? Täglich ab einer je Instanz festen Zeit zwischen 01:00 und 05:00 Uhr (BA4), stündlich für
     * Instanzen ohne eingehende Verbindungen (BA13), immer bei offenem Pflichtlauf. Massgebend ist der letzte
     * erfolgreiche Lauf: Ein verpasster oder misslungener Lauf wird beim nächsten Aufruf nachgeholt bzw. wiederholt.
     */
    public static function due(?CarbonImmutable $now = null): bool
    {
        if (! self::enabled() || ! self::installed()) {
            return false;
        }
        if (self::restorePending()) {
            return true;
        }
        $now ??= self::now();
        $last = self::lastSuccess();
        if (config('eduksx.ident_reconciliation.hourly', false)) {
            return $last === null || $last->lessThanOrEqualTo($now->subMinutes(55));
        }
        $local = $now->setTimezone((string) config('app.timezone', 'UTC'));
        $slot = $local->startOfDay()->addMinutes(60 + self::slotMinutes());
        if ($local->lessThan($slot)) {
            $slot = $slot->subDay();
        }

        return $last === null || $last->lessThan($slot->utc());
    }

    /** Minuten nach 01:00 Uhr für den Start dieser Instanz (0–239), fest aus App-Schlüssel und Modul abgeleitet. */
    public static function slotMinutes(): int
    {
        return (int) (hexdec(substr(hash('sha256', (string) config('app.key').'|'.Module::key().'|ident-reconciliation'), 0, 7)) % 240);
    }

    // ── Lauf ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Ein Lauf. Gibt die Zahlen des Laufs zurück (ohne Personendaten).
     *
     * @return array{id: string, result: string, reason: ?string, pairs: int, suspended: int, released: int, executed: int, failed: int, held: bool}
     *
     * @throws IdentReconciliationFailed wenn der Lauf nicht eingerichtet ist oder schon ein Lauf läuft
     */
    public static function run(bool $mandatory = false): array
    {
        $why = self::misconfiguration() ?? (self::enabled() ? null : 'Bestandsabgleich nicht eingeschaltet.');
        if ($why !== null) {
            throw new IdentReconciliationFailed('not_configured', $why);
        }
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new IdentReconciliationFailed('busy', 'Bestandsabgleich: Es läuft schon ein Lauf.');
        }
        try {
            return self::runLocked($mandatory);
        } finally {
            $lock->release();
        }
    }

    /** @return array{id: string, result: string, reason: ?string, pairs: int, suspended: int, released: int, executed: int, failed: int, held: bool} */
    private static function runLocked(bool $mandatory): array
    {
        $provider = self::provider();
        $accounts = Federation::accounts();
        if (! $accounts instanceof AccountReconciliation) {
            throw new IdentReconciliationFailed('not_configured', 'Das Kontomodell des Moduls setzt Federation\\AccountReconciliation nicht um.');
        }
        $now = self::now();
        $runId = (string) Str::uuid7();
        self::settings();
        $mandatory = $mandatory || self::restorePending();
        DB::table(self::RUNS)->insert(['id' => $runId, 'started_at' => $now, 'mandatory' => $mandatory, 'result' => 'running']);
        DB::table(self::RUNS)->where('started_at', '<', $now->subDays(self::RUN_RETENTION_DAYS))->delete();
        $counts = ['pairs' => 0, 'active' => 0, 'unassigned' => 0, 'removed' => 0, 'unknown' => 0, 'new_unknown' => 0, 'new_removed' => 0, 'suspended' => 0, 'released' => 0, 'executed' => 0, 'failed' => 0, 'without_membership' => 0, 'only_unknown' => 0, 'declined' => 0, 'declined_unknown' => 0];

        try {
            [$pairs, $linked, $counts['without_membership'], $locked, $ignored] = self::pairs($provider, $accounts);
            $counts['pairs'] = count($pairs) - count($locked + $ignored);
            $counts['only_unknown'] = count(array_unique(array_map(fn (int $i): string => $pairs[$i][0], array_keys($ignored))));
            [$answers, $stateId] = self::ask($provider, $pairs);
        } catch (IdentReconciliationFailed $e) {
            return self::finish($runId, 'failed', $e->reason, null, $counts, null);
        } catch (Throwable $e) {
            Log::error('eduksx.ident_reconciliation.failed', ['error' => class_basename($e)]);

            return self::finish($runId, 'failed', 'module', null, $counts, null);
        }

        foreach ($answers as $i => $status) {
            if (! isset($locked[$i]) && ! isset($ignored[$i])) {
                $counts[$status]++;
            } elseif ($status === 'unknown') {   // wirkt auch dort, darum auch in der Bezugsgrösse der Notbremse
                $counts[$status]++;
                $counts['pairs']++;
            }
        }

        try {
            return self::apply($runId, $provider, $accounts, $pairs, $locked, $ignored, $linked, $answers, $stateId, $now, $counts);
        } catch (Throwable $e) {
            // Auflage D1: nie die Meldung (SQL-Bindings mit Konto-IDs, Texte des Moduls), nur die Klasse
            Log::error('eduksx.ident_reconciliation.failed', ['error' => class_basename($e)]);

            return self::finish($runId, 'failed', 'module', $stateId, $counts, null);
        }
    }

    /**
     * Antworten anwenden: Stand-Kennung, Schritt 1, Aufheben, Schritt 2, Notbremse.
     *
     * @param  list<array{0: string, 1: string, 2: ?string}>  $pairs
     * @param  array<int, true>  $locked  Paare gesperrter Konten nach Schritt 2 (#502), Index wie $pairs
     * @param  array<int, true>  $ignored  Paare, für die nur `unknown` zählt (BA19, #484), Index wie $pairs
     * @param  array<string, true>  $linked
     * @param  array<int, string>  $answers
     * @param  array<string, int>  $counts
     * @return array{id: string, result: string, reason: ?string, pairs: int, suspended: int, released: int, executed: int, failed: int, held: bool}
     */
    private static function apply(string $runId, Provider $provider, AccountReconciliation $accounts, array $pairs, array $locked, array $ignored, array $linked, array $answers, ?string $stateId, CarbonImmutable $now, array $counts): array
    {

        // Stand-Kennung (BA15): gewechselt → nichts anwenden, keine Sperre aufheben, Bestätigungen neu beginnen
        $lastState = self::lastStateId();
        if ($stateId !== null && $lastState !== null && $stateId !== $lastState) {
            DB::table(self::MARKS)->update(['state_id' => $stateId, 'first_seen_at' => $now, 'updated_at' => $now]);   // Bestätigende bleiben vermerkt, siehe markRestored()
            DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->update(['decision' => 'superseded', 'decided_at' => $now]);
            Log::warning('eduksx.ident_reconciliation.state_changed');
            if (SecurityLog::installed()) {
                SecurityLog::record('ident_reconciliation.state_changed', null, ['marks' => DB::table(self::MARKS)->count()], null, Actor::system());
            }

            return self::finish($runId, 'state_changed', null, $stateId, $counts, null);
        }

        // gewünschter Stand je Vermerk: Konto|Organisation → Status
        $desired = [];
        $confirmed = [];   // Schlüssel, die dieser Lauf als «nicht abweichend» bestätigt hat
        $perAccount = $accounts instanceof RestsAccounts && self::perAccount() ? self::standings($accounts, $pairs, $answers) : [];
        foreach ($perAccount as $accountId => $standing) {
            $accountId = (string) $accountId;
            if ($standing['status'] === 'unknown') {
                $desired[$accountId.'|'.self::ACCOUNT_SCOPE] = 'unknown';
                self::restartRest($accountId);

                continue;   // ein bisheriger Vermerk zum Ruhen bleibt, damit es sich später aufheben lässt
            }
            $confirmed[$accountId.'|'.self::ACCOUNT_SCOPE] = true;
            if (Federation::loginOnly() && $standing['status'] !== 'active') {
                self::restartRest($accountId);

                continue;   // niemand hat dort eine Zuweisung (OA4 c)
            }
            $confirmed[$accountId.'|'.self::REST_SCOPE] = true;
            $confirmed[$accountId.'|'.self::LINK_SCOPE] = true;
            if ($standing['status'] !== 'active') {
                $desired[$accountId.'|'.($standing['from_ident'] ? self::REST_SCOPE : self::LINK_SCOPE)] = $standing['status'];
            }
        }
        foreach ($pairs as $i => [$accountId, , $organizationId]) {
            if ($organizationId === null) {
                continue;
            }
            $status = $answers[$i];
            if ($status === 'unknown') {
                $desired[$accountId.'|'.self::ACCOUNT_SCOPE] = 'unknown';

                continue;
            }
            $confirmed[$accountId.'|'.self::ACCOUNT_SCOPE] = true;
            if (isset($locked[$i])) {
                continue;   // schon gesperrt: nur wecken (#502)
            }
            if (isset($ignored[$i])) {
                $confirmed[$accountId.'|'.$organizationId] = true;   // BA19: ein Austritt zählt hier nicht, auch kein früher vermerkter

                continue;
            }
            if ($status !== 'active' && Federation::loginOnly()) {
                continue;   // niemand hat dort eine Zuweisung (OA4 c)
            }
            if ($status === 'unassigned' && $accounts->hasLocalAssignment($accountId, $organizationId)) {
                $status = 'active';   // BA10: lokale Zuweisung im Modul
            }
            if ($status === 'active') {
                $confirmed[$accountId.'|'.$organizationId] = true;

                continue;
            }
            $desired[$accountId.'|'.$organizationId] = $status;
        }
        foreach (array_keys($desired) as $key) {
            unset($confirmed[$key]);
        }

        $existing = [];
        foreach (DB::table(self::MARKS)->get() as $row) {
            $mark = self::mark($row);
            $existing[$mark['account_id'].'|'.$mark['organization_id']] = $mark;
        }

        // neue Abweichungen zählen, je Paar (für die Notbremse, BA7)
        $pairsPerAccount = array_count_values(array_map(fn (array $p): string => $p[0], $pairs));
        $orgsPerAccount = [];
        foreach ($pairs as [$accountId, , $organizationId]) {
            $orgsPerAccount[$accountId][$organizationId ?? self::ACCOUNT_SCOPE] = true;   // ohne Organisation eine gemeinsame Zahl
        }
        $new = [];
        foreach ($desired as $key => $status) {
            $mark = $existing[$key] ?? null;
            if ($mark !== null && ! $mark['recount'] && $mark['status'] !== $status && self::isRestScope($mark['organization_id'])) {
                // «ohne Zuweisung» und «ausgetreten» wechseln: gleiche Wirkung, die mitgeteilte Frist läuft weiter (GR8)
                DB::table(self::MARKS)->where('id', $mark['id'])->update(['status' => $status, 'updated_at' => $now]);
                $existing[$key]['status'] = $status;

                continue;
            }
            if ($mark === null || $mark['status'] !== $status || $mark['recount']) {
                $new[$key] = $status;
                if ($status === 'unknown') {
                    $counts['new_unknown'] += $pairsPerAccount[explode('|', $key)[0]] ?? 1;
                } else {
                    $counts['new_removed']++;
                }
            }
        }

        // Schritt 1: neue Abweichungen sperren bzw. ruhen lassen
        $suspendFailed = 0;
        $declined = [];
        $failed = [];   // Konten, bei denen Schritt 1 in diesem Lauf gescheitert ist
        $keptAdmins = [];   // Organisation → letztes Konto der Verwaltung, das trotz `unknown` offen bleibt
        $declinedUnknown = 0;
        foreach ($new as $key => $status) {
            [$accountId, $organizationId] = explode('|', $key);
            $mark = $existing[$key] ?? null;
            try {
                if (! self::suspend($accounts, $provider, $accountId, $organizationId, $status, array_keys($orgsPerAccount[$accountId] ?? []), $keptAdmins)) {
                    // BA20: das Modul sperrt dieses Konto absichtlich nicht; ohne Vermerk folgt kein Schritt 2, also zählt es auch nicht für die Notbremse
                    unset($new[$key]);
                    $counts[$status === 'unknown' ? 'new_unknown' : 'new_removed'] -= $status === 'unknown' ? $pairsPerAccount[$accountId] ?? 1 : 1;
                    $declined[$accountId] = true;
                    $declinedUnknown += $status === 'unknown' ? 1 : 0;
                    self::audit(self::isAccountScope($organizationId) ? 'account.suspension_declined' : 'membership.suspension_declined', $provider, $accountId, $organizationId, $status);
                    if ($mark !== null && ($lifted = self::liftNow($accounts, $provider, $accountId, $organizationId, $now)) !== null) {
                        DB::table(self::MARKS)->where('id', $mark['id'])->delete();   // sonst bliebe das Konto gesperrt
                        unset($existing[$key]);
                        if ($lifted) {
                            $counts['released']++;
                            self::audit(self::isAccountScope($organizationId) ? 'account.released_by_reconciliation' : 'membership.released_by_reconciliation', $provider, $accountId, $organizationId, null);
                        }
                    }

                    continue;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                $suspendFailed++;
                $failed[$accountId] = true;
                Log::error('eduksx.ident_reconciliation.suspend_failed', ['error' => class_basename($e)]);

                continue;
            }
            $values = ['status' => $status, 'state_id' => (string) $stateId, 'run_id' => $runId, 'first_seen_at' => $now, 'recount' => false, 'updated_at' => $now] + self::withoutConfirmation();
            if ($mark === null) {
                DB::table(self::MARKS)->insert($values + ['id' => (string) Str::uuid7(), 'account_id' => $accountId, 'organization_id' => $organizationId, 'created_at' => $now]);
            } else {
                DB::table(self::MARKS)->where('id', $mark['id'])->update($values);
            }
            $existing[$key] = ['id' => $mark['id'] ?? '', 'account_id' => $accountId, 'organization_id' => $organizationId, 'status' => $status, 'state_id' => (string) $stateId, 'first_seen_at' => $now->toDateTimeString(), 'recount' => false];
            if ($organizationId === self::LINK_SCOPE) {
                continue;   // das Konto selbst bleibt, nur die Sitzungen aus Ident enden
            }
            $counts['suspended']++;
            self::audit(self::isAccountScope($organizationId) ? 'account.suspended_by_reconciliation' : 'membership.suspended_by_reconciliation', $provider, $accountId, $organizationId, $status);
        }

        $counts['declined'] = count($declined);
        $counts['declined_unknown'] = $declinedUnknown;

        // Notbremse (BA7): Schritt 1 gilt immer, sie hält nur Schritt 2 zurück
        $tripped = self::tripped($counts['new_unknown'], $counts['new_removed'], $counts['pairs']);
        $heldCounts = null;
        if ($tripped) {
            $heldCounts = [];
            foreach ($new as $key => $status) {
                [$accountId, $org] = explode('|', $key);
                // unknown betrifft das Konto: je Organisation seiner Paare zählen, damit der Betrieb weiss, mit wem er spricht (C5)
                foreach (self::isAccountScope($org) ? array_keys($orgsPerAccount[$accountId] ?? []) : [$org] as $organizationId) {
                    $heldCounts[$organizationId][$status] = ($heldCounts[$organizationId][$status] ?? 0) + 1;
                }
            }
            ksort($heldCounts);
        }

        // Aufheben: nur Vermerke, die dieser Lauf mit gleicher Stand-Kennung als nicht abweichend bestätigt; verwaiste entfernen
        foreach ($existing as $key => $mark) {
            if (isset($desired[$key])) {
                continue;
            }
            [$accountId, $organizationId] = explode('|', $key);
            if (! isset($linked[$accountId])) {
                DB::table(self::MARKS)->where('account_id', $accountId)->where('organization_id', $organizationId)->delete();   // Verknüpfung fehlt (C1)

                continue;
            }
            $asked = isset($confirmed[$key]) && $mark['state_id'] === $stateId;   // nur mit derselben Stand-Kennung
            if (! $asked && ! self::isAccountScope($organizationId) && ! self::hasPair($pairs, $accountId, $organizationId)) {
                // Zugehörigkeit im Modul nicht mehr vorhanden (memberships() nennt auch ruhende): nur den Vermerk entfernen, nichts aufheben
                DB::table(self::MARKS)->where('account_id', $accountId)->where('organization_id', $organizationId)->delete();
                unset($existing[$key]);

                continue;
            }
            if (! $asked) {
                continue;   // nicht angefragt (z. B. Konto ohne Zugehörigkeit): Sperre bleibt
            }
            try {
                $lifted = self::liftNow($accounts, $provider, $accountId, $organizationId, $now);
                if ($lifted === null) {
                    continue;
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('eduksx.ident_reconciliation.release_failed', ['error' => class_basename($e)]);

                continue;
            }
            DB::table(self::MARKS)->where('account_id', $accountId)->where('organization_id', $organizationId)->delete();
            unset($existing[$key]);
            if ($organizationId === self::LINK_SCOPE || ! $lifted) {
                continue;
            }
            $counts['released']++;
            self::audit(self::isAccountScope($organizationId) ? 'account.released_by_reconciliation' : 'membership.released_by_reconciliation', $provider, $accountId, $organizationId, null);
        }

        if ($accounts instanceof RestsAccounts) {
            self::wakeConfirmed($accounts, $provider, array_keys(array_filter($perAccount, fn (array $standing): bool => $standing['status'] === 'active')), $existing, $now, $counts);
        }

        if ($accounts instanceof WakesMemberships) {
            self::wakeLocked($accounts, $provider, array_filter(array_intersect_key($pairs, $locked), fn (int $i): bool => $answers[$i] === 'active', ARRAY_FILTER_USE_KEY), $existing, $now, $counts);
        }

        // Schritt 2 nach Bestätigung, ausser die Notbremse hält (dieser oder ein früherer, nicht entschiedener Lauf)
        $held = $tripped || self::openHolds() > 0;
        if (! $held) {
            // nach einer Ablehnung oder einem Fehler in Schritt 1 folgt für das ganze Konto kein Schritt 2, auch nicht für eine andere Organisation (BA20, #623)
            $due = array_filter($desired, fn (string $key): bool => ! isset(($declined + $failed)[explode('|', $key)[0]]), ARRAY_FILTER_USE_KEY);
            self::execute($accounts, $provider, $due, $existing, (string) $stateId, $now, $counts);
        }

        if ($tripped) {
            Log::warning('eduksx.ident_reconciliation.halted', ['new_unknown' => $counts['new_unknown'], 'new_removed' => $counts['new_removed']]);
            if (SecurityLog::installed()) {
                SecurityLog::record('ident_reconciliation.halted', null, ['run' => $runId, 'new_unknown' => $counts['new_unknown'], 'new_removed' => $counts['new_removed'], 'pairs' => $counts['pairs']], null, Actor::system());
            }
        }
        if ($suspendFailed === 0) {
            DB::table(self::SETTINGS)->where('id', 1)->update(['restore_pending_at' => null, 'updated_at' => $now]);   // Schritt 1 angewendet (§4.2)
            RestRegister::release();   // lokale Zuweisungen neben Ident wirken wieder (Rollenkonzept F108 n)
        }

        $heldAt = self::heldSince();
        if ($heldAt !== null && $heldAt->lessThan($now->subDays(self::ESCALATE_DAYS))) {
            Log::warning('eduksx.ident_reconciliation.escalated', ['reason' => 'held']);   // BA16: an die projektverantwortliche Person
        }

        return self::finish($runId, $tripped ? 'held' : 'ok', null, $stateId, $counts, $heldCounts);
    }

    /**
     * Konten wecken, die das Modul nach einem Ereignis ohne Vermerk ruhen lässt und die Ident als `active` bestätigt (#495), z. B.
     * nach dem Ende an einer von zwei Schulen. Traf nach Beginn des Laufs noch ein Ereignis ein, bleibt das Ruhen: Die Antwort könnte
     * älter sein.
     *
     * @param  list<int|string>  $active
     * @param  array<string, array{id: string, account_id: string, organization_id: string, status: string, state_id: string, first_seen_at: string, recount: bool}>  $existing  übrige Vermerke
     * @param  array<string, int>  $counts
     */
    private static function wakeConfirmed(RestsAccounts $accounts, Provider $provider, array $active, array $existing, CarbonImmutable $now, array &$counts): void
    {
        $skip = array_fill_keys(array_column($existing, 'account_id'), true);
        foreach (array_chunk(array_map(strval(...), $active), IdentAccountStatusClient::MAX_PAIRS) as $chunk) {
            $ids = array_values(array_filter($chunk, fn (string $id): bool => ! isset($skip[$id])));
            $ids = array_values(array_diff($ids, IdentityLinks::ambiguousAmong($provider->issuer, $ids)));   // ungeklärt, wem es gehört (VK10)
            if ($ids === []) {
                continue;
            }
            try {
                $woken = array_values(array_intersect($ids, $accounts->wakeResting($ids, $now)));
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('eduksx.ident_reconciliation.release_failed', ['error' => class_basename($e)]);

                continue;
            }
            foreach ($woken as $accountId) {
                $counts['released']++;
                self::audit('account.released_by_reconciliation', $provider, $accountId, self::REST_SCOPE, null);
            }
        }
    }

    /**
     * Konten wecken, die das Modul nach dem Ende der Zugehörigkeit gesperrt hat und die Ident wieder als `active` meldet (GR11, #502).
     *
     * @param  array<int, array{0: string, 1: string, 2: ?string}>  $active
     * @param  array<string, array{id: string, account_id: string, organization_id: string, status: string, state_id: string, first_seen_at: string, recount: bool}>  $existing  übrige Vermerke
     * @param  array<string, int>  $counts
     */
    private static function wakeLocked(WakesMemberships $accounts, Provider $provider, array $active, array $existing, CarbonImmutable $now, array &$counts): void
    {
        $byOrganization = [];
        foreach ($active as [$accountId, , $organizationId]) {
            if ($organizationId !== null && ! isset($existing[$accountId.'|'.self::ACCOUNT_SCOPE])) {   // `unknown` gilt dem ganzen Konto
                $byOrganization[$organizationId][$accountId] = $accountId;
            }
        }
        foreach ($byOrganization as $organizationId => $accountIds) {
            foreach (array_chunk(array_values($accountIds), IdentAccountStatusClient::MAX_PAIRS) as $ids) {
                try {
                    $ids = array_values(array_diff($ids, IdentityLinks::ambiguousAmong($provider->issuer, $ids)));   // ungeklärt, wem es gehört (VK8, VK10)
                    $woken = $ids === [] ? [] : array_values(array_intersect($ids, $accounts->wakeMemberships((string) $organizationId, $ids, $now)));
                } catch (Throwable $e) {
                    $counts['failed']++;
                    Log::error('eduksx.ident_reconciliation.release_failed', ['error' => class_basename($e)]);

                    continue;
                }
                foreach ($woken as $accountId) {
                    $counts['released']++;
                    self::audit('membership.released_by_reconciliation', $provider, $accountId, (string) $organizationId, null);
                }
            }
        }
    }

    /**
     * Schritt 2 für bestätigte Vermerke: mindestens 24 Stunden alt, gleiche Stand-Kennung, gleicher Status.
     *
     * @param  array<string, string>  $desired
     * @param  array<string, array{id: string, account_id: string, organization_id: string, status: string, state_id: string, first_seen_at: string, recount: bool}>  $existing
     * @param  array<string, int>  $counts
     */
    private static function execute(AccountReconciliation $accounts, Provider $provider, array $desired, array $existing, string $stateId, CarbonImmutable $now, array &$counts): void
    {
        $returned = IdentTransitions::returnedIds();
        $deleteUnknown = (bool) config('eduksx.ident_reconciliation.delete_unknown', false);
        foreach ($desired as $key => $status) {
            $mark = $existing[$key] ?? null;
            if ($mark === null || $mark['recount'] || $mark['status'] !== $status || $mark['state_id'] !== $stateId   // «neu zählen»: Schritt 1 ist in diesem Lauf gescheitert
                || CarbonImmutable::parse($mark['first_seen_at'], 'UTC')->greaterThan($now->subSeconds(self::CONFIRM_AFTER))) {
                continue;
            }
            [$accountId, $organizationId] = explode('|', $key);
            $rests = self::isRestScope($organizationId);
            if ($rests && CarbonImmutable::parse($mark['first_seen_at'], 'UTC')->greaterThan($now->subDays(self::REST_DAYS))) {
                continue;   // im Ruhen bleiben Rückkehr und Übernahme möglich (GR8)
            }
            $details = ['origin' => 'reconciliation', 'status' => $status];
            try {
                if ($status === 'unknown') {
                    if (! $deleteUnknown) {
                        continue;   // Auflage C10: gesperrt lassen, bis die Löschung eingeschaltet ist
                    }
                    if ($returned !== [] && array_intersect(self::organizations($accounts->memberships([$accountId])[$accountId] ?? []), $returned) !== []) {
                        continue;   // auch Konto einer auf die lokale Anmeldung zurückgekehrten Organisation: gesperrt lassen (AU4)
                    }
                    if (IdentityLinks::ambiguous($provider->issuer, $accountId)) {
                        continue;   // mehrere Verknüpfungen: gesperrt lassen, bis geklärt ist, wem das Konto gehört (VK10)
                    }
                    $accounts->delete($accountId);
                    IdentAccountEvents::deleted($provider->key, $accountId, $details);
                } elseif ($rests) {
                    if (! self::endRest($accounts, $provider, $mark, $details)) {
                        continue;
                    }
                } else {
                    $accounts->removeMembership($accountId, $organizationId);
                    IdentAccountEvents::membershipGone($provider->key, $accountId, $organizationId, $details);
                }
                $counts['executed']++;
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('eduksx.ident_reconciliation.execute_failed', ['status' => $status, 'error' => class_basename($e)]);
            }
        }
    }

    /**
     * Ruhen beenden (GR8): Konto aus Ident löschen, bei einem vorbestehenden nur die Verknüpfung lösen. Vermerk, Verknüpfung und
     * Herkunft zählen im Zeitpunkt der Ausführung, nicht vom Beginn des Laufs: Hat sich die Person inzwischen angemeldet oder das
     * Konto übernommen, geschieht nichts. Die Sperre auf dem Vermerk hält eine gleichzeitige Anmeldung bis zum Ende auf.
     *
     * @param  array{id: string, account_id: string, organization_id: string, status: string, state_id: string, first_seen_at: string, recount: bool}  $mark
     * @param  array<string, mixed>  $details
     */
    private static function endRest(AccountReconciliation $accounts, Provider $provider, array $mark, array $details): bool
    {
        return DB::transaction(function () use ($accounts, $provider, $mark, $details): bool {
            $accountId = $mark['account_id'];
            $row = DB::table(self::MARKS)->where('id', $mark['id'])->lockForUpdate()->first();
            $current = $row === null ? null : self::mark($row);
            if ($current === null || $current['recount'] || $current['status'] !== $mark['status'] || $current['first_seen_at'] !== $mark['first_seen_at']
                || ! DB::table(Federation::TABLE)->where('issuer', $provider->issuer)->where('account_id', $accountId)->exists()
                || IdentityLinks::ambiguous($provider->issuer, $accountId)) {   // mehrere Verknüpfungen: wie bei «unknown» (VK10)
                return false;
            }
            if ($mark['organization_id'] === self::LINK_SCOPE) {
                self::unlink($accounts, $provider, $accountId, self::people($row->confirmed_by_ids ?? null), self::confirmation($row));

                return true;
            }
            if (! $accounts instanceof RestsAccounts || $accounts->createdFromIdent([$accountId]) === []) {
                return false;
            }
            $accounts->delete($accountId);
            IdentAccountEvents::deleted($provider->key, $accountId, $details);

            return true;
        });
    }

    /** Ident bestätigt das Ruhen nicht mehr: Kommt die Abweichung wieder, beginnt die Frist neu. */
    private static function restartRest(string $accountId): void
    {
        DB::table(self::MARKS)->where('account_id', $accountId)->whereIn('organization_id', [self::REST_SCOPE, self::LINK_SCOPE])->update(['recount' => true]);
    }

    private static function isRestScope(string $organizationId): bool
    {
        return $organizationId === self::REST_SCOPE || $organizationId === self::LINK_SCOPE;
    }

    /**
     * Paare des Laufs: je verknüpftes Konto aus Ident jede Organisation des Moduls, je Konto ohne Organisation (BA17) genau eines.
     *
     * @return array{0: list<array{0: string, 1: string, 2: ?string}>, 1: array<string, true>, 2: int, 3: array<int, true>, 4: array<int, true>} Paare (Konto, Subjekt, Organisation), verknüpfte Konten, Konten ohne Zugehörigkeit, Paare gesperrter Konten (#502), Paare, für die nur `unknown` zählt (#484)
     */
    private static function pairs(Provider $provider, AccountReconciliation $accounts): array
    {
        $pairs = [];
        $linked = [];
        $without = 0;
        $locked = [];
        $ignored = [];
        $returned = IdentTransitions::returnedIds();   // über Konten einer auf die lokale Anmeldung zurückgekehrten Organisation entscheidet Ident nicht mehr (AU4, #632)
        DB::table(Federation::TABLE)->where('issuer', $provider->issuer)->orderBy('id')->select(['id', 'account_id', 'subject'])
            ->chunk(IdentAccountStatusClient::MAX_PAIRS, function ($rows) use ($accounts, $returned, &$pairs, &$linked, &$without, &$locked, &$ignored): void {
                if (self::perAccount()) {
                    foreach ($rows as $row) {
                        $linked[(string) $row->account_id] = true;
                        $pairs[] = [(string) $row->account_id, (string) $row->subject, null];
                    }

                    return;
                }
                $ids = array_values(array_unique(array_map(fn ($row): string => (string) $row->account_id, $rows->all())));
                $memberships = $accounts->memberships($ids);
                $closed = $accounts instanceof WakesMemberships ? $accounts->lockedMemberships($ids) : [];
                $unknownOnly = $accounts instanceof IgnoresDepartures ? $accounts->onlyUnknownCounts($ids) : [];
                foreach ($rows as $row) {
                    $accountId = (string) $row->account_id;
                    $linked[$accountId] = true;
                    $all = self::organizations($memberships[$accountId] ?? []);
                    $ended = array_values(array_diff(self::organizations($closed[$accountId] ?? []), $returned));
                    $organizations = array_values(array_diff($all, $ended, $returned));
                    if ($organizations === [] && $ended === [] && array_intersect($all, $returned) === []) {
                        $without++;
                    }
                    $only = self::organizations($unknownOnly[$accountId] ?? []);
                    foreach ($organizations as $organizationId) {
                        if (in_array($organizationId, $only, true)) {
                            $ignored[count($pairs)] = true;
                        }
                        $pairs[] = [$accountId, (string) $row->subject, $organizationId];
                    }
                    foreach ($ended as $organizationId) {
                        if (in_array($organizationId, $only, true)) {
                            $ignored[count($pairs)] = true;   // zählt nur mit offenem Vermerk, sonst gilt die Sperre nach Schritt 2
                        }
                        $locked[count($pairs)] = true;
                        $pairs[] = [$accountId, (string) $row->subject, $organizationId];
                    }
                }
            });

        // Mit offenem Vermerk läuft die Bestätigung noch: Schritt 1 allein ist keine Sperre nach dem Ende der Zugehörigkeit
        $marked = $locked === [] ? [] : array_fill_keys(DB::table(self::MARKS)->get(['account_id', 'organization_id'])->map(fn ($m): string => $m->account_id.'|'.$m->organization_id)->all(), true);
        $locked = array_filter($locked, fn (int $i): bool => ! isset($marked[$pairs[$i][0].'|'.$pairs[$i][2]]), ARRAY_FILTER_USE_KEY);

        return [$pairs, $linked, $without, $locked, array_diff_key($ignored, $locked)];
    }

    /**
     * @param  list<string>  $organizations
     * @return list<string>
     */
    private static function organizations(array $organizations): array
    {
        return array_values(array_unique(array_map(strtolower(...), array_filter($organizations, fn (string $org): bool => Str::isUuid($org) && ! self::isAccountScope(strtolower($org))))));
    }

    /**
     * Bei Ident nachfragen und die Antworten prüfen (BA12): gleicher Aussteller, eine Stand-Kennung für alle Blöcke,
     * genau die gefragten Paare, `unknown` je Konto einheitlich.
     *
     * @param  list<array{0: string, 1: string, 2: ?string}>  $pairs
     * @return array{0: array<int, string>, 1: ?string} Status je Paar (Index wie $pairs), Stand-Kennung
     */
    private static function ask(Provider $provider, array $pairs): array
    {
        $answers = [];
        $stateId = null;
        foreach (array_chunk($pairs, IdentAccountStatusClient::MAX_PAIRS, true) as $chunk) {
            $index = [];
            $request = [];
            foreach ($chunk as $i => [, $subject, $organizationId]) {
                $index[$subject."\n".$organizationId] = $i;
                $request[] = ['subject' => $subject] + ($organizationId !== null ? ['organization_id' => $organizationId] : []);
            }
            $response = IdentAccountStatusClient::status($provider->issuer, $request);
            if ($response['issuer'] !== $provider->issuer) {
                throw new IdentReconciliationFailed('invalid', 'Ident: Die Antwort nennt einen anderen Aussteller.');
            }
            $state = strtolower($response['state_id']);
            if ($stateId !== null && $state !== $stateId) {
                throw new IdentReconciliationFailed('invalid', 'Ident: Die Stand-Kennung hat innerhalb eines Laufs gewechselt.');
            }
            $stateId = $state;
            if (count($response['accounts']) !== count($index)) {
                throw new IdentReconciliationFailed('invalid', 'Ident: Die Antwort enthält nicht genau die gefragten Paare.');
            }
            $seen = [];
            foreach ($response['accounts'] as $entry) {
                $key = $entry['subject']."\n".strtolower($entry['organization_id'] ?? '');   // eine nicht angefragte Organisation macht die Antwort ungültig (BA17)
                if (! isset($index[$key]) || isset($seen[$key])) {
                    throw new IdentReconciliationFailed('invalid', 'Ident: Die Antwort enthält nicht genau die gefragten Paare.');
                }
                $seen[$key] = true;
                $answers[$index[$key]] = $entry['status'];
            }
        }
        // unknown gilt für die Person bei Ident: alle Paare ihrer Kennung müssen es melden. Nicht je Konto, denn eines mit
        // mehreren Verknüpfungen (Bestand von vor #453) würde sonst den ganzen Lauf verhindern
        $bySubject = [];
        foreach ($pairs as $i => [, $subject]) {
            $bySubject['s'.$subject][$answers[$i] === 'unknown' ? 'unknown' : 'known'] = true;
        }
        foreach ($bySubject as $kinds) {
            if (count($kinds) > 1) {
                throw new IdentReconciliationFailed('invalid', 'Ident: Ein Konto ist in derselben Antwort zugleich bekannt und unbekannt.');
            }
        }
        ksort($answers);

        return [$answers, $stateId];
    }

    /**
     * Stand je Konto ohne Organisation (BA17). Bei mehreren Verknüpfungen (Bestand von vor #453) gilt `unknown` vor allem anderen wie
     * bisher; sonst genügt eine aktive.
     *
     * @param  list<array{0: string, 1: string, 2: ?string}>  $pairs
     * @param  array<int, string>  $answers
     * @return array<string, array{status: string, from_ident: bool}>
     */
    private static function standings(RestsAccounts $accounts, array $pairs, array $answers): array
    {
        $order = ['removed' => 0, 'unassigned' => 1, 'active' => 2, 'unknown' => 3];
        $status = [];
        foreach ($pairs as $i => [$accountId]) {
            $before = $status[$accountId] ?? null;
            $status[$accountId] = $before !== null && $order[$before] > $order[$answers[$i]] ? $before : $answers[$i];
        }
        $away = array_map(strval(...), array_keys(array_filter($status, fn (string $s): bool => $s === 'removed' || $s === 'unassigned')));
        $fromIdent = [];
        foreach (array_chunk($away, IdentAccountStatusClient::MAX_PAIRS) as $chunk) {
            $fromIdent += array_fill_keys(array_map(strtolower(...), $accounts->createdFromIdent($chunk)), true);
        }
        $out = [];
        foreach ($status as $accountId => $value) {
            $out[$accountId] = ['status' => $value, 'from_ident' => isset($fromIdent[strtolower((string) $accountId)])];
        }

        return $out;
    }

    /** Betrifft der Vermerk das ganze Konto, ohne Organisation? */
    private static function isAccountScope(string $organizationId): bool
    {
        return in_array($organizationId, [self::ACCOUNT_SCOPE, self::REST_SCOPE, self::LINK_SCOPE], true);
    }

    /**
     * Schritt 1 im Modul. False, wenn das Modul das Konto absichtlich nicht sperrt (BA20). Als Fehler gilt eine Ablehnung, die unbemerkt
     * bliebe (ohne die Spalten für die Anzahl oder ohne Sicherheitsprotokoll), und bei `unknown` jede, die nicht das letzte Konto der
     * Verwaltung betrifft: Sonst unterbliebe eine verlangte Löschung. Je Organisation gibt es höchstens ein letztes (#623).
     *
     * @param  list<string>  $organizations  Organisationen des Kontos
     * @param  array<string, true>  $keptAdmins  Organisationen, deren letztes Konto dieser Lauf schon offen gelassen hat
     */
    private static function suspend(AccountReconciliation $accounts, Provider $provider, string $accountId, string $organizationId, string $status, array $organizations, array &$keptAdmins): bool
    {
        if ($organizationId === self::LINK_SCOPE) {
            self::endSessions($accounts, $provider, $accountId);

            return true;
        }
        try {
            if ($organizationId === self::REST_SCOPE && $accounts instanceof RestsAccounts) {
                $accounts->rest($accountId);
            } else {
                $accounts->suspend($accountId, $organizationId === self::ACCOUNT_SCOPE ? null : $organizationId);
            }
        } catch (SuspensionDeclined $e) {
            if (! self::countsExceptions() || ! SecurityLog::installed()) {
                throw $e;
            }
            if ($status === 'unknown') {
                if (! $e->lastAdministrator || array_intersect_key($keptAdmins, array_flip($organizations)) !== []) {
                    throw $e;
                }
                $keptAdmins += array_fill_keys($organizations, true);
            }

            return false;
        }

        return true;
    }

    /** Konto von vor der Verknüpfung (VK5, BA17): Es bleibt, aber Sitzungen und Token aus Ident enden sofort. */
    private static function endSessions(AccountReconciliation $accounts, Provider $provider, string $accountId): void
    {
        foreach (DB::table(Federation::TABLE)->where('issuer', $provider->issuer)->where('account_id', $accountId)->pluck('subject')->all() as $subject) {
            IdentClaims::forgetSubject($provider->issuer, (string) $subject);
            FederatedSessions::endSubject($provider->issuer, (string) $subject);
        }
        if ($accounts instanceof ManagesIdentityLinks) {
            $accounts->endingLink($accountId, $provider->key);
        }
    }

    /**
     * Schritt 1 während eines Laufs aufheben. Null: Vermerk und Ruhen bleiben; false: Der Vermerk fällt weg, das Konto ruht aus einem
     * neueren Anlass weiter.
     */
    private static function liftNow(AccountReconciliation $accounts, Provider $provider, string $accountId, string $organizationId, CarbonImmutable $now): ?bool
    {
        if ($organizationId === self::REST_SCOPE && $accounts instanceof RestsAccounts) {
            if (IdentityLinks::ambiguous($provider->issuer, $accountId)) {
                return null;   // ungeklärt, wem das Konto gehört (VK10)
            }

            // kam seit Beginn des Laufs ein neuer Anlass, ruht es ohne Vermerk weiter, der nächste Lauf entscheidet
            return $accounts->wakeResting([$accountId], $now) !== [];
        }
        self::lift($accounts, $accountId, $organizationId);

        return true;
    }

    /** Schritt 1 im Modul aufheben. */
    private static function lift(AccountReconciliation $accounts, string $accountId, string $organizationId): void
    {
        if ($organizationId === self::LINK_SCOPE) {
            return;
        }
        if ($organizationId === self::REST_SCOPE) {
            if ($accounts instanceof RestsAccounts) {
                $accounts->wake($accountId);
            }

            return;
        }
        $accounts->release($accountId, $organizationId === self::ACCOUNT_SCOPE ? null : $organizationId);
    }

    /**
     * Schritt 2 für ein vorbestehendes Konto: nur die Verknüpfung lösen, das Konto bleibt (GR8, MX6). Danach gelten die Folgen aus
     * KONZEPT-ANMELDUNG VK14 d: gesperrt bis zur Freigabe, und wer Schritt 2 bestätigt hat, gibt nicht selbst frei (#497).
     *
     * @param  list<string>  $confirmedBy
     * @param  'automatic'|'person'|'unknown'  $confirmation  bei `unknown` entscheidet später niemand anstelle der Person (VK4 h)
     */
    private static function unlink(AccountReconciliation $accounts, Provider $provider, string $accountId, array $confirmedBy, string $confirmation): void
    {
        foreach (DB::table(Federation::TABLE)->where('issuer', $provider->issuer)->where('account_id', $accountId)->get(['id', 'subject']) as $link) {
            IdentClaims::forgetSubject($provider->issuer, (string) $link->subject);
            FederatedSessions::endSubject($provider->issuer, (string) $link->subject);
            if (IdentityLinks::drop((string) $link->id)) {
                $case = (string) Str::uuid7();
                IdentityLinks::block($provider->issuer, $accountId, $confirmedBy, (string) $link->subject, involved: $confirmation === FederationAudit::UNKNOWN ? null : $confirmedBy);
                FederationAudit::link('identity.unlinked', $provider->key, $accountId, Actor::system(), 'provider', ['cause' => 'reconciliation', 'confirmation' => $confirmation, 'case' => $case]);
                foreach ($confirmedBy as $personId) {
                    // je Person ein Eintrag: So gelten Auskunft, Halt und Löschung auch für sie
                    FederationAudit::link('identity.unlink_confirmed', $provider->key, $accountId, new Actor('console', $personId), 'operator', ['cause' => 'reconciliation', 'case' => $case]);
                }
            }
        }
        self::forgetAccount($accountId);
        if ($accounts instanceof AccountResolver && $accounts instanceof ManagesIdentityLinks) {
            DB::afterCommit(fn () => rescue(function () use ($accounts, $provider, $accountId): void {
                $account = $accounts->find($accountId);
                if ($account !== null) {
                    $accounts->linkChanged($account, $provider->key, 'unlinked');
                }
            }));
        }
    }

    /** @param  list<array{0: string, 1: string, 2: ?string}>  $pairs */
    private static function hasPair(array $pairs, string $accountId, string $organizationId): bool
    {
        foreach ($pairs as [$account, , $organization]) {
            if ($account === $accountId && $organization === $organizationId) {
                return true;
            }
        }

        return false;
    }

    /** Hält die Notbremse (BA7)? Je Art mehr als die Anzahl und mehr als der Anteil an allen Paaren des Laufs. */
    public static function tripped(int $newUnknown, int $newRemoved, int $pairs): bool
    {
        $t = self::thresholds();

        return ($newUnknown > $t['unknown_count'] && $newUnknown * 100 > $t['unknown_percent'] * $pairs)
            || ($newRemoved > $t['removed_count'] && $newRemoved * 100 > $t['removed_percent'] * $pairs);
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, array<string, int>>|null  $heldCounts
     * @return array{id: string, result: string, reason: ?string, pairs: int, suspended: int, released: int, executed: int, failed: int, held: bool}
     */
    private static function finish(string $runId, string $result, ?string $reason, ?string $stateId, array $counts, ?array $heldCounts): array
    {
        $now = self::now();
        DB::table(self::RUNS)->where('id', $runId)->update((self::countsExceptions() ? $counts : array_diff_key($counts, ['only_unknown' => 0, 'declined' => 0, 'declined_unknown' => 0])) + [
            'finished_at' => $now,
            'result' => $result,
            'reason' => $reason,
            'state_id' => $stateId,
            'held_counts' => $heldCounts !== null ? json_encode($heldCounts) : null,
        ]);
        $log = ['result' => $result, 'reason' => $reason] + array_intersect_key($counts, array_flip(['pairs', 'active', 'unassigned', 'removed', 'unknown', 'suspended', 'released', 'executed', 'failed']));
        $unresolved = self::unresolved($now);
        if ($unresolved > 0) {
            $log['unresolved'] = $unresolved;
            Log::warning('eduksx.ident_reconciliation.unresolved', ['accounts' => $unresolved, 'days' => self::unresolvedDays()]);   // #494
        }
        if ($counts['declined'] > 0) {
            $log['declined'] = $counts['declined'];
            $log['declined_unknown'] = $counts['declined_unknown'];
            Log::warning('eduksx.ident_reconciliation.declined', ['accounts' => $counts['declined'], 'unknown' => $counts['declined_unknown']]);   // BA20: täglich, bis geklärt
        }
        if ($result === 'failed') {
            Log::warning('eduksx.ident_reconciliation.run', $log);
            $first = DB::table(self::RUNS)->min('started_at');
            $since = self::lastSuccess() ?? ($first !== null ? CarbonImmutable::parse((string) $first, 'UTC') : null);
            if ($since !== null && $since->lessThan($now->subDays(self::ESCALATE_DAYS))) {
                Log::warning('eduksx.ident_reconciliation.escalated', ['reason' => 'no_success']);   // BA12
            }
        } else {
            Log::info('eduksx.ident_reconciliation.run', $log);
        }
        if (SecurityLog::installed() && $result !== 'failed') {
            SecurityLog::record('ident_reconciliation.completed', null, ['run' => $runId] + $log, null, Actor::system());
        }

        return ['id' => $runId, 'result' => $result, 'reason' => $reason, 'pairs' => $counts['pairs'], 'suspended' => $counts['suspended'], 'released' => $counts['released'], 'executed' => $counts['executed'], 'failed' => $counts['failed'], 'held' => $result === 'held'];
    }

    // ── Entscheide des Betriebs (BA16) ───────────────────────────────────────────────────────────────────────────

    /**
     * Gehaltene Läufe freigeben: Danach führt der nächste Lauf Schritt 2 aus; er wird sofort angestossen. Person (UUID)
     * und Grund stehen im Sicherheitsprotokoll. Ohne gehaltenen Lauf geschieht nichts.
     *
     * @param  string|list<string>  $people  UUID der handelnden Personen; auf dem Server sind es zwei (#617)
     * @return int Anzahl entschiedener Läufe
     */
    public static function release(string $runId, string|array $people, string $reason): int
    {
        return self::decide('released', $runId, $people, $reason);
    }

    /**
     * Gehaltene Läufe verwerfen (Auflage C3): Die Sperren aus Schritt 1 bleiben, die Bestätigung beginnt neu, und die
     * Paare zählen im nächsten Lauf wieder als neu (BA16). Der nächste Lauf wird sofort angestossen.
     *
     * @param  string|list<string>  $people  UUID der handelnden Personen; auf dem Server sind es zwei (#617)
     * @return int Anzahl entschiedener Läufe
     */
    public static function discard(string $runId, string|array $people, string $reason): int
    {
        return self::decide('discarded', $runId, $people, $reason);
    }

    /**
     * Entscheid zu den gehaltenen Läufen bis und mit dem genannten (Auflage D2): Wer entscheidet, nennt den jüngsten Lauf,
     * den er in `--status` gesehen hat; später gehaltene Läufe bleiben offen. Die Zahlen je Organisation werden danach
     * gelöscht (Auflage D3).
     *
     * @param  string|list<string>  $people
     */
    private static function decide(string $decision, string $runId, string|array $people, string $reason): int
    {
        [$people, $reason] = self::operators($people, $reason);
        $now = self::now();
        $until = Str::isUuid($runId) ? DB::table(self::RUNS)->where('id', strtolower($runId))->where('result', 'held')->whereNull('decision')->value('started_at') : null;
        if ($until === null) {
            throw new InvalidArgumentException('Lauf: Kennung eines gehaltenen, nicht entschiedenen Laufs aus --status.');
        }
        $runs = array_values(array_map(strval(...), DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->where('started_at', '<=', $until)->pluck('id')->all()));
        DB::transaction(function () use ($decision, $runs, $now, $people): void {
            DB::table(self::RUNS)->whereIn('id', $runs)->update(['decision' => $decision, 'decided_at' => $now, 'held_counts' => null]);
            if ($decision === 'discarded') {
                DB::table(self::MARKS)->whereIn('run_id', $runs)->update(['recount' => true, 'first_seen_at' => $now, 'updated_at' => $now] + self::withoutConfirmation());
            } else {
                foreach ($people as $personId) {
                    self::rememberConfirmation($personId);
                }
            }
        });
        self::decided('ident_reconciliation.'.$decision, null, ['runs' => $runs], $people, $reason);

        return count($runs);
    }

    /**
     * Alle Vermerke aufheben, wenn der Abgleich dauerhaft ausgeschaltet wird (Auflage D3). Ruft `release()` im Modul,
     * sofern ein Kontomodell mit Bestandsabgleich eingebunden ist; Person und Grund im Sicherheitsprotokoll.
     *
     * @param  string|list<string>  $people  UUID der handelnden Personen; auf dem Server sind es zwei (#617)
     * @return int Anzahl aufgehobener Vermerke
     */
    public static function releaseAll(string|array $people, string $reason): int
    {
        [$people, $reason] = self::operators($people, $reason);
        if (! self::tablesReady()) {
            return 0;
        }
        $accounts = Federation::accounts();
        $count = 0;
        foreach (DB::table(self::MARKS)->orderBy('id')->get() as $row) {
            $mark = self::mark($row);
            if ($accounts instanceof AccountReconciliation) {
                self::lift($accounts, $mark['account_id'], $mark['organization_id']);
            }
            DB::table(self::MARKS)->where('id', $mark['id'])->delete();
            $count++;
        }
        self::decided('ident_reconciliation.marks_released', null, ['marks' => $count], $people, $reason);

        return $count;
    }

    /**
     * Schwellen der Notbremse ändern (BA7): je Wert 0 bis zum Vierfachen der Vorgabe; mit Person und Grund im
     * Sicherheitsprotokoll.
     *
     * @param  array<string, mixed>  $values  Teilmenge von {@see DEFAULT_THRESHOLDS}
     * @param  string|list<string>  $people  UUID der handelnden Personen; auf dem Server sind es zwei (#617)
     */
    public static function setThresholds(array $values, string|array $people, string $reason): void
    {
        [$people, $reason] = self::operators($people, $reason);
        $old = self::thresholds();
        $new = [...$old, ...self::assertThresholds($values)];
        self::settings();
        DB::table(self::SETTINGS)->where('id', 1)->update($new + ['updated_at' => self::now()]);
        self::decided('ident_reconciliation.thresholds_changed', null, ['old' => $old, 'new' => $new], $people, $reason);
    }

    /**
     * Werte der Notbremse prüfen und auf ihren Typ bringen.
     *
     * @internal
     *
     * @param  array<string, mixed>  $values
     * @return array<string, int|float>
     */
    public static function assertThresholds(array $values): array
    {
        $new = [];
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFAULT_THRESHOLDS) || ! is_numeric($value) || $value < 0 || $value > self::DEFAULT_THRESHOLDS[$key] * self::MAX_FACTOR) {
                throw new InvalidArgumentException("Schwelle «{$key}»: 0 bis höchstens das Vierfache der Vorgabe (".(self::DEFAULT_THRESHOLDS[$key] ?? 0) * self::MAX_FACTOR.').');
            }
            $new[$key] = str_ends_with($key, '_count') ? (int) $value : round((float) $value, 2);
        }

        return $new;
    }

    /**
     * Je handelnde Person ein Eintrag: So gelten Auskunft, Halt und Löschung für beide (#617).
     *
     * @param  array<string, mixed>  $details
     * @param  non-empty-list<string>  $people
     */
    private static function decided(string $action, ?string $organizationId, array $details, array $people, string $reason): void
    {
        DB::transaction(function () use ($action, $organizationId, $details, $people, $reason): void {
            foreach ($people as $personId) {
                SecurityLog::record($action, $organizationId, $details, $reason, new Actor('console', $personId));
            }
        });
    }

    /**
     * Angaben eines Entscheids auf dem Server prüfen, bevor ein Antrag entsteht: zwei verschiedene Personen und ein Grund (#617).
     *
     * @internal
     *
     * @param  list<string>  $people
     */
    public static function assertDecision(array $people, string $reason): void
    {
        if (count(self::operators($people, $reason)[0]) !== 2) {
            throw new InvalidArgumentException('Handelnde Personen: --person zweimal angeben, mit den UUID zweier verschiedener Personen im Betrieb.');
        }
    }

    /**
     * @param  string|array<array-key, string>  $people
     * @return array{0: non-empty-list<string>, 1: string}
     */
    private static function operators(string|array $people, string $reason): array
    {
        if (! SecurityLog::installed()) {
            throw new InvalidArgumentException('Ohne Sicherheitsprotokoll keine Entscheide zum Bestandsabgleich.');
        }
        $people = array_values(array_unique(array_map(strtolower(...), (array) $people)));
        if ($people === [] || array_filter($people, Str::isUuid(...)) !== $people) {
            throw new InvalidArgumentException('Handelnde Person: UUID des Kontos der Person im Betrieb.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Grund: Pflicht, höchstens 500 Zeichen, ohne Namen von Personen.');
        }

        return [$people, $reason];
    }

    // ── Stand für Befehl, Systemprüfung und Kennzahlen ──────────────────────────────────────────────────────────────

    /** @return array{unknown_count: int, unknown_percent: float, removed_count: int, removed_percent: float} */
    public static function thresholds(): array
    {
        $row = self::tablesReady() ? DB::table(self::SETTINGS)->where('id', 1)->first() : null;
        if ($row === null) {
            return self::DEFAULT_THRESHOLDS;
        }

        return ['unknown_count' => (int) $row->unknown_count, 'unknown_percent' => (float) $row->unknown_percent, 'removed_count' => (int) $row->removed_count, 'removed_percent' => (float) $row->removed_percent];
    }

    public static function lastSuccess(): ?CarbonImmutable
    {
        $at = self::tablesReady() ? DB::table(self::RUNS)->whereIn('result', ['ok', 'held', 'state_changed'])->max('started_at') : null;

        return $at !== null ? CarbonImmutable::parse((string) $at, 'UTC') : null;
    }

    /** Zeitpunkt, seit dem die Notbremse hält (ältester nicht entschiedener gehaltener Lauf); null, wenn sie nicht hält. */
    public static function heldSince(): ?CarbonImmutable
    {
        $at = self::tablesReady() ? DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->min('started_at') : null;

        return $at !== null ? CarbonImmutable::parse((string) $at, 'UTC') : null;
    }

    public static function openHolds(): int
    {
        return self::tablesReady() ? DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->count() : 0;
    }

    /**
     * Zahlen ohne Personendaten: offene Vermerke je Status, davon noch nicht bestätigt (jünger als 24 Stunden), Konten
     * ohne Zugehörigkeit im letzten Lauf (Auflage C7).
     *
     * @return array{unknown: int, removed: int, unassigned: int, unconfirmed: int, without_membership: int}
     */
    public static function counts(): array
    {
        $out = ['unknown' => 0, 'removed' => 0, 'unassigned' => 0, 'unconfirmed' => 0, 'without_membership' => 0];
        if (! self::tablesReady()) {
            return $out;
        }
        foreach (DB::table(self::MARKS)->selectRaw('status, count(*) as n')->groupBy('status')->get() as $row) {
            $status = (string) $row->status;
            if ($status === 'unknown' || $status === 'removed' || $status === 'unassigned') {
                $out[$status] = (int) $row->n;
            }
        }
        $out['unconfirmed'] = DB::table(self::MARKS)->where('first_seen_at', '>', self::now()->subSeconds(self::CONFIRM_AFTER))->count();
        $out['without_membership'] = (int) (DB::table(self::RUNS)->whereIn('result', ['ok', 'held', 'state_changed'])->orderByDesc('started_at')->value('without_membership') ?? 0);

        return $out;
    }

    /**
     * Anzahl Konten, die Ident seit mehr als {@see unresolvedDays()} Tagen als `unknown` meldet und die darum gesperrt sind (#494).
     * Es zählt der Beginn der Sperre, nicht der letzte Neubeginn der Bestätigung. Nie Konten oder Kennungen; gelöscht wird
     * deswegen nichts, den Entscheid je Fall trifft die Schule.
     */
    public static function unresolved(?CarbonImmutable $now = null): int
    {
        return self::tablesReady() ? DB::table(self::MARKS)->where('organization_id', self::ACCOUNT_SCOPE)->where('status', 'unknown')
            ->where('created_at', '<', ($now ?? self::now())->subDays(self::unresolvedDays()))->count() : 0;
    }

    /**
     * Ausnahmen des Moduls im letzten angewendeten Lauf, als Anzahl Konten: für die nur `unknown` zählt (BA19, #484) und die es absichtlich
     * nicht sperrt (BA20, #496), davon jene, deren Konto Ident nicht mehr kennt (#623).
     *
     * @return array{only_unknown: int, declined: int, declined_unknown: int}
     */
    public static function exceptions(): array
    {
        $row = self::tablesReady() && self::countsExceptions() ? DB::table(self::RUNS)->whereIn('result', ['ok', 'held'])->orderByDesc('started_at')->orderByDesc('id')->first(['only_unknown', 'declined', 'declined_unknown']) : null;

        return ['only_unknown' => (int) ($row->only_unknown ?? 0), 'declined' => (int) ($row->declined ?? 0), 'declined_unknown' => (int) ($row->declined_unknown ?? 0)];
    }

    private static function countsExceptions(): bool
    {
        return Schema::hasColumn(self::RUNS, 'declined_unknown');
    }

    /** Frist aus `eduksx.ident_reconciliation.unresolved_days`; ohne gültige Angabe (mindestens 1 Tag) die Vorgabe. */
    public static function unresolvedDays(): int
    {
        $days = filter_var(config('eduksx.ident_reconciliation.unresolved_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);

        return $days === false ? self::UNRESOLVED_DAYS : $days;
    }

    /**
     * Gehaltene Läufe mit den Zahlen je Organisation und Status für die Rücksprache (BA16, Auflage C5); nie Konten.
     *
     * @return list<array{id: string, started_at: string, counts: array<string, array<string, int>>}>
     */
    public static function holds(): array
    {
        if (! self::tablesReady()) {
            return [];
        }

        $out = [];
        foreach (DB::table(self::RUNS)->where('result', 'held')->whereNull('decision')->orderBy('started_at')->get() as $row) {
            /** @var array<string, array<string, int>> $counts */
            $counts = (array) json_decode(is_string($row->held_counts ?? null) ? $row->held_counts : '{}', true);
            $out[] = ['id' => (string) $row->id, 'started_at' => (string) $row->started_at, 'counts' => $counts];
        }

        return $out;
    }

    /**
     * Befunde für die Systemprüfung (§4.2, BA12, BA16): [Stufe, Text]; Stufe `ok`, `warning` oder `error`.
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    public static function health(?CarbonImmutable $now = null): array
    {
        $wrong = self::misconfiguration();
        if ($wrong !== null) {
            return [['error', $wrong, 'Die Einrichtung stimmt nicht. eduksx:anmeldung-pruefen nennt den Grund.']];   // der Grund kann Werte der Umgebung nennen (#603)
        }
        if (! self::enabled()) {
            // Auflage D3: ausgeschaltet, aber Vermerke liegen noch: gesperrt ohne Schritt 2 und ohne Aufhebung
            return self::tablesReady() && DB::table(self::MARKS)->exists()
                ? [['warning', 'Bestandsabgleich ausgeschaltet, aber Vermerke bestehen: einschalten oder mit eduksx:bestandsabgleich --vermerke-aufheben aufheben.']]
                : [];
        }
        $now ??= self::now();
        $out = [];
        if (self::restorePending()) {
            $out[] = ['error', 'Pflichtlauf nach dem Zurückspielen offen: Anmeldung über Ident gesperrt, bis ein Lauf gelingt.'];
        }
        $last = self::lastSuccess();
        $since = $last ?? (($first = DB::table(self::RUNS)->min('started_at')) !== null ? CarbonImmutable::parse((string) $first, 'UTC') : null);
        if ($last === null && $since === null) {
            $out[] = ['warning', 'Noch kein Lauf des Bestandsabgleichs.'];
        } elseif ($since !== null && $since->lessThan($now->subDays(self::ESCALATE_DAYS))) {
            $out[] = ['error', 'Seit mehr als '.self::ESCALATE_DAYS.' Tagen kein erfolgreicher Lauf: an die projektverantwortliche Person melden (BA12).'];
        } elseif ($since !== null && $since->lessThan($now->subDays(self::WARN_DAYS))) {
            $out[] = ['warning', 'Seit mehr als '.self::WARN_DAYS.' Tagen kein erfolgreicher Lauf (BA12).'];
        }
        $reason = DB::table(self::RUNS)->where('result', '!=', 'running')->orderByDesc('started_at')->orderByDesc('id')->value('reason');
        if ($reason === 'form_not_allowed') {
            $out[] = ['error', 'Ident lässt diese Form der Abfrage für die Instanz nicht zu: eduksx.ident_reconciliation.per_account und die Einstellung in Ident müssen übereinstimmen (BA17).'];
        }
        $held = self::heldSince();
        if ($held !== null) {
            $out[] = $held->lessThan($now->subDays(self::ESCALATE_DAYS))
                ? ['error', 'Notbremse hält seit mehr als '.self::ESCALATE_DAYS.' Tagen: an die projektverantwortliche Person melden (BA16).']
                : ['warning', 'Notbremse hält: freigeben oder verwerfen nach Rücksprache mit der Organisation (eduksx:bestandsabgleich --status).'];
        }
        if (IdentAccountStatusClient::tokenSource() === 'access_state') {
            $out[] = ['warning', 'Bestandsabgleich nutzt das Dienst-Token des Sperrstands; es braucht zusätzlich den Scope ident:accounts.status (eigenes Token empfohlen).'];
        }
        if (! config('eduksx.ident_reconciliation.delete_unknown', false) && self::counts()['unknown'] > 0) {
            $out[] = ['warning', 'Konten mit Status unknown bleiben gesperrt: Löschung erst nach Klärung der Subjekte (eduksx.ident_reconciliation.delete_unknown).'];
        }
        $unresolved = self::unresolved($now);
        if ($unresolved > 0) {
            $out[] = ['warning', $unresolved.' '.($unresolved === 1 ? 'Konto ist' : 'Konten sind').' seit mehr als '.self::unresolvedDays().' Tagen gesperrt, weil Ident die Verknüpfung nicht kennt: mit der Schule klären und je Fall entscheiden (wieder verknüpfen oder löschen). Es wird nichts von selbst gelöscht, solange die Löschung ausgeschaltet oder angehalten ist.'];
        }
        $exceptions = self::exceptions();
        if ($exceptions['declined_unknown'] > 0) {
            $out[] = ['warning', $exceptions['declined_unknown'].' '.($exceptions['declined_unknown'] === 1 ? 'Konto bleibt' : 'Konten bleiben').' offen und ungelöscht, obwohl Ident die Person nicht mehr kennt: Es ist das letzte Konto der Verwaltung. Die Schule setzt einen Ersatz ein, danach sperrt der nächste Lauf das Konto (BA20).'];
        }
        $left = $exceptions['declined'] - $exceptions['declined_unknown'];
        if ($left > 0) {
            $out[] = ['warning', $left.' '.($left === 1 ? 'Konto sperrt' : 'Konten sperrt').' das Modul absichtlich nicht, obwohl Ident den Zugang nicht mehr bestätigt: mit der Schule klären (Dokumentation des Moduls, BA20). Bis dahin bleibt der Zugang offen.'];
        }
        if (self::counts()['without_membership'] > 0) {
            $out[] = ['warning', 'Verknüpfte Konten ohne Zugehörigkeit im letzten Lauf: nach der Frist des Moduls löschen (K2, 30 Tage).'];
        }

        if ($out === [] && $last === null) {
            return [['warning', 'Noch kein erfolgreicher Lauf des Bestandsabgleichs.']];
        }
        if ($out === []) {
            $out[] = ['ok', 'letzter erfolgreicher Lauf '.$last->toDateTimeString().' UTC'];
        }
        if ($exceptions['only_unknown'] > 0) {
            $out[] = ['ok', 'Für '.$exceptions['only_unknown'].' '.($exceptions['only_unknown'] === 1 ? 'Konto' : 'Konten').' zählt ein Austritt in Ident nicht: Das Modul beendet diese Zugehörigkeiten selbst (BA19).'];
        }

        return $out;
    }

    // ── Hilfen ──────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function audit(string $event, Provider $provider, string $accountId, string $organizationId, ?string $status): void
    {
        FederationAudit::lifecycle($event, $provider->key, 'account', $accountId, self::isAccountScope($organizationId) ? null : $organizationId, ['origin' => 'reconciliation'] + ($status !== null ? ['status' => $status] : []));
    }

    private static function provider(): Provider
    {
        $provider = Federation::provider((string) IdentAccountEvents::providerKey());
        if ($provider === null) {
            throw new IdentReconciliationFailed('not_configured', 'Anbieter für Ident ist nicht eingerichtet.');
        }

        return $provider;
    }

    private static function lastStateId(): ?string
    {
        $state = DB::table(self::RUNS)->whereIn('result', ['ok', 'held', 'state_changed'])->whereNotNull('state_id')->orderByDesc('started_at')->value('state_id');

        return $state !== null ? strtolower((string) $state) : null;
    }

    /**
     * Vermerk als Feldliste mit festen Typen.
     *
     * @return array{id: string, account_id: string, organization_id: string, status: string, state_id: string, first_seen_at: string, recount: bool}
     */
    private static function mark(object $row): array
    {
        $get = fn (string $name): mixed => property_exists($row, $name) ? $row->{$name} : null;

        return [
            'id' => (string) $get('id'),
            'account_id' => (string) $get('account_id'),
            'organization_id' => strtolower((string) $get('organization_id')),
            'status' => (string) $get('status'),
            'state_id' => strtolower((string) $get('state_id')),
            'first_seen_at' => (string) $get('first_seen_at'),
            'recount' => (bool) $get('recount'),
        ];
    }

    /** Zeile der Einstellungen anlegen, falls sie fehlt. */
    private static function settings(): void
    {
        $now = self::now();
        DB::table(self::SETTINGS)->insertOrIgnore(['id' => 1] + self::DEFAULT_THRESHOLDS + ['created_at' => $now, 'updated_at' => $now]);
    }

    private static function tablesReady(): bool
    {
        return Schema::hasTable(self::MARKS);
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }
}
