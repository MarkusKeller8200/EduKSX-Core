<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Ein Abruf bei Ident ist misslungen oder die Antwort passt nicht zur Anfrage (`IdentAccessClient`). Die Meldung nennt
 * nur die Art des Fehlers, nie IDs von Personen und nie das Token; sie darf ins Protokoll. Folge ist immer: nichts
 * freigeben (R34).
 *
 * @experimental
 */
final class IdentAccessFailed extends RuntimeException
{
    /**
     * @param  int|null  $status  HTTP-Status der Antwort; null, wenn keine kam oder sie nicht zur Anfrage passt
     * @param  bool  $unreachable  true: Es kam keine Antwort
     */
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $unreachable = false)
    {
        parent::__construct($message);
    }
}
