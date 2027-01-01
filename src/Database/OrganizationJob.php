<?php

namespace EduKSX\Core\Database;

use Closure;
use EduKSX\Core\OrganizationContext;
use InvalidArgumentException;

/**
 * Job-Middleware für Aufträge einer Organisation (DB-Standard B1 Regel 2 und 4; #566): setzt den Datenbankkontext auf
 * `organizationId` aus der Nutzlast, sonst auf die Organisation, die den Auftrag eingereiht hat (#592), und bricht ohne gültige ab. Der Auftrag läuft in einer Transaktion; Aufrufe an fremde Dienste gehören in
 * einen eigenen Auftrag. Die Nutzlast trägt nur IDs, keine Eloquent-Modelle: Laravel lädt sie vor der Middleware, also ohne Kontext, und
 * fände nichts. Auch `failed()` läuft ohne Kontext.
 *
 *     public function __construct(public string $organizationId) {}
 *
 *     public function middleware(): array { return [new OrganizationJob]; }
 *
 * @experimental
 */
final class OrganizationJob
{
    /** @param  Closure(object): mixed  $next */
    public function handle(object $job, Closure $next): mixed
    {
        $id = get_object_vars($job)['organizationId'] ?? OrganizationContext::current();
        if (! is_string($id)) {
            throw new InvalidArgumentException('Datenbankkontext: '.$job::class.' trägt keine organizationId und wurde ohne Organisation eingereiht.');
        }

        return RowSecurity::run($id, fn (): mixed => $next($job));
    }
}
