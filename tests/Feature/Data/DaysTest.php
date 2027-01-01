<?php

namespace EduKSX\Core\Tests\Feature\Data;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Data\Days;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Tag ↔ Zeitpunkt in der Zeitzone der Schule (#654). */
final class DaysTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> Tag, Beginn, Ende (exklusiv) in UTC */
    public static function days(): array
    {
        return ['Winter' => ['2027-01-31', '2027-01-30 23:00:00', '2027-01-31 23:00:00'], 'Sommer' => ['2027-07-31', '2027-07-30 22:00:00', '2027-07-31 22:00:00'],
            'Umstellung auf Sommerzeit' => ['2027-03-28', '2027-03-27 23:00:00', '2027-03-28 22:00:00'], 'Umstellung auf Winterzeit' => ['2027-10-31', '2027-10-30 22:00:00', '2027-10-31 23:00:00'],
            'Schalttag' => ['2028-02-29', '2028-02-28 23:00:00', '2028-02-29 23:00:00']];
    }

    #[DataProvider('days')]
    public function test_day_is_stored_in_utc_with_exclusive_end(string $day, string $from, string $until): void
    {
        CarbonImmutable::setTestNow('2026-12-01 10:00:00');
        $end = Days::until($day);
        $this->assertNotNull($end);
        $this->assertSame([$from, $until], [Days::from($day)->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
        $this->assertSame('UTC', $end->getTimezone()->getName());
        $this->assertSame([$day, $day, $day], [Days::of(Days::from($day)), Days::lastDay($end), Days::lastWholeDay($end)], 'hin und zurück');
    }

    public function test_today_means_from_now_on_and_until_local_midnight(): void
    {
        foreach (['2027-07-10 21:59:59' => ['2027-07-10', '2027-07-10 22:00:00'], '2027-07-10 22:00:00' => ['2027-07-11', '2027-07-11 22:00:00'],
            '2027-01-10 22:59:59' => ['2027-01-10', '2027-01-10 23:00:00'], '2027-01-10 23:00:00' => ['2027-01-11', '2027-01-11 23:00:00']] as $now => [$today, $end]) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($now, 'UTC')->addMicroseconds(500));
            $this->assertSame([$today, $now.'.000000', $now, $end], [Days::today(), Days::from($today)->format('Y-m-d H:i:s.u'), Days::from(null)->format('Y-m-d H:i:s'), Days::until($today)?->format('Y-m-d H:i:s')], $now);
        }
    }

    /** @return array<string, array{string, string, string}> Ende in UTC, letzter Tag, letzter ganzer Tag */
    public static function ends(): array
    {
        return ['Tagesende in UTC, Sommer' => ['2027-07-31 23:59:59', '2027-07-31', '2027-07-31'], 'Tagesende in UTC, Winter' => ['2027-01-31 23:59:59', '2027-01-31', '2027-01-31'],
            'Tagesende in Zürich' => ['2027-07-31 21:59:59', '2027-07-31', '2027-07-31'], 'Mittag' => ['2027-07-31 10:00:00', '2027-07-31', '2027-07-30'],
            'kurz nach Mitternacht' => ['2027-07-31 22:00:01', '2027-08-01', '2027-07-31']];
    }

    #[DataProvider('ends')]
    public function test_last_day_of_existing_ends(string $end, string $last, string $whole): void
    {
        $time = new DateTimeImmutable($end.' UTC');
        $this->assertSame([$last, $whole], [Days::lastDay($time), Days::lastWholeDay($time)]);
    }

    public function test_impossible_days_are_refused(): void
    {
        foreach (['2027-02-31', '2027-02-29', '2027-13-01', '31.02.2027', '2027-2-1', "2027-02-01\n", 'morgen'] as $day) {
            $this->assertFalse(Days::valid($day), $day);
            foreach ([fn () => Days::from($day), fn () => Days::until($day)] as $call) {
                try {
                    $call();
                    $this->fail($day.' müsste abgewiesen werden.');
                } catch (ProblemException $e) {
                    $this->assertSame([422, 'invalid_date'], [$e->status, $e->problemCode]);
                }
            }
        }
        $this->assertSame([null, null, null, null], [Days::until(null), Days::until(''), Days::lastDay(null), Days::of(null)]);
        $this->assertFalse(Days::valid(null));
    }

    /** #669: «von … bis und mit …» für Filter, auch am Tag der Zeitumstellung; heute beginnt um Mitternacht. */
    public function test_period_covers_whole_local_days(): void
    {
        $period = fn (?string $from, ?string $to): array => array_map(fn (\DateTimeInterface $time): string => $time->format('Y-m-d H:i:s e'), Days::period($from, $to));
        $this->assertSame(['from' => '2027-07-30 22:00:00 UTC', 'to' => '2027-07-31 21:59:59 UTC'], $period('2027-07-31', '2027-07-31'));
        $this->assertSame(['from' => '2027-01-14 23:00:00 UTC', 'to' => '2027-01-15 22:59:59 UTC'], $period('2027-01-15', '2027-01-15'));
        $this->assertSame(['from' => '2027-03-27 23:00:00 UTC', 'to' => '2027-03-28 21:59:59 UTC'], $period('2027-03-28', '2027-03-28'));
        $this->assertSame([], $period(null, ''));
        $this->assertStringContainsString('00:00:00', (Days::period(Days::today(), null)['from'] ?? null)?->setTimezone(Days::zone())->format('H:i:s') ?? '');
        $this->expectException(ProblemException::class);
        Days::period('2027-02-31', null);
    }

    public function test_zone_is_configurable_and_independent_of_the_application(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->assertSame('2027-07-31 22:00:00', Days::until('2027-07-31')?->format('Y-m-d H:i:s'));
        config(['eduksx.timezone' => 'UTC']);
        $this->assertSame('2027-08-01 00:00:00', Days::until('2027-07-31')?->format('Y-m-d H:i:s'));
        $this->assertSame('2027-07-31', Days::lastDay(Days::until('2027-07-31')));
        config(['eduksx.timezone' => '']);
        $this->assertSame('Europe/Zurich', Days::zone()->getName());
    }
}
