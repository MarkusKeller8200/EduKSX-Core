<?php

namespace EduKSX\Core\Fetch;

use RuntimeException;

/**
 * Ein sicherer Abruf kam nicht zustande ({@see SafeFetch}, #652). Der Text ist fest und darf in der Oberfläche erscheinen; er
 * nennt nie Adresse, Name oder Inhalt, und die auslösende Ausnahme hängt nie daran.
 *
 * @experimental
 */
final class FetchRefused extends RuntimeException
{
    public const INVALID = 'address_invalid';

    public const INTERNAL = 'address_internal';

    public const UNKNOWN = 'name_unknown';

    public const REDIRECT = 'redirect_refused';

    public const TOO_LARGE = 'too_large';

    public const UNREACHABLE = 'unreachable';

    public const SETUP = 'setup';

    private const TEXTS = [
        self::INVALID => 'Bitte eine vollständige Adresse mit https angeben, ohne Anmeldename und ohne eigenen Port.',
        self::INTERNAL => 'Diese Adresse führt in ein internes Netz und ist nicht erlaubt. Ausnahmen gibt der Betrieb frei (EDUKSX_FETCH_INTERNAL_HOSTS).',
        self::UNKNOWN => 'Der Name in dieser Adresse lässt sich nicht auflösen. Bitte die Schreibweise prüfen.',
        self::REDIRECT => 'Diese Adresse leitet zu oft oder an ein nicht erlaubtes Ziel weiter.',
        self::TOO_LARGE => 'Der Inhalt ist zu gross.',
        self::UNREACHABLE => 'Die Gegenstelle antwortet nicht. Bitte später nochmals versuchen.',
        self::SETUP => 'Der Server ist für Abrufe nicht richtig eingerichtet (cURL oder EDUKSX_FETCH_PROXY).',
    ];

    /** @param  key-of<self::TEXTS>  $reason  eine der Konstanten */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::TEXTS[$reason]);
    }
}
