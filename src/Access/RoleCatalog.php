<?php

namespace EduKSX\Core\Access;

use InvalidArgumentException;

/**
 * Katalog der Funktionsrollen (docs/KONZEPT-ROLLEN.md «Rollenkatalog», Etappe 2a, #148): 102 Einträge – die Wurzel
 * `person`, die Gruppe `staff`, 15 Bereiche und 85 zuweisbare Grundrollen, davon 31 optional. Der Schlüssel einer
 * Grundrolle ändert sich nie (S1–S10, R20); den Anzeigenamen kann jede Schule anpassen.
 *
 *     RoleCatalog::isAssignable('pedagogy.class_teacher');   // true
 *     RoleCatalog::ancestors('pedagogy.class_teacher');      // ['pedagogy.teacher', 'pedagogy', 'staff', 'person']
 *     RoleCatalog::keyProblems('org.pedagogy.cycle3_head');  // [] – gültiger Schlüssel einer eigenen Rolle (S10)
 *
 * Der Baum ist kein Organigramm: Vererbt wird entlang `parent`, und nur, was das einzelne Recht erlaubt (R2, R27).
 * Wurzel, Gruppe und Bereiche sind Knoten des Baums und nie zuweisbar (S2).
 *
 * Maschinenlesbar für Ident und andere Abnehmer: `RoleCatalog::export()`, gleich in
 * `resources/access/function-roles.json` (ein Test hält beide gleich).
 *
 * @experimental
 */
final class RoleCatalog
{
    /** Version des Katalogs (R11): steigt mit jeder Änderung an Schlüsseln, Eltern oder Merkmalen. */
    public const VERSION = 2;

    public const ROOT = 'root';

    public const GROUP = 'group';

    public const AREA = 'area';

    public const ROLE = 'role';

    /** Präfix eigener Rollen der Schule (S10): `org.<bereich>.<rolle>`. */
    public const CUSTOM_PREFIX = 'org';

    /** Bereiche, deren Zuweisungen eine Grundlage (Vertrag, Auftrag oder Verfahren) nennen müssen (E49). */
    public const BASIS_REQUIRED_AREAS = ['provider', 'external', 'partner', 'transition'];

