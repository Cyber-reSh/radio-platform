<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\Aggregator;
use App\Stats\Application\SessionBuilder;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;

final class AggregatorTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
    }

    public function testHoursSplitAtMidnightAndMonthAndAddUpToDuration(): void
    {
        $this->seedSessions($this->station);
        // Stunden in UTC: A liegt 22:50–23:20 UTC am 30.11.
        $hours = $this->statsDb()->fetchAllKeyValue(
            "SELECT to_char(hour AT TIME ZONE 'Europe/Berlin', 'YYYY-MM-DD HH24:MI'), sum(listening_seconds) FROM stats_hourly GROUP BY hour ORDER BY hour",
        );
        self::assertSame([
            '2026-11-30 23:00' => 600,
            '2026-12-01 00:00' => 3000,
            '2026-12-01 10:00' => 3660,
            '2026-12-01 11:00' => 1800,
        ], array_map('intval', $hours));
        self::assertSame(1800 + 1800 + 5400 + 60, (int) $this->statsDb()->fetchOne('SELECT sum(listening_seconds) FROM stats_hourly'), 'Jede Sekunde genau einmal');
        self::assertSame(4, (int) $this->statsDb()->fetchOne('SELECT sum(sessions) FROM stats_hourly'), 'Jede Sitzung genau einmal, in der Stunde ihres Beginns');
        self::assertSame(0, (int) $this->statsDb()->fetchOne('SELECT count(*) FROM stats_dirty_hours'));
    }

    public function testQuarterHoursHavePeakAndAverage(): void
    {
        $this->seedSessions($this->station);
        $quarters = $this->statsDb()->fetchAllAssociative(
            "SELECT to_char(quarter_start AT TIME ZONE 'Europe/Berlin', 'YYYY-MM-DD HH24:MI') AS q, peak_concurrent, avg_concurrent
               FROM stats_quarter_hours WHERE scope = '' ORDER BY quarter_start",
        );
        $byQuarter = array_column($quarters, null, 'q');
        // 00:00–00:15: A 900 s, B 600 s → 1500 / 900.
        self::assertSame(2, $byQuarter['2026-12-01 00:00']['peak_concurrent']);
        self::assertSame('1.67', $byQuarter['2026-12-01 00:00']['avg_concurrent']);
        // 10:15–10:30: C 900 s, D 60 s.
        self::assertSame(2, $byQuarter['2026-12-01 10:15']['peak_concurrent']);
        self::assertSame('1.07', $byQuarter['2026-12-01 10:15']['avg_concurrent']);
        self::assertSame(1, $byQuarter['2026-12-01 11:15']['peak_concurrent']);
        self::assertArrayNotHasKey('2026-12-01 11:30', $byQuarter, 'Leere Viertelstunden werden nicht gespeichert');

        $web = $this->statsDb()->fetchOne("SELECT max(peak_concurrent) FROM stats_quarter_hours WHERE scope = 'channel:web' AND quarter_start < '2026-12-01 01:00:00+01'");
        self::assertSame(1, $web, 'Auf dem Weg web hört um Mitternacht nur A');
    }

    public function testUniquesPerDayWeekAndMonth(): void
    {
        $this->seedSessions($this->station);
        $uniques = $this->statsDb()->fetchAllKeyValue("SELECT period_kind || ' ' || period_start, listeners FROM stats_uniques ORDER BY 1");
        self::assertSame([
            'day 2026-11-30' => 1,
            'day 2026-12-01' => 3,
            'month 2026-11-01' => 1,
            'month 2026-12-01' => 3,
            'week 2026-11-30' => 3,
        ], $uniques);
    }

    /** Mit Filter zählt die Statistik einzelne Hörer aus vorab gerechneten Werten je Stream, je Weg und für beides. */
    public function testUniquesPerStreamAndChannel(): void
    {
        $this->seedSessions($this->station);
        $mp3 = 'stream:'.$this->streamIdOf($this->station, 'mp3');
        $high = 'stream:'.$this->streamIdOf($this->station, 'aac-high');
        $read = fn (): array => $this->statsDb()->fetchAllKeyValue("SELECT scope, listeners FROM stats_filtered_uniques WHERE period_kind = 'day' AND period_start = '2026-12-01'");
        $expected = [$mp3 => 2, $high => 1, 'channel:web' => 2, 'channel:radiode' => 1, $mp3.' channel:web' => 2, $high.' channel:radiode' => 1];
        self::assertEquals($expected, $read());

        // Zählt eine Sitzung nicht mehr, verschwindet ihr Wert; der alte bleibt nicht stehen.
        $this->statsDb()->executeStatement("UPDATE stats_sessions SET counted = false WHERE channel = 'radiode'");
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-12-01 00:00:00'), new \DateTimeImmutable('2026-12-01 01:00:00'));
        while ($aggregator->run() > 0) {
        }
        self::assertEquals([$mp3 => 2, 'channel:web' => 2, $mp3.' channel:web' => 2], $read());
    }

    public function testRecomputingGivesTheSameValues(): void
    {
        $this->seedSessions($this->station);
        $before = $this->statsDb()->fetchAllAssociative('SELECT * FROM stats_hourly ORDER BY hour, stream_id, channel');
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-11-30 00:00:00'), new \DateTimeImmutable('2026-12-02 00:00:00'));
        while ($aggregator->run() > 0) {
        }
        self::assertSame($before, $this->statsDb()->fetchAllAssociative('SELECT * FROM stats_hourly ORDER BY hour, stream_id, channel'));
    }

    public function testBatchSizeFollowsSettings(): void
    {
        $this->service(SettingsRegistry::class)->set('stats.aggregate_batch_hours', 10, null);
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-12-01 00:00:00'), new \DateTimeImmutable('2026-12-01 23:00:00'));
        self::assertSame(24, (int) $this->statsDb()->fetchOne('SELECT count(*) FROM stats_dirty_hours'));
        self::assertSame(10, $aggregator->run());
        self::assertSame(14, (int) $this->statsDb()->fetchOne('SELECT count(*) FROM stats_dirty_hours'));
    }

    public function testSessionBuilderMarksTouchedHours(): void
    {
        $id = (int) $this->statsDb()->fetchOne(
            "INSERT INTO stats_connections (node, line_hash, station_id, stream_id, started_at, ended_at, listener_key, channel, created_at)
             VALUES ('origin', ?, ?, ?, '2026-12-01 09:50:00+01', '2026-12-01 11:05:00+01', ?, 'web', now()) RETURNING id",
            [str_repeat('1', 64), $this->station->id()->toRfc4122(), $this->streamIdOf($this->station, 'mp3'), str_repeat('e', 64)],
        );
        $this->service(SessionBuilder::class)->mergeAll([$id]);
        $hours = $this->statsDb()->fetchFirstColumn("SELECT to_char(hour AT TIME ZONE 'Europe/Berlin', 'HH24:MI') FROM stats_dirty_hours ORDER BY hour");
        self::assertSame(['09:00', '10:00', '11:00'], $hours);
    }

    public function testConcurrencyTreatsIntervalsAsHalfOpen(): void
    {
        self::assertSame([1, 1200], Aggregator::concurrency([[0, 600], [600, 1200]], 0, 1200), 'Gehen und Kommen in derselben Sekunde');
        self::assertSame([2, 901], Aggregator::concurrency([[0, 600], [599, 900]], 0, 900));
        self::assertSame([0, 0], Aggregator::concurrency([[0, 100]], 100, 200));
    }
}
