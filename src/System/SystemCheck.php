<?php

namespace EduKSX\Core\System;

use InvalidArgumentException;

/**
 * Eine Zeile der Systemseite (#93): Bereich, Prüfung, Status und Hinweis. Der Hinweis ist ein fester Text für
 * Administrator:innen und nennt nie ein Geheimnis, eine Personenangabe oder einen Ausnahmetext. Nennt er einen eingestellten Wert,
 * steht in `publicHint` dieselbe Aussage ohne den Wert für die gemeinsame Seite «Systemzustand» ({@see SystemOverview::page()}, #603).
 *
 * @experimental
 */
final class SystemCheck
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    public const STATUSES = [self::OK, self::WARNING, self::ERROR];

    public function __construct(
        public readonly string $area,
        public readonly string $name,
        public readonly string $status,
        public readonly string $hint = '',
        public readonly ?string $publicHint = null,
    ) {
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException("Unbekannter Status «{$status}». Erlaubt: ".implode(', ', self::STATUSES));
        }
    }

    public static function ok(string $area, string $name, string $hint = ''): self
    {
        return new self($area, $name, self::OK, $hint);
    }

    public static function warning(string $area, string $name, string $hint, ?string $publicHint = null): self
    {
        return new self($area, $name, self::WARNING, $hint, $publicHint);
    }

    public static function error(string $area, string $name, string $hint, ?string $publicHint = null): self
    {
        return new self($area, $name, self::ERROR, $hint, $publicHint);
    }

    /** @return array{area: string, name: string, status: string, hint: string} */
    public function toArray(): array
    {
        return ['area' => $this->area, 'name' => $this->name, 'status' => $this->status, 'hint' => $this->hint];
    }
}