    /** Ein Wort eines Schlüssels (S3): Kleinbuchstaben, Ziffern, `_`. */
    public const SEGMENT_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    /**
     * Schlüssel → [Bezeichnung, Elternrolle, Art, optional]. Reihenfolge wie im Konzept.
     *
     * @var array<string, array{0: string, 1: string|null, 2: string, 3: bool}>
     */
    private const ENTRIES = [
        'person' => ['Person mit Zugang', null, self::ROOT, false],
        'org_admin' => ['Organisations-Admin', 'person', self::ROLE, false],
        'staff' => ['Mitarbeitende', 'person', self::GROUP, false],
        'board' => ['Schulbehörde / Schulpflege', 'person', self::AREA, false],
        'board.member' => ['Behördenmitglied', 'board', self::ROLE, false],
        'board.president' => ['Schulpräsidium', 'board.member', self::ROLE, false],
        'governance' => ['Governance', 'person', self::AREA, false],
        'governance.data_protection_officer' => ['Datenschutzbeauftragte:r', 'governance', self::ROLE, false],
        'governance.security_officer' => ['Informationssicherheitsverantwortliche:r (ISV)', 'governance', self::ROLE, false],
        'governance.data_owner' => ['Anwendungsdatenverantwortliche:r (ADV)', 'governance', self::ROLE, false],
        'governance.auditor' => ['Externe Revision', 'governance', self::ROLE, true],
        'governance.subject_access' => ['Auskunft über eigene Personendaten (IDG)', 'governance', self::ROLE, false],
        'parent' => ['Eltern', 'person', self::AREA, false],
        'parent.guardian' => ['Erziehungsberechtigte', 'parent', self::ROLE, false],
        'parent.council_member' => ['Elternrat-Mitglied', 'parent.guardian', self::ROLE, false],
        'parent.council_president' => ['Elternrat-Präsidium', 'parent.council_member', self::ROLE, false],
        'provider' => ['Dienstleister', 'person', self::AREA, false],
        'provider.it_support' => ['Externer IT-Dienstleister', 'provider', self::ROLE, true],
        'provider.it_admin' => ['Externer IT-Dienstleister mit Adminrechten', 'provider.it_support', self::ROLE, true],
        'provider.processor' => ['Auftragsbearbeiter', 'provider', self::ROLE, true],
        'provider.vendor_support' => ['Software-Hersteller (Support)', 'provider', self::ROLE, true],
        'pupil' => ['Lernende', 'person', self::AREA, false],
        'pupil.student' => ['Schülerin, Schüler', 'pupil', self::ROLE, false],
        'pupil.class_council_member' => ['Mitglied Klassenrat', 'pupil.student', self::ROLE, false],
        'pupil.school_parliament_member' => ['Mitglied Schulparlament', 'pupil.student', self::ROLE, false],
        'external' => ['Externe', 'person', self::AREA, false],
        'external.school_doctor' => ['Schulärztin, Schularzt', 'external', self::ROLE, true],
        'external.school_dentist' => ['Schulzahnärztin, Schulzahnarzt', 'external', self::ROLE, true],
        'external.heritage_language_teacher' => ['HSK-Lehrperson', 'external', self::ROLE, true],
        'external.specialist' => ['Externe Fachstelle', 'external', self::ROLE, true],
        'external.therapist' => ['Externe Therapeutin, externer Therapeut', 'external', self::ROLE, true],
        'external.career_counselor' => ['Berufsberatung (biz)', 'external', self::ROLE, true],
        'partner' => ['Partnerschulen', 'person', self::AREA, false],
        'partner.special_school' => ['Sonderschule', 'partner', self::ROLE, true],
        'partner.special_school_teacher' => ['Lehrperson Sonderschule (ISS)', 'partner.special_school', self::ROLE, true],
        'partner.hospital_school' => ['Spitalschule', 'partner', self::ROLE, true],
        'partner.private_school' => ['Privatschule', 'partner', self::ROLE, true],
        'partner.public_school' => ['Andere Volksschule', 'partner', self::ROLE, true],
        'partner.upper_secondary_school' => ['Weiterführende Schule', 'partner', self::ROLE, true],
        'transition' => ['Übertritt', 'person', self::AREA, false],
        'transition.administration' => ['Abgebende Schulverwaltung', 'transition', self::ROLE, true],
        'transition.administration_head' => ['Leitung abgebende Schulverwaltung', 'transition.administration', self::ROLE, true],
        'transition.delivery_reviewer' => ['Prüfung der eigenen Lieferung', 'transition', self::ROLE, true],
        'transition.principal' => ['Abgebende Schulleitung', 'transition', self::ROLE, true],
        'transition.teacher' => ['Abgebende Lehrperson', 'transition', self::ROLE, true],
        'leadership' => ['Gesamtleitung', 'staff', self::AREA, false],
        'leadership.executive_board' => ['Geschäftsleitung', 'leadership', self::ROLE, true],
        'leadership.education_head' => ['Leitung Bildung', 'leadership', self::ROLE, true],
        'counseling' => ['Therapie und Beratung', 'staff', self::AREA, false],
        'counseling.speech_therapist' => ['Logopädie', 'counseling', self::ROLE, false],
        'counseling.psychomotor_therapist' => ['Psychomotorik', 'counseling', self::ROLE, false],
        'counseling.psychotherapist' => ['Psychotherapie', 'counseling', self::ROLE, false],
        'counseling.audio_educator' => ['Audiopädagogik', 'counseling', self::ROLE, false],
        'counseling.school_social_worker' => ['Schulsozialarbeit', 'counseling', self::ROLE, false],
        'counseling.school_psychologist' => ['Schulpsychologischer Dienst', 'counseling', self::ROLE, true],
        'pedagogy' => ['Pädagogik', 'staff', self::AREA, false],
        'pedagogy.principal' => ['Schulleitung', 'pedagogy', self::ROLE, false],
        'pedagogy.principal_assistant' => ['Schulleitungsassistenz', 'pedagogy', self::ROLE, true],
        'pedagogy.teacher' => ['Lehrperson', 'pedagogy', self::ROLE, false],
        'pedagogy.class_teacher' => ['Klassenlehrperson', 'pedagogy.teacher', self::ROLE, false],
        'pedagogy.subject_teacher' => ['Fachlehrperson', 'pedagogy.teacher', self::ROLE, false],
        'pedagogy.long_term_substitute' => ['Vikariat lang', 'pedagogy.teacher', self::ROLE, false],
        'pedagogy.special_needs_teacher' => ['Schulische Heilpädagogik / Förderlehrperson', 'pedagogy.teacher', self::ROLE, false],
        'pedagogy.second_language_teacher' => ['DaZ-Lehrperson', 'pedagogy.teacher', self::ROLE, false],
        'pedagogy.course_teacher' => ['Kurslehrperson', 'pedagogy.teacher', self::ROLE, true],
        'pedagogy.exam_prep_teacher' => ['Lehrperson Mittelschulvorbereitung', 'pedagogy.teacher', self::ROLE, true],
        'pedagogy.career_coach' => ['Berufswahl-Coach', 'pedagogy', self::ROLE, true],
        'pedagogy.short_term_substitute' => ['Kurzvikariat', 'pedagogy', self::ROLE, false],
        'pedagogy.school_assistant' => ['Schulassistenz', 'pedagogy', self::ROLE, false],
        'pedagogy.class_assistant' => ['Klassenassistenz', 'pedagogy', self::ROLE, false],
        'pedagogy.civilian_service' => ['Zivildienstleistende', 'pedagogy', self::ROLE, true],
        'pedagogy.intern' => ['Praktikantinnen und Praktikanten', 'pedagogy', self::ROLE, true],
        'pedagogy.school_conference_member' => ['Mitglied Schulkonferenz', 'pedagogy', self::ROLE, false],
        'administration' => ['Schulverwaltung', 'staff', self::AREA, false],
        'administration.clerk' => ['Schulverwaltung allgemein', 'administration', self::ROLE, false],
        'administration.head' => ['Schulverwaltungsleitung', 'administration', self::ROLE, false],
        'administration.hr' => ['Fachbereich Mitarbeitende', 'administration', self::ROLE, false],
        'administration.hr_head' => ['Leitung Fachbereich Mitarbeitende', 'administration.hr', self::ROLE, false],
        'administration.pupils' => ['Fachbereich Lernende', 'administration', self::ROLE, false],
        'administration.pupils_head' => ['Leitung Fachbereich Lernende', 'administration.pupils', self::ROLE, false],
        'administration.special_needs' => ['Fachbereich Sonderpädagogik', 'administration', self::ROLE, false],
        'administration.special_needs_head' => ['Leitung Fachbereich Sonderpädagogik', 'administration.special_needs', self::ROLE, false],
        'administration.finance' => ['Fachbereich Finanzen', 'administration', self::ROLE, false],
        'administration.finance_head' => ['Leitung Fachbereich Finanzen', 'administration.finance', self::ROLE, false],
        'administration.facilities' => ['Fachbereich Infrastruktur / Liegenschaften', 'administration', self::ROLE, false],
        'administration.facilities_head' => ['Leitung Fachbereich Infrastruktur / Liegenschaften', 'administration.facilities', self::ROLE, false],
        'ict' => ['ICT', 'staff', self::AREA, false],
        'ict.head' => ['Leitung ICT', 'ict', self::ROLE, false],
        'ict.pedagogical_support' => ['Pädagogischer ICT-Support (PICTS)', 'ict', self::ROLE, false],
        'ict.technical_support' => ['Technischer ICT-Support (TICTS)', 'ict', self::ROLE, false],
        'ict.system_admin' => ['Systemadministration', 'ict', self::ROLE, false],
        'ict.application_manager' => ['Applikationsverantwortliche:r', 'ict', self::ROLE, false],
        'ict.license_manager' => ['Lizenzverwaltung', 'ict', self::ROLE, false],
        'operations' => ['Betrieb', 'staff', self::AREA, false],
        'operations.caretaker' => ['Hauswart / Hausdienst', 'operations', self::ROLE, false],
        'operations.caretaker_head' => ['Hauswartleitung', 'operations.caretaker', self::ROLE, false],
        'operations.hall_caretaker' => ['Hallenwart', 'operations', self::ROLE, false],
        'operations.cleaner' => ['Reinigung', 'operations', self::ROLE, false],
        'operations.bus_driver' => ['Schulbusfahrerin, Schulbusfahrer', 'operations', self::ROLE, false],
        'care' => ['Betreuung / Tagesstrukturen', 'staff', self::AREA, false],
        'care.carer' => ['Betreuungsperson', 'care', self::ROLE, false],
        'care.head' => ['Leitung Betreuung', 'care.carer', self::ROLE, false],
    ];

