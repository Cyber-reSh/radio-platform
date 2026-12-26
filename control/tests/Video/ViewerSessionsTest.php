<?php

declare(strict_types=1);

namespace App\Tests\Video;

use App\Accounts\Domain\Membership;
use App\Retention\Application\DataRetention;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\Aggregator;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\ProcessResult;
use App\Stats\Application\ReportFigures;
use App\Stats\Application\StatsFilter;
use App\Stats\Infrastructure\ProcessIngestBatchHandler;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use App\Stats\Infrastructure\SessionPartitions;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Zuschauer aus Zeilen des Zugriffsprotokolls (Format von Traefik 3.6, erfundene Adressen aus Dokumentationsnetzen):
 * Segmente mit Bild unter /video/ werden Sitzungen in stats_video_sessions, getrennt von den Hörsitzungen. Ein Segment
 * dauert in der Vorgabe 4 s; Zeiten in UTC.
 */
final class ViewerSessionsTest extends ApiTestCase
{
    private const NODES = [
        'origin' => 'Bearer test-ingest-origin-0123456789abcdef01',
        'edge-1' => 'Bearer test-ingest-edge1-0123456789abcdef0123',
    ];
    private const INGEST = ['Authorization' => 'Basic dmlkZW86ZGV2LXZpZGVvLWluZ2VzdC10b2tlbg=='];
    private const SESSION_A = 'AAECAwQFBgcICQoLDA0ODw';
    private const SESSION_B = '_-8AAQIDBAUGBwgJCgsMDQ';
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const DAY = '2026-12-16';

