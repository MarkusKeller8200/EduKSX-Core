<?php

namespace EduKSX\Core\Events;

use EduKSX\Core\Fetch\SafeFetch;
use SensitiveParameter;

/**
 * Empfänger ausgehender Ereignisse (#591). Welche es gibt und was sie erhalten, legt das Modul fest.
 *
 * @experimental
 */
final class EventRecipient
{
    /**
     * @param  string  $name  fester, kurzer Name ohne Personendaten, z. B. der Modulschlüssel; steht in der Tabelle und im Protokoll
     * @param  string  $url  Adresse des Empfangs (https)
     * @param  list<string>  $keys  Signaturschlüssel; zwei während eines Wechsels
     * @param  list<string>  $types  Arten, z. B. `registry.learner.updated` oder `registry.*`; leer = keine
     * @param  bool  $entered  Die Adresse hat jemand in der Oberfläche erfasst, nicht der Betrieb: Zugestellt wird nur über den sicheren
     *                         Abruf ({@see SafeFetch}, #652), also nicht ins interne Netz
     */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        #[SensitiveParameter] public readonly array $keys,
        public readonly array $types,
        public readonly bool $entered = false,
    ) {}

    public function accepts(string $type): bool
    {
        foreach ($this->types as $pattern) {
            if ($pattern === $type || (str_ends_with($pattern, '.*') && str_starts_with($type, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }

    /** Verschlüsselt erreichbar? Auf dem eigenen Rechner genügt http, nie im Betrieb. */
    public function reachable(bool $production): bool
    {
        $parts = parse_url($this->url);
        if (! is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https'
            || (! $production && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true));
    }

    /** @return array<string, mixed> ohne Schlüssel, falls jemand das Objekt ausgibt */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'types' => $this->types, 'keys' => count($this->keys)];
    }
}
