<?php

namespace EduKSX\Core;

use Illuminate\Support\Facades\Context;

/**
 * Organisation der laufenden Anfrage bzw. des laufenden Auftrags (#125). Das Modul setzt sie nach der Anmeldung;
 * befristetes Debug (Logging) und Notfallzugriff (Access) lesen sie hier. Gespeichert im Laravel-Context, damit sie
 * auch in Aufträge der Warteschlange mitgeht.
 *
 *     OrganizationContext::set($organization->id);
 *
 * @api
 */
final class OrganizationContext
{
    /** Schlüssel im Laravel-Context. */
    public const KEY = 'organization_id';

    public static function set(?string $organizationId): void
    {
        if ($organizationId === null || $organizationId === '') {
            Context::forget(self::KEY);

            return;
        }
        Context::add(self::KEY, $organizationId);
    }

    /** Organisation der Anfrage, sonst null. */
    public static function current(): ?string
    {
        $id = Context::get(self::KEY);

        return is_string($id) && $id !== '' ? $id : null;
    }
}
