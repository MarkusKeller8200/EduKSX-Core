<?php

namespace EduKSX\Core\Pdf;

use RuntimeException;

/**
 * Ein PDF liess sich nicht lesen ({@see PdfText}, #650). Der Text ist fest und darf in der Oberfläche erscheinen; er nennt nie Dateinamen
 * oder Inhalt, und die Meldung des Programms hängt nie daran.
 *
 * @experimental
 */
final class PdfUnreadable extends RuntimeException
{
    public const MISSING = 'program_missing';

    public const NOT_PDF = 'not_pdf';

    public const DAMAGED = 'damaged';

    public const LOCKED = 'locked';

    public const TOO_LARGE = 'too_large';

    public const TOO_MANY_PAGES = 'too_many_pages';

    public const TOO_MUCH_TEXT = 'too_much_text';

    public const TIMEOUT = 'timeout';

    private const TEXTS = [
        self::MISSING => 'PDF-Dateien lassen sich auf diesem Server nicht lesen. Dem Betrieb fehlt das Programm pdftotext (Paket poppler-utils).',
        self::NOT_PDF => 'Diese Datei ist kein PDF.',
        self::DAMAGED => 'Dieses PDF ist beschädigt oder lässt sich nicht lesen. Bitte neu speichern und nochmals versuchen.',
        self::LOCKED => 'Dieses PDF ist geschützt. Bitte eine Fassung ohne Passwort verwenden.',
        self::TOO_LARGE => 'Dieses PDF ist zu gross.',
        self::TOO_MANY_PAGES => 'Dieses PDF hat zu viele Seiten.',
        self::TOO_MUCH_TEXT => 'Dieses PDF enthält zu viel Text.',
        self::TIMEOUT => 'Das Lesen dieses PDF dauert zu lange. Bitte die Datei aufteilen.',
    ];

    /** @param  key-of<self::TEXTS>  $reason  eine der Konstanten */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::TEXTS[$reason]);
    }
}
