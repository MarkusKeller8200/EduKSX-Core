<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Das Datum der Überprüfung einer Einschränkung ist erreicht (E84 c): Das Modul meldet es den Personen mit dem Recht; mit `escalated` ist die Überprüfung seit {@see ProcessingRestrictions::ESCALATE_DAYS} Tagen überfällig, und das Modul benachrichtigt zusätzlich das Schulpräsidium. Die Einschränkung endet nie von selbst. Nur IDs und das Datum, keine Geschäftsnummer.
 *
 * @experimental
 */
final class ProcessingRestrictionReviewDue
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $restrictionId, public readonly string $reviewOn, public readonly bool $escalated = false) {}
}
