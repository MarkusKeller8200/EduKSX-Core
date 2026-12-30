<?php

namespace EduKSX\Core\Access;

/**
 * Eine Zuweisung oder ein Antrag, wie die Rechteverwaltung sie zeigt.
 *
 * Verweise auf einzelne Lernende oder Beziehungen ({@see ScopeTypes::HIDDEN}) stehen nie mit ihrem Wert in `$scopes`, sondern
 * mit {@see self::NOT_SHOWN}; ebenso Werte, die die Person in diesem Zustand nicht zu sehen braucht.
 *
 * @experimental
 */
final readonly class AssignmentEntry
{
    public const NOT_SHOWN = '*';

    /** Zustände: `requested`, `effective`, `not_yet_valid`, `assignment_locked`, `account_locked`, `role_locked`, `source_not_effective`, `dormant`, `expired`, `revoked`. */
    public const STATUSES = [
        'requested', 'effective', 'not_yet_valid', 'assignment_locked', 'account_locked', 'role_locked', 'source_not_effective', 'dormant', 'expired', 'revoked',
    ];

    /**
     * @param  string  $id  ID des Eintrags in der Umsetzung (UUID); steht in der Adresse des Schritts
     * @param  string  $version  Stand des Eintrags; der nächste Schritt gibt ihn zurück (GV7)
     * @param  string  $account  Stabile Referenz des Kontos
     * @param  string|null  $role  Schlüssel der Funktionsrolle
     * @param  array<string, string>  $scopes  Typ → Wert oder {@see self::NOT_SHOWN}
     * @param  string|null  $validUntil  Ende, ISO 8601 in UTC
     * @param  string  $status  Einer aus {@see self::STATUSES}
     * @param  list<AssignmentStep>  $steps  Schritte, die diese Person jetzt an diesem Eintrag tun kann (GV2)
     * @param  string|null  $name  Name der Person, freiwillig (GV4). Nur zum Anzeigen: Der Core schreibt ihn nirgends hin
     * @param  array{reason: string, since: string}|null  $dormant  Grund und Beginn, wenn die Zuweisung ruht
     */
    public function __construct(
        public string $id,
        public string $version,
        public string $account,
        public ?string $role,
        public array $scopes,
        public ?string $validUntil,
        public string $status,
        public array $steps,
        public bool $sensitive = false,
        public ?string $name = null,
        public ?array $dormant = null,
    ) {}

    public function offers(AssignmentStep $step): bool
    {
        return in_array($step, $this->steps, true);
    }
}
