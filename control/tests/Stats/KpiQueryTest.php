<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\StatsFilter;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

/** Werte aus der Tabelle in StatsFixtures. */
final class KpiQueryTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->seedSessions($this->station);
    }

    public function testTotalsOfOneDay(): void
    {
        $totals = $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02'));
        self::assertSame(3, $totals['sessions']);
        self::assertSame(8460, $totals['listening_seconds']);
        self::assertSame(2.4, $totals['listening_hours']);
        self::assertSame(2820, $totals['average_duration_seconds']);
        self::assertSame(round(8460 / 86400, 2), $totals['average_concurrent']);
        self::assertSame(2, $totals['peak_concurrent']);
        self::assertSame(['day' => 3, 'week' => null, 'month' => 3], $totals['listeners'], 'Keine Woche beginnt am Dienstag, dem 01.12.');
    }

    public function testSessionAcrossMonthCountsOnceWithItsShares(): void
    {
        $november = $this->kpis()->totals($this->filter('2026-11-01', '2026-12-01'));
        $december = $this->kpis()->totals($this->filter('2026-12-01', '2027-01-01'));
        self::assertSame([1, 600], [$november['sessions'], $november['listening_seconds']]);
        self::assertSame([3, 8460], [$december['sessions'], $december['listening_seconds']]);
        $both = $this->kpis()->totals($this->filter('2026-11-30', '2026-12-02'));
        self::assertSame([4, 9060], [$both['sessions'], $both['listening_seconds']]);
        self::assertSame(3, $both['listeners']['week'], 'Die Woche ab Montag, 30.11.');
    }

    public function testFilterByChannelAndStream(): void
    {
        $web = $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02', channel: 'web'));
        self::assertSame([2, 6660, 2], [$web['sessions'], $web['listening_seconds'], $web['peak_concurrent']]);
        self::assertSame(2, $web['listeners']['day'], 'Live aus den Sitzungen: a und c');

        $aac = $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02', stream: 'aac-high'));
        self::assertSame([1, 1800, 1], [$aac['sessions'], $aac['listening_seconds'], $aac['peak_concurrent']]);

        $both = $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02', stream: 'mp3', channel: 'web'));
        self::assertSame(6660, $both['listening_seconds']);
        self::assertNull($both['peak_concurrent'], 'Für beide Filter zugleich gibt es keine Viertelstundenwerte');
    }

    public function testLiveUniquesMatchStoredUniques(): void
    {
        $stored = $this->kpis()->totals($this->filter('2026-11-30', '2026-12-02'))['listeners'];
        $live = $this->kpis()->totals($this->filter('2026-11-30', '2026-12-02', stream: 'mp3'))['listeners'];
        self::assertSame(['day' => 2, 'week' => 3, 'month' => 3], $stored, 'Tage: 1 (30.11.) und 3 (01.12.), im Schnitt 2');
        // Mit Filter mp3 fehlt b: 30.11. a, 01.12. a und c.
        self::assertSame(['day' => 2, 'week' => 2, 'month' => 2], $live);
    }

    public function testHourTimeline(): void
    {
        $rows = $this->kpis()->rows($this->filter('2026-12-01', '2026-12-02'), 'hour');
        self::assertCount(24, $rows);
        self::assertSame('2026-12-01T00:00:00+01:00', $rows[0]['period']);
        self::assertSame([1, 3000, 2], [$rows[0]['sessions'], $rows[0]['listening_seconds'], $rows[0]['peak_concurrent']]);
        self::assertSame([2, 3660, 2], [$rows[10]['sessions'], $rows[10]['listening_seconds'], $rows[10]['peak_concurrent']]);
        self::assertSame([0, 1800, 1], [$rows[11]['sessions'], $rows[11]['listening_seconds'], $rows[11]['peak_concurrent']]);
        self::assertSame([0, 0, 0], [$rows[5]['sessions'], $rows[5]['listening_seconds'], $rows[5]['peak_concurrent']]);
    }

    public function testDayTimelineAndWeekdayGrid(): void
    {
        $days = $this->kpis()->rows($this->filter('2026-11-30', '2026-12-02'), 'day');
        self::assertSame(['2026-11-30', '2026-12-01'], array_column($days, 'period'));
        self::assertSame([600, 8460], array_column($days, 'listening_seconds'));

        $grid = $this->kpis()->rows($this->filter('2026-11-30', '2026-12-02'), 'weekday');
        self::assertCount(7 * 24, $grid);
        $tuesdayMidnight = $grid[24];
        self::assertSame([2, 0, 3000], [$tuesdayMidnight['weekday'], $tuesdayMidnight['hour'], $tuesdayMidnight['listening_seconds']]);
        self::assertSame(round(3000 / 3600, 2), $tuesdayMidnight['average_concurrent']);
        self::assertNull($grid[48]['average_concurrent'], 'Mittwoch liegt nicht im Zeitraum');
    }

    public function testBreakdowns(): void
    {
        $filter = $this->filter('2026-12-01', '2026-12-02');
        $regions = $this->kpis()->rows($filter, 'region');
        self::assertSame(['Mecklenburg-Vorpommern', 'Schleswig-Holstein'], array_column($regions, 'region'));
        self::assertSame([6660, 1800], array_column($regions, 'listening_seconds'));
        self::assertSame([2, 1], array_column($regions, 'sessions'));
        self::assertSame([78.7, 21.3], array_column($regions, 'share_percent'));

        self::assertSame(['web', 'radiode'], array_column($this->kpis()->rows($filter, 'channel'), 'channel'));
        $streams = $this->kpis()->rows($filter, 'stream');
        self::assertSame(['mp3', 'aac-high'], array_column($streams, 'stream'));

        $players = $this->kpis()->rows($filter, 'player');
        self::assertSame(['VLC', 'Chrome'], array_column($players, 'player'));
        self::assertSame([6600, 1860], array_column($players, 'listening_seconds'));
        self::assertSame([1, 2], array_column($players, 'sessions'), 'A begann am 30.11.');
    }

    public function testPreviousPeriodAndYear(): void
    {
        $filter = $this->filter('2026-12-01', '2026-12-02');
        self::assertSame([1, 600], array_values(array_intersect_key($this->kpis()->totals($filter->previous()), ['sessions' => 0, 'listening_seconds' => 0])));
        self::assertSame(0, $this->kpis()->totals($filter->previousYear())['sessions']);
        self::assertSame('2025-12-01', $filter->previousYear()->from->format('Y-m-d'));
    }

    private function filter(string $from, string $to, ?string $stream = null, ?string $channel = null): StatsFilter
    {
        return new StatsFilter(
            $this->station->id()->toRfc4122(),
            new \DateTimeImmutable($from),
            new \DateTimeImmutable($to),
            $stream === null ? null : $this->streamIdOf($this->station, $stream),
            $channel,
        );
    }

    /**
     * Ein Vergleich zählt nur, wenn die Erfassung den Vergleichszeitraum weit genug abdeckt (Issue 80). Die Testdaten
     * beginnen am 30.11. um 23:50 Uhr: Der 30.11. ist nur ein Bruchstück.
     */
    public function testComparisonNeedsCoverageOfThePeriod(): void
    {
        $day = $this->filter('2026-12-01', '2026-12-02');
        self::assertEquals(new \DateTimeImmutable('2026-11-30 23:00:00'), $this->kpis()->recordedSince($this->station->id()->toRfc4122()));
        self::assertFalse($this->kpis()->covers($day->previous()), 'Vom 30.11. sind nur die letzten 10 Minuten erfasst.');
        self::assertFalse($this->kpis()->covers($day->previousYear()));
        self::assertTrue($this->kpis()->covers($day), 'Der 01.12. ist ganz erfasst.');

        // Vorgabe 90 %: Beginnt die Erfassung in den ersten 10 % des Zeitraums, gilt er als abgedeckt.
        $twelveDays = $this->filter('2026-11-30', '2026-12-12');
        self::assertTrue($this->kpis()->covers($twelveDays), '23 Stunden nach Beginn liegen in den ersten 10 % von 12 Tagen.');
        $fiveDays = $this->filter('2026-11-30', '2026-12-05');
        self::assertFalse($this->kpis()->covers($fiveDays));
        $this->service(SettingsRegistry::class)->set('stats.comparison_min_coverage_percent', 75, null);
        self::assertTrue($this->kpis()->covers($fiveDays), 'Mit 75 % reichen 23 Stunden Lücke bei 5 Tagen.');

        $other = $this->createStation('wismar', 'wismar.fm');
        self::assertNull($this->kpis()->recordedSince($other->id()->toRfc4122()));
        self::assertFalse($this->kpis()->covers(new StatsFilter($other->id()->toRfc4122(), new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-02'))));
    }

    private function kpis(): KpiQuery
    {
        return $this->service(KpiQuery::class);
    }
}
