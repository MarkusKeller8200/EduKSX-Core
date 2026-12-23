<?php

namespace EduKSX\Core\Events;

use RuntimeException;

/**
 * Lauf des Bestandsabgleichs ohne Wirkung abgebrochen (BA12). `reason` ist ein festes Wort für Protokoll und Lauf,
 * die Meldung enthält nie ein Subjekt, eine Konto-ID oder den Inhalt einer Antwort.
 *
 * @internal
 */
final class IdentReconciliationFailed extends RuntimeException
{
    public const REASONS = ['not_configured', 'request_invalid', 'unreachable', 'invalid', 'busy', 'form_not_allowed'];

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
