<?php

namespace EduKSX\Core\Security;

use InvalidArgumentException;

/**
 * Zweck einer Abfrage im Protokoll der Schule (Architektur KONZEPT-ROLLEN §8g AI3; #436): eine feste Zweckkategorie und die
 * Geschäftsnummer des Vorgangs, nie ein Name. Ohne sie lässt sich {@see SecurityLogReader} nicht aufrufen, auch nicht direkt aus einem
 * Modul. Leistungs- und Verhaltenskontrolle ist nie ein Zweck, ebenso die Suche nach Personen ohne Anlass.
 *
 *     $zweck = new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2027-0042');
 *     $seite = SecurityLogReader::page($organizationId, $zweck, ['action' => 'access.']);
 *     SecurityLog::step('…', null, 'ok', $organizationId, $zweck->details());   // liest das Modul selbst, gehört beides in seinen Eintrag
 *
 * @experimental
 */
final readonly class AuditPurpose
{
    /** Vorfälle und Missbrauch erkennen und aufklären. */
    public const INCIDENT = 'incident';

    /** Auskunft an eine betroffene Person. */
    public const SUBJECT_ACCESS = 'subject_access';

    /** Nachweis gegenüber der Aufsicht. */
    public const SUPERVISION = 'supervision';

    public const CATEGORIES = [self::INCIDENT, self::SUBJECT_ACCESS, self::SUPERVISION];

    /** Buchstaben, Ziffern, Punkt, Schrägstrich, Binde- und Unterstrich, mit mindestens einer Ziffer, höchstens 50 Zeichen. */
    public const CASE_PATTERN = '/^(?=[^0-9]*[0-9])[A-Za-z0-9][A-Za-z0-9.\/_-]{0,49}$/D';

    /** @throws InvalidArgumentException */
    public function __construct(public string $category, public string $case)
    {
        $problems = self::problems($category, $case);
        if ($problems !== []) {
            throw new InvalidArgumentException('Protokoll: '.implode(' ', $problems));
        }
    }

    /** @return list<string> leer, wenn beides gilt */
    public static function problems(string $category, string $case): array
    {
        $problems = [];
        if (! in_array($category, self::CATEGORIES, true)) {
            $problems[] = 'Jede Abfrage nennt eine Zweckkategorie: '.implode(', ', self::CATEGORIES).'.';
        }
        if (preg_match(self::CASE_PATTERN, $case) !== 1) {
            $problems[] = 'Jede Abfrage nennt die Geschäftsnummer des Vorgangs, nie Namen (z. B. ISV-2027-0042).';
        }

        return $problems;
    }

    /**
     * Angaben für den Eintrag, der die Abfrage festhält.
     *
     * @return array{purpose: string, case: string}
     */
    public function details(): array
    {
        return ['purpose' => $this->category, 'case' => $this->case];
    }
}
