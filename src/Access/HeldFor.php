<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Wartefrist der zweiten Person (Architektur KONZEPT-ROLLEN §8h MX22; #485): Gilt eine Zuweisung seit mindestens n Tagen?
 * Bekannt ist nur der Tag, höchstens {@see WINDOW} Tage zurück. Gezählt werden volle Tage danach, damit die Frist nie zu früh
 * erfüllt ist. Fehlt der Tag oder liegt er in der Zukunft: nein.
 *
 * @internal
 */
final class HeldFor
{
    /** So weit zurück nennt Ident den Tag höchstens; wer länger dabei ist, steht mit dem Grenztag im Token. */
    public const WINDOW = 30;

    public static function days(?DateTimeImmutable $validFrom, int $days, ?DateTimeInterface $now = null): bool
    {
        if ($days < 1 || $days >= self::WINDOW) {
            throw new InvalidArgumentException('Wartefrist: 1 bis '.(self::WINDOW - 1).' Tage.');
        }

        return $validFrom !== null && ($now ?? new DateTimeImmutable) >= $validFrom->modify('+'.($days + 1).' days');
    }

    /**
     * @param  list<ClaimEntry|PlatformEntry>  $entries
     */
    public static function decision(array $entries, AccessDecision $decision, int $days, ?DateTimeInterface $now): bool
    {
        $held = false;
        foreach ($entries as $entry) {
            foreach ($decision->allowed ? $decision->paths : [] as $path) {
                $held = (self::days($entry->validFrom, $days, $now) && $path['assignment'] === $entry->assignment && $path['role'] === $entry->role) || $held;
            }
        }

        return $held;
    }

    /** Tag aus dem Claim (Schema: `JJJJ-MM-TT`, UTC); null, wenn er fehlt oder kein Datum ist. */
    public static function parse(mixed $day): ?DateTimeImmutable
    {
        $date = is_string($day) ? DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC')) : false;

        return $date !== false && $date->format('Y-m-d') === $day ? $date : null;
    }

    /** Tag für den lokalen Claim, gleich begrenzt wie der von Ident. */
    public static function day(DateTimeImmutable $since, DateTimeImmutable $now): string
    {
        $utc = new DateTimeZone('UTC');

        return max($since->setTimezone($utc)->format('Y-m-d'), $now->setTimezone($utc)->modify('-'.self::WINDOW.' days')->format('Y-m-d'));
    }
}
