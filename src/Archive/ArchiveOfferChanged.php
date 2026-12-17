<?php

namespace EduKSX\Core\Archive;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ereignis zu einem Archivangebot: `offered`, `reminded`, `taken_over`, `not_archival`, `deleted`. Das Modul
 * benachrichtigt damit die Schule bzw. das Archiv (Mails gehören dem Modul).
 *
 * @experimental
 */
final class ArchiveOfferChanged
{
    use Dispatchable;

    public function __construct(public readonly ArchiveOffer $offer, public readonly string $kind) {}
}
