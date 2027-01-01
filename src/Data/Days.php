<?php

namespace EduKSX\Core\Data;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use EduKSX\Core\Problem\ProblemException;

/**
 * Tag ↔ Zeitpunkt in der Zeitzone der Schule (#654, `eduksx.timezone`, Vorgabe Europe/Zurich). Gespeichert wird in UTC, das
 * Ende exklusiv: «bis und mit 31.07.» endet am 01.08. um 00:00 Uhr Schweizer Zeit. In der Oberfläche heisst «bis» immer
 * «bis und mit»; {@see lastDay()} nennt diesen Tag.
 *
 *     $from = Days::from($request->input('gueltig_ab'));     // leer oder heute: ab sofort
 *     $until = Days::until($request->input('gueltig_bis'));   // leer: null
 *
 * @api
 */
final class Days
{
    public static function zone(): DateTimeZone
    {
        $zone = config('eduksx.timezone');

        return new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'Europe/Zurich');
    }

    public static function today(): string
    {
        return self::now()->setTimezone(self::zone())->format('Y-m-d');
    }

    /**
     * Beginn in UTC. Heute (oder kein Tag) heisst ab sofort, sonst ab Mitternacht in der Zeitzone der Schule.
     *
     * @throws ProblemException 422 `invalid_date`
     */
    public static function from(?string $day): DateTimeImmutable
    {
        return $day === null || $day === '' || $day === self::today() ? self::now()->toDateTimeImmutable() : self::utc(self::start($day));
    }

    /**
     * Ende in UTC, exklusiv: Der genannte Tag gilt noch ganz. Ohne Tag null.
     *
     * @throws ProblemException 422 `invalid_date`
     */
    public static function until(?string $day): ?DateTimeImmutable
    {
        return $day === null || $day === '' ? null : self::utc(self::start($day)->addDay());
    }

    /**
     * Zeitraum «von … bis und mit …» für einen Filter (#669): ganze Tage in der Zeitzone der Schule, als Zeitpunkte in UTC. Beide
     * Grenzen gehören dazu (`>=` und `<=`, auf die Sekunde). Anders als bei {@see from()} beginnt auch heute um Mitternacht.
     *
     *     $filter = Days::period($request->input('von'), $request->input('bis'));
     *
     * @return array{from?: DateTimeImmutable, to?: DateTimeImmutable} ohne Tag fehlt die Grenze
     *
     * @throws ProblemException 422 `invalid_date`
     */
    public static function period(?string $from, ?string $to): array
    {
        $period = [];
        if ($from !== null && $from !== '') {
            $period['from'] = self::utc(self::start($from));
        }
        if ($to !== null && $to !== '') {
            $period['to'] = self::utc(self::start($to)->addDay()->subSecond());
        }

        return $period;
    }

    /** Tag, an dem etwas begann. */
    public static function of(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : self::local($time)->format('Y-m-d');
    }

    /** Letzter Tag, an dem etwas gilt («bis und mit»). Ein Ende um 23:59:59 UTC ist das Tagesende aus der Zeit vor 0.21.0. */
    public static function lastDay(?DateTimeInterface $end): ?string
    {
        if ($end === null) {
            return null;
        }
        $utc = CarbonImmutable::instance($end)->utc();

        return $utc->format('H:i:s') === '23:59:59' ? $utc->format('Y-m-d') : self::of($utc->subSecond());
    }

    /** Letzter Tag, der bis zum Ende ganz gilt: um eine Frist zu übertragen, ohne sie je zu verlängern. */
    public static function lastWholeDay(DateTimeInterface $end): string
    {
        return self::local(CarbonImmutable::instance($end)->addSecond())->startOfDay()->subDay()->format('Y-m-d');
    }

    /** Ein Tag als JJJJ-MM-TT, den es gibt: der 31.02. nicht. */
    public static function valid(mixed $day): bool
    {
        return is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function start(string $day): CarbonImmutable
    {
        if (! self::valid($day)) {
            throw new ProblemException(422, 'invalid_date', 'Das Datum ist ungültig.');
        }

        return CarbonImmutable::parse($day.' 00:00:00', self::zone());
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }

    private static function local(DateTimeInterface $time): CarbonImmutable
    {
        return CarbonImmutable::instance($time)->setTimezone(self::zone());
    }

    private static function utc(CarbonImmutable $time): DateTimeImmutable
    {
        return $time->utc()->toDateTimeImmutable();
    }
}