    /**
     * Alle Einträge in der Reihenfolge des Konzepts.
     *
     * @return array<string, array{key: string, label: string, parent: string|null, kind: string, area: string|null, assignable: bool, optional: bool, basis_required: bool}>
     */
    public static function all(): array
    {
        $all = [];
        foreach (array_keys(self::ENTRIES) as $key) {
            $all[$key] = self::get($key);
        }

        return $all;
    }

    /**
     * Elternrolle jedes Eintrags ausser der Wurzel, nach Schlüssel sortiert.
     *
     * @return array<string, string>
     */
    public static function parents(): array
    {
        $parents = [];
        foreach (self::ENTRIES as $key => $entry) {
            if ($entry[1] !== null) {
                $parents[$key] = $entry[1];
            }
        }
        ksort($parents);

        return $parents;
    }

    public static function has(string $key): bool
    {
        return isset(self::ENTRIES[$key]);
    }

    /** @return array{key: string, label: string, parent: string|null, kind: string, area: string|null, assignable: bool, optional: bool, basis_required: bool} */
    public static function get(string $key): array
    {
        $entry = self::ENTRIES[$key] ?? throw new InvalidArgumentException("Unbekannte Funktionsrolle «{$key}».");
        $area = self::area($key);

        return [
            'key' => $key,
            'label' => $entry[0],
            'parent' => $entry[1],
            'kind' => $entry[2],
            'area' => $area,
            'assignable' => $entry[2] === self::ROLE,
            'optional' => $entry[3],
            'basis_required' => $area !== null && in_array($area, self::BASIS_REQUIRED_AREAS, true),
        ];
    }

