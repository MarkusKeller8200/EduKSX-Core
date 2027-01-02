<?php

namespace EduKSX\Core\Pdf;

/**
 * Eine Seite: Text mit Zeilen und Absätzen in Lesereihenfolge, dazu auf Abruf die Wörter mit ihrer Lage ({@see lines()}).
 *
 * @experimental
 */
final readonly class PdfPage
{
    /**
     * @param  int  $number  ab 1
     * @param  float  $width  in Punkten
     * @param  float  $height  in Punkten
     * @param  string  $layout  Ausgabe von pdftotext zu dieser Seite; die Wörter entstehen erst auf Abruf, das spart viel Speicher
     */
    private function __construct(public int $number, public float $width, public float $height, public string $text, private string $layout) {}

    /** @internal für {@see PdfText} */
    public static function parse(int $number, string $layout): self
    {
        preg_match('/^width="([\d.]+)" height="([\d.]+)"/', $layout, $size);
        $blocks = array_map(fn (array $lines): string => implode("\n", array_map(fn (array $words): string => implode(' ', array_map(fn (PdfWord $word): string => $word->text, $words)), $lines)), self::blocks($layout));

        return new self($number, (float) ($size[1] ?? 0), (float) ($size[2] ?? 0), implode("\n\n", $blocks), $layout);
    }

    /** @return list<list<PdfWord>> Zeilen mit ihren Wörtern, in Lesereihenfolge */
    public function lines(): array
    {
        return array_merge(...self::blocks($this->layout));
    }

    /** @return list<PdfWord> */
    public function words(): array
    {
        return array_merge(...$this->lines());
    }

    /** Zeichen ohne Leerraum. */
    public function characters(): int
    {
        return mb_strlen((string) preg_replace('/\s+/u', '', $this->text));
    }

    /** @return list<non-empty-list<list<PdfWord>>> Absätze mit Zeilen, ohne leere */
    private static function blocks(string $layout): array
    {
        $blocks = [];
        foreach (array_slice(explode('<block ', $layout), 1) as $block) {
            $lines = array_values(array_filter(array_map(self::line(...), array_slice(explode('<line ', $block), 1)), fn (array $words): bool => $words !== []));
            if ($lines !== []) {
                $blocks[] = $lines;
            }
        }

        return $blocks;
    }

    /** @return list<PdfWord> */
    private static function line(string $line): array
    {
        preg_match_all('~<word xMin="(-?[\d.]+)" yMin="(-?[\d.]+)" xMax="(-?[\d.]+)" yMax="(-?[\d.]+)">([^<]*)</word>~', $line, $found, PREG_SET_ORDER);
        $words = [];
        foreach ($found as $word) {
            $text = trim((string) preg_replace('/[\p{Cc}]+/u', '', html_entity_decode(mb_scrub($word[5], 'UTF-8'), ENT_QUOTES | ENT_XML1, 'UTF-8')));
            if ($text !== '') {
                $words[] = new PdfWord($text, (float) $word[1], (float) $word[2], (float) $word[3], (float) $word[4]);
            }
        }

        return $words;
    }
}
