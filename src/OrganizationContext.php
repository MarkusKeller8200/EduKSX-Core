<?php

namespace EduKSX\Core;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;

/**
 * Organisation der laufenden Anfrage bzw. des laufenden Auftrags (#125). Das Modul setzt sie nach der Anmeldung;
 * befristetes Debug (Logging) und Notfallzugriff (Access) lesen sie hier. Gespeichert im Laravel-Context, damit sie
 * auch in Aufträge der Warteschlange mitgeht: Ein Auftrag läuft mit der Organisation, die ihn eingereiht hat, auch bei einer
 * Wiederholung; danach gilt wieder die vorherige (#592).
 *
 *     OrganizationContext::set($organization->id);                       // Anfrage
 *     OrganizationContext::run($organization->id, fn () => …);           // Befehl oder Lauf, je Organisation einzeln
 *
 * Danach richten sich der Trait `Eloquent\BelongsToOrganization` und `Database\RowSecurity::run()`.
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

    /**
     * Arbeit für genau eine Organisation; danach gilt wieder die vorherige, auch nach einem Fehler (#592). Ein mit `dispatch()`
     * zurückgegebener Auftrag geht noch mit dieser Organisation in die Warteschlange; zurück kommt dann `null`. Eine noch nicht ausgeführte
     * Abfrage (Builder, `cursor()`, `lazy()`) lässt sich nicht zurückgeben.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws InvalidArgumentException ohne Organisation
     * @throws LogicException bei einer noch nicht ausgeführten Abfrage
     */
    public static function run(string $organizationId, Closure $work): mixed
    {
        if ($organizationId === '') {
            throw new InvalidArgumentException('Organisation fehlt.');
        }
        $before = self::current();
        self::set($organizationId);
        try {
            $result = $work();
            if ($result instanceof PendingDispatch) {
                unset($result);   // jetzt einreihen: Laravel täte es sonst erst nach dem Zurücksetzen, also ohne diese Organisation

                return null; // @phpstan-ignore return.type
            }
            if ($result instanceof Builder || $result instanceof Relation || $result instanceof LazyCollection || $result instanceof Generator) {
                throw new LogicException('OrganizationContext::run(): Die Abfrage liefe erst danach, also mit der vorherigen Organisation. Das Ergebnis vollständig laden, z. B. mit get().');
            }

            return $result;
        } finally {
            self::set($before);
        }
    }
}
