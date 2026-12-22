<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Lokale Zuweisungen wirken nach dem Zurückspielen einer Sicherung wieder ({@see RestRegister::release()}, MX6). Erst
 * jetzt lässt sich prüfen, wer noch wirksamen Zugang hat. Ohne Angaben.
 *
 * @experimental
 */
final class RestRegisterReleased
{
    use Dispatchable;
}
