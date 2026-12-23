<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optionale Ergänzung zum `AccountResolver` (KONZEPT-ANMELDUNG §4a, VK4 d; #500): Eine Identität war irrtümlich mit dem falschen Konto
 * verknüpft, die Kontoverwaltung nennt das richtige. Ohne diese Schnittstelle weist `Access\LinkManagement::releaseTo()` ab.
 *
 * @experimental
 */
interface RedirectsLinks
{
    /**
     * Darf `$target` anstelle von `$previous` verknüpft werden? Verbindlich nur wahr, wenn beide zur selben Organisation gehören und
     * `$target` aktiv, nicht gesperrt und nicht in Löschung ist. Rechte, Zuweisungen und Einträge gehen nie über. Der Core ruft das bei der
     * Freigabe, bei der Zustimmung und beim Verknüpfen auf.
     */
    public function mayRedirectLink(Authenticatable $previous, Authenticatable $target): bool;
}
