<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingValidationError;
use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\Aggregator;
use App\Stats\Application\HlsVariants;
use App\Stats\Application\KpiQuery;
use App\Stats\Application\ListeningHabits;
use App\Stats\Application\ProcessResult;
use App\Stats\Application\StatsFilter;
use App\Stats\Infrastructure\ProcessIngestBatchHandler;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Hörsitzungen über HLS aus Zeilen des Zugriffsprotokolls (Format von Traefik 3.6, erfundene Adressen aus
 * Dokumentationsnetzen). Ein Segment dauert in der Vorgabe 4 s; Zeiten in UTC.
 */
final class HlsSessionsTest extends ApiTestCase
{
    private const NODES = [
        'origin' => 'Bearer test-ingest-origin-0123456789abcdef01',
        'edge-1' => 'Bearer test-ingest-edge1-0123456789abcdef0123',
    ];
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

    public function testSegmentsOfOneKeyFormOneSession(): void
    {
        // 30 Segmente im Abstand von 4 s ab 20:00:00, das letzte um 20:01:56; gehört bis 20:02:00.
        $result = $this->ingest($this->segmentLines(self::SESSION_A, '20:00:00', 30));
        self::assertSame(30, $result->inserted);
        self::assertSame(0, $result->ignored);

        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame('hls', $sessions[0]['protocol']);
        self::assertSame(self::DAY.' 20:00:00', $sessions[0]['start']);
        self::assertSame(self::DAY.' 20:02:00', $sessions[0]['end']);
        self::assertSame(120, $sessions[0]['duration_seconds']);
        self::assertTrue($sessions[0]['counted']);
        self::assertSame('web', $sessions[0]['channel']);
        self::assertSame('Chrome', $sessions[0]['player']);
        self::assertSame('DE', $sessions[0]['country']);
        self::assertSame([HlsVariants::id('aac-96')], json_decode((string) $sessions[0]['streams'], true));
        self::assertSame(hash('sha256', self::SESSION_A), $sessions[0]['hls_session'], 'Der Schlüssel aus dem Link steht nur als Prüfsumme da');

        // Die Stunde der Sitzung (20 Uhr UTC) ist für die Verdichtung vorgemerkt.
        self::assertSame(
            [self::DAY.' 20:00:00'],
            $this->db()->fetchFirstColumn("SELECT to_char(hour AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM stats_dirty_hours WHERE station_id = ?", [$this->station->id()->toRfc4122()]),
        );

        $connection = $this->db()->fetchAssociative('SELECT stream_id, hls_variant, hls_session, extract(epoch FROM ended_at - started_at)::int AS seconds FROM stats_connections LIMIT 1');
        self::assertSame(['stream_id' => null, 'hls_variant' => 'aac-96', 'hls_session' => hash('sha256', self::SESSION_A), 'seconds' => 4], $connection);

        // Ein zweiter Player am selben Anschluss mit demselben Browser: eigene Sitzung, derselbe Hörer.
        $this->ingest($this->segmentLines(self::SESSION_B, '20:00:30', 20));
        $sessions = $this->sessions();
        self::assertCount(2, $sessions);
        self::assertSame($sessions[0]['listener_key'], $sessions[1]['listener_key']);

        // Eine andere Segmentlänge gilt für neue Abrufe.
        $this->service(SettingsRegistry::class)->set('hls.segment_seconds', 6, null);
        $this->ingest($this->segmentLines(self::SESSION_A, '22:00:00', 20, step: 6));
        self::assertSame(120, $this->db()->fetchOne("SELECT duration_seconds FROM stats_sessions WHERE started_at >= '".self::DAY." 22:00:00+00'"));
    }

    /** @return iterable<string, array{?int, int}> */
    public static function gaps(): iterable
    {
        yield 'Vorgabe 20 s' => [null, 20];
        yield 'Lücke 60 s' => [60, 60];
        yield 'Lücke 5 s' => [5, 5];
    }

