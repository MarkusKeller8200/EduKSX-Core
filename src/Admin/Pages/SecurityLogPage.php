<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Data\Days;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Spreadsheet\Download;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite «Sicherheitsprotokoll» (S4, E3-5; #680) über den Leseweg des Core ({@see AuditLog}): `access.audit.read` für die ganze Organisation,
 * Zweck und Geschäftsnummer bei jeder Abfrage, jede Abfrage steht selbst im Protokoll. Der Export hat sein eigenes Recht und verlangt eine
 * frische Bestätigung. Das Recht gehört zur Rechteverwaltung, nicht zum Manifest; darum prüft {@see AccessAdmin} es. Nur im lokalen Betrieb.
 * Das Protokoll der Plattform zeigt diese Seite nie.
 *
 * @internal
 */
final class SecurityLogPage extends PageContent
{
    public static function steps(): array
    {
        return ['entries', 'subject', 'export'];
    }

    /** Die Abfragen ändern nichts; Zweck und Geschäftsnummer stehen in der Anfrage, nie in der Adresse oder Sitzung. */
    public static function reading(): array
    {
        return ['entries', 'subject'];
    }

    public static function allowed(Request $request): bool
    {
        $who = AccessAdmin::available() ? AccessAdmin::context($request) : null;

        return $who !== null && AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_READ);
    }

    public function data(Request $request): array
    {
        $who = self::who($request);

        return ['security_log' => [
            'purposes' => AuditPurpose::CATEGORIES,
            'can' => ['export' => AccessAdmin::allows($who['organization'], $who['account'], AccessAdministration::AUDIT_EXPORT)],
        ]];
    }

    public function step(Request $request, string $step): array|Response
    {
        $who = self::who($request);
        $category = $request->input('purpose');
        $case = $request->input('case');
        if (! is_string($category) || ! is_string($case) || AuditPurpose::problems($category, trim($case)) !== []) {
            self::deny('purpose', (string) __('eduksx::access.audit_purpose_invalid'));
        }
        $purpose = new AuditPurpose($category, trim($case));
        try {
            if ($step === 'subject') {
                return ['subject' => AuditLog::subject($who['organization'], self::text($request, 'account', 255), $who['account'], $purpose)];
            }
            $filter = self::filter($request);
            if ($step === 'export') {
                $export = AuditLog::export($who['organization'], $who['account'], $purpose, $filter, self::text($request, 'reason', 200), $request->boolean('sign_ins'));

                return Download::table('xlsx', AuditLog::HEADER, $export['rows'], 'sicherheitsprotokoll');
            }
            $page = AuditLog::entries($who['organization'], $who['account'], $purpose, $filter, max(1, (int) $request->integer('page', 1)));

            return ['entries' => array_map(fn (array $entry): array => array_intersect_key($entry, array_flip(['event_id', 'occurred_at', 'action', 'category', 'actor_type', 'actor_id', 'target_type', 'target_id', 'result'])), $page['entries']),
                'page' => $page['page'], 'more' => $page['more']];
        } catch (AssignmentRefused $e) {
            self::deny('security_log', implode(' ', $e->problems));
        } catch (InvalidArgumentException) {
            self::deny('filter', (string) __('eduksx::admin.not_possible'));
        }
    }

    /** @return array{organization: string, account: string} */
    private static function who(Request $request): array
    {
        return AccessAdmin::context($request) ?? abort(403);
    }

    /** @return array<string, mixed> Aktion, Ergebnis und Zeitraum; nach einer Person sucht nur die Auskunft */
    private static function filter(Request $request): array
    {
        $filter = [];
        foreach (['action', 'result'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && $value !== '') {
                $filter[$field] = $value;
            }
        }
        $from = $request->input('from');
        $to = $request->input('to');

        return $filter + Days::period(is_string($from) ? $from : null, is_string($to) ? $to : null);   // Tage der Schule
    }
}
