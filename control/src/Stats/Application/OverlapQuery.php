<?php

declare(strict_types=1);

namespace App\Stats\Application;

use Doctrine\DBAL\Connection;

/**
 * Misst gezählte Sitzungen in beliebigen Zeitfenstern, etwa Sendungen oder Titeln, direkt aus stats_sessions:
 * Sitzungen, die im Fenster beginnen, Sitzungen, die im Fenster laufen (active), Hörsekunden im Fenster (Anteil wie in
 * den Stundenwerten) und einzelne Hörer mit Sitzung im Fenster.
 *
 * Damit die Suche je Fenster den Index über den Beginn nutzt, begrenzt sie den Beginn nach unten mit der längsten
 * Sitzung im Zeitraum.
 */
final readonly class OverlapQuery
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * @param list<array{int, int}> $windows Fenster als Unix-Sekunden [Beginn, Ende)
     *
     * @return list<array{sessions: int, active: int, seconds: int, listeners: int}> in der Reihenfolge der Fenster
     */
    public function measure(StatsFilter $filter, array $windows): array
    {
        if ($windows === []) {
            return [];
        }
        $from = min(array_column($windows, 0));
        $to = max(array_column($windows, 1));
        $filters = '';
        $params = [];
        if ($filter->streamId !== null) {
            $filters .= ' AND s.streams->>0 = ?';
            $params[] = $filter->streamId;
        }
        if ($filter->channel !== null) {
            $filters .= ' AND s.channel = ?';
            $params[] = $filter->channel;
        }
        $longest = (int) $this->db->fetchOne(
            'SELECT COALESCE(max(s.duration_seconds), 0) FROM stats_sessions s
              WHERE s.station_id = ? AND s.counted AND s.started_at < to_timestamp(?) AND s.ended_at > to_timestamp(?)'.$filters,
            [$filter->stationId, $to, $from, ...$params],
        );

        $rows = $this->db->fetchAllAssociative(
            'SELECT w.idx, x.sessions, x.active, x.seconds, x.listeners
               FROM unnest(?::int[], ?::bigint[], ?::bigint[]) AS w(idx, ws, we)
              CROSS JOIN LATERAL (
                    SELECT count(*) FILTER (WHERE s.started_at >= to_timestamp(w.ws)) AS sessions,
                           count(*) FILTER (WHERE floor(extract(epoch FROM s.started_at))::bigint + s.duration_seconds > w.ws) AS active,
                           COALESCE(sum(GREATEST(0, LEAST(floor(extract(epoch FROM s.started_at))::bigint + s.duration_seconds, w.we)
                                                    - GREATEST(floor(extract(epoch FROM s.started_at))::bigint, w.ws))), 0) AS seconds,
                           count(DISTINCT s.listener_key) AS listeners
                      FROM stats_sessions s
                     WHERE s.station_id = ? AND s.counted
                       AND s.started_at >= to_timestamp(w.ws - ? - 1) AND s.started_at < to_timestamp(w.we)
                       AND s.ended_at > to_timestamp(w.ws)'.$filters.'
              ) AS x
              ORDER BY w.idx',
            [
                '{'.implode(',', array_keys($windows)).'}',
                '{'.implode(',', array_column($windows, 0)).'}',
                '{'.implode(',', array_column($windows, 1)).'}',
                $filter->stationId,
                $longest,
                ...$params,
            ],
        );

        return array_map(static fn (array $row): array => [
            'sessions' => (int) $row['sessions'],
            'active' => (int) $row['active'],
            'seconds' => (int) $row['seconds'],
            'listeners' => (int) $row['listeners'],
        ], $rows);
    }
}