    #[DataProvider('gaps')]
    public function testGapSplitsSession(?int $setting, int $gap): void
    {
        if ($setting !== null) {
            $this->service(SettingsRegistry::class)->set('hls.session_gap_seconds', $setting, null);
        }
        // Erster Teil: 20:00:00 bis 20:01:00 gehört. Der nächste Abruf genau an der Lücke gehört noch dazu.
        $this->ingest($this->segmentLines(self::SESSION_A, '20:00:00', 15));
        $edge = 60 + $gap;
        $this->ingest($this->segmentLines(self::SESSION_A, \sprintf('20:%02d:%02d', intdiv($edge, 60), $edge % 60), 15));
        self::assertCount(1, $this->sessions(), 'Pause von genau '.$gap.' s');
        self::assertSame(60 + $gap + 60, $this->sessions()[0]['duration_seconds']);

        // Eine Sekunde mehr Pause beginnt eine neue Sitzung.
        $next = 60 + $gap + 60 + $gap + 1;
        $this->ingest($this->segmentLines(self::SESSION_A, \sprintf('20:%02d:%02d', intdiv($next, 60), $next % 60), 15));
        $sessions = $this->sessions();
        self::assertCount(2, $sessions, 'Pause von '.($gap + 1).' s');
        self::assertSame(60, $sessions[1]['duration_seconds']);
        self::assertSame($sessions[0]['hls_session'], $sessions[1]['hls_session']);
    }

    public function testGapSettingHasBounds(): void
    {
        foreach ([4, 301] as $outside) {
            try {
                $this->service(SettingsRegistry::class)->set('hls.session_gap_seconds', $outside, null);
                self::fail('Wert '.$outside.' wurde angenommen.');
            } catch (SettingValidationError $e) {
                self::assertSame('Der Wert für „Lücke innerhalb einer HLS-Sitzung“ muss zwischen 5 und 300 Sekunden liegen.', $e->getMessage());
            }
        }
    }

    public function testQualitySwitchStaysOneSession(): void
    {
        $lines = [
            ...$this->segmentLines(self::SESSION_A, '20:00:00', 5, 'he-aac-48'),
            ...$this->segmentLines(self::SESSION_A, '20:00:20', 20, 'aac-192'),
            ...$this->segmentLines(self::SESSION_A, '20:01:40', 3, 'aac-96'),
        ];
        $this->ingest($lines);
        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame(112, $sessions[0]['duration_seconds']);
        self::assertEquals(['aac-192' => 20, 'he-aac-48' => 5, 'aac-96' => 3], json_decode((string) $sessions[0]['hls_variants'], true));
        self::assertSame(
            [HlsVariants::id('aac-192'), HlsVariants::id('he-aac-48'), HlsVariants::id('aac-96')],
            json_decode((string) $sessions[0]['streams'], true),
            'Die am längsten gehörte Qualität steht vorn',
        );

        // Mit weiteren Segmenten in der kleinen Qualität wechselt nur der Stream der Sitzung.
        $this->ingest($this->segmentLines(self::SESSION_A, '20:01:52', 30, 'he-aac-48'));
        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame(232, $sessions[0]['duration_seconds']);
        self::assertEquals(['he-aac-48' => 35, 'aac-192' => 20, 'aac-96' => 3], json_decode((string) $sessions[0]['hls_variants'], true));
        self::assertSame(HlsVariants::id('he-aac-48'), json_decode((string) $sessions[0]['streams'], true)[0]);

        $labels = $this->service(KpiQuery::class)->streamLabels($this->station->id()->toRfc4122());
        self::assertSame('HLS aac-192', $labels[HlsVariants::id('aac-192')] ?? null);
        self::assertSame('HLS he-aac-48', $labels[HlsVariants::id('he-aac-48')] ?? null);
        self::assertSame('mp3', $labels[$this->streamId('mp3')] ?? null);
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_hls_variants'));
    }

