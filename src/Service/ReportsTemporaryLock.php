<?php

namespace EduKSX\Core\Service;

use DateTimeInterface;
use EduKSX\Core\Federation\AccountResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optionale Ergänzung zum {@see AccountResolver}: Ist die Sperre eines Kontos nur automatisch und vorübergehend, etwa nach
 * zu vielen Fehlversuchen (EduKSX-Architektur KONZEPT-ROLLEN §8h MX15 b bis d, #560)? Dann läuft ein gewöhnliches
 * Servicekonto dieser Person zunächst weiter ({@see ServiceResponsibles}). Ohne diese Schnittstelle gilt jede Sperre als
 * verfügt und sperrt das Servicekonto sofort.
 *
 * Beim Sperren und Entsperren ruft das Modul zusätzlich {@see ServiceResponsibles::lockChanged()} auf, sonst bleibt eine kurze
 * Sperre zwischen zwei Aufrufen des Dienstes unbemerkt.
 *
 * Verbindlich: im Zweifel null; keine Personendaten in Ausnahmetexten.
 *
 * @experimental
 */
interface ReportsTemporaryLock
{
    /**
     * Beginn der laufenden vorübergehenden Sperre. Core fragt nur, wenn `isLocked()` wahr ist. Der Zeitpunkt bleibt gleich,
     * solange die Sperre ohne Unterbruch dauert, auch wenn weitere Fehlversuche sie verlängern.
     *
     * Null, wenn die Verwaltung das Konto gesperrt hat, auch zusätzlich zu einer automatischen Sperre, bei Austritt, Halt oder
     * Sicherheitsvorfall und wenn die Art nicht bekannt ist.
     */
    public function temporarilyLockedSince(Authenticatable $account): ?DateTimeInterface;
}
