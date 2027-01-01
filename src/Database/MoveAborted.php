<?php

namespace EduKSX\Core\Database;

use RuntimeException;

/**
 * Umzug der Datenbank abgebrochen (#596). Die Meldung nennt Tabelle, Spalte und Fehlercode, nie einen Wert.
 *
 * @internal
 */
final class MoveAborted extends RuntimeException {}
