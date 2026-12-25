<?php

namespace EduKSX\Core\Access;

use InvalidArgumentException;

/**
 * Typen der Geltungsbereiche (docs/KONZEPT-ROLLEN.md «Geltungsbereiche und Bedingungen», E34, Etappe 2a, #148).
 *
 * Ein Geltungsbereich schränkt nur ein (R21). «Enthält» legt die Hierarchie fest: Eine Zuweisung auf einen Standort
 * gilt auch für dessen Klassen, Gruppen und Kurse. Alle übrigen Typen sind eigene Dimensionen. Ob eine konkrete
 * Klasse zu einem konkreten Standort gehört, sagt die angemeldete Quelle der Geltungsbereiche (E35), nicht diese
 * Liste; sie nennt nur, zwischen welchen Typen ein «enthält» überhaupt möglich ist.
 *
 * @experimental
 */
final class ScopeTypes
{
    /**
     * Schlüssel → [Bezeichnung, enthält (direkt), gilt je Schuljahr].
     *
     * @var array<string, array{0: string, 1: list<string>, 2: bool}>
     */
    private const TYPES = [
        'organization' => ['Organisation', ['site', 'unit', 'class', 'group', 'course'], false],
        'site' => ['Standort', ['class', 'group', 'course'], false],
        'unit' => ['Einheit', [], false],
        'level' => ['Stufe', [], false],
        'class' => ['Klasse', [], true],
        'group' => ['Gruppe', [], true],
        'subject' => ['Fach', [], false],
        'course' => ['Kurs', [], true],
        'module' => ['Modul', [], false],
        'pupil' => ['Einzelne Lernende', [], false],
        'relation' => ['Beziehung', [], false],
        'self' => ['Selbst', [], false],
        'transition' => ['Übertritt', ['transition_class'], false],
        'sending_organization' => ['Abgebende Schulgemeinde', ['transition_class'], false],
        'transition_class' => ['Klasse im Übertritt', [], false],
        'transition_case' => ['Einzelner Schulwechsel', [], false],
    ];

    /** Typen, die nie in einem Token stehen, nur als serverseitig auflösbarer Verweis (E45). */
    public const NEVER_IN_TOKEN = ['pupil', 'relation'];

    /**
     * Typen, deren Wert keine Seite der Rechteverwaltung zeigt oder zur Wahl stellt: Verweise auf ein einzelnes Kind. Der
     * Schulwechsel (`transition_case`) steht als zufällige Kennung im Token, ist aber ein Pseudonym (KONZEPT-IDENT UT7, F123).
     */
    public const HIDDEN = [...self::NEVER_IN_TOKEN, 'transition_case'];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public static function has(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    public static function label(string $type): string
    {
        return self::definition($type)[0];
    }

    /** Kann ein Geltungsbereich des Typs `$outer` einen des Typs `$inner` enthalten? Ein Typ enthält sich nicht selbst. */
    public static function contains(string $outer, string $inner): bool
    {
        self::definition($inner);

        return in_array($inner, self::definition($outer)[1], true);
    }

    /**
     * Typen, die ein Geltungsbereich dieses Typs enthalten kann.
     *
     * @return list<string>
     */
    public static function contained(string $type): array
    {
        return self::definition($type)[1];
    }

    /** Wechselt die ID mit dem Schuljahr (Klasse, Gruppe, Kurs)? Solche Zuweisungen enden spätestens am 31. Juli (E35). */
    public static function perSchoolYear(string $type): bool
    {
        return self::definition($type)[2];
    }

    /** Darf ein Geltungsbereich dieses Typs im Claim eines Tokens stehen (E45)? */
    public static function allowedInToken(string $type): bool
    {
        self::definition($type);

        return ! in_array($type, self::NEVER_IN_TOKEN, true);
    }

    /** @return array{0: string, 1: list<string>, 2: bool} */
    private static function definition(string $type): array
    {
        return self::TYPES[$type] ?? throw new InvalidArgumentException("Unbekannter Geltungsbereich «{$type}» (E34).");
    }
}
