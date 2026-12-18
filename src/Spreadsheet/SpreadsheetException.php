<?php

namespace EduKSX\Core\Spreadsheet;

use RuntimeException;

/**
 * Datei lässt sich nicht lesen oder schreiben (#96). Die Meldung ist ein fester deutscher Text ohne Inhalt der Datei
 * und darf so in der Oberfläche erscheinen.
 *
 * @experimental
 */
final class SpreadsheetException extends RuntimeException {}
