<?php

namespace EduKSX\Core\Federation;

use LogicException;
use SensitiveParameter;

/**
 * Ergebnis einer Anmeldung über den Anbieter ohne lokales Konto ({@see Federation::receive()}, #514).
 *
 * - `passkey`: Der Anbieter belegt eine Anmeldung mit Passkey ({@see ProviderFactor::passkey()}).
 * - `authenticatedAt`: Zeitpunkt der Anmeldung beim Anbieter (`auth_time`), nie in der Zukunft; 0 ohne Angabe.
 * - `confirmed`: Die Anfrage war eine Bestätigung (`stepUp`); `auth_time` liegt dann belegt nach ihrem Start.
 * - `claims`: geprüfte Claims, nur beim Anbieter der Art `ident`; sonst leer.
 * - `idToken`: nur für die spätere Abmeldung beim Anbieter ({@see TokenClient::endSession()}). Wer es aufbewahrt, verschlüsselt es.
 *
 * Nie als Ganzes speichern oder protokollieren: nicht serialisierbar, ohne Inhalte in `var_dump`/`print_r`.
 *
 * @experimental
 */
final readonly class ProviderLogin
{
    /** @param  array<string, mixed>  $claims */
    public function __construct(
        public Identity $identity,
        public bool $passkey,
        public int $authenticatedAt,
        public bool $confirmed,
        #[SensitiveParameter] public array $claims,
        #[SensitiveParameter] public string $idToken,
    ) {}

    /** @return array<string, bool|int|string> */
    public function __debugInfo(): array
    {
        return ['identity' => '***', 'passkey' => $this->passkey, 'authenticatedAt' => $this->authenticatedAt, 'confirmed' => $this->confirmed, 'claims' => '***', 'idToken' => '***'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('ProviderLogin wird nie gespeichert.');
    }

    /** @param  array<mixed>  $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('ProviderLogin wird nie gespeichert.');
    }
}