    private Station $station;
    private int $line = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testViewerWithQualitySwitchIsOneSession(): void
    {
        // 10 Segmente in 720p ab 20:00:00, danach 15 in 480p; das letzte um 20:01:36, gesehen bis 20:01:40.
        $result = $this->ingest([
            ...$this->pictureLines(self::SESSION_A, '20:00:00', 10, '720p'),
            ...$this->pictureLines(self::SESSION_A, '20:00:40', 15, '480p'),
        ]);
        self::assertSame(25, $result->inserted);
        self::assertSame(0, $result->ignored);

        $sessions = $this->viewerSessions();
        self::assertCount(1, $sessions);
        self::assertSame(self::DAY.' 20:00:00', $sessions[0]['start']);
        self::assertSame(self::DAY.' 20:01:40', $sessions[0]['end']);
        self::assertSame(100, $sessions[0]['duration_seconds']);
        self::assertTrue($sessions[0]['counted']);
        self::assertEquals(['480p' => 15, '720p' => 10], json_decode((string) $sessions[0]['hls_variants'], true));
        self::assertSame('web', $sessions[0]['channel']);
        self::assertSame('DE', $sessions[0]['country']);
        self::assertSame(hash('sha256', self::SESSION_A), $sessions[0]['hls_session'], 'Der Schlüssel aus dem Link steht nur als Prüfsumme da');

        // Der Hörfunk bleibt unberührt: keine Hörsitzung, keine Stunde zum Verdichten, keine Qualität in seiner Liste.
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_sessions'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_dirty_hours'));
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_hls_variants'));

        // Weitere Segmente über einen anderen Edge-Server gehören zur selben Sitzung.
        $this->ingest($this->pictureLines(self::SESSION_A, '20:01:40', 5, '720p'), 'edge-1');
        $sessions = $this->viewerSessions();
        self::assertCount(1, $sessions);
        self::assertSame(120, $sessions[0]['duration_seconds']);
        self::assertEquals(['480p' => 15, '720p' => 15], json_decode((string) $sessions[0]['hls_variants'], true));

        // Nach einer Pause über die Lücke hinaus beginnt eine neue Sitzung; ein anderer Schlüssel ist immer eine eigene.
        $this->ingest([
            ...$this->pictureLines(self::SESSION_A, '20:10:00', 20, '720p'),
            ...$this->pictureLines(self::SESSION_B, '20:10:00', 20, '480p', ip: '203.0.113.77'),
        ]);
        self::assertSame([120, 80, 80], array_column($this->viewerSessions(), 'duration_seconds'));
    }

    public function testViewerNumbersStaySeparateFromListeners(): void
    {
        Clock::set(new MockClock('2026-12-20 12:00:00', 'Europe/Berlin'));
        $this->login($this->createUser());
        // Dieselbe Person hört zehn Minuten über Icecast, zwei über HLS und sieht zwei Minuten zu.
        $this->ingest([
            $this->line('20:00:00', '/visador/mp3?src=web', durationSeconds: 600),
            ...$this->soundLines(self::SESSION_A, '20:10:05', 30),
            ...$this->pictureLines(self::SESSION_B, '20:00:00', 30, '720p'),
        ]);
        self::assertSame(['icecast', 'hls'], $this->db()->fetchFirstColumn('SELECT protocol FROM stats_sessions ORDER BY started_at'));
        self::assertCount(1, $this->viewerSessions());

        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable(self::DAY.' 19:00:00+00'), new \DateTimeImmutable(self::DAY.' 22:00:00+00'));
        while ($aggregator->run() > 0) {
        }
        $filter = new StatsFilter($this->station->id()->toRfc4122(), new \DateTimeImmutable(self::DAY.' 00:00:00'), new \DateTimeImmutable('2026-12-17 00:00:00'));
        $listening = $this->service(KpiQuery::class)->totals($filter);
        self::assertSame(2, $listening['sessions'], 'Zuschauer zählen bei den Hörern nicht mit');
        self::assertSame(720, $listening['listening_seconds']);

        $stats = $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        $this->assertStatus(200);
        self::assertSame(['sessions' => 1, 'viewers' => 1, 'watch_seconds' => 120, 'average_duration_seconds' => 120, 'peak_concurrent' => 1], $stats['totals']);
        self::assertSame([['quality' => '720p', 'segments' => 30, 'share_percent' => 100]], $stats['qualities']);
        self::assertSame([['day' => self::DAY, 'sessions' => 1, 'viewers' => 1, 'watch_seconds' => 120]], $stats['days']);
        self::assertSame(['station' => 'visador', 'from' => self::DAY, 'to' => self::DAY], array_intersect_key($stats, array_flip(['station', 'from', 'to'])));

        // Ein zweiter Zuschauer sieht 60 s lang gleichzeitig zu, in der kleineren Qualität.
        $this->ingest($this->pictureLines(self::SESSION_A, '20:01:00', 15, '480p', ip: '203.0.113.77'));
        $stats = $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        self::assertSame(['sessions' => 2, 'viewers' => 2, 'watch_seconds' => 180, 'average_duration_seconds' => 90, 'peak_concurrent' => 2], $stats['totals']);
        self::assertSame([
            ['quality' => '720p', 'segments' => 30, 'share_percent' => 66.7],
            ['quality' => '480p', 'segments' => 15, 'share_percent' => 33.3],
        ], $stats['qualities']);

        // Ein anderer Tag zeigt nichts, und der Zeitraum folgt denselben Grenzen wie die Hörerstatistik.
        $empty = $this->json('GET', '/api/stations/visador/video/stats?from=2026-12-17&to=2026-12-17');
        self::assertSame(['sessions' => 0, 'viewers' => 0, 'watch_seconds' => 0, 'average_duration_seconds' => 0, 'peak_concurrent' => 0], $empty['totals']);
        self::assertSame([], $empty['qualities']);
        self::assertSame([], $empty['days']);
        $error = $this->json('GET', '/api/stations/visador/video/stats?from=2026-12-17&to=2026-12-16');
        $this->assertStatus(422);
        self::assertSame('Das Ende des Zeitraums liegt vor seinem Beginn. Tausch „von“ und „bis“.', $error['error']['message']);

        // Mit einer anderen Mindestdauer zählt die kurze Sitzung nicht mehr.
        $this->service(SettingsRegistry::class)->set('stats.min_session_duration', 90, null);
        $this->ingest($this->pictureLines(self::SESSION_A, '20:02:00', 1, '480p', ip: '203.0.113.77'));
        $stats = $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        self::assertSame(1, $stats['totals']['sessions']);
        self::assertSame(1, $stats['totals']['viewers']);
    }

    public function testOnlySignedPictureSegmentsCount(): void
    {
        $session = 'session='.self::SESSION_A.'&expires=1797451200&signature='.str_repeat('a', 64);
        $result = $this->ingest([
            $this->line('20:00:00', '/video/live.m3u8?src=web', host: 'visador.out.radio.test'),
            $this->line('20:00:01', '/video/720p.m3u8?'.$session, host: 'visador.out.radio.test'),
            $this->line('20:00:02', '/video/visador/720p/7.ts?expires=1797451200&signature='.str_repeat('a', 64)),
            $this->line('20:00:03', '/video/visador/720p/7.ts?session=kurz&expires=1797451200&signature='.str_repeat('a', 64)),
            $this->line('20:00:04', '/video/visador/720p/7.ts?'.$session, status: 403),
            $this->line('20:00:05', '/video/unbekannt/720p/7.ts?'.$session),
            $this->line('20:00:06', '/video/visador/720p/index.m3u8?'.$session),
            $this->line('20:00:07', '/video/visador/720p/7.aac?'.$session),
            $this->line('20:00:08', '/video/visador/720p/x/7.ts?'.$session),
        ]);
        self::assertSame(0, $result->inserted);
        self::assertSame([], $this->viewerSessions());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_sessions'));
    }

    public function testBotsAndShortVisitsAreKeptButNotCounted(): void
    {
        $this->login($this->createUser());
        $this->ingest([
            ...$this->pictureLines(self::SESSION_A, '20:00:00', 30, '720p', agent: 'curl/8.5.0'),
            ...$this->pictureLines(self::SESSION_B, '20:00:00', 3, '720p', ip: '203.0.113.77'),
        ]);
        $sessions = $this->viewerSessions('duration_seconds');
        self::assertSame([12, 120], array_column($sessions, 'duration_seconds'));
        self::assertSame([false, false], array_column($sessions, 'counted'));
        self::assertNotNull($sessions[1]['excluded_reason']);
        self::assertNull($sessions[0]['excluded_reason']);
        $stats = $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        self::assertSame(0, $stats['totals']['sessions']);
        self::assertSame([], $stats['qualities']);
    }

    public function testReportShowsVideoOnlyWhenTheStationSentInTheMonth(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/video/key');
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => true]);
        $this->assertStatus(200);
        $figures = $this->service(ReportFigures::class);
        $id = $this->station->id()->toRfc4122();
        self::assertArrayNotHasKey('video', $figures->figures($id, '2026-12'), 'Ohne Übertragung nennen die Mediadaten kein Video.');

        // Der Sender überträgt am 16.12. eine halbe Stunde.
        Clock::set(new MockClock(self::DAY.' 20:00:00', 'UTC'));
        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'video_connected', 'data' => ['protocol' => 'rtmp']], self::INGEST);
        $this->assertStatus(204);
        Clock::set(new MockClock(self::DAY.' 20:30:00', 'UTC'));
        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'video_disconnected'], self::INGEST);
        $this->assertStatus(204);

        $sent = $figures->figures($id, '2026-12');
        self::assertSame(['sessions' => 0, 'viewers' => 0, 'watch_seconds' => 0, 'average_duration_seconds' => 0, 'peak_concurrent' => 0], $sent['video']['totals'], 'Gesendet, aber niemand sah zu.');
        self::assertSame([], $sent['video']['qualities']);

        $this->ingest([
            ...$this->pictureLines(self::SESSION_A, '20:00:00', 30, '720p'),
            ...$this->pictureLines(self::SESSION_B, '20:01:00', 30, '480p', ip: '203.0.113.77'),
        ]);
        $watched = $figures->figures($id, '2026-12');
        self::assertSame(['sessions' => 2, 'viewers' => 2, 'watch_seconds' => 240, 'average_duration_seconds' => 120, 'peak_concurrent' => 2], $watched['video']['totals']);
        self::assertSame(['720p', '480p'], array_column($watched['video']['qualities'], 'quality'));
        self::assertSame($sent['totals'], $watched['totals'], 'Die Kennzahlen des Hörfunks ändern sich durch Zuschauer nicht.');

        self::assertArrayNotHasKey('video', $figures->figures($id, '2026-11'), 'Der Monat davor bleibt ohne Video.');
        self::assertArrayNotHasKey('video', $figures->figures($id, '2027-01'));
    }

    public function testRunningBroadcastCountsOnlyForMonthsThatHaveBegun(): void
    {
        $this->login($this->createUser());
        $this->json('POST', '/api/stations/visador/video/key');
        $this->json('PATCH', '/api/stations/visador/video', ['enabled' => true]);
        $this->assertStatus(200);
        Clock::set(new MockClock(self::DAY.' 20:00:00', 'UTC'));
        $this->json('POST', '/api/internal/video/events', ['station' => 'visador', 'type' => 'video_connected', 'data' => ['protocol' => 'rtmp']], self::INGEST);
        $this->assertStatus(204);
        $figures = $this->service(ReportFigures::class);
        $id = $this->station->id()->toRfc4122();

        self::assertArrayHasKey('video', $figures->figures($id, '2026-12'), 'Die laufende Übertragung zählt für den laufenden Monat.');
        self::assertArrayNotHasKey('video', $figures->figures($id, '2026-11'), 'Vor dem Beginn der Übertragung lief kein Bild.');
        self::assertArrayNotHasKey('video', $figures->figures($id, '2027-01'), 'Ein Monat, der noch nicht begonnen hat, hat kein Bild.');

        // Die Übertragung läuft über den Monatswechsel: Jetzt zählt auch der neue Monat.
        Clock::set(new MockClock('2027-01-03 09:00:00', 'UTC'));
        self::assertArrayHasKey('video', $figures->figures($id, '2027-01'));
    }

    public function testTeamMembersSeeTheViewerNumbers(): void
    {
        $member = $this->createUser('team@example.org', false);
        $this->addMember($member, $this->station, Membership::ROLE_STATION_TEAM);
        $this->login($member);
        $this->ingest($this->pictureLines(self::SESSION_A, '20:00:00', 30, '720p'));

        $stats = $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        $this->assertStatus(200);
        self::assertSame(1, $stats['totals']['viewers'], 'Wer zum Team gehört, sieht die Zahlen der Zuschauer.');
        // Ändern bleibt Sache des Sender-Admins.
        $this->json('POST', '/api/stations/visador/video/key');
        $this->assertStatus(403);

        $this->login($this->createUser('fremd@example.org', false));
        $this->json('GET', '/api/stations/visador/video/stats?from='.self::DAY.'&to='.self::DAY);
        $this->assertStatus(404);
    }

    public function testViewerSessionsLeaveWithTheListeningSessions(): void
    {
        foreach (['2024-10-31 20:00:00+00', '2024-11-01 20:00:00+00', '2026-12-16 20:00:00+00'] as $start) {
            $this->db()->insert('stats_video_sessions', [
                'station_id' => $this->station->id()->toRfc4122(), 'listener_key' => str_repeat('a', 64), 'started_at' => $start,
                'ended_at' => (new \DateTimeImmutable($start))->modify('+2 minutes')->format('Y-m-d H:i:sP'), 'duration_seconds' => 120,
                'channel' => 'web', 'counted' => 'true', 'hls_session' => str_repeat('b', 64), 'hls_variants' => '{"720p": 30}',
            ]);
        }
        $clean = fn (): array => (new DataRetention($this->db(), $this->service(SettingsRegistry::class), new MockClock('2026-12-24T03:00:00Z'), $this->service(SessionPartitions::class), new NullLogger()))->run();

        // Laufender Monat und 25 davor: Der Oktober 2024 geht, der November bleibt.
        self::assertSame(1, $clean()['Sitzungen der Zuschauer']);
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_video_sessions'));
        $this->service(SettingsRegistry::class)->set('retention.session_months', 13, null);
        self::assertSame(1, $clean()['Sitzungen der Zuschauer']);
        self::assertSame(['2026-12-16'], $this->db()->fetchFirstColumn("SELECT to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') FROM stats_video_sessions"));
    }

    public function testChannelNamesWhereViewersWatch(): void
    {
        $this->login($this->createUser());
        $state = $this->json('GET', '/api/stations/visador/video');
        self::assertSame('https://visador.listen.radio.localhost/video/live.m3u8', $state['watch_url']);
        self::assertSame('https://visador.listen.radio.localhost/player/video', $state['page_url']);
    }

    /** @return list<string> Zeilen für Segmente mit Bild */
    private function pictureLines(string $session, string $from, int $segments, string $variant, int $step = 4, string $ip = '203.0.113.10', string $agent = self::CHROME, string $host = 'edge-nord-a1.edge.radio.test'): array
    {
        return $this->segmentLines('/video/visador/%s/%d.ts', $session, $from, $segments, $variant, $step, $ip, $agent, $host);
    }

    /** @return list<string> Zeilen für Segmente des Hörfunks über HLS */
    private function soundLines(string $session, string $from, int $segments, string $variant = 'aac-96'): array
    {
        return $this->segmentLines('/hls/visador/%s/%d.aac', $session, $from, $segments, $variant, 4, '203.0.113.10', self::CHROME, 'edge-nord-a1.edge.radio.test');
    }

    /** @return list<string> */
    private function segmentLines(string $path, string $session, string $from, int $segments, string $variant, int $step, string $ip, string $agent, string $host): array
    {
        $start = new \DateTimeImmutable(self::DAY.' '.$from.'+00');
        $lines = [];
        for ($i = 0; $i < $segments; ++$i) {
            $lines[] = $this->line(
                $start->modify(\sprintf('+%d seconds', $i * $step))->format('H:i:s'),
                \sprintf($path.'?session=%s&expires=1797451200&signature=%s&src=web&player=p-1', $variant, 100 + $this->line, $session, str_repeat('a', 64)),
                $ip, $agent, $host,
            );
        }

        return $lines;
    }

    /** Eine Zeile des Zugriffsprotokolls; jede ist anders, wie im Betrieb. */
    private function line(string $time, string $pathAndQuery, string $ip = '203.0.113.10', string $agent = self::CHROME, string $host = 'origin.radio.test', int $status = 200, int $durationSeconds = 0): string
    {
        return json_encode([
            'ClientHost' => $ip,
            'DownstreamContentSize' => 1_500_000,
            'DownstreamStatus' => $status,
            // Ein Segment ist in Millisekunden ausgeliefert.
            'Duration' => $durationSeconds > 0 ? $durationSeconds * 1_000_000_000 : 40_000_000,
            'RequestCount' => ++$this->line,
            'RequestHost' => $host,
            'RequestMethod' => 'GET',
            'RequestPath' => $pathAndQuery,
            'StartUTC' => self::DAY.'T'.$time.'.000000000Z',
            'entryPointName' => 'websecure',
            'request_User-Agent' => $agent,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /** @param list<string> $lines */
    private function ingest(array $lines, string $node = 'origin'): ProcessResult
    {
        $this->json('POST', '/api/ingest/access-log', array_map(static fn (string $l): array => ['node' => $node, 'line' => $l], $lines), ['Authorization' => self::NODES[$node]]);
        $this->assertStatus(202);
        $id = $this->db()->fetchOne('SELECT id FROM ingest_batches ORDER BY received_at DESC, id DESC LIMIT 1');
        self::assertIsString($id);
        $result = $this->service(ProcessIngestBatchHandler::class)(new ProcessIngestBatchMessage($id));
        self::assertInstanceOf(ProcessResult::class, $result);

        return $result;
    }

    /** @return list<array<string, mixed>> Sitzungen der Zuschauer mit Beginn und Ende in UTC */
    private function viewerSessions(string $order = 'started_at'): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT *, to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS start, to_char(ended_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"end\"
               FROM stats_video_sessions ORDER BY ".$order.', id',
        );
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }
}
