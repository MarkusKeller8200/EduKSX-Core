<?php

namespace EduKSX\Core\Federation;

use InvalidArgumentException;

/**
 * Texte des Moduls für die Hinweisseite vor dem Anlegen eines Kontos (KONZEPT-ROLLEN GR6, #489): kurze Sätze in der Sprache
 * der Person, ohne HTML. Die Arten der Angaben nennt Core selbst, nie ihre Werte.
 *
 * @experimental
 */
final readonly class AccountNotice
{
    /**
     * @param  string  $purpose  wozu das Modul die Angaben braucht, auch die E-Mail-Adresse
     * @param  string  $visibleTo  wer sie sieht
     * @param  string  $retention  wie lange sie bleiben (GR8)
     * @param  string  $rights  wo die Person Auskunft und Löschung verlangt
     * @param  string  $correction  wo die Person falsche Angaben berichtigen lässt
     * @param  string  $privacyUrl  Datenschutzhinweis der Schule (`https://…` oder Pfad im Modul)
     */
    public function __construct(
        public string $purpose,
        public string $visibleTo,
        public string $retention,
        public string $rights,
        public string $correction,
        public string $privacyUrl,
    ) {
        foreach ([$purpose, $visibleTo, $retention, $rights, $correction] as $text) {
            if (trim($text) === '') {
                throw new InvalidArgumentException('Hinweis vor dem Anlegen eines Kontos: Es fehlt ein Text.');
            }
        }
        if (preg_match('~^(https://[^\s/]|/(?![/\\\\]))~', $privacyUrl) !== 1) {
            throw new InvalidArgumentException('Hinweis vor dem Anlegen eines Kontos: Der Datenschutzhinweis braucht eine Adresse mit https:// oder einen Pfad.');
        }
    }
}
