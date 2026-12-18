<?php

namespace EduKSX\Core\Data;

/**
 * Wer eine Änderung ausgelöst hat (Historie). `type` z. B. user, admin, service, guest, system, console; `id` als UUID (Plattform-ID
 * der Person bzw. lokale ID); `label` nur, wenn das Modul eine Anzeige braucht – sie ist personenbezogen (B2).
 *
 * @api
 */
final class Actor
{
    public function __construct(
        public readonly string $type,
        public readonly ?string $id = null,
        public readonly ?string $label = null,
    ) {}

    public static function system(): self
    {
        return new self('system');
    }

    /** Von Hand ausgeführter Serverbefehl des Betriebs (im Unterschied zu `system`: automatisch oder nach Zeitplan). */
    public static function console(): self
    {
        return new self('console');
    }
}
