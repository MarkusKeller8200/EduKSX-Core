<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ereignis nach jedem Schritt der Vier-Augen-Vergabe (#49): `requested`, `approved`, `rejected`, `withdrawn`,
 * `expired`. Das Modul benachrichtigt damit Zielperson und z. B. die Schulleitung (Mails gehören dem Modul).
 *
 * @experimental
 */
final class RoleRequestChanged
{
    use Dispatchable;

    public function __construct(public readonly RoleRequest $request, public readonly string $kind) {}
}
