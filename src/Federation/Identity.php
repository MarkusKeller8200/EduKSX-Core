<?php

namespace EduKSX\Core\Federation;

/**
 * Geprüfte Identität nach der Anmeldung (docs/PLAN-OIDC-CLIENT-2026-12.md §2). Mehr bleibt vom ID-Token nicht: alle
 * übrigen Claims werden nach der Prüfung verworfen (Auflage P2), das Token selbst wird nie gespeichert (P3).
 *
 * - `issuer`, `subject`: Schlüssel der Verknüpfung (KONZEPT-ANMELDUNG §4)
 * - `acr`, `amr`: nur gesetzt, wenn der Anbieter als zweiter Faktor freigegeben ist (Provider::$secondFactor)
 * - `sid`: Sitzung beim Anbieter, für das Abmelden
 * - `tenantId`, `objectId`: nur bei Entra (`tid`, `oid`)
 * - `organizationId`: Zielorganisation des Tokens (`eduksx_roles.organization_id`), nur beim Anbieter für Ident (#232);
 *   nur im Speicher, nie als UUID in der Sitzung (Auflage Q7 aus #184; die Modulliste hält nur ihren Hash)
 *
 * @experimental
 */
final readonly class Identity
{
    /** @param  list<string>  $amr */
    public function __construct(
        public string $provider,
        public string $issuer,
        public string $subject,
        public ?string $acr = null,
        public array $amr = [],
        public ?string $sid = null,
        public ?string $tenantId = null,
        public ?string $objectId = null,
        public ?string $organizationId = null,
    ) {}
}
