<?php

namespace EduKSX\Core\Security;

use EduKSX\Core\Data\Actor;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bekanntgaben an Stellen ohne Anmeldung (docs/KONZEPT-ROLLEN.md «Geltungsbereiche und Bedingungen» und
 * «Sicherheitsprotokoll», F89; #317): Volksschulamt, kjz, KESB, Polizei, Gemeindeamt und andere Stellen erhalten keine
 * Rolle, sondern Daten über eine Schnittstelle oder einen Export. Jede Bekanntgabe steht vorher im Sicherheitsprotokoll,
 * mit Grundlage und Kategorie der empfangenden Stelle.
 *
 *     $event = Disclosures::record($org, Disclosures::EXPORT, 'pupils.export', Disclosures::LAW, 'vsg-zh:§12',
 *         'authority.school_office', [$pupilId]);              // erst danach Daten herausgeben
 *     Disclosures::failed($org, $event);                       // Herausgabe danach gescheitert
 *     Disclosures::record($org, Disclosures::INTERFACE, 'stats.read', Disclosures::LAW, 'vsg-zh:§3',
 *         'authority.school_office', [], aggregateCount: 412);  // anonymisiert oder zusammengefasst
 *
 * Regeln:
 *
 * - Pflicht sind Kanal, Recht, Typ und Verweis der Grundlage und die Kategorie der Stelle. Fehlt eine Angabe oder ist
 *   sie ungültig, wird abgewiesen, und nichts wird geschrieben. Das Modul gibt Daten erst nach dem Eintrag heraus (E68).
 * - Die Grundlage ist ein Verweis ohne Leerzeichen (wie E49, z. B. `zgb:314c`, `kesb:2027/14`), nie eine Beschreibung
 *   und nie ein Name. Einen Freitext (`reason`) nimmt der Eintrag nicht an.
 * - Die Kategorie nennt die Stelle nach Art, nie eine Person, Adresse oder Abteilung ({@see CATEGORIES}). Ein Modul
 *   ergänzt eigene Kategorien unter `eduksx.disclosures.recipient_categories` nur im Namensraum `module.<modul>.…`.
 * - Personenbezogene Bekanntgabe: Referenzen der Datensätze sind Pflicht (UUID oder ULID, 1 bis {@see MAX_RECORDS});
 *   mehr teilt das Modul auf. Anonymisierte oder zusammengefasste Bekanntgabe: nur mit `aggregateCount`, ohne Referenzen.
 * - Der Eintrag (`disclosure.made`) gehört zur Kategorie «Besonders schützenswerte Daten und Bekanntgaben» (ab Werk
 *   5 Jahre). Zusammen mit der Referenz eines Kindes lässt die Kategorie der Stelle auf besondere Personendaten schliessen
 *   (z. B. Kindesschutz): Gelesen wird er nur mit `access.audit.read`, die Kopie im Anwendungsprotokoll trägt nur Zählwerte.
 * - `SecurityLog` weist einen Eintrag `disclosure.made` ohne diese Angaben auch beim direkten Schreiben ab.
 * - Nicht erkannt wird ein Modul, das eine Bekanntgabe gar nicht meldet; das regelt die Pflicht `audit` im Manifest (Etappe 2c).
 *
 * @api
 */
final class Disclosures
{
    public const INTERFACE = 'interface';

    public const EXPORT = 'export';

    public const CHANNELS = [self::INTERFACE, self::EXPORT];

    /** Typ der Grundlage: Gesetz oder Verordnung, Verfügung oder Auftrag, Einwilligung, Vertrag. */
    public const LAW = 'law';

    public const ORDER = 'order';

    public const CONSENT = 'consent';

    public const CONTRACT = 'contract';

    public const BASIS_TYPES = [self::LAW, self::ORDER, self::CONSENT, self::CONTRACT];

    /** Kategorien der empfangenden Stelle ab Werk (nach Art der Stelle, keine Unterkategorien). */
    public const CATEGORIES = [
        'authority.school_office' => 'Volksschulamt',
        'authority.youth_family' => 'Kinder- und Jugendhilfe (kjz)',
        'authority.child_protection' => 'Kindes- und Erwachsenenschutzbehörde (KESB)',
        'authority.police' => 'Polizei',
        'authority.judiciary' => 'Gericht, Staatsanwaltschaft, Jugendanwaltschaft',
        'authority.social' => 'Sozialdienst',
        'authority.municipality' => 'Gemeindeamt',
        'authority.other' => 'andere Behörde',
        'school.other' => 'andere Schule ausserhalb der Plattform',
        'private' => 'Privatperson oder Dritte (z. B. Rechtsvertretung, Versicherung)',
    ];

    public const MAX_RECORDS = 100;

    public const MADE = 'disclosure.made';

    public const FAILED = 'disclosure.failed';

    private const BASIS_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/#§-]{0,99}$/u';

    private const KEY_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /**
     * Bekanntgabe vor der Herausgabe festhalten.
     *
     * @param  list<string>  $records  Referenzen der Datensätze (UUID oder ULID); leer nur mit `$aggregateCount`
     * @return string event_id des Eintrags
     */
    public static function record(string $organizationId, string $channel, string $ability, string $basisType, string $basis, string $recipientCategory, array $records, ?int $aggregateCount = null, ?Actor $actor = null): string
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Eine Bekanntgabe gehört zu einer Organisation (UUID).');
        }
        $records = array_values(array_unique(array_map(fn (mixed $r): string => strtolower((string) $r), $records)));
        $details = array_filter([
            'channel' => $channel,
            'ability' => $ability,
            'module' => is_string(config('eduksx.module')) ? config('eduksx.module') : null,
            'basis_type' => $basisType,
            'basis' => $basis,
            'recipient_category' => $recipientCategory,
            'records' => $records,
            'count' => $aggregateCount ?? count($records),
            'aggregate' => $aggregateCount !== null ? true : null,
        ], fn (mixed $v): bool => $v !== null && $v !== []);

        return SecurityLog::step(self::MADE, null, 'ok', $organizationId, $details, null, $actor);
    }

    /** Herausgabe nach dem Eintrag gescheitert: Folgeeintrag mit Verweis auf die Bekanntgabe. */
    public static function failed(string $organizationId, string $eventId, ?Actor $actor = null): string
    {
        if (! Str::isUuid($organizationId) || ! Str::isUuid($eventId)) {
            throw new InvalidArgumentException('Organisation und Eintrag der Bekanntgabe sind UUIDs.');
        }

        return SecurityLog::step(self::FAILED, ['type' => 'security_event', 'id' => $eventId], 'failed', $organizationId, [], null, $actor);
    }

    /**
     * Kategorien ab Werk und die des Moduls (Schlüssel → Bezeichnung für die Anzeige).
     *
     * @return array<string, string>
     */
    public static function categories(): array
    {
        $extra = config('eduksx.disclosures.recipient_categories', []);
        $module = config('eduksx.module');
        $categories = self::CATEGORIES;
        foreach (is_array($extra) ? $extra : [] as $key => $label) {
            if (is_string($key) && is_string($label) && is_string($module) && $module !== ''
                && str_starts_with($key, 'module.'.$module.'.') && preg_match(self::KEY_PATTERN, $key) === 1 && strlen($key) <= 80
                && ! isset(self::CATEGORIES[$key])) {
                $categories[$key] = mb_substr($label, 0, 100);
            }
        }

        return $categories;
    }

    /**
     * Probleme eines Eintrags `disclosure.made` (für {@see SecurityLog}); leer, wenn er dem Vertrag entspricht.
     *
     * @param  array<array-key, mixed>  $details
     * @return list<string>
     */
    public static function problems(array $details, ?string $organizationId, ?string $reason): array
    {
        $problems = [];
        if ($organizationId === null || ! Str::isUuid($organizationId)) {
            $problems[] = 'Organisation fehlt.';
        }
        if ($reason !== null && $reason !== '') {
            $problems[] = 'Kein Freitext: Die Grundlage ist ein Verweis.';
        }
        if (! in_array($details['channel'] ?? null, self::CHANNELS, true)) {
            $problems[] = 'Kanal: interface oder export.';
        }
        if (! is_string($details['ability'] ?? null) || preg_match(self::KEY_PATTERN, $details['ability']) !== 1 || strlen($details['ability']) > 100) {
            $problems[] = 'Recht fehlt oder ist ungültig.';
        }
        if (! in_array($details['basis_type'] ?? null, self::BASIS_TYPES, true)) {
            $problems[] = 'Typ der Grundlage: law, order, consent oder contract.';
        }
        if (! is_string($details['basis'] ?? null) || preg_match(self::BASIS_PATTERN, $details['basis']) !== 1) {
            $problems[] = 'Grundlage fehlt: Verweis ohne Leerzeichen, höchstens 100 Zeichen (z. B. vsg-zh:§12).';
        }
        if (! is_string($details['recipient_category'] ?? null) || ! array_key_exists($details['recipient_category'], self::categories())) {
            $problems[] = 'Kategorie der empfangenden Stelle fehlt oder ist unbekannt.';
        }
        $records = $details['records'] ?? [];
        $aggregate = ($details['aggregate'] ?? false) === true;
        if (! is_array($records) || array_filter($records, fn (mixed $r): bool => ! is_string($r) || ! (Str::isUuid($r) || Str::isUlid($r))) !== []) {
            $problems[] = 'Referenzen der Datensätze: nur UUID oder ULID.';
        } elseif ($aggregate ? $records !== [] : ($records === [] || count($records) > self::MAX_RECORDS)) {
            $problems[] = $aggregate
                ? 'Zusammengefasste Bekanntgabe: ohne Referenzen.'
                : 'Personenbezogene Bekanntgabe: 1 bis '.self::MAX_RECORDS.' Referenzen; mehr in Teilen.';
        }
        if (! is_int($details['count'] ?? null) || $details['count'] < 1) {
            $problems[] = 'Anzahl fehlt.';
        }

        return $problems;
    }
}
