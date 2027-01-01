<?php

namespace EduKSX\Core\Data;

use DateTimeInterface;
use JsonSerializable;
use Throwable;
use UnitEnum;

/**
 * Maskiert Personendaten und Geheimnisse (KONZEPT-PROTOKOLLIERUNG §6, API-Standard C7; #126): Werte unter bekannten
 * Feldnamen ganz, in Texten bekannte Muster (E-Mail, Telefonnummer, AHV-Nummer, IBAN, Bearer-Token, JWT). Grundbaustein
 * für Protokolle (Logging), Sicherheitsprotokoll (Security) und Protokollpaket (Platform). Module protokollieren IDs,
 * keine Namen oder Inhalte – die Maskierung ist das Sicherheitsnetz. Weitere Feldnamen:
 * config('eduksx.logging.mask_keys').
 *
 * @api
 */
final class Masking
{
    public const MASK = '[maskiert]';

    /** So tief werden verschachtelte Felder und Objekte maskiert; darunter steht kein Inhalt mehr. */
    private const MAX_DEPTH = 10;

    /** So viele Objekte werden je Aufruf höchstens umgewandelt; danach steht nur noch die Klasse. */
    private const MAX_OBJECTS = 1000;

    /** So viele Zeichen vom Text einer Ausnahme stehen höchstens da, solange befristetes Debug läuft. */
    private const MAX_EXCEPTION_TEXT = 300;

    /** Feldnamen (Kleinschreibung, ohne _ und -), deren Wert immer maskiert wird. Die Quell-Adresse bleibt (API C7). */
    private const KEYS = [
        'email', 'mail', 'name', 'firstname', 'lastname', 'displayname', 'username', 'phone', 'mobile', 'telefon',
        'address', 'adresse', 'street', 'birthdate', 'dateofbirth', 'geburtsdatum', 'ahv', 'iban', 'password',
        'passwort', 'secret', 'token', 'accesstoken', 'refreshtoken', 'apikey', 'authorization', 'cookie', 'body',
        'clientsecret', 'otp', 'totp',
    ];

    /** @var array<string, string> Muster → Ersatz */
    private const PATTERNS = [
        // Bearer-Token und JWT
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i' => 'Bearer '.self::MASK,
        '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/' => self::MASK,
        // E-Mail
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => self::MASK,
        // AHV-Nummer (756.xxxx.xxxx.xx)
        '/\b756[.\s]?\d{4}[.\s]?\d{4}[.\s]?\d{2}\b/' => self::MASK,
        // IBAN (CH und andere)
        '/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){3,7}(?:\s?[A-Z0-9]{1,4})?\b/' => self::MASK,
        // Telefonnummern (international oder 0xx xxx xx xx)
        '/(?<![\w.-])(?:\+|00)\d{2}[\s.\/-]?\d{2,3}(?:[\s.\/-]?\d{2,4}){2,3}\b/' => self::MASK,
        '/(?<![\w.-])0\d{2}[\s.\/-]\d{3}[\s.\/-]\d{2}[\s.\/-]\d{2}\b/' => self::MASK,
    ];

    /** @var list<string> */
    private array $keys;

    /** @var array<int, true> Objekte auf dem Weg zum aktuellen Wert (Kreise) */
    private array $path = [];

    private int $objects = 0;

    private bool $exceptionText = false;

    /** @param  list<string>  $extraKeys */
    public function __construct(array $extraKeys = [])
    {
        $this->keys = array_values(array_unique(array_merge(self::KEYS, array_map(self::normalize(...), $extraKeys))));
    }

    /** Mit den zusätzlichen Feldnamen aus config('eduksx.logging.mask_keys'). */
    public static function fromConfig(): self
    {
        return new self(array_values(array_map('strval', (array) config('eduksx.logging.mask_keys', []))));
    }

    public static function text(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  bool  $exceptionText  Text von Ausnahmen maskiert und gekürzt aufnehmen; nur solange befristetes Debug läuft (#649)
     * @return array<array-key, mixed>
     */
    public function array(array $data, bool $exceptionText = false): array
    {
        $this->path = [];
        $this->objects = 0;
        $this->exceptionText = $exceptionText;

        return $this->walk($data, 0);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [self::MASK];
        }
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(self::normalize($key), $this->keys, true) && $value !== null && $value !== '') {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->walk($value, $depth + 1);
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
            } elseif (is_object($value)) {
                $data[$key] = $this->object($value, $depth);
            }
        }

        return $data;
    }

    /**
     * Objekte im Kontext (#458, #649): Von Ausnahmen bleiben Klasse, Code, Datei und Zeile, auch von den vorangehenden. Ihr Text fehlt,
     * denn er kann Namen enthalten (z. B. die Werte einer Datenbankabfrage), und die erkennt kein Muster. Zeitpunkte und Enums bleiben, was sich in Felder umwandeln lässt, wird so maskiert; sonst steht nur die
     * Klasse, denn der Text eines Objekts kann alles enthalten (z. B. eine ganze HTTP-Anfrage).
     */
    private function object(object $value, int $depth): mixed
    {
        if ($value instanceof DateTimeInterface || $value instanceof UnitEnum) {
            return $value;
        }
        $id = spl_object_id($value);
        if ($depth >= self::MAX_DEPTH || isset($this->path[$id]) || ++$this->objects > self::MAX_OBJECTS) {
            return '['.$value::class.']';
        }
        $this->path[$id] = true;
        try {
            return $this->convert($value, $depth);
        } finally {
            unset($this->path[$id]);
        }
    }

    private function convert(object $value, int $depth): mixed
    {
        if ($value instanceof Throwable) {
            $previous = $value->getPrevious();

            return ['class' => $value::class]
                + ($this->exceptionText ? ['message' => self::excerpt($value->getMessage())] : [])
                + ['code' => is_int($value->getCode()) ? $value->getCode() : self::text((string) $value->getCode()), 'file' => $value->getFile().':'.$value->getLine()]
                + ($previous !== null ? ['previous' => $this->object($previous, $depth + 1)] : []);
        }
        try {
            $plain = $value instanceof JsonSerializable ? $value->jsonSerialize() : null;
        } catch (Throwable) {
            $plain = null;
        }

        return match (true) {
            is_array($plain) => $this->walk($plain, $depth + 1),
            is_string($plain) => self::text($plain),
            is_int($plain), is_float($plain), is_bool($plain) => $plain,
            default => '['.$value::class.']',
        };
    }

    /** Zuerst maskieren, dann kürzen: Sonst bliebe ein angeschnittenes Muster stehen. */
    private static function excerpt(string $text): string
    {
        $text = self::text(trim((string) preg_replace('/\s+/', ' ', $text)));

        return mb_strlen($text) > self::MAX_EXCEPTION_TEXT ? mb_substr($text, 0, self::MAX_EXCEPTION_TEXT).'…' : $text;
    }

    private static function normalize(string $key): string
    {
        return str_replace(['_', '-', ' '], '', strtolower($key));
    }
}
