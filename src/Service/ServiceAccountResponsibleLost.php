<?php

namespace EduKSX\Core\Service;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die verantwortliche Person eines Servicekontos hat keinen wirksamen Zugang mehr (MX15, #442). Das Modul meldet es der
 * Rechteverwaltung: zuerst mit dem Ende der Frist, danach bei der Sperre (`$suspended`). Kommt je Stufe einmal. Ist die
 * Prüfung ausgeschaltet, meldet der Core nur ein gelöschtes Konto, ohne Frist (#398). Nur
 * IDs, keine Namen.
 *
 * @experimental
 */
final class ServiceAccountResponsibleLost
{
    use Dispatchable;

    /** @param  string|null  $until  Ende der Frist (`Y-m-d\TH:i:s\Z`); null bei der Sperre und ohne Prüfung */
    public function __construct(
        public readonly string $serviceAccountId,
        public readonly ?string $organizationId,
        public readonly bool $suspended,
        public readonly ?string $until = null,
    ) {}
}
