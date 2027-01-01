<?php

namespace EduKSX\Core\Ai;

use Normalizer;

/**
 * Anzeichen für Personendaten in einem Text (KW11 g; Core #576): E-Mail-Adresse, Telefon- und AHV-Nummer, Anrede, Titel
 * oder Funktion mit Name. Lieber zu streng. Ein Hinweis, keine Garantie: Namen ohne Anrede und in Kleinschreibung erkennt die Prüfung nicht;
 * ohne Treffer bleibt das Modul verantwortlich. {@see ModelCall} prüft damit jeden Aufruf; abschalten lässt sich das nicht.
 *
 * @experimental
 */
final class PersonalHints
{
    /** Geprüft wird der vereinheitlichte Text ({@see variants()}): gewöhnliche Leerzeichen, Bindestriche und Umlaute. */
    private const PATTERNS = [
        // E-Mail-Adresse, auch umschrieben: «(at)», «[punkt]»
        '/[\p{L}\p{N}._%+-]+\s?(?:@|[(\[]\s?(?:at|ät)\s?[)\]])\s?[\p{L}\p{N}-]+(?:(?:\.|\s?[(\[]\s?(?:punkt|dot|point)\s?[)\]]\s?)[\p{L}\p{N}-]+)+/iu',
        // Telefon: Schweiz in jeder Gruppierung, danach international
        '/(?<![\d.])(?:\(?(?:\+41|0041)\)?\s?(?:\(0\))?\s?|\(?0)[1-9]\d\)?(?:[\s.\/-]{0,3}\d){7}(?!\d)/u',
        '/(?<![\d.])(?:\+|00)[1-9]\d{0,2}(?:[\s.\/()-]{0,3}\d){7,12}(?!\d)/u',
        // AHV-Nummer
        '/(?<!\d)756[.\s-]?\d{4}[.\s-]?\d{4}[.\s-]?\d{2}(?!\d)/u',
        // Anrede oder Titel mit Name, auch mit Abkürzungen («Dr. phil.») und Namenszusatz («von») dazwischen
        '/(?<!\p{L})(?:Frau|FRAU|Herrn?|HERRN?|Fr\.|Hr\.|Hrn\.|Familie|Fam\.|Dr\.|Prof\.|Mme|Mlle|Madame|Monsieur|Signora|Signor|Mrs?\.?|Ms\.?)\s+(?:\p{L}+\.\s*)*(?:(?:von|vom|van|de|di|da|zu|zur)\s+)*\p{Lu}[\p{L}\'’-]+/u',
        // Funktion oder Bezug mit Vor- und Nachname
        '/(?<!\p{L})(?:(?:Schulleit|Lehr|Klassenlehr|Präsident|Rektor|Leit|Sekretär|Beauftragt|Schül)(?:er|erin|in|e|en|person)?|Lernende[rn]?|Mutter|Vater|Eltern|Kind|Tochter|Sohn)\s+\p{Lu}\p{Ll}+\s+\p{Lu}\p{Ll}+/u',
        // Geburtsdatum
        '/(?<!\p{L})(?:geb\.|geboren(?:\s+am)?|Geburtsdatum:?|Geburtstag:?)\s*\d{1,2}\.\s?(?:\d{1,2}\.|\p{L}+)\s?\d{2,4}/iu',
    ];

    public static function in(#[\SensitiveParameter] string $text): bool
    {
        foreach (self::variants($text) as $variant) {
            if ($variant === null) {
                return true;   // ungültiges UTF-8 lässt sich nicht prüfen
            }
            foreach (self::PATTERNS as $pattern) {
                if (preg_match($pattern, $variant) !== 0) {   // auch false (Fehler des Musters) gilt als Treffer
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Der Text vereinheitlicht und dazu ohne die Schreibweise von JSON, HTML und Webadressen und ohne Auszeichnung: Sie
     * verdecken sonst ein Muster, das Modell liest aber darüber hinweg.
     *
     * @return list<string|null>
     */
    private static function variants(#[\SensitiveParameter] string $text): array
    {
        $plain = self::plain($text);
        if ($plain === null) {
            return [null];
        }
        $decoded = (string) preg_replace_callback('/\\\\(?:u([0-9a-f]{4})|[nrt])/i', fn (array $m): string => isset($m[1]) ? (string) mb_chr((int) hexdec($m[1])) : ' ', $plain);
        $decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = rawurldecode($decoded);
        $decoded = self::plain(mb_check_encoding($url, 'UTF-8') ? $url : $decoded) ?? $plain;

        return array_values(array_unique([$plain, $decoded, (string) preg_replace('/[*_~`"«»„“”‹›]+/u', '', $decoded)]));
    }

    /** Gleiche Form für gleich gelesene Zeichen; null bei ungültigem UTF-8. */
    private static function plain(#[\SensitiveParameter] string $text): ?string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? Normalizer::normalize($text, Normalizer::FORM_KC) : false;

        return $text === false ? null : preg_replace(['/\p{Cf}+/u', '/[\p{Pd}\x{2212}]/u', '/\p{Zs}/u'], ['', '-', ' '], $text);
    }
}
