<?php

namespace EduKSX\Core\Logging;

use EduKSX\Core\Data\Masking;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Monolog-Prozessor: maskiert Meldung, Kontext und Zusatzfelder jedes Protokolleintrags mit Data\Masking (#126).
 * Eingebunden über UseEduksxFormat.
 *
 * @internal
 */
final class MaskPersonalData implements ProcessorInterface
{
    public function __construct(private readonly Masking $masking) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: Masking::text($record->message),
            // Text einer Ausnahme nur, solange für die Organisation befristetes Debug läuft (§5, #649)
            context: $this->masking->array($record->context, OmitExceptionText::in($record) !== [] && OrganizationDebug::allowsExceptionText()),
            extra: $this->masking->array($record->extra),
        );
    }
}
