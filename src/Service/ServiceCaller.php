<?php

namespace EduKSX\Core\Service;

/**
 * Wer die API aufruft: ein Servicekonto des Moduls oder ein Dienst mit Zugriffstoken von Ident (#417). Die Middleware
 * `eduksx.service-token` legt ihn bei beiden Arten unter dem Anfrage-Attribut {@see ATTRIBUTE} ab; `service_token`
 * (ServiceAccountToken) gibt es weiterhin nur bei Servicekonten.
 *
 * @experimental
 */
final readonly class ServiceCaller
{
    public const ATTRIBUTE = 'service_caller';

    public const ACCOUNT = 'account';

    public const IDENT = 'ident';

    /**
     * @param  self::ACCOUNT|self::IDENT  $kind
     * @param  string  $id  ID des Servicekontos bzw. Kennung des Dienstes bei Ident (`sub`)
     * @param  list<string>  $scopes  heutige Scopes des Moduls
     * @param  string|null  $organizationId  Organisation, für die der Aufrufer gilt (Feld des Servicekontos bzw. geprüfter
     *                                       Claim von Ident). Null heisst «keine genannt», nie «alle»: Endpunkte mit Daten
     *                                       einer Organisation weisen null ab oder regeln den Fall ausdrücklich
     */
    public function __construct(public string $kind, public string $id, public array $scopes, public ?string $organizationId = null) {}

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
