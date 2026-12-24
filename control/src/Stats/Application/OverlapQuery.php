<?php

declare(strict_types=1);

namespace App\Stats\Application;

use Doctrine\DBAL\Connection;

/**
 * Misst gezählte Sitzungen in beliebigen Zeitfenstern, etwa Sendungen oder Titeln, direkt aus stats_sessions:
 * Sitzungen, die im Fenster beginnen, Sitzungen, die im Fenster laufen (active), Hörsekunden im Fenster (Anteil wie in
 * den Stundenwerten) und einzelne Hörer mit Sitzung im Fenster.
 *
 * Die Abfrage liest jede Sitzung einmal und findet ihre Fenster über zwei aufsteigende Listen (width_bucket): die
 * Anfänge der Fenster und das späteste Ende bis zu jedem Fenster. So bleiben auch viele kurze Fenster hintereinander
 * schnell, in denen dieselbe lange Sitzung immer wieder vorkommt.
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
        $filters = '';
        $params = [];
        if ($filter->streamId !== null) {
            $filters .= ' AND streams->>0 = ?';
            $params[] = $filter->streamId;
        }
        if ($filter->channel !== null) {
            $filters .= ' AND channel = ?';
            $params[] = $filter->channel;
        }
        $sorted = $windows;
        asort($sorted);
        $starts = array_column($sorted, 0);
        $ends = array_column($sorted, 1);
        $latestEnds = [];
        foreach ($ends as $end) {
            $latestEnds[] = max($end, end($latestEnds) ?: $end);
        }

        // s und f: Beginn abgerundet und Ende aufgerundet auf volle Sekunden, damit nur ganze Zahlen verglichen werden.
        $rows = $this->db->fetchAllAssociative(
            'WITH w AS (SELECT * FROM unnest(?::bigint[], ?::bigint[]) WITH ORDINALITY AS w(ws, we, i)),
                  x AS (SELECT listener_key, duration_seconds AS d, floor(extract(epoch FROM started_at))::bigint AS s, ceil(extract(epoch FROM ended_at))::bigint AS f
                          FROM stats_sessions
                         WHERE station_id = ? AND counted AND started_at < to_timestamp(?) AND ended_at > to_timestamp(?)'.$filters.')
             SELECT i, sum(sessions) AS sessions, sum(active) AS active, sum(seconds) AS seconds, count(*) AS listeners
               FROM (SELECT w.i, x.listener_key, count(*) FILTER (WHERE x.s >= w.ws) AS sessions, count(*) FILTER (WHERE x.s + x.d > w.ws) AS active,
                            sum(GREATEST(0, LEAST(x.s + x.d, w.we) - GREATEST(x.s, w.ws))) AS seconds
                       FROM x
                      CROSS JOIN LATERAL generate_series(width_bucket(x.s, ?::bigint[]) + 1, width_bucket(x.f - 1, ?::bigint[])) AS n(i)
                       JOIN w ON w.i = n.i AND w.we > x.s
                      GROUP BY 1, 2) AS per_listener
              GROUP BY 1',
            [self::list($starts), self::list($ends), $filter->stationId, max($ends), min($starts), ...$params, self::list($latestEnds), self::list($starts)],
        );

        $order = array_keys($sorted);
        $measured = array_fill(0, \count($windows), ['sessions' => 0, 'active' => 0, 'seconds' => 0, 'listeners' => 0]);
        foreach ($rows as $row) {
            $measured[$order[(int) $row['i'] - 1]] = [
                'sessions' => (int) $row['sessions'],
                'active' => (int) $row['active'],
                'seconds' => (int) $row['seconds'],
                'listeners' => (int) $row['listeners'],
            ];
        }

        return $measured;
    }

    /** @param list<int> $values */
    private static function list(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
