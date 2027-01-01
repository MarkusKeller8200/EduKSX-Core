<?php

namespace EduKSX\Core\Fetch;

/**
 * Ergebnis eines sicheren Abrufs ({@see SafeFetch::get()}).
 *
 * @experimental
 */
final readonly class FetchedPage
{
    public function __construct(
        /** Adresse nach allen Weiterleitungen */
        public string $url,
        public int $status,
        public string $contentType,
        #[\SensitiveParameter] public string $body,
    ) {}
}
