<?php

namespace EduKSX\Core\Accounts;

/**
 * Passkey-Pflicht für lokale Konten ein- oder ausgeschaltet (#424). Das Modul informiert darauf die Betroffenen (PP12).
 *
 * @experimental
 */
final readonly class PasskeyRequirementChanged
{
    /** @param  'admin'|'default'|'command'  $reason */
    public function __construct(public bool $on, public string $reason) {}
}
