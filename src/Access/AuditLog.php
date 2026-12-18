<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeInterface;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Sicherheitsprotokoll der eigenen Organisation ansehen, Auskunft zu einem Konto geben und exportieren
 * (docs/KONZEPT-ROLLEN.md R43, «Sicherheitsprotokoll»; #188, K3, K6; Etappe 2c).
 *
 *     $seite = AuditLog::entries($organizationId, $wer, ['action' => 'access.assignment.'], 2);
 *     $auskunft = AuditLog::subject($organizationId, $konto, $wer);
 *     $export = AuditLog::export($organizationId, $wer, ['from' => $von, 'to' => $bis], 'Auftrag ISV-2026-014');
 *     Download::table('xlsx', AuditLog::HEADER, $export['rows'], 'sicherheitsprotokoll');
 *
 * Regeln:
 *
 * - Ansehen und Auskunft verlangen `access.audit.read`, der Export das eigene Recht `access.audit.export`, jeweils für
 *   die ganze Organisation ({@see GrantAuthority}). Gezeigt wird nur die eigene Organisation (Mandantentrennung).
 * - Jede Abfrage steht selbst im Sicherheitsprotokoll, auch als abgewiesener Versuch: mit dem Filter, beim Export
 *   mit Begründung und Anzahl. Sucht die Abfrage nach einer Person oder einem Ziel, steht dieses als Ziel im Eintrag;
 *   bei der Auskunft ist es das Konto.
 * - Die Auskunft nennt nur Zeitpunkt, Aktion, Rolle des Kontos (handelnd oder Ziel) und Ergebnis: nichts über Dritte.
 * - Der Export ist ein privilegierter Schritt: Die aufrufende Seite verlangt davor den zweiten Faktor
 *   (`Auth\StepUp`).
 *
 * Nur im lokalen Betrieb; mit Ident prüft das Modul das Recht über {@see AccessCheck} und liest mit
 * {@see SecurityLogReader}.
 *
 * @experimental
 */
final class AuditLog
{
    /** Spalten des Exports, passend zu {@see export()}. */
    public const HEADER = ['Zeitpunkt (UTC)', 'Aktion', 'Kategorie', 'Art der handelnden Stelle', 'Handelnde Person', 'Art des Ziels', 'Ziel', 'Ergebnis', 'Begründung', 'Angaben', 'Eintrag'];

    /**
     * Einträge der Organisation, neueste zuerst.
     *
     * @param  array{action?: string, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws AssignmentRefused ohne das Recht
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function entries(string $organizationId, string $by, array $filter = [], int $page = 1): array
    {
        $searched = self::searched($filter);
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.viewed', $searched);
        $result = SecurityLogReader::page($organizationId, $filter, $page);
        SecurityLog::step('access.audit.viewed', $searched, 'ok', $organizationId, [...self::by($by), 'filter' => self::describe($filter), 'page' => $result['page']], null, $actor);

        return $result;
    }

    /**
     * Auskunft: Einträge zu einem Konto, ohne Angaben zu Dritten.
     *
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null}>, complete: bool} `complete` false: mehr Einträge als {@see SecurityLogReader::MAX_ROWS}
     *
     * @throws AssignmentRefused ohne das Recht
     */
    public static function subject(string $organizationId, string $account, string $by): array
    {
        if ($account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new AssignmentRefused(['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        $target = ['type' => 'account', 'id' => $account];
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.disclosed', $target);
        $result = SecurityLogReader::subject($organizationId, $account);
        SecurityLog::step('access.audit.disclosed', $target, 'ok', $organizationId,
            [...self::by($by), 'entries' => count($result['entries']), 'complete' => $result['complete']], null, $actor);

        return $result;
    }

    /**
     * Export der Einträge, älteste zuerst, als Zeilen für `Spreadsheet\Download::table()`.
     *
     * @param  array{action?: string, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @param  string  $reason  Begründung oder Auftragsreferenz, Pflicht
     * @return array{rows: list<list<string>>, complete: bool, generated_at: string} `complete` false: mehr Treffer als {@see SecurityLogReader::MAX_ROWS}, Zeitraum enger wählen
     *
     * @throws AssignmentRefused ohne das Recht oder ohne Begründung
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function export(string $organizationId, string $by, array $filter, string $reason): array
    {
        if (trim($reason) === '') {
            throw new AssignmentRefused(['Der Export braucht eine Begründung oder Auftragsreferenz.']);
        }
        $searched = self::searched($filter);
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_EXPORT, 'access.audit.exported', $searched);
        $result = SecurityLogReader::all($organizationId, $filter);
        $rows = [];
        foreach ($result['entries'] as $entry) {
            $rows[] = [
                $entry['occurred_at'], $entry['action'], $entry['category'], $entry['actor_type'], $entry['actor_id'] ?? '',
                $entry['target_type'] ?? '', $entry['target_id'] ?? '', $entry['result'] ?? '', $entry['reason'] ?? '',
                $entry['details'] === [] ? '' : (string) json_encode($entry['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $entry['event_id'],
            ];
        }
        SecurityLog::step('access.audit.exported', $searched, 'ok', $organizationId,
            [...self::by($by), 'filter' => self::describe($filter), 'entries' => count($rows), 'complete' => $result['complete']], $reason, $actor);

        return ['rows' => $rows, 'complete' => $result['complete'], 'generated_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /**
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string}
     */
    private static function authorize(string $organizationId, string $by, string $right, string $action, ?array $target): array
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Protokoll: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; mit Ident prüft das Modul das Recht selbst.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Protokoll: Das Sicherheitsprotokoll ist nicht eingerichtet.');
        }
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1
            || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        if (GrantAuthority::problems($right, Assignments::effective($organizationId, $by), $whole, Module::key()) !== []) {
            SecurityLog::step($action, $target, 'denied', $organizationId, self::by($by), null, $actor);
            throw new AssignmentRefused(['Für diesen Schritt fehlt das Recht für die ganze Organisation (R26).']);
        }

        return [$organizationId, $actor, $by];
    }

    /**
     * Wonach gesucht wird, wenn der Filter eine Person oder ein Ziel nennt: Es steht als Ziel im Protokolleintrag der
     * Abfrage, damit eine Suche nach einer bestimmten Person nachvollziehbar ist (und mit dem Konto vergessen wird).
     *
     * @param  array<string, mixed>  $filter
     * @return array{type: string, id: string}|null
     */
    private static function searched(array $filter): ?array
    {
        $target = $filter['target'] ?? null;
        if (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $target['type']) === 1 && $target['id'] !== '' && strlen($target['id']) <= 255) {
            return ['type' => $target['type'], 'id' => $target['id']];
        }
        $actor = $filter['actor_id'] ?? null;

        return is_string($actor) && Str::isUuid($actor) ? ['type' => 'account', 'id' => $actor] : null;
    }

    /** @return array<string, string> */
    private static function by(string $by): array
    {
        return Str::isUuid($by) ? [] : ['by' => $by];
    }

    /**
     * Filter fürs Protokoll: was gesucht wurde, ohne die gesuchte Person zu wiederholen.
     *
     * @param  array<string, mixed>  $filter
     * @return array<string, bool|string>
     */
    private static function describe(array $filter): array
    {
        $described = [];
        foreach ($filter as $key => $value) {
            $described[$key] = match (true) {
                $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                in_array($key, ['action', 'result'], true) && is_string($value) => $value,
                default => true,
            };
        }

        return $described;
    }
}
