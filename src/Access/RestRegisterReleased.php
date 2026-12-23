<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Lokale Zuweisungen wirken nach dem Zurückspielen einer Sicherung wieder ({@see RestRegister::release()}, MX6). Erst
 * jetzt lässt sich prüfen, wer noch wirksamen Zugang hat. Nennt nur den Anlass.
 *
 * @experimental
 */
final class RestRegisterReleased
{
    use Dispatchable;

    /** @param  bool  $restored  Eine Sicherung kam zurück; false, wenn nur alles ruhen gelassen wurde */
    public function __construct(public readonly bool $restored) {}
}
