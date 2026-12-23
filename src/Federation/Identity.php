<?php

namespace EduKSX\Core\Federation;

/**
 * Geprüfte Identität nach der Anmeldung (docs/PLAN-OIDC-CLIENT-2026-12.md §2). Mehr bleibt vom ID-Token nicht: alle
 * übrigen Claims werden nach der Prüfung verworfen (Auflage P2), das Token selbst wird nie gespeichert (P3).
 *
 * - `issuer`, `subject`: Schlüssel der Verknüpfung (KONZEPT-ANMELDUNG §4)
 * - `providerFactor`: Der Anbieter belegt einen zweiten Faktor und ist dafür freigegeben ({@see ProviderFactor}); nur
 *   dieses Ergebnis, nie die Rohwerte von `acr`/`amr` (Auflage R6, #353)
 * - `freshFactor`: Anmeldung beim Anbieter für eine frische Bestätigung (`max_age`), `auth_time` liegt nach dem Start
 *   dieser Anmeldung ({@see IdTokenVerifier::verifyWithProfile()}); nur zusammen mit `providerFactor` eine Bestätigung
 * - `sid`: Sitzung beim Anbieter, für das Abmelden
 * - `tenantId`, `objectId`: nur bei Entra (`tid`, `oid`)
 * - `organizationId`: Zielorganisation des Tokens (`eduksx_roles.organization_id`), nur beim Anbieter für Ident (#232);
 *   nur im Speicher, nie als UUID in der Sitzung (Auflage Q7 aus #184; die Modulliste hält nur ihren Hash)
 * - `issuedAt`: `iat` des ID-Tokens, für den Vergleich mit einer Abmeldung beim Anbieter (#415)
 *
 * @experimental
 */
final readonly class Identity
{
    public function __construct(
        public string $provider,
        public string $issuer,
        public string $subject,
        public bool $providerFactor = false,
        public bool $freshFactor = false,
        public ?string $sid = null,
        public ?string $tenantId = null,
        public ?string $objectId = null,
        public ?string $organizationId = null,
        public ?int $issuedAt = null,
    ) {}

    /** Dieselbe Person ohne Organisation, für Installationen «nur Anmeldung» (#487). */
    public function withoutOrganization(): self
    {
        return new self($this->provider, $this->issuer, $this->subject, $this->providerFactor, $this->freshFactor, $this->sid, $this->tenantId, $this->objectId, null, $this->issuedAt);
    }
}
