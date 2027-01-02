<?php

namespace EduKSX\Core\Pdf;

/**
 * Gelesenes PDF, immer vollständig: Überschreitet es eine Grenze, gibt es keines ({@see PdfUnreadable}).
 *
 * @experimental
 */
final readonly class PdfDocument
{
    /**
     * @param  non-empty-list<PdfPage>  $pages
     * @param  int  $minimum  Zeichen, ab denen eine Seite als lesbar gilt (`eduksx.pdf.min_characters`)
     */
    public function __construct(public array $pages, private int $minimum) {}

    public function text(): string
    {
        return trim(implode("\n\n", array_filter(array_map(fn (PdfPage $page): string => $page->text, $this->pages), fn (string $text): bool => $text !== '')));
    }

    /**
     * Seiten mit zu wenig Text: leer, nur ein Bild oder eingescannt.
     *
     * @return list<int> Seitenzahlen ab 1
     */
    public function pagesWithoutText(): array
    {
        return array_values(array_map(fn (PdfPage $page): int => $page->number, array_filter($this->pages, fn (PdfPage $page): bool => $page->characters() < $this->minimum)));
    }

    /** Eingescannt: Mehr als die Hälfte der Seiten enthält zu wenig Text. Texterkennung ist Sache des Moduls. */
    public function isScan(): bool
    {
        return count($this->pagesWithoutText()) * 2 > count($this->pages);
    }
}
