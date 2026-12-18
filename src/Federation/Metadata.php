<?php

namespace EduKSX\Core\Federation;

/**
 * Geprüfte Angaben aus der Discovery eines Anbieters (OpenID Connect Discovery 1.0 §3). Nur was der Ablauf braucht.
 *
 * @experimental
 */
final readonly class Metadata
{
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public ?string $endSessionEndpoint,
        public ?string $revocationEndpoint = null,
    ) {}

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'issuer' => $this->issuer,
            'authorization_endpoint' => $this->authorizationEndpoint,
            'token_endpoint' => $this->tokenEndpoint,
            'jwks_uri' => $this->jwksUri,
            'end_session_endpoint' => $this->endSessionEndpoint,
            'revocation_endpoint' => $this->revocationEndpoint,
        ];
    }
}
