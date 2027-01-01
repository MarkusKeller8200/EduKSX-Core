<?php

namespace EduKSX\Core\Ai;

use RuntimeException;

/**
 * Einheitlicher Fehler des Bausteins «KI-Aufrufe» (EduKSX-Architektur KONZEPT-CORE 4.3a, KW11; Core #576). Der Text ist fest
 * und darf in der Oberfläche erscheinen. Er enthält nie Prompt, Antwort, Schlüssel, Adresse oder den Fehlertext des
 * Anbieters; auch die auslösende Ausnahme hängt nie daran, weil sie sonst über das Fehlerprotokoll sichtbar würde (KW11 h).
 *
 * @experimental
 */
final class AiException extends RuntimeException
{
    public const PERSONAL_DATA = 'personal_data';

    public const PROVIDER_INCOMPLETE = 'provider_incomplete';

    public const PACKAGE_MISSING = 'package_missing';

    public const ADDRESS = 'address_refused';

    public const TOO_LARGE = 'too_large';

    public const UNREACHABLE = 'unreachable';

    public const KEY = 'key_refused';

    public const CREDIT = 'credit_missing';

    public const MODEL = 'model_unknown';

    public const LIMIT = 'limit_reached';

    public const OUTAGE = 'provider_outage';

    public const REJECTED = 'request_rejected';

    public const REFUSED = 'model_refused';

    public const INCOMPLETE = 'answer_incomplete';

    public const FORMAT = 'answer_invalid';

    public const UNEXPECTED = 'unexpected';

    private const TEXTS = [
        self::PERSONAL_DATA => 'Der Text enthält Anzeichen für Personendaten und geht darum an keinen KI-Dienst.',
        self::PROVIDER_INCOMPLETE => 'Der KI-Anbieter ist nicht vollständig eingerichtet (Vertrag, Datenstandort, kein Training, Löschfrist).',
        self::PACKAGE_MISSING => 'Für diesen KI-Anbieter fehlt ein Paket auf dem Server (anthropic-ai/sdk).',
        self::ADDRESS => 'Diese Adresse darf der Server nicht aufrufen.',
        self::TOO_LARGE => 'Der Inhalt ist zu gross.',
        self::UNREACHABLE => 'Die Gegenstelle antwortet nicht. Bitte später nochmals versuchen.',
        self::KEY => 'Der Anbieter lehnt den Schlüssel ab. Bitte Schlüssel und Berechtigung prüfen.',
        self::CREDIT => 'Beim Anbieter fehlt Guthaben.',
        self::MODEL => 'Der Anbieter kennt dieses Modell nicht.',
        self::LIMIT => 'Beim Anbieter ist die Begrenzung erreicht. Bitte später nochmals versuchen.',
        self::OUTAGE => 'Beim Anbieter ist eine Störung. Bitte später nochmals versuchen.',
        self::REJECTED => 'Der Anbieter hat die Anfrage abgelehnt. Vielleicht passt das Modell nicht.',
        self::REFUSED => 'Das Modell beantwortet diese Frage nicht.',
        self::INCOMPLETE => 'Die Antwort ist unvollständig. Bitte die Frage enger stellen.',
        self::FORMAT => 'Das Modell hat nicht im verlangten Format geantwortet.',
        self::UNEXPECTED => 'Der Anbieter hat unerwartet geantwortet. Bitte nochmals versuchen.',
    ];

    /** @param  string  $reason  eine der Konstanten */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::TEXTS[$reason] ?? self::TEXTS[self::UNEXPECTED]);
    }

    /** Fehler zu einem HTTP-Status des Anbieters. */
    public static function forStatus(int $status): self
    {
        return new self(match (true) {
            in_array($status, [401, 403], true) => self::KEY,
            $status === 402 => self::CREDIT,
            $status === 404 => self::MODEL,
            $status === 413 => self::TOO_LARGE,
            $status === 429 => self::LIMIT,
            $status >= 500 => self::OUTAGE,
            default => self::REJECTED,
        });
    }
}
