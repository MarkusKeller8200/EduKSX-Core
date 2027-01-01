<?php

namespace EduKSX\Core\Disclosure;

/**
 * Für wen und in welcher Fassung die Auskunft entsteht (#658). Erhalten die Auswahl und die Prüfungen eines {@see DisclosureSection}.
 *
 * @experimental
 */
final readonly class DisclosureSubject
{
    /**
     * @param  string  $account  Kennung des Kontos im Modul
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @param  string|null  $organizationId  Organisation der laufenden Auswahl; null: ohne Einschränkung (nur in der Fassung für die Person)
     * @param  bool  $ambiguous  Das Konto war oder ist mit mehreren Personen verknüpft
     */
    public function __construct(
        public string $account,
        public array $subjects = [],
        public bool $administration = false,
        public ?string $organizationId = null,
        public bool $ambiguous = false,
    ) {}

    /** @return list<string> alle Angaben, unter denen dieses Konto geführt wird */
    public function ids(): array
    {
        return array_values(array_unique([$this->account, ...$this->subjects]));
    }

    public function is(mixed $value): bool
    {
        return (is_string($value) || is_int($value)) && in_array((string) $value, $this->ids(), true);
    }

    public function within(?string $organizationId): self
    {
        return new self($this->account, $this->subjects, $this->administration, $organizationId, $this->ambiguous);
    }
}
