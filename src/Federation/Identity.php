<?php

namespace EduKSX\Core\Federation;

/**
 * Geprüfte Identität nach der Anmeldung (docs/PLAN-OIDC-CLIENT-2026-12.md §2). Mehr bleibt vom ID-Token nicht: alle
 * übrigen Claims werden nach der Prüfung verworfen (Auflage P2), das Token selbst wird nie gespeichert (P3).
 *
 * - `issuer`, `subject`: Schlüssel der Verknüpfung (KONZEPT-ANMELDUNG §4)
 * - `acr`, `amr`: zählen nur als zweiter Faktor, wenn der Anbieter dafür freigegeben ist (Provider::$secondFactor)
 * - `sid`: Sitzung beim Anbieter, für das Abmelden
 * - `tenantId`, `objectId`: nur bei Entra (`tid`, `oid`)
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
    ) {}
}
