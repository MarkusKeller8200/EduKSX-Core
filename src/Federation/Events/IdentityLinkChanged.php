<?php

namespace EduKSX\Core\Federation\Events;

/**
 * Eine Verknüpfung entsteht (`linked`) oder wird gelöst. Läuft in derselben Transaktion wie die Änderung: Wirft ein
 * Empfänger, bleibt alles, wie es war. Der Core lässt damit lokale Zuweisungen ruhen und behält Sperren (#442). Die
 * Kennung `subject` gehört in kein Protokoll.
 *
 * @internal
 */
final class IdentityLinkChanged
{
    public function __construct(public readonly string $issuer, public readonly string $subject, public readonly string $accountId, public readonly bool $linked) {}
}