    public function testIpChangeKeepsFirstRegion(): void
    {
        // Das Gerät wechselt mitten im Hören vom Festnetz (DE) ins Mobilnetz (Adresse aus AT).
        $lines = [
            ...$this->segmentLines(self::SESSION_A, '20:00:00', 10),
            ...$this->segmentLines(self::SESSION_A, '20:00:40', 10, ip: '2001:db8::42'),
        ];
        $this->ingest($lines);
        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame(80, $sessions[0]['duration_seconds']);
        self::assertSame('DE', $sessions[0]['country']);
        self::assertSame('Mecklenburg-Vorpommern', $sessions[0]['region']);
        self::assertSame(
            $this->db()->fetchOne('SELECT listener_key FROM stats_connections ORDER BY started_at LIMIT 1'),
            $sessions[0]['listener_key'],
            'Der Hörer-Schlüssel des ersten Abrufs gilt für die Sitzung',
        );
        self::assertSame(2, (int) $this->db()->fetchOne('SELECT count(DISTINCT listener_key) FROM stats_connections'));
    }

    public function testSegmentsFromTwoEdgesMerge(): void
    {
        $early = $this->segmentLines(self::SESSION_A, '20:00:00', 10, host: 'visador.out.radio.test');
        $late = $this->segmentLines(self::SESSION_A, '20:00:40', 10, host: 'edge-nord-a1.edge.radio.test', channel: 'radiode');
        // Der Edge-Server liefert zuerst, der Origin danach.
        self::assertSame(10, $this->ingest($late, 'edge-1')->inserted);
        self::assertSame(self::DAY.' 20:00:40', $this->sessions()[0]['start']);
        self::assertSame(10, $this->ingest($early, 'origin')->inserted);

        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame(self::DAY.' 20:00:00', $sessions[0]['start']);
        self::assertSame(self::DAY.' 20:01:20', $sessions[0]['end']);
        self::assertSame('web', $sessions[0]['channel'], 'Merkmale des frühesten Abrufs');
        self::assertSame(['aac-96' => 20], json_decode((string) $sessions[0]['hls_variants'], true));

        // Dieselbe Lieferung noch einmal ändert nichts.
        self::assertSame(0, $this->ingest($late, 'edge-1')->inserted);
        self::assertSame(['aac-96' => 20], json_decode((string) $this->sessions()[0]['hls_variants'], true));
        self::assertSame(80, $this->sessions()[0]['duration_seconds']);
    }

    public function testPlaylistRequestsAloneAreNoSession(): void
    {
        $session = 'session='.self::SESSION_A.'&expires=1797451200&signature='.str_repeat('a', 64);
        $lines = [
            $this->line('20:00:00', '/hls/live.m3u8?src=web', host: 'visador.out.radio.test'),
            $this->line('20:00:01', '/hls/aac-96.m3u8?'.$session, host: 'visador.out.radio.test'),
            $this->line('20:00:05', '/hls/aac-96.m3u8?'.$session, host: 'visador.out.radio.test'),
            // Segmente, die keine Hörzeit sind: ohne oder mit fremdem Schlüssel, abgelehnt, unbekannter Sender, kein Segment.
            $this->line('20:00:06', '/hls/visador/aac-96/7.aac?expires=1797451200&signature='.str_repeat('a', 64)),
            $this->line('20:00:07', '/hls/visador/aac-96/7.aac?session=kurz&expires=1797451200&signature='.str_repeat('a', 64)),
            $this->line('20:00:08', '/hls/visador/aac-96/7.aac?'.$session, status: 403),
            $this->line('20:00:09', '/hls/unbekannt/aac-96/7.aac?'.$session),
            $this->line('20:00:10', '/hls/visador/aac-96.state?'.$session),
            $this->line('20:00:11', '/hls/visador/aac-96/x/7.aac?'.$session),
            $this->line('20:00:12', '/hls/visador/aac-96/liste.m3u8?'.$session),
            $this->line('20:00:13', '/hls/visador/aac-96/7?'.$session),
        ];
        $result = $this->ingest($lines);
        self::assertSame(0, $result->inserted);
        self::assertSame(\count($lines), $result->ignored);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM stats_connections'));
        self::assertCount(0, $this->sessions());
    }

