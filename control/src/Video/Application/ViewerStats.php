<?php

declare(strict_types=1);

namespace App\Video\Application;

use App\Encoder\Domain\SourceEvent;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Kennzahlen der Zuschauer eines Senders aus stats_video_sessions. Sie stehen neben der Hörerstatistik und gehen in
 * keine ihrer Zahlen ein. Gezählt werden wie dort nur Sitzungen ab der Mindestdauer und ohne Ausschlussgrund.
 */
final readonly class ViewerStats
{
    private const FORMAT = 'Y-m-d H:i:sP';

    public function __construct(private Connection $db, private ClockInterface $clock)
    {
    }

    /**
     * Sitzungen (im Zeitraum begonnen), verschiedene Zuschauer, Sehdauer im Zeitraum, Sehdauer je Sitzung, die im
     * Zeitraum lief, und die höchste Zahl gleichzeitiger Zuschauer.
     *
     * @return array{sessions: int, viewers: int, watch_seconds: int, average_duration_seconds: int, peak_concurrent: int}
     */
    public function totals(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $params = ['from' => $from->format(self::FORMAT), 'to' => $to->format(self::FORMAT), 'station' => $stationId];
        $row = $this->db->fetchAssociative(
            'SELECT count(*) FILTER (WHERE started_at >= :from) AS sessions, count(*) AS active, count(DISTINCT listener_key) AS viewers,
                    COALESCE(floor(sum(EXTRACT(EPOCH FROM (LEAST(ended_at, :to) - GREATEST(started_at, :from))))), 0) AS watch_seconds
               FROM stats_video_sessions
              WHERE station_id = :station AND counted AND started_at < :to AND ended_at > :from',
            $params,
        );
        // Ende vor Beginn zum selben Zeitpunkt: Wer geht, während ein anderer kommt, sah nicht gleichzeitig zu.
        $peak = $this->db->fetchOne(
            'SELECT COALESCE(max(concurrent), 0) FROM (
                 SELECT sum(step) OVER (ORDER BY at, step) AS concurrent FROM (
                     SELECT GREATEST(started_at, :from) AS at, 1 AS step FROM stats_video_sessions
                      WHERE station_id = :station AND counted AND started_at < :to AND ended_at > :from
                     UNION ALL
                     SELECT LEAST(ended_at, :to), -1 FROM stats_video_sessions
                      WHERE station_id = :station AND counted AND started_at < :to AND ended_at > :from
                 ) AS steps
             ) AS running',
            $params,
        );
        $active = (int) ($row['active'] ?? 0);
        $seconds = (int) ($row['watch_seconds'] ?? 0);

        return [
            'sessions' => (int) ($row['sessions'] ?? 0),
            'viewers' => (int) ($row['viewers'] ?? 0),
            'watch_seconds' => $seconds,
            'average_duration_seconds' => $active === 0 ? 0 : (int) round($seconds / $active),
            'peak_concurrent' => (int) $peak,
        ];
    }

    /**
     * Abgerufene Segmente je Qualität, die meistgesehene zuerst, bei Gleichstand die höhere.
     *
     * @return list<array{quality: string, segments: int, share_percent: float}>
     */
    public function qualities(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT v.key AS quality, sum(v.value::int) AS segments
               FROM stats_video_sessions s, jsonb_each_text(s.hls_variants) AS v
              WHERE s.station_id = :station AND s.counted AND s.started_at < :to AND s.ended_at > :from
              GROUP BY v.key ORDER BY segments DESC, NULLIF(regexp_replace(v.key, \'[^0-9]\', \'\', \'g\'), \'\')::bigint DESC NULLS LAST, quality',
            ['from' => $from->format(self::FORMAT), 'to' => $to->format(self::FORMAT), 'station' => $stationId],
        );
        $all = array_sum(array_map('intval', array_column($rows, 'segments')));

        return array_map(static fn (array $row): array => [
            'quality' => (string) $row['quality'],
            'segments' => (int) $row['segments'],
            'share_percent' => round((int) $row['segments'] * 100 / max(1, $all), 1),
        ], $rows);
    }

    /**
     * Je Tag (Ortszeit) die dort begonnenen Sitzungen mit ihrer ganzen Dauer.
     *
     * @return list<array{day: string, sessions: int, viewers: int, watch_seconds: int}>
     */
    public function days(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT to_char(started_at AT TIME ZONE :zone, 'YYYY-MM-DD') AS day, count(*) AS sessions, count(DISTINCT listener_key) AS viewers,
                    sum(duration_seconds) AS watch_seconds
               FROM stats_video_sessions
              WHERE station_id = :station AND counted AND started_at >= :from AND started_at < :to
              GROUP BY 1 ORDER BY 1",
            ['from' => $from->format(self::FORMAT), 'to' => $to->format(self::FORMAT), 'station' => $stationId, 'zone' => $from->getTimezone()->getName()],
        );

        return array_map(static fn (array $row): array => [
            'day' => (string) $row['day'],
            'sessions' => (int) $row['sessions'],
            'viewers' => (int) $row['viewers'],
            'watch_seconds' => (int) $row['watch_seconds'],
        ], $rows);
    }

    /**
     * Ob der Sender im Zeitraum Bild gesendet hat: Die Annahme hat eine Verbindung oder ihr Ende gemeldet, die
     * Übertragung lief von vorher durch, oder es gibt Zuschauer.
     */
    public function broadcast(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        $params = ['from' => $from->format(self::FORMAT), 'to' => $to->format(self::FORMAT), 'station' => $stationId];
        // Eine laufende Übertragung zählt für jeden Zeitraum, der schon begonnen hat.
        $params['begun'] = $this->clock->now() >= $from ? 'true' : 'false';

        return (bool) $this->db->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM source_events WHERE station_id = :station AND type IN (:types) AND occurred_at >= :from AND occurred_at < :to)
                 OR EXISTS (SELECT 1 FROM video_channels WHERE station_id = :station AND connected_at IS NOT NULL AND connected_at < :to AND :begun::boolean)
                 OR EXISTS (SELECT 1 FROM stats_video_sessions WHERE station_id = :station AND started_at < :to AND ended_at > :from)',
            $params + ['types' => [SourceEvent::VIDEO_CONNECTED, SourceEvent::VIDEO_DISCONNECTED]],
            ['types' => ArrayParameterType::STRING],
        );
    }

    /**
     * Teil der Mediadaten; null, wenn der Sender im Zeitraum kein Bild gesendet hat.
     *
     * @return array{totals: array<string, int>, qualities: list<array<string, mixed>>}|null
     */
    public function report(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        if (!$this->broadcast($stationId, $from, $to)) {
            return null;
        }

        return ['totals' => $this->totals($stationId, $from, $to), 'qualities' => $this->qualities($stationId, $from, $to)];
    }
}
