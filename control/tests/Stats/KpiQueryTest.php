<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\Aggregator;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\StatsFilter;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/** Werte aus der Tabelle in StatsFixtures. */
final class KpiQueryTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2027-01-15 12:00:00');
        $this->station = $this->createStation('visador');
        $this->seedSessions($this->station);
    }

    public function testTotalsOfOneDay(): void
    {
        $totals = $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02'));
        self::assertSame(3, $totals['sessions']);
        self::assertSame(8460, $totals['listening_seconds']);
        self::assertSame(2.4, $totals['listening_hours']);
        self::assertSame(2115, $totals['average_duration_seconds'], '8460 Sekunden in den vier Sitzungen des Tages: A lief von gestern weiter');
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

    /** Zwei Webseiten mit eingebettetem Player (Issue 179): B hörte über die Zeitung, C und D über die Senderseite. */
    public function testSitesCountTheirSessions(): void
    {
        $this->statsDb()->executeStatement("UPDATE stats_sessions SET site = 'zeitung.test' WHERE listener_key LIKE 'b%'");
        $this->statsDb()->executeStatement("UPDATE stats_sessions SET site = 'visador.test' WHERE started_at >= '2026-12-01 10:00:00+01'");
        $sites = $this->kpis()->rows($this->filter('2026-12-01', '2026-12-02'), 'site');
        self::assertSame(['visador.test', 'zeitung.test', ''], array_column($sites, 'site'));
        self::assertSame([2, 1, 0], array_column($sites, 'sessions'), 'E zählt nicht, A begann am 30.11.');
        self::assertSame([5460, 1800, 1200], array_column($sites, 'listening_seconds'));

        $web = $this->kpis()->rows($this->filter('2026-12-01', '2026-12-02', channel: 'web'), 'site');
        self::assertSame(['visador.test', ''], array_column($web, 'site'), 'Der Filter nach dem Weg gilt auch hier.');
    }

    /** Aus den Adressen bisheriger Sitzungen übernimmt die Migration den Namen der Webseite. */
    public function testMigrationFillsSitesOfStoredSessions(): void
    {
        $referers = ['a' => 'https://www.Visador.test/live?x=1', 'b' => 'http://zeitung.test:8080', 'c' => 'http://192.168.1.20/radio', 'd' => 'android-app://com.example/'];
        foreach ($referers as $listener => $referer) {
            $this->statsDb()->executeStatement('UPDATE stats_sessions SET referer = ?, site = NULL WHERE listener_key LIKE ?', [$referer, $listener.'%']);
        }
        require_once \dirname(__DIR__, 2).'/migrations/Version20261225000006.php';
        $this->statsDb()->executeStatement(\sprintf(\DoctrineMigrations\Version20261225000006::FILL, 'stats_sessions'));
        self::assertSame(
            ['a' => 'visador.test', 'b' => 'zeitung.test', 'c' => null, 'd' => null],
            $this->statsDb()->fetchAllKeyValue('SELECT DISTINCT left(listener_key, 1) AS listener, site FROM stats_sessions ORDER BY 1'),
        );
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

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    private function at(string $moment): void
    {
        Clock::set(new MockClock($moment, 'Europe/Berlin'));
    }

    private function aggregate(string $from, string $to): void
    {
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable($from), new \DateTimeImmutable($to));
        while ($aggregator->run() > 0) {
        }
    }

    /** Wer schon vorher zuhörte, bringt Hörzeit mit und muss deshalb auch beim Teilen mitzählen (Issue 204). */
    public function testAverageDurationStaysWithinTheSection(): void
    {
        $day = $this->filter('2026-12-01', '2026-12-02');
        $hours = array_column($this->kpis()->rows($day, 'hour'), 'average_duration_seconds');
        self::assertSame([1500, 1830, 1800], [$hours[0], $hours[10], $hours[11]], 'Um 11 Uhr begann niemand, C hört eine halbe Stunde weiter');
        self::assertNull($hours[5], 'Niemand hat gehört');
        self::assertLessThanOrEqual(3600, max($hours));

        $days = $this->kpis()->rows($this->filter('2026-11-30', '2026-12-02'), 'day');
        self::assertSame([600, 2115], array_column($days, 'average_duration_seconds'));
        self::assertSame(2265, $this->kpis()->totals($this->filter('2026-11-30', '2026-12-02'))['average_duration_seconds'], '9060 Sekunden in vier Sitzungen');

        $by = fn (string $group): array => array_column($this->kpis()->rows($day, $group), 'average_duration_seconds');
        self::assertSame([2220, 1800], $by('region'));
        self::assertSame([2220, 1800], $by('channel'));
        self::assertSame([2220, 1800], $by('stream'));
        self::assertSame([3300, 930], $by('player'));
        self::assertSame(2220, $this->kpis()->totals($this->filter('2026-12-01', '2026-12-02', channel: 'web'))['average_duration_seconds']);
    }

    /** Stundenwerte aus der Zeit vor dieser Rechnung bekommen die weiterlaufenden Sitzungen durch die Migration. */
    public function testMigrationFillsCarriedSessionsOfStoredHours(): void
    {
        $read = fn (): array => $this->statsDb()->fetchAllKeyValue(
            "SELECT to_char(hour AT TIME ZONE 'Europe/Berlin', 'DD HH24') || ' ' || channel, carried_sessions FROM stats_hourly ORDER BY 1",
        );
        $expected = $read();
        self::assertSame(['01 00 radiode' => 0, '01 00 web' => 1, '01 10 web' => 0, '01 11 web' => 1, '30 23 web' => 0], $expected);
        $this->statsDb()->executeStatement('UPDATE stats_hourly SET carried_sessions = 0');
        require_once \dirname(__DIR__, 2).'/migrations/Version20261224000002.php';
        $this->statsDb()->executeStatement(\DoctrineMigrations\Version20261224000002::FILL);
        self::assertSame($expected, $read());
    }

    /** Durchschnitte rechnen ab Beginn der Erfassung (30.11., 23 Uhr); davor bleibt alles leer (Issue 206). */
    public function testAveragesStartWithTheRecording(): void
    {
        $filter = $this->filter('2026-11-28', '2026-12-02');
        self::assertSame(round(9060 / (25 * 3600), 2), $this->kpis()->totals($filter)['average_concurrent']);
        $days = $this->kpis()->rows($filter, 'day');
        self::assertSame([null, null, 0.17, 0.1], array_column($days, 'average_concurrent'));
        self::assertSame([null, null, 1, 3], array_column($days, 'sessions'));
        self::assertSame([null, null, 600, 8460], array_column($days, 'listening_seconds'));
        self::assertSame([null, null, 1, 2], array_column($days, 'peak_concurrent'));

        $hours = $this->kpis()->rows($this->filter('2026-11-30', '2026-12-02'), 'hour');
        self::assertSame([null, null], [$hours[22]['sessions'], $hours[22]['average_concurrent']]);
        self::assertSame([1, 0.17], [$hours[23]['sessions'], $hours[23]['average_concurrent']]);
        self::assertSame([0, 0.0], [$hours[24 + 5]['sessions'], $hours[24 + 5]['average_concurrent']], '0 heißt: Niemand hat gehört');

        $grid = $this->kpis()->rows($filter, 'weekday');
        self::assertSame([null, null, null, null], [$grid[22]['sessions'], $grid[22]['listening_seconds'], $grid[22]['average_concurrent'], $grid[22]['peak_concurrent']], 'Montag, 22 Uhr');
        self::assertSame([1, 0.17], [$grid[23]['sessions'], $grid[23]['average_concurrent']], 'Montag, 23 Uhr');

        $before = $this->kpis()->totals($this->filter('2026-11-01', '2026-11-08'));
        self::assertNull($before['average_concurrent']);
        self::assertNull($before['peak_concurrent']);
    }

    public function testTheRunningHourCountsWithItsElapsedPart(): void
    {
        $this->at('2026-12-01 11:30:00');
        $filter = $this->filter('2026-12-01', '2026-12-02');
        self::assertSame(round(8460 / (11.5 * 3600), 2), $this->kpis()->totals($filter)['average_concurrent']);
        $hours = $this->kpis()->rows($filter, 'hour');
        self::assertSame(1.0, $hours[11]['average_concurrent'], 'C hört die ganze bisherige Stunde');
        self::assertNull($hours[12]['sessions'], 'Die Zukunft ist leer');
        $grid = $this->kpis()->rows($filter, 'weekday');
        self::assertSame([1.0, null], [$grid[24 + 11]['average_concurrent'], $grid[24 + 12]['average_concurrent']]);
    }

    /** Eine laufende Woche hat noch nicht alle Hörer und drückte das Mittel (Issue 205). */
    public function testRunningPeriodsStayOutOfTheListenerAverage(): void
    {
        foreach (['a' => '07', 'b' => '08', 'c' => '09', 'd' => '13'] as $listener => $day) {
            $this->session($this->station, $listener, "2026-12-$day 18:00:00", "2026-12-$day 19:00:00", 'mp3', 'web', 'Hamburg', 'VLC');
        }
        $this->session($this->station, 'a', '2026-12-14 18:00:00', '2026-12-14 19:00:00', 'mp3', 'web', 'Hamburg', 'VLC');
        $this->session($this->station, 'a', '2026-12-16 08:00:00', '2026-12-16 09:00:00', 'mp3', 'web', 'Hamburg', 'VLC');
        $this->session($this->station, 'b', '2026-12-16 08:00:00', '2026-12-16 09:00:00', 'mp3', 'web', 'Hamburg', 'VLC');
        $this->aggregate('2026-12-07 00:00:00', '2026-12-16 12:00:00');
        $this->at('2026-12-16 12:00:00');

        foreach ([null, 'web'] as $channel) {
            $all = $this->kpis()->totals($this->filter('2026-12-02', '2026-12-17', channel: $channel));
            self::assertSame(['day' => 1, 'week' => 4, 'month' => null], $all['listeners']);
            self::assertSame(['day' => false, 'week' => false, 'month' => false], $all['listeners_running']);

            // In den letzten Tagen begann nur die laufende Woche: Ihr Stand erscheint, gekennzeichnet als laufend.
            $recent = $this->kpis()->totals($this->filter('2026-12-10', '2026-12-17', channel: $channel));
            self::assertSame(['day' => 1, 'week' => 2, 'month' => null], $recent['listeners']);
            self::assertSame(['day' => false, 'week' => true, 'month' => false], $recent['listeners_running']);

            $today = $this->kpis()->totals($this->filter('2026-12-16', '2026-12-17', channel: $channel));
            self::assertSame([2, true], [$today['listeners']['day'], $today['listeners_running']['day']]);
        }

        // Ein Vergleichszeitraum endet zur selben Uhrzeit wie der laufende: Angebrochene Tage und Wochen darin gelten
        // ebenfalls als laufend, auch wenn sie längst vorbei sind.
        $cut = $this->filter('2026-12-10', '2026-12-17')->previous(new \DateTimeImmutable('2026-12-16 12:00:00'));
        self::assertSame(['2026-12-03 00:00', '2026-12-09 12:00'], [$cut->from->format('Y-m-d H:i'), $cut->to->format('Y-m-d H:i')]);
        $before = $this->kpis()->totals($cut);
        self::assertSame(1, $before['listeners']['day'], 'Der 7. und der 8.; der halbe 9. zählt nicht mit');
        self::assertTrue($before['listeners_running']['week']);
    }

    private function kpis(): KpiQuery
    {
        return $this->service(KpiQuery::class);
    }
}
