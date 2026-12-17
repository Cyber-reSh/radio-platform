<?php

declare(strict_types=1);

namespace App\Tests\Stats;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Application\SessionBuilder;
use App\Stations\Domain\Station;
use App\Tests\Support\ApiTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;

final class SessionBuilderTest extends ApiTestCase
{
    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private Station $station;
    private int $hash = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->station = $this->createStation('visador');
    }

    /** @return iterable<string, array{int}> */
    public static function gaps(): iterable
    {
        yield 'Vorgabe 30 s' => [30];
        yield '120 s' => [120];
    }

    #[DataProvider('gaps')]
    public function testGapBelowThresholdMerges(int $gap): void
    {
        $this->gap($gap);
        $this->connect('20:00:00', '20:10:00');
        $session = $this->connect('20:10:00', '20:20:00', offset: $gap);
        self::assertSame(1, $this->sessionCount());
        self::assertSame('2026-12-16 20:00:00', $session->startedAt->format('Y-m-d H:i:s'));
        self::assertSame(1200 + $gap, $session->durationSeconds());
    }

    #[DataProvider('gaps')]
    public function testGapAboveThresholdSplits(int $gap): void
    {
        $this->gap($gap);
        $this->connect('20:00:00', '20:10:00');
        $this->connect('20:10:00', '20:20:00', offset: $gap + 1);
        self::assertSame(2, $this->sessionCount());
    }

    #[DataProvider('gaps')]
    public function testStreamChangeStaysOneSession(int $gap): void
    {
        $this->gap($gap);
        $this->connect('20:00:00', '20:10:00', 'mp3');
        $session = $this->connect('20:10:05', '20:30:00', 'aac-high');
        self::assertSame(1, $this->sessionCount());
        self::assertSame([$this->streamId('mp3'), $this->streamId('aac-high')], $session->streams);
        $row = $this->db()->fetchAssociative('SELECT streams, duration_seconds FROM stats_sessions');
        self::assertIsArray($row);
        self::assertSame([$this->streamId('mp3'), $this->streamId('aac-high')], json_decode((string) $row['streams'], true));
        self::assertSame(1800, $row['duration_seconds']);
    }

    #[DataProvider('gaps')]
    public function testShortSessionIsNotCounted(int $gap): void
    {
        $this->gap($gap);
        self::assertFalse($this->connect('20:00:00', '20:00:59')->counted);
        self::assertTrue($this->connect('20:00:59', '20:01:00')->counted, 'Mit der zweiten Verbindung erreicht die Sitzung 60 s');

        $this->service(SettingsRegistry::class)->set('stats.min_session_duration', 300, null);
        self::assertFalse($this->connect('21:00:00', '21:04:59')->counted);
    }

    #[DataProvider('gaps')]
    public function testOutOfOrderConnectionsMergeTheSame(int $gap): void
    {
        $this->gap($gap);
        // Erst die späte, dann die frühe, zuletzt die verbindende Verbindung: zwei Sitzungen werden eine.
        $this->connect('20:20:00', '20:30:00', 'aac-high');
        $this->connect('20:00:00', '20:10:00', 'mp3', channel: 'radiode');
        self::assertSame(2, $this->sessionCount());
        $session = $this->connect('20:10:00', '20:20:00', 'aac-low');
        self::assertSame(1, $this->sessionCount());
        self::assertSame(1800, $session->durationSeconds());
        self::assertSame([$this->streamId('mp3'), $this->streamId('aac-low'), $this->streamId('aac-high')], $session->streams);
        self::assertSame('radiode', $this->db()->fetchOne('SELECT channel FROM stats_sessions'), 'Merkmale der frühesten Verbindung');
    }

    public function testOtherListenerOrStationStaysApart(): void
    {
        $this->connect('20:00:00', '20:10:00');
        $this->connect('20:10:00', '20:20:00', key: str_repeat('b', 64));
        $other = $this->createStation('wismar', 'wismar.fm');
        $this->connect('20:10:00', '20:20:00', station: $other);
        self::assertSame(3, $this->sessionCount());
    }

    public function testExcludedConnectionIsNeverCounted(): void
    {
        self::assertFalse($this->connect('20:00:00', '21:00:00', excluded: 'bot')->counted);
        self::assertSame('bot', $this->db()->fetchOne('SELECT excluded_reason FROM stats_sessions'));
    }

    public function testSessionMovesToEarlierMonthPartition(): void
    {
        $this->connect('00:00:10', '00:30:00', day: '2027-01-01');
        $this->connect('23:59:50', '00:00:00', day: '2026-12-31', endDay: '2027-01-01');
        self::assertSame(1, $this->sessionCount());
        self::assertSame(1, $this->db()->fetchOne('SELECT count(*) FROM stats_sessions_202612'));
        self::assertSame(0, $this->db()->fetchOne('SELECT count(*) FROM stats_sessions_202701'));
    }

    public function testSecondWorkerWaitsForTheSameListener(): void
    {
        $this->db()->beginTransaction();
        $this->connect('20:00:00', '20:10:00');

        // Eine zweite Verbindung zur Datenbank, wie ein zweiter Worker: Die Sperre für diesen Hörer ist belegt, für einen
        // anderen frei.
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
        self::assertIsString($url);
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url);
        $database = $this->db()->getDatabase();
        self::assertNotNull($database);
        self::assertNotSame('', $database);
        $params['dbname'] = $database;
        $other = DriverManager::getConnection($params);
        try {
            $try = 'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))';
            self::assertFalse((bool) $other->fetchOne($try, [SessionBuilder::lockName($this->station->id()->toRfc4122(), self::KEY)]));
            self::assertTrue((bool) $other->fetchOne($try, [SessionBuilder::lockName($this->station->id()->toRfc4122(), str_repeat('c', 64))]));
        } finally {
            $other->close();
            $this->db()->rollBack();
        }
    }

    private function gap(int $seconds): void
    {
        $this->service(SettingsRegistry::class)->set('stats.session_merge_gap', $seconds, null);
    }

    private function connect(
        string $from,
        string $to,
        string $stream = 'mp3',
        int $offset = 0,
        string $key = self::KEY,
        ?Station $station = null,
        string $channel = 'web',
        ?string $excluded = null,
        string $day = '2026-12-16',
        ?string $endDay = null,
    ): \App\Stats\Domain\ListeningSession {
        $station ??= $this->station;
        $start = (new \DateTimeImmutable($day.' '.$from.'+00:00'))->modify('+'.$offset.' seconds');
        $end = (new \DateTimeImmutable(($endDay ?? $day).' '.$to.'+00:00'))->modify('+'.$offset.' seconds');
        $id = (int) $this->db()->fetchOne(
            'INSERT INTO stats_connections (node, line_hash, station_id, stream_id, started_at, ended_at, listener_key, channel, excluded_reason, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, now()) RETURNING id',
            ['origin', hash('sha256', (string) ++$this->hash), $station->id()->toRfc4122(), $this->streamId($stream, $station), $start->format('Y-m-d H:i:sP'), $end->format('Y-m-d H:i:sP'), $key, $channel, $excluded],
        );
        $row = $this->db()->fetchAssociative('SELECT * FROM stats_connections WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $this->service(SessionBuilder::class)->merge($row);
    }

    private function sessionCount(): int
    {
        return (int) $this->db()->fetchOne('SELECT count(*) FROM stats_sessions');
    }

    private function streamId(string $slug, ?Station $station = null): string
    {
        $stream = ($station ?? $this->station)->stream($slug);
        self::assertNotNull($stream);

        return $stream->id()->toRfc4122();
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }
}
