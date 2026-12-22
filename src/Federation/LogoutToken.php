<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;

/**
 * Geprüftes Logout-Token (OpenID Connect Back-Channel Logout 1.0 §2.4 und §2.6; #415). Die Signatur prüft
 * {@see SignedToken}; danach gilt hier: `typ` fehlt, ist `JWT` oder `logout+jwt`; `iss` genau der eingerichtete
 * Aussteller; `aud` enthält die Client-ID; `iat`, `exp` und `jti` Pflicht, Laufzeit höchstens zwei Stunden; `events` enthält das Ereignis der Norm als
 * Objekt; `nonce` ist verboten (sonst wäre ein ID-Token verwendbar); `sub`, `sid` oder beide.
 *
 * Dass jedes Token nur einmal wirkt, prüft {@see FederatedSessions::receive()}.
 *
 * @experimental
 */
final readonly class LogoutToken
{
    public const EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /** Längste Laufzeit; so lange bleibt `jti` höchstens gespeichert. */
    public const MAX_LIFETIME = 7200;

    private const TYPES = ['jwt', 'logout+jwt', 'application/logout+jwt'];

    private function __construct(
        public string $id,
        public ?string $subject,
        public ?string $sid,
        public int $issuedAt,
        public int $expiresAt,
    ) {}

    public static function verify(Provider $provider, #[\SensitiveParameter] string $token): self
    {
        $verified = SignedToken::verify($provider, $token);
        $claims = $verified->claims;
        if (($claims['iss'] ?? null) !== $provider->issuer) {
            throw FederationFailed::because('issuer');
        }
        if (! in_array($provider->clientId, $verified->audiences(), true)) {
            throw FederationFailed::because('audience');
        }
        $events = $claims['events'] ?? null;
        if (($verified->type !== null && ! in_array($verified->type, self::TYPES, true))
            || ! is_array($events) || ! is_array($events[self::EVENT] ?? null)
            || array_key_exists('nonce', $claims)) {
            throw FederationFailed::because('token_type');
        }
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        $id = $verified->text('jti');
        $subject = $verified->text('sub');
        $sid = $verified->text('sid');
        if (! is_numeric($issuedAt) || ! is_numeric($expiresAt) || $id === null || ($subject === null && $sid === null)
            // vorhanden, aber unbrauchbar: nicht still auf die andere Angabe ausweichen
            || (isset($claims['sub']) && $subject === null) || (isset($claims['sid']) && $sid === null)
            || (int) $expiresAt - (int) $issuedAt > self::MAX_LIFETIME) {
            throw FederationFailed::because('claims');
        }
        if ((int) $issuedAt > CarbonImmutable::now()->getTimestamp() + IdTokenVerifier::leeway()) {
            throw FederationFailed::because('not_yet_valid');
        }

        return new self($id, $subject, $sid, (int) $issuedAt, (int) $expiresAt);
    }
}