    public function testBotsAndShortSessionsAreFiltered(): void
    {
        // Ein Abrufprogramm über zwei Minuten und ein Hörer über 56 s.
        $this->ingest([
            ...$this->segmentLines(self::SESSION_A, '20:00:00', 30, agent: 'curl/8.5.0'),
            ...$this->segmentLines(self::SESSION_B, '20:00:00', 14),
        ]);
        $sessions = $this->sessions('hls_session');
        self::assertCount(2, $sessions);
        $bot = $sessions[0]['hls_session'] === hash('sha256', self::SESSION_A) ? $sessions[0] : $sessions[1];
        $short = $sessions[0]['hls_session'] === hash('sha256', self::SESSION_A) ? $sessions[1] : $sessions[0];
        self::assertFalse($bot['counted']);
        self::assertNotNull($bot['excluded_reason']);
        self::assertSame(56, $short['duration_seconds']);
        self::assertFalse($short['counted'], 'Unter stats.min_session_duration (60 s)');
        self::assertNull($short['excluded_reason']);

        // Mit dem nächsten Segment erreicht die Sitzung die Mindestdauer.
        $this->ingest($this->segmentLines(self::SESSION_B, '20:00:56', 1));
        self::assertTrue((bool) $this->db()->fetchOne('SELECT counted FROM stats_sessions WHERE hls_session = ?', [hash('sha256', self::SESSION_B)]));

        // Mit einer anderen Mindestdauer zählt eine kurze Sitzung.
        $this->service(SettingsRegistry::class)->set('stats.min_session_duration', 10, null);
        $this->ingest($this->segmentLines('BBECAwQFBgcICQoLDA0ODw', '21:00:00', 3));
        self::assertTrue((bool) $this->db()->fetchOne('SELECT counted FROM stats_sessions WHERE hls_session = ?', [hash('sha256', 'BBECAwQFBgcICQoLDA0ODw')]));
    }

    public function testKpisSeparateHlsFromIcecast(): void
    {
        Clock::set(new MockClock('2026-12-20 12:00:00', 'Europe/Berlin'));
        // Derselbe Hörer (Adresse und Browser) hört erst zehn Minuten über Icecast und gleich danach zwei über HLS.
        $this->ingest([
            $this->line('20:00:00', '/visador/mp3?src=web', durationSeconds: 600),
            ...$this->segmentLines(self::SESSION_A, '20:10:05', 30),
        ]);
        $sessions = $this->sessions();
        self::assertCount(2, $sessions, 'Icecast und HLS bleiben getrennte Sitzungen, auch innerhalb der Lücke');
        self::assertSame(['icecast', 'hls'], array_column($sessions, 'protocol'));
        self::assertSame($sessions[0]['listener_key'], $sessions[1]['listener_key'], 'Es bleibt ein Hörer');

        // Eine weitere Verbindung zu Icecast geht in die Icecast-Sitzung, auch wenn die HLS-Sitzung näher liegt.
        $this->ingest([$this->line('20:10:20', '/visador/aac-high?src=web', durationSeconds: 170)]);
        $sessions = $this->sessions();
        self::assertCount(2, $sessions);
        self::assertSame(790, $sessions[0]['duration_seconds']);
        self::assertSame(120, $sessions[1]['duration_seconds']);

        $aggregator = $this->service(Aggregator::class);
        $aggregator->markRange($this->station->id()->toRfc4122(), new \DateTimeImmutable(self::DAY.' 19:00:00+00'), new \DateTimeImmutable(self::DAY.' 22:00:00+00'));
        while ($aggregator->run() > 0) {
        }
        $filter = new StatsFilter($this->station->id()->toRfc4122(), new \DateTimeImmutable(self::DAY.' 00:00:00'), new \DateTimeImmutable('2026-12-17 00:00:00'));
        $kpis = $this->service(KpiQuery::class);
        $streams = $kpis->rows($filter, 'stream');
        self::assertSame(['mp3', 'HLS aac-96'], array_column($streams, 'stream'));
        self::assertSame([790, 120], array_column($streams, 'listening_seconds'));
        self::assertSame([1, 1], array_column($streams, 'sessions'));

        // Der Filter auf die Qualität zeigt nur HLS.
        $hls = new StatsFilter($filter->stationId, $filter->from, $filter->to, HlsVariants::id('aac-96'));
        self::assertSame(120, $kpis->totals($hls)['listening_seconds']);
        self::assertSame(1, $kpis->totals($hls)['sessions']);

        $media = $this->service(ListeningHabits::class)->measure($filter, 'all', 'stream')['media'];
        self::assertSame(['mp3', 'HLS aac-96'], array_column($media, 'medium'));
    }

