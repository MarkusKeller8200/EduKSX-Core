<?php

namespace EduKSX\Core\Backup;

use RuntimeException;

/**
 * Eine Regel verhindert die Sicherung (Schlüssel fehlt, Umgebung nicht erlaubt, Datenbank nicht unterstützt,
 * Sicherheitsprotokoll fehlt). Die Meldung ist ein fester Text ohne Pfad und ohne Schlüssel; `rule` nennt die Regel.
 *
 * @experimental
 */
final class BackupRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $rule)
    {
        parent::__construct($message);
    }
}
