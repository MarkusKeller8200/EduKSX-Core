<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Meldung zum Notfallzugriff im neuen Rollenmodell (docs/KONZEPT-ROLLEN.md E42, F90; #316). Das Modul stellt sie den
 * Funktionsrollen in `$recipients` der Organisation zu (Mails gehören dem Modul) und protokolliert die Zustellung.
 *
 * Arten (`$kind`):
 * - `started`, `ended`, `expired`, `revoked`: Beginn und Ende eines Notfallzugriffs (an Organisations-Admins, ISV und
 *   Datenschutz)
 * - `frequent`: mehr als {@see EmergencyGrants::FREQUENT_STARTS} Starts desselben Plattformkontos in 24 Stunden (an ISV
 *   und Datenschutz)
 * - `review_overdue`: Sichtung nach Fristablauf ausgeblieben (an das Präsidium)
 * - `review_concern`: Sichtung mit Ergebnis «nicht angemessen» oder «unklar» (an das Präsidium, mit Hinweis auf einen
 *   Halt im Sicherheitsprotokoll, E76)
 *
 * Die Meldung nennt das Plattformkonto nur als Kennung, die Rechte des Umfangs und die Zeiten; nie die Auftragsreferenz
 * und nie Datensätze (Q8). `$unstaffed` nennt Empfängerrollen, die in der Organisation nicht besetzt sind (nur im
 * lokalen Betrieb bekannt); sind weder ISV noch Datenschutz besetzt, steht das Präsidium schon in `$recipients` (Q9).
 *
 * @experimental
 */
final class EmergencyGrantChanged
{
    use Dispatchable;

    /**
     * @param  list<string>  $abilities
     * @param  list<string>  $recipients  Funktionsrollen der Organisation
     * @param  list<string>  $unstaffed  nicht besetzte Empfängerrollen
     */
    public function __construct(
        public readonly string $organizationId,
        public readonly string $grantId,
        public readonly string $kind,
        public readonly string $subject,
        public readonly array $abilities,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $endsAt,
        public readonly ?DateTimeImmutable $endedAt,
        public readonly array $recipients,
        public readonly array $unstaffed = [],
        public readonly ?string $result = null,
    ) {}
}