    /** Zuweisbar ist nur eine Grundrolle; Wurzel, Gruppe und Bereiche nie (S2). Unbekannte Schlüssel: nein (R34). */
    public static function isAssignable(string $key): bool
    {
        return (self::ENTRIES[$key][2] ?? null) === self::ROLE;
    }

    /** @return list<string> Schlüssel der 15 Bereiche */
    public static function areas(): array
    {
        return array_keys(array_filter(self::ENTRIES, fn (array $entry): bool => $entry[2] === self::AREA));
    }

    /** @return list<string> Schlüssel der zuweisbaren Grundrollen */
    public static function assignable(): array
    {
        return array_keys(array_filter(self::ENTRIES, fn (array $entry): bool => $entry[2] === self::ROLE));
    }

    /**
     * Elternkette von der direkten Elternrolle bis zur Wurzel (R3: höchstens eine Elternrolle).
     *
     * @return list<string>
     */
    public static function ancestors(string $key): array
    {
        if (! isset(self::ENTRIES[$key])) {
            throw new InvalidArgumentException("Unbekannte Funktionsrolle «{$key}».");
        }
        $chain = [];
        $parent = self::ENTRIES[$key][1];
        while ($parent !== null) {
            $chain[] = $parent;
            $parent = self::ENTRIES[$parent][1];
        }

        return $chain;
    }

