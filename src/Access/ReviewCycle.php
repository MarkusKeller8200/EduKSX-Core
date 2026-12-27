<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Fristen der Überprüfung zum Schuljahreswechsel (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», R9, E28, E48; F25):
 * Das Schuljahr beginnt am 1. August (E35: Zuweisungen auf Klassen enden am 31. Juli).
 *
 *     $cycle = ReviewCycle::at($now, new DateTimeZone('Europe/Zurich'));
 *     $cycle->opens;      // 1. Juni: ab hier wird erinnert, ab hier zählt eine Bestätigung
 *     $cycle->deadline;   // 30 Tage nach Schuljahresbeginn: nicht bestätigt → gesperrt
 *     $cycle->graceEnd;   // 30 weitere Tage für den letzten Organisations-Admin und die letzte genehmigende Stelle
 *
 * Vor dem 1. Juni gilt noch der Durchgang des Vorjahrs: Was seit dem letzten 1. Juni weder bestätigt noch neu
 * vergeben wurde, ist überfällig. Rein, ohne Datenbank.
 *
 * @experimental
 */
final readonly class ReviewCycle
{
    /** Erinnerung ab 1. Juni (E28). */
    public const OPENS = '06-01';

    /** Schuljahresbeginn (E35). */
    public const START = '08-01';

    /** Tage nach Schuljahresbeginn bis zur Sperre (E28). */
    public const DAYS = 30;

    /** Weitere Tage für die letzte Verwaltungs- und Genehmigungsstelle (E48). */
    public const GRACE_DAYS = 30;

    /** Genehmigende Stellen (E26): Funktionsrollen mit `access.approvals.approve` in der Vorlage. */
    public const APPROVING_ROLES = ['org_admin', 'governance.data_owner', 'board.president'];

    public const DUE = 'due';

    public const OVERDUE = 'overdue';

    public const ESCALATED = 'escalated';

    private function __construct(
        public DateTimeImmutable $opens,
        public DateTimeImmutable $start,
        public DateTimeImmutable $deadline,
        public DateTimeImmutable $graceEnd,
    ) {}

    /** Der Durchgang, der zu diesem Zeitpunkt läuft; Tagesgrenzen in der genannten Zeitzone. */
    public static function at(DateTimeImmutable $now, DateTimeZone $zone): self
    {
        $local = $now->setTimezone($zone);
        $year = (int) $local->format('Y');
        if ($local < new DateTimeImmutable($year.'-'.self::OPENS.' 00:00:00', $zone)) {
            $year--;
        }
        $start = new DateTimeImmutable($year.'-'.self::START.' 00:00:00', $zone);
        $deadline = $start->modify('+'.self::DAYS.' days');

        return new self(
            new DateTimeImmutable($year.'-'.self::OPENS.' 00:00:00', $zone),
            $start,
            $deadline,
            $deadline->modify('+'.self::GRACE_DAYS.' days'),
        );
    }

    /**
     * Derselbe Durchgang mit den Fristen für eine Zuweisung, die an diesem Tag beginnt: Sie lässt sich mindestens
     * {@see self::DAYS} Tage ab ihrem Beginn bestätigen, danach folgt die Ausnahmefrist (F125). Früher als für alle
     * anderen endet die Frist nie.
     */
    public function forBeginning(DateTimeImmutable $begin): self
    {
        $deadline = $begin->setTimezone($this->start->getTimezone())->setTime(0, 0)->modify('+'.self::DAYS.' days');

        return $deadline <= $this->deadline ? $this : new self($this->opens, $this->start, $deadline, $deadline->modify('+'.self::GRACE_DAYS.' days'));
    }

    /**
     * Gilt eine unbefristete Zuweisung in diesem Durchgang als bestätigt? Ja, wenn sie seit dem 1. Juni bestätigt,
     * genehmigt oder erfasst wurde.
     *
     * @param  DateTimeImmutable|null  ...$moments  Bestätigung, Genehmigung, Erfassung
     */
    public function confirmed(?DateTimeImmutable ...$moments): bool
    {
        foreach ($moments as $moment) {
            if ($moment !== null && $moment >= $this->opens) {
                return true;
            }
        }

        return false;
    }

    /** Stand einer nicht bestätigten Zuweisung: fällig, überfällig oder über die Ausnahmefrist hinaus. */
    public function stage(DateTimeImmutable $now): string
    {
        return match (true) {
            $now < $this->deadline => self::DUE,
            $now < $this->graceEnd => self::OVERDUE,
            default => self::ESCALATED,
        };
    }
}
