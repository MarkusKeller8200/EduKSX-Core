<?php

namespace EduKSX\Core\Accounts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Selbstregistrierung im Hintergrund (#354, RG7): Domäne, bestehendes Konto und offene Anfrage prüft erst dieser
 * Auftrag, damit Antwort und Antwortzeit für die anfragende Person in jedem Fall gleich sind. Verschlüsselt in der
 * Warteschlange (Adresse, Name). Ohne Warteschlange (`sync`) läuft er sofort, und die Antwortzeit kann sich
 * unterscheiden: im Betrieb eine echte Warteschlange verwenden.
 *
 * @internal
 */
final class ProcessRegistration implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function __construct(
        #[\SensitiveParameter] public readonly string $email,
        #[\SensitiveParameter] public readonly ?string $displayName,
        public readonly ?string $organizationId,
    ) {}

    public function handle(AccountRequests $requests): void
    {
        $requests->createRegistration($this->email, $this->displayName, $this->organizationId);
    }
}
