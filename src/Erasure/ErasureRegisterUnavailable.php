<?php

namespace EduKSX\Core\Erasure;

use RuntimeException;

/**
 * Das Löschregister ist nicht eingerichtet, nicht erreichbar, nicht lesbar oder verändert (DB-Standard B3 Regel 3).
 * Ohne Register wird nicht wiederhergestellt; einziger Ausweg ist der Notfallweg N3 (KONZEPT-NOTFALL). Die Meldung
 * ist ein fester Text ohne Pfad, Schlüssel oder Inhalt.
 *
 * @experimental
 */
final class ErasureRegisterUnavailable extends RuntimeException {}