    public function testThroughput(): void
    {
        // STATS_THROUGHPUT_LINES erlaubt eine größere Messung von Hand, die CI nimmt die Vorgabe.
        $count = max(100, (int) (getenv('STATS_THROUGHPUT_LINES') ?: 2000));
        // 250 Hörer, jeder ruft alle 4 s ein Segment ab; Lieferungen zu 1000 Zeilen wie batch.max_events in Vector.
        $lines = [];
        for ($i = 0; $i < $count; ++$i) {
            $listener = $i % 250;
            $second = intdiv($i, 250) * 4;
            $lines[] = $this->line(
                \sprintf('20:%02d:%02d', intdiv($second, 60) % 60, $second % 60),
                \sprintf('/hls/visador/aac-96/%d.aac?session=%s&expires=1797451200&signature=%s&src=web', 100 + intdiv($i, 250), substr(strtr(base64_encode(hash('sha256', (string) $listener, true)), '+/', '-_'), 0, 22), str_repeat('a', 64)),
                ip: '203.0.113.'.$listener,
            );
        }
        $start = hrtime(true);
        $inserted = 0;
        foreach (array_chunk($lines, 1000) as $chunk) {
            $inserted += $this->ingest($chunk)->inserted;
        }
        $seconds = (hrtime(true) - $start) / 1e9;
        self::assertSame($count, $inserted);
        self::assertSame(min(250, $count), (int) $this->db()->fetchOne('SELECT count(*) FROM stats_sessions'));
        if (getenv('STATS_THROUGHPUT_LINES') !== false) {
            fwrite(\STDERR, \sprintf("\n%d Segmentzeilen in %.2f s, %d Zeilen je Sekunde\n", $count, $seconds, $count / $seconds));
        }
        // Großzügige Grenze für langsame CI-Rechner wie in AccessLogProcessorTest: Sie fängt grobe Rückschritte wie
        // eine Abfrage je Zeile.
        self::assertGreaterThan(100.0, $count / $seconds, \sprintf('%d Zeilen in %.1f s', $count, $seconds));
    }

    /**
     * Abrufe aufeinanderfolgender Segmente einer Sitzung.
     *
     * @return list<string>
     */
    private function segmentLines(string $session, string $from, int $segments, string $variant = 'aac-96', int $step = 4, string $ip = '203.0.113.10', string $agent = self::CHROME, string $host = 'edge-nord-a1.edge.radio.test', string $channel = 'web'): array
    {
        $start = new \DateTimeImmutable(self::DAY.' '.$from.'+00');
        $lines = [];
        for ($i = 0; $i < $segments; ++$i) {
            $lines[] = $this->line(
                $start->modify(\sprintf('+%d seconds', $i * $step))->format('H:i:s'),
                \sprintf('/hls/visador/%s/%d.aac?session=%s&expires=1797451200&signature=%s&src=%s&player=p-1', $variant, 100 + $this->line, $session, str_repeat('a', 64), $channel),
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
            'DownstreamContentSize' => 48000,
            'DownstreamStatus' => $status,
            // Ein Segment ist in Millisekunden ausgeliefert.
            'Duration' => $durationSeconds > 0 ? $durationSeconds * 1_000_000_000 : 12_000_000,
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

    /** @return list<array<string, mixed>> Sitzungen mit Beginn und Ende in UTC */
    private function sessions(string $order = 'started_at'): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT *, to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS start, to_char(ended_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"end\"
               FROM stats_sessions ORDER BY ".$order.', id',
        );
    }

    private function streamId(string $slug): string
    {
        return (string) $this->db()->fetchOne('SELECT s.id FROM station_streams s JOIN stream_templates t ON t.id = s.template_id WHERE t.slug = ?', [$slug]);
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }
}
