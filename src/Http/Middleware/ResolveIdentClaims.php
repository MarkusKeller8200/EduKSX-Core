<?php

namespace EduKSX\Core\Http\Middleware;

use Closure;
use EduKSX\Core\Federation\IdentClaims;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Claims von EduKSX-Ident je Anfrage an die Zugriffsprüfung (#221, Alias `eduksx.ident-claims`): erneuert bei Bedarf
 * und legt `RoleClaim`/`PlatformClaim` in die Anfrage ({@see IdentClaims}). Im Modul nach `StartSession`, in der Gruppe
 * `web`: `$middleware->web(append: [\EduKSX\Core\Http\Middleware\ResolveIdentClaims::class])`, dazu
 * `AccessGates::registerFromRequest()`. Ohne Anmeldung über Ident ändert sich nichts.
 *
 * @experimental
 */
final class ResolveIdentClaims
{
    public function handle(Request $request, Closure $next): Response
    {
        IdentClaims::resolve($request);

        return $next($request);
    }
}
