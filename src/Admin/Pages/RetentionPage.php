<?php

namespace EduKSX\Core\Admin\Pages;

use Carbon\CarbonImmutable;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Retention\RetentionRun;
use Illuminate\Http\Request;

/**
 * Seite «Löschfristen» (S6, E4-9, E4-10; #681) zu {@see RetentionRun}: je Art, wie viele Datensätze der eigenen Organisation fällig sind und
 * in 30 Tagen werden. Werte von 1 bis 4 stehen als «< 5». Es gibt keine Summe, aus der sie sich berechnen liessen. Das älteste Datum steht nur
 * als Monat und Jahr und nur ab 5 betroffenen Personen; ist deren Zahl unbekannt, fehlt es.
 *
 * @internal
 */
final class RetentionPage extends PageContent
{
    public const DAYS = 30;

    public const SMALLEST = 5;

    public function data(Request $request): array
    {
        $figures = RetentionRun::figures(self::DAYS, AdminPages::organization());

        return ['retention' => [
            'enabled' => RetentionRun::enabled(),
            'days' => self::DAYS,
            'items' => array_map(fn (array $row): array => [
                'category' => $row['category'], 'label' => $row['label'], 'deadline' => $row['deadline'], 'active' => $row['active'],
                'count' => self::shown($row['count']),
                'soon' => self::shown($row['soon']),
                'oldest_month' => $row['count'] >= self::SMALLEST && $row['persons'] !== null && $row['persons'] >= self::SMALLEST && $row['oldest'] !== null
                    ? CarbonImmutable::parse($row['oldest'])->format('Y-m') : null,
            ], $figures['rows']),
            // auch 0 als «< 5»: Der Wechsel von 0 verriete eine einzelne eingeschränkte Bearbeitung (B13)
            'waiting' => $figures['waiting'] < self::SMALLEST ? self::few() : $figures['waiting'],
            'complete' => $figures['failed'] === 0,
        ]];
    }

    private static function shown(int $count): int|string
    {
        return $count > 0 && $count < self::SMALLEST ? self::few() : $count;
    }

    private static function few(): string
    {
        return '< '.self::SMALLEST;
    }
}
