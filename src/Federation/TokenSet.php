<?php

namespace EduKSX\Core\Federation;

use LogicException;

/**
 * Antwort des Token-Endpunkts, nur im Speicher (Core #232, Auflagen P3 und N3): das ID-Token zur Prüfung und, beim
 * Anbieter für Ident, das Access-Token für den einmaligen Abruf der Modulliste. Nie in Sitzung, Cache, Protokoll oder
 * Ausnahme: nicht serialisierbar, ohne Token in `var_dump`/`print_r`.
 *
 * @internal
 */
final class TokenSet
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $idToken,
        #[\SensitiveParameter] public readonly ?string $accessToken = null,
        #[\SensitiveParameter] public readonly ?string $refreshToken = null,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['idToken' => '***', 'accessToken' => $this->accessToken === null ? 'null' : '***', 'refreshToken' => $this->refreshToken === null ? 'null' : '***'];
    }

    public function __toString(): string
    {
        return 'TokenSet(***)';
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('TokenSet wird nie gespeichert.');
    }

    /** @param  array<mixed>  $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('TokenSet wird nie gespeichert.');
    }
}
