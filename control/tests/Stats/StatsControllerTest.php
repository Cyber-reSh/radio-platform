<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Accounts\Domain\Membership;
use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stats\Application\Aggregator;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class StatsControllerTest extends ApiTestCase
{
    use StatsFixtures;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
        $this->seedSessions($this->station);
    }

    public function testTeamSeesOwnStationOnly(): void
    {
        $this->createStation('luebeck', 'Radio Lübeck');
        $user = $this->createUser('team@example.org', operator: false);
        $this->addMember($user, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($user);

        $data = $this->json('GET', '/api/stations/visador/stats?from=2026-12-01&to=2026-12-01&group=channel');
        $this->assertStatus(200);
        self::assertIsArray($data);
        self::assertSame(3, $data['totals']['sessions']);
        self::assertNull($data['previous'], 'Der 30.11. ist nur ab 23:50 Uhr erfasst: kein Vergleich (Issue 80).');
        self::assertNull($data['previous_year']);
        self::assertSame('2026-11-30', $data['recorded_since']);
        self::assertSame(60, $data['definitions']['min_session_duration_seconds']);
        self::assertSame(['web', 'radiode'], array_column($data['rows'], 'channel'));

        $this->json('GET', '/api/stations/luebeck/stats?from=2026-12-01&to=2026-12-01');
        $this->assertStatus(404);
        $this->client->request('GET', '/api/stations/luebeck/stats.csv?from=2026-12-01&to=2026-12-01');
        $this->assertStatus(404);
    }

    public function testCsvUsesSemicolonAndGermanDecimal(): void
    {
        $this->login($this->createUser());
        $this->client->request('GET', '/api/stations/visador/stats.csv?from=2026-12-01&to=2026-12-01&group=region');
        $this->assertStatus(200);
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('statistik-visador-2026-12-01-2026-12-01-region.csv', (string) $response->headers->get('Content-Disposition'));
        $lines = explode("\r\n", trim((string) $response->getContent()));
        self::assertSame("\u{FEFF}Land;Region;Sitzungen;Hörstunden;Durchschnittliche Hördauer (Minuten);Anteil an den Hörstunden (%)", $lines[0]);
        // 6660 s = 1,85 h, verteilt auf A, C und D: 2220 s = 37 min.
        self::assertSame('DE;Mecklenburg-Vorpommern;2;1,85;37,0;78,7', $lines[1]);
        self::assertSame('DE;Schleswig-Holstein;1;0,50;30,0;21,3', $lines[2]);
    }

    public function testCsvNamesListenersWithoutSite(): void
    {
        $this->login($this->createUser());
        $this->client->request('GET', '/api/stations/visador/stats.csv?from=2026-12-01&to=2026-12-01&group=site');
        $this->assertStatus(200);
        $lines = explode("\r\n", trim((string) $this->client->getResponse()->getContent()));
        self::assertStringStartsWith("\u{FEFF}Webseite;Sitzungen;", $lines[0]);
        self::assertStringStartsWith('direkt oder unbekannt;3;', $lines[1]);
    }

    public function testCsvOfWeekdayGridNamesDays(): void
    {
        $this->login($this->createUser());
        $this->client->request('GET', '/api/stations/visador/stats.csv?from=2026-12-01&to=2026-12-01&group=weekday');
        $lines = explode("\r\n", trim((string) $this->client->getResponse()->getContent()));
        self::assertCount(1 + 7 * 24, $lines);
        self::assertSame('Dienstag;00:00;1;0,83;0,83;2', $lines[1 + 24]);
    }

    /** Bei gleichbleibenden Hörern zeigt der Vergleich um halb eins keine Veränderung (Issue 205). */
    public function testRunningPeriodsAreComparedUpToTheSameTime(): void
    {
        foreach (['2026-12-07', '2026-12-08'] as $day) {
            for ($hour = 0; $hour < ($day === '2026-12-08' ? 12 : 24); ++$hour) {
                $start = new \DateTimeImmutable(\sprintf('%s %02d:00:00', $day, $hour));
                $this->session($this->station, 'a', $start->format('Y-m-d H:i:s'), $start->modify('+30 minutes')->format('Y-m-d H:i:s'), 'mp3', 'web', 'Hamburg', 'VLC');
            }
        }
        $this->session($this->station, 'b', '2026-12-08 12:05:00', '2026-12-08 12:20:00', 'mp3', 'web', 'Hamburg', 'VLC');
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-08 13:00'));
        while ($aggregator->run() > 0) {
        }
        $this->login($this->createUser());
        try {
            Clock::set(new MockClock('2026-12-08 12:30:00', 'Europe/Berlin'));
            $today = $this->json('GET', '/api/stations/visador/stats?from=2026-12-08&to=2026-12-08');
            $this->assertStatus(200);
            self::assertSame('2026-12-08T12:00:00+01:00', $today['compared_until']);
            self::assertSame(13, $today['totals']['sessions'], 'Die Anzeige selbst reicht bis jetzt');
            self::assertSame([12, 12 * 1800], [$today['compared']['sessions'], $today['compared']['listening_seconds']]);
            self::assertSame([12, 12 * 1800], [$today['previous']['sessions'], $today['previous']['listening_seconds']]);

            $yesterday = $this->json('GET', '/api/stations/visador/stats?from=2026-12-07&to=2026-12-07');
            self::assertSame([null, null], [$yesterday['compared_until'], $yesterday['compared']], 'Ein abgeschlossener Tag wird ganz verglichen');
            self::assertSame(0, $yesterday['previous']['sessions']);

            // In der ersten Stunde eines Zeitraums gibt es noch nichts zu vergleichen.
            Clock::set(new MockClock('2026-12-08 00:20:00', 'Europe/Berlin'));
            $early = $this->json('GET', '/api/stations/visador/stats?from=2026-12-08&to=2026-12-08');
            self::assertSame([null, null, null], [$early['compared'], $early['previous'], $early['previous_year']]);
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /**
     * Wer gerade zuhört, steht noch nicht in der Statistik. Vom früheren Zeitraum zählen deshalb nur Sitzungen, die zur
     * selben Uhrzeit schon beendet waren; sonst zeigt der Vergleich bei gleichen Hörern ein Minus (Issue 218).
     */
    public function testComparisonLeavesOutSessionsThatWereStillRunningAtTheSameTime(): void
    {
        $day = function (string $date, bool $finished): void {
            foreach (['a', 'b'] as $listener) {
                $this->session($this->station, $listener, $date.' 09:00:00', $date.' 09:30:00', 'mp3', 'web', 'Hamburg', 'VLC');
            }
            // Zu Ende nach der letzten vollen Stunde, aber vor jetzt: zählt an beiden Tagen mit dem Teil bis 13 Uhr.
            $this->session($this->station, 'c', $date.' 12:30:00', $date.' 13:10:00', 'mp3', 'web', 'Hamburg', 'VLC');
            if ($finished) {
                foreach (['d', 'e', 'f'] as $listener) {
                    $this->session($this->station, $listener, $date.' 08:00:00', $date.' 18:00:00', 'mp3', 'web', 'Hamburg', 'VLC');
                }
                $this->session($this->station, 'g', $date.' 11:00:00', $date.' 19:00:00', 'mp3', 'app', 'Hamburg', 'VLC');
            }
        };
        $day('2026-12-07', true);
        $day('2026-12-08', false);
        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable('2026-12-07'), new \DateTimeImmutable('2026-12-08 14:00'));
        while ($aggregator->run() > 0) {
        }
        $this->login($this->createUser());
        $figures = static fn (array $t): array => array_intersect_key($t, array_flip(['sessions', 'listening_seconds', 'average_duration_seconds', 'average_concurrent', 'peak_concurrent']));
        try {
            Clock::set(new MockClock('2026-12-08 13:20:00', 'Europe/Berlin'));
            foreach (['', '&channel=web', '&stream=mp3'] as $filter) {
                $today = $this->json('GET', '/api/stations/visador/stats?from=2026-12-08&to=2026-12-08'.$filter);
                $this->assertStatus(200);
                self::assertSame([3, 2 * 1800 + 1800, 2], [$today['compared']['sessions'], $today['compared']['listening_seconds'], $today['compared']['peak_concurrent']], $filter);
                self::assertSame($figures($today['compared']), $figures($today['previous']), 'Gleiche Hörer, keine Veränderung '.$filter);
            }

            // Endet der frühere Tag ganz im Zeitraum, zählt er vollständig.
            $yesterday = $this->json('GET', '/api/stations/visador/stats?from=2026-12-07&to=2026-12-07')['totals'];
            self::assertSame([7, 5], [$yesterday['sessions'], $yesterday['peak_concurrent']]);
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /** Wochenraster und Aufschlüsselung brauchen nur ihre Zeilen; die Kennzahlen kommen einmal je Ansicht. */
    public function testRowsComeWithoutTotalsOnRequest(): void
    {
        $this->login($this->createUser());
        $path = '/api/stations/visador/stats?from=2026-12-01&to=2026-12-01&group=channel';
        $full = $this->json('GET', $path);
        $rows = $this->json('GET', $path.'&totals=0');
        $this->assertStatus(200);
        self::assertSame(['totals', 'compared_until', 'compared', 'previous', 'previous_year', 'recorded_since'], array_values(array_diff(array_keys($full), array_keys($rows))));
        self::assertNotSame([], $rows['rows']);
        self::assertSame($full['rows'], $rows['rows']);
        self::assertSame($full, $this->json('GET', $path.'&totals=1'));
    }

    public function testInvalidInputIsExplained(): void
    {
        $this->login($this->createUser());
        $cases = [
            '?from=2026-13-01' => 'kein gültiges Datum',
            '?from=2026-12-05&to=2026-12-01' => 'vor seinem Beginn',
            '?group=week' => 'Gruppierung „week“ gibt es nicht',
            '?stream=ogg' => 'Stream „ogg“',
            '?channel=Radio%20DE' => 'unerlaubte Zeichen',
            '?totals=nein' => 'Möglich sind: 1, 0',
        ];
        foreach ($cases as $query => $message) {
            $data = $this->json('GET', '/api/stations/visador/stats'.$query);
            $this->assertStatus(422);
            self::assertIsArray($data);
            self::assertSame('invalid_input', $data['error']['code']);
            self::assertStringContainsString($message, $data['error']['message'], $query);
        }
    }

    public function testRangeLimitFollowsSettings(): void
    {
        $this->login($this->createUser());
        $this->json('GET', '/api/stations/visador/stats?from=2026-01-01&to=2026-12-01');
        $this->assertStatus(200);

        $this->service(SettingsRegistry::class)->set('stats.max_query_days', 10, null);
        $data = $this->json('GET', '/api/stations/visador/stats?from=2026-11-01&to=2026-11-11');
        $this->assertStatus(422);
        self::assertIsArray($data);
        self::assertStringContainsString('11 Tage, erlaubt sind höchstens 10', $data['error']['message']);
        $this->json('GET', '/api/stations/visador/stats?from=2026-11-01&to=2026-11-10');
        $this->assertStatus(200);
    }
}