    /** Bereich, zu dem ein Eintrag gehört; null für Wurzel, Gruppe und `org_admin`. */
    public static function area(string $key): ?string
    {
        if (! isset(self::ENTRIES[$key])) {
            throw new InvalidArgumentException("Unbekannte Funktionsrolle «{$key}».");
        }
        foreach ([$key, ...self::ancestors($key)] as $candidate) {
            if (self::ENTRIES[$candidate][2] === self::AREA) {
                return $candidate;
            }
        }

        return null;
    }

    /** Verlangt eine Zuweisung dieser Rolle das Pflichtfeld Grundlage (E49)? Gilt auch für eigene Rollen des Bereichs. */
    public static function basisRequired(string $key): bool
    {
        if (self::isCustomKey($key)) {
            return in_array(explode('.', $key)[1] ?? '', self::BASIS_REQUIRED_AREAS, true);
        }

        return self::get($key)['basis_required'];
    }

    /** Hat der Schlüssel die Form einer eigenen Rolle der Schule (`org.…`, S10)? Sagt nichts über die Gültigkeit. */
    public static function isCustomKey(string $key): bool
    {
        return str_starts_with($key, self::CUSTOM_PREFIX.'.');
    }

    /**
     * Prüft den Schlüssel einer **zuweisbaren** Rolle nach S1–S10 (R20); leer, wenn er gültig ist.
     *
     * Grundrollen müssen im Katalog stehen und zuweisbar sein. Eigene Rollen der Schule heissen
     * `org.<bereich>.<rolle>` mit einem Bereich aus dem Katalog; ob es die Rolle gibt, weiss die Zuweisungsquelle
     * (Ident bzw. der lokale Baustein), nicht der Katalog.
     *
     * @return list<string>
     */
    public static function keyProblems(string $key): array
    {
        if (isset(self::ENTRIES[$key])) {
            return self::ENTRIES[$key][2] === self::ROLE
                ? []
                : ["«{$key}» ist ein Knoten des Katalogs (Wurzel, Gruppe oder Bereich) und nie zuweisbar (S2)."];
        }
        $parts = explode('.', $key);
        if ($parts[0] !== self::CUSTOM_PREFIX) {
            return count($parts) === 2 && isset(self::ENTRIES[$parts[0]]) && self::ENTRIES[$parts[0]][2] === self::AREA
                ? ["«{$key}» ist keine Grundrolle; eigene Rollen der Schule tragen das Präfix «org.» (S10)."]
                : ["«{$key}» ist keine Grundrolle des Katalogs (S1)."];
        }
        if (count($parts) !== 3) {
            return ["«{$key}»: Eigene Rollen heissen org.<bereich>.<rolle> (S10)."];
        }
        [, $area, $role] = $parts;
        $problems = [];
        if (! isset(self::ENTRIES[$area]) || self::ENTRIES[$area][2] !== self::AREA) {
            $problems[] = "«{$key}»: «{$area}» ist kein Bereich des Katalogs (S10).";
        }
        if (preg_match(self::SEGMENT_PATTERN, $role) !== 1) {
            $problems[] = "«{$key}»: Rolle in Kleinbuchstaben, Wörter mit «_» (S3).";
        } elseif ($role === $area || str_starts_with($role, $area.'_')) {
            $problems[] = "«{$key}»: Die Rolle wiederholt den Bereich (S4).";
        }

        return $problems;
    }

    /** Wirft, wenn der Schlüssel keine zuweisbare Rolle bezeichnen kann (R20, R34). */
    public static function assertKey(string $key): void
    {
        $problems = self::keyProblems($key);
        if ($problems !== []) {
            throw new InvalidArgumentException(implode(' ', $problems));
        }
    }

    /**
     * Katalog als Daten für Abnehmer ohne PHP (Ident, Dokumentation): Version und alle Einträge.
     *
     * @return array{version: int, basis_required_areas: list<string>, roles: list<array{key: string, label: string, parent: string|null, kind: string, area: string|null, assignable: bool, optional: bool, basis_required: bool}>}
     */
    public static function export(): array
    {
        return [
            'version' => self::VERSION,
            'basis_required_areas' => self::BASIS_REQUIRED_AREAS,
            'roles' => array_values(self::all()),
        ];
    }
}
