<?php

namespace EduKSX\Core\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;
use Symfony\Component\Mime\Email;

/**
 * Signatur je Verbindung (#90): als Text oder HTML an jede Mail angehängt. HTML wird bereinigt (nur einfache
 * Auszeichnung, keine Skripte, keine Bilder, Links nur http(s) und mailto); die Textfassung entsteht automatisch.
 * Setzt die Verbindung eine Antwortadresse und die Mail keine, gilt die der Verbindung.
 *
 * @experimental
 */
final class Signature
{
    /** Erlaubte Elemente; alle anderen werden entfernt (Inhalt bleibt, ausser bei SKIP). */
    private const ALLOWED = ['p', 'br', 'b', 'strong', 'i', 'em', 'u', 'a', 'span', 'div', 'ul', 'ol', 'li', 'small', 'hr'];

    /** Elemente, die samt Inhalt entfernt werden. */
    private const SKIP = ['script', 'style', 'iframe', 'object', 'embed', 'img', 'svg', 'math', 'form', 'input', 'button', 'link', 'meta', 'head', 'title', 'template', 'noscript'];

    /** HTML bereinigen. */
    public static function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="eduksx-signature">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('eduksx-signature');
        if (! $root instanceof DOMElement) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES);
        }
        self::clean($root);
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return trim($out);
    }

    /** Textfassung einer HTML-Signatur. */
    public static function toText(string $html): string
    {
        $text = (string) preg_replace('/<\s*br\s*\/?>/i', "\n", $html);
        $text = (string) preg_replace('/<\/(p|div|li|ul|ol)>/i', "\n", $text);
        $text = (string) preg_replace('/<a\s[^>]*href="(?:mailto:)?([^"]+)"[^>]*>(.*?)<\/a>/is', '$2 ($1)', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace("/[ \t]+/", ' ', $text);
        $text = (string) preg_replace("/ *\n */", "\n", $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** Signatur und Antwortadresse der Verbindung an eine Mail anhängen. */
    public static function apply(Email $email, MailConnection $connection): void
    {
        if ($connection->reply_to !== null && $connection->reply_to !== '' && $email->getReplyTo() === []) {
            $email->replyTo($connection->reply_to);
        }
        $signature = (string) ($connection->signature ?? '');
        if ($signature === '' || $email->getHeaders()->has('X-EduKSX-Signature')) {
            return;
        }
        $email->getHeaders()->addTextHeader('X-EduKSX-Signature', 'added');
        if ($connection->signature_format === 'html') {
            $html = self::sanitize($signature);
            $text = self::toText($html);
        } else {
            $text = $signature;
            $html = nl2br(htmlspecialchars($signature, ENT_QUOTES), false);
        }

        $body = $email->getTextBody();
        if (is_string($body)) {
            $email->text(rtrim($body)."\n\n-- \n".$text."\n", $email->getTextCharset() ?? 'utf-8');
        }
        $htmlBody = $email->getHtmlBody();
        if (is_string($htmlBody)) {
            $block = '<div class="eduksx-signature" style="margin-top:16px">-- <br>'.$html.'</div>';
            $position = stripos($htmlBody, '</body>');
            $htmlBody = $position === false ? $htmlBody.$block : substr($htmlBody, 0, $position).$block.substr($htmlBody, $position);
            $email->html($htmlBody, $email->getHtmlCharset() ?? 'utf-8');
        }
        if ($body === null && $htmlBody === null) {
            $email->text("-- \n".$text."\n");
        }
    }

    private static function clean(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::SKIP, true)) {
                $node->removeChild($child);

                continue;
            }
            self::clean($child);
            if (! in_array($tag, self::ALLOWED, true)) {
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            $href = $tag === 'a' ? trim($child->getAttribute('href')) : '';
            foreach (iterator_to_array($child->attributes ?? []) as $attribute) {
                $child->removeAttribute($attribute->nodeName);
            }
            if ($tag === 'a' && preg_match('/^(https?:\/\/|mailto:)[^\s"<>]+$/i', $href) === 1) {
                $child->setAttribute('href', $href);
            }
        }
    }
}
