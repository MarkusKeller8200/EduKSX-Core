<?php

namespace EduKSX\Core\Pdf;

/**
 * Ein Wort mit seiner Lage auf der Seite, in Punkten (1/72 Zoll) ab der oberen linken Ecke.
 *
 * @experimental
 */
final readonly class PdfWord
{
    public function __construct(public string $text, public float $left, public float $top, public float $right, public float $bottom) {}
}
