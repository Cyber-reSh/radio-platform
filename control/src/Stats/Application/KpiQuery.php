<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Programme\Application\ShowSchedule;
use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Kennzahlen eines Senders aus den verdichteten Werten. Gezählt werden nur gezählte Sitzungen (ab Mindestdauer, ohne
 * Filtertreffer).
 *
 * Definitionen:
 * - Sitzungen: gezählte Sitzungen, die im Zeitraum beginnen.
 * - Hörstunden: Hörsekunden im Zeitraum; eine Sitzung über die Grenze zählt mit ihrem Anteil.
 * - Durchschnittliche Hördauer: Hörsekunden im Abschnitt geteilt durch die Sitzungen, die in ihm liefen, auch wenn sie
 *   vorher begannen. Sie ist damit nie länger als der Abschnitt.
 * - Gleichzeitige Hörer im Durchschnitt: Hörsekunden geteilt durch die verstrichene Zeit, frühestens ab Beginn der
 *   Erfassung. Abschnitte ohne Erfassung und in der Zukunft bleiben leer (null); 0 heißt: Niemand hat gehört.
 * - Spitze: höchster Stand gleichzeitiger Hörer in einer Viertelstunde.
 * - Einzelne Hörer: Durchschnitt über die Tage, Wochen und Monate mit Hörern, die im Zeitraum beginnen. Laufende zählen
 *   nicht mit, weil ihnen noch Hörer fehlen; gibt es nur einen laufenden, steht sein Stand da (listeners_running).
 * - Sendungen: Termine aus dem Sendeplan, gemessen direkt an den Sitzungen; Hörer je Termin im Durchschnitt.
 * - Player, Gerät und Stadt kommen aus den Sitzungen selbst (Aufbewahrung retention.session_months), alles andere aus
 *   den Stundenwerten.
 */
final readonly class KpiQuery
{
    public const GROUPS = ['hour', 'day', 'weekday', 'region', 'channel', 'stream', 'player', 'device', 'city', 'show'];
    /** Länge der Abschnitte in stats_quarter_hours, in Sekunden. */
    private const QUARTER = 900;
    /** Sitzungen, die im Zeitraum liefen: darin begonnene und an seinem Anfang (Parameter) weiterlaufende. */
    private const ACTIVE = 'COALESCE(sum(sessions), 0) + COALESCE(sum(carried_sessions) FILTER (WHERE hour = ?), 0)';
    private const SESSION_GROUPS = ['player' => ['player'], 'device' => ['device'], 'city' => ['country', 'region', 'city']];
    private const HOURLY_GROUPS = ['region' => ['country', 'region'], 'channel' => ['channel'], 'stream' => ['stream_id']];

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
        private ShowSchedule $schedule,
        private OverlapQuery $overlap,
        private SettingsRegistry $settings,
    )
    {
    }

    /** Früheste Stunde, für die der Sender verdichtete Daten hat; null, solange es keine gibt. */
    public function recordedSince(string $stationId): ?\DateTimeImmutable
    {
        $first = $this->db->fetchOne('SELECT min(hour) FROM stats_hourly WHERE station_id = ?', [$stationId]);

        return \is_string($first) ? new \DateTimeImmutable($first) : null;
    }

    /**
     * Taugt der Zeitraum als Vergleich? Nur, wenn die Erfassung ihn weit genug abdeckt (Einstellung
     * „stats.comparison_min_coverage_percent“). Begann sie erst mitten im Zeitraum, ergäbe der Vergleich Werte wie
     * „+361.291 %“.
     */
    public function covers(StatsFilter $period): bool
    {
        $since = $this->recordedSince($period->stationId);
        if ($since === null) {
            return false;
        }
        $length = $period->to->getTimestamp() - $period->from->getTimestamp();
        $gap = (int) floor($length * (100 - $this->settings->int('stats.comparison_min_coverage_percent')) / 100);

        return $since->getTimestamp() <= $period->from->getTimestamp() + $gap;
    }

    /**
     * @return array{sessions: int, listening_seconds: int, listening_hours: float, average_duration_seconds: ?int,
     *               average_concurrent: ?float, peak_concurrent: ?int, listeners: array{day: ?int, week: ?int, month: ?int},
     *               listeners_running: array{day: bool, week: bool, month: bool}}
     */
    public function totals(StatsFilter $filter): array
    {
        [$where, $params] = $this->hourlyWhere($filter);
        $row = $this->db->fetchAssociative(
            'SELECT COALESCE(sum(sessions), 0) AS sessions, COALESCE(sum(listening_seconds), 0) AS seconds, '.self::ACTIVE.' AS active
               FROM stats_hourly WHERE '.$where,
            [self::ts($filter->from), ...$params],
        );
        $running = $this->stillRunning($filter);
        $sessions = (int) ($row['sessions'] ?? 0) - $running['sessions'];
        $seconds = (int) ($row['seconds'] ?? 0) - $running['seconds'];
        $elapsed = $this->elapsedSeconds($filter->from->getTimestamp(), $filter->to->getTimestamp(), $this->recordedFrom($filter));
        $scope = $filter->scope();
        $peak = $scope === null ? null : $this->db->fetchOne(
            'SELECT max(peak_concurrent) FROM stats_quarter_hours WHERE station_id = ? AND scope = ? AND quarter_start >= ? AND quarter_start < ?',
            [$filter->stationId, $scope, self::ts($filter->from), self::ts($running['since'] ?? $filter->to)],
        );
        if ($scope !== null && $running['since'] !== null) {
            $peak = max((int) $peak, $this->endedPeak($filter, $running['since']));
        }

        $listeners = $this->listeners($filter);

        return [
            'sessions' => $sessions,
            'listening_seconds' => $seconds,
            'listening_hours' => round($seconds / 3600, 1),
            'average_duration_seconds' => self::averageDuration($seconds, (int) ($row['active'] ?? 0) - $running['active']),
            'average_concurrent' => $elapsed > 0 ? round($seconds / $elapsed, 2) : null,
            'peak_concurrent' => $scope === null || $elapsed === 0 ? null : (int) $peak,
            'listeners' => $listeners['average'],
            'listeners_running' => $listeners['running'],
        ];
    }

    /**
     * Anteil der Sitzungen, die zum Zeitpunkt endedBy des Filters noch liefen, an den Stundenwerten; `since` ist der
     * Beginn der Viertelstunde, ab der die erste von ihnen in den gleichzeitigen Hörern steckt.
     *
     * @return array{sessions: int, active: int, seconds: int, since: ?\DateTimeImmutable}
     */
    private function stillRunning(StatsFilter $filter): array
    {
        if ($filter->endedBy === null) {
            return ['sessions' => 0, 'active' => 0, 'seconds' => 0, 'since' => null];
        }
        [$where, $params] = self::sessionWhere($filter);
        $row = $this->db->fetchAssociative(
            'SELECT count(*) FILTER (WHERE s >= x.ws) AS sessions, count(*) AS active, COALESCE(sum(LEAST(s + duration_seconds, x.we) - GREATEST(s, x.ws)), 0) AS seconds,
                    min(GREATEST(s, x.ws)) AS since
               FROM (SELECT floor(extract(epoch FROM started_at))::bigint AS s, duration_seconds FROM stats_sessions WHERE '.$where.' AND ended_at > ?) AS r,
                    (SELECT ?::bigint AS ws, ?::bigint AS we) AS x
              WHERE s + duration_seconds > x.ws',
            [...$params, self::ts($filter->endedBy), $filter->from->getTimestamp(), $filter->to->getTimestamp()],
        ) ?: [];
        $since = isset($row['since']) ? (int) $row['since'] : null;

        return [
            'sessions' => (int) ($row['sessions'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
            'seconds' => (int) ($row['seconds'] ?? 0),
            'since' => $since === null ? null : $filter->from->setTimestamp($since - $since % self::QUARTER),
        ];
    }

    /** Höchster Stand gleichzeitiger Hörer von $since bis zum Ende des Zeitraums, nur mit den bis endedBy beendeten Sitzungen. */
    private function endedPeak(StatsFilter $filter, \DateTimeImmutable $since): int
    {
        [$where, $params] = self::sessionWhere($filter);

        // Wer geht und wer im selben Moment kommt, hört nicht gleichzeitig: Abgänge (-1) stehen vor Zugängen.
        return (int) $this->db->fetchOne(
            'WITH s AS (SELECT floor(extract(epoch FROM started_at))::bigint AS a, duration_seconds FROM stats_sessions WHERE '.$where.' AND ended_at > ? AND ended_at <= ?),
                  events AS (SELECT GREATEST(a, ?::bigint) AS at, 1 AS change FROM s WHERE a + duration_seconds > ?::bigint
                             UNION ALL SELECT a + duration_seconds, -1 FROM s WHERE a + duration_seconds > ?::bigint)
             SELECT COALESCE(max(level), 0) FROM (SELECT sum(change) OVER (ORDER BY at, change ROWS UNBOUNDED PRECEDING) AS level FROM events) AS levels',
            [...$params, self::ts($since), self::ts($filter->endedBy ?? $filter->to), $since->getTimestamp(), $since->getTimestamp(), $since->getTimestamp()],
        );
    }

    /** @return list<array<string, string|int|float|null>> */
    public function rows(StatsFilter $filter, string $group): array
    {
        return match ($group) {
            'hour' => $this->timeline($filter, 'hour'),
            'day' => $this->timeline($filter, 'day'),
            'weekday' => $this->weekdays($filter),
            'region', 'channel', 'stream' => $this->hourlyBreakdown($filter, self::HOURLY_GROUPS[$group]),
            'player', 'device', 'city' => $this->sessionBreakdown($filter, self::SESSION_GROUPS[$group]),
            'show' => $this->shows($filter),
            default => throw new \InvalidArgumentException(\sprintf('Unbekannte Gruppierung „%s“.', $group)),
        };
    }

    /**
     * Kennzahlen je Sendung. Termine über die Grenze des Zeitraums zählen mit dem Teil, der in ihn fällt; Termine vor
     * Beginn der Erfassung und Termine, die noch kommen, zählen nicht mit.
     *
     * @return list<array<string, string|int|float|null>>
     */
    private function shows(StatsFilter $filter): array
    {
        $occurrences = $this->schedule->occurrences($filter->stationId, $filter->from, $filter->to);
        $windows = array_map(static fn ($o): array => [
            max($o->start->getTimestamp(), $filter->from->getTimestamp()),
            min($o->end->getTimestamp(), $filter->to->getTimestamp()),
        ], $occurrences);
        $measured = $this->overlap->measure($filter, $windows);
        $since = $this->recordedFrom($filter);
        $shows = [];
        foreach ($occurrences as $index => $occurrence) {
            $show = $shows[$occurrence->showId] ?? ['show' => $occurrence->name, 'occurrences' => 0, 'sessions' => 0, 'active' => 0, 'seconds' => 0, 'listeners' => 0, 'elapsed' => 0];
            $elapsed = $this->elapsedSeconds($windows[$index][0], $windows[$index][1], $since);
            $show['occurrences'] += $elapsed > 0 ? 1 : 0;
            $show['sessions'] += $measured[$index]['sessions'];
            $show['active'] += $measured[$index]['active'];
            $show['seconds'] += $measured[$index]['seconds'];
            $show['listeners'] += $measured[$index]['listeners'];
            $show['elapsed'] += $elapsed;
            $shows[$occurrence->showId] = $show;
        }
        $total = array_sum(array_column($shows, 'seconds'));
        $rows = [];
        foreach ($shows as $id => $show) {
            $recorded = $show['elapsed'] > 0;
            $rows[] = [
                'show_id' => (string) $id,
                'show' => $show['show'],
                'occurrences' => $show['occurrences'],
                'sessions' => $recorded ? $show['sessions'] : null,
                'listening_seconds' => $recorded ? $show['seconds'] : null,
                'average_duration_seconds' => self::averageDuration($show['seconds'], $show['active']),
                'average_concurrent' => $recorded ? round($show['seconds'] / $show['elapsed'], 2) : null,
                'average_listeners' => $recorded ? round($show['listeners'] / $show['occurrences'], 1) : null,
                'share_percent' => $recorded && $total > 0 ? round(100 * $show['seconds'] / $total, 1) : null,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['listening_seconds'], $a['show']] <=> [$a['listening_seconds'], $b['show']]);

        return $rows;
    }

    /** @return list<array<string, string|int|float|null>> */
    private function timeline(StatsFilter $filter, string $unit): array
    {
        $zone = self::zone();
        [$where, $params] = $this->hourlyWhere($filter);
        $bucket = $unit === 'hour' ? 'hour' : '(hour AT TIME ZONE ?)::date';
        $bucketParams = $unit === 'hour' ? [] : [$zone->getName()];
        $step = $unit === 'hour' ? '+1 hour' : '+1 day';
        $starts = [];
        for ($cursor = $unit === 'hour' ? $filter->from->setTimezone(new \DateTimeZone('UTC')) : $filter->from; $cursor < $filter->to; $cursor = $cursor->modify($step)) {
            $starts[] = $cursor;
        }
        $values = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT '.$bucket.' AS bucket, sum(sessions) AS sessions, sum(listening_seconds) AS seconds,
                    sum(sessions) + COALESCE(sum(carried_sessions) FILTER (WHERE hour = ANY(?::timestamptz[])), 0) AS active
               FROM stats_hourly WHERE '.$where.' GROUP BY 1',
            [...$bucketParams, '{'.implode(',', array_map(static fn (\DateTimeImmutable $s): string => '"'.self::ts($s).'"', $starts)).'}', ...$params],
        ) as $row) {
            $values[$this->bucketKey((string) $row['bucket'], $unit)] = $row;
        }
        $peaks = [];
        $scope = $filter->scope();
        if ($scope !== null) {
            $quarterBucket = $unit === 'hour' ? "date_trunc('hour', quarter_start AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'" : '(quarter_start AT TIME ZONE ?)::date';
            foreach ($this->db->fetchAllAssociative(
                'SELECT '.$quarterBucket.' AS bucket, max(peak_concurrent) AS peak FROM stats_quarter_hours
                  WHERE station_id = ? AND scope = ? AND quarter_start >= ? AND quarter_start < ? GROUP BY 1',
                [...$bucketParams, $filter->stationId, $scope, self::ts($filter->from), self::ts($filter->to)],
            ) as $row) {
                $peaks[$this->bucketKey((string) $row['bucket'], $unit)] = (int) $row['peak'];
            }
        }

        $rows = [];
        $since = $this->recordedFrom($filter);
        foreach ($starts as $cursor) {
            $key = $unit === 'hour' ? (string) $cursor->getTimestamp() : $cursor->format('Y-m-d');
            $sessions = (int) ($values[$key]['sessions'] ?? 0);
            $seconds = (int) ($values[$key]['seconds'] ?? 0);
            $elapsed = $this->elapsedSeconds($cursor->getTimestamp(), $cursor->modify($step)->getTimestamp(), $since);
            $rows[] = [
                'period' => $unit === 'hour' ? $cursor->setTimezone($zone)->format(\DATE_ATOM) : $cursor->format('Y-m-d'),
                'sessions' => $elapsed > 0 ? $sessions : null,
                'listening_seconds' => $elapsed > 0 ? $seconds : null,
                'average_duration_seconds' => self::averageDuration($seconds, (int) ($values[$key]['active'] ?? 0)),
                'average_concurrent' => $elapsed > 0 ? round($seconds / $elapsed, 2) : null,
                'peak_concurrent' => $scope === null || $elapsed === 0 ? null : ($peaks[$key] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Wochenraster: je Wochentag (1 = Montag) und Stunde in Ortszeit. Der Durchschnitt gleichzeitiger Hörer teilt durch
     * die verstrichene Zeit der erfassten Stunden dieser Art im Zeitraum.
     *
     * @return list<array<string, string|int|float|null>>
     */
    private function weekdays(StatsFilter $filter): array
    {
        $zone = self::zone();
        [$where, $params] = $this->hourlyWhere($filter);
        $values = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT extract(isodow FROM hour AT TIME ZONE ?)::int AS weekday, extract(hour FROM hour AT TIME ZONE ?)::int AS hour_of_day,
                    sum(sessions) AS sessions, sum(listening_seconds) AS seconds
               FROM stats_hourly WHERE '.$where.' GROUP BY 1, 2',
            [$zone->getName(), $zone->getName(), ...$params],
        ) as $row) {
            $values[$row['weekday'].'-'.$row['hour_of_day']] = $row;
        }
        $peaks = [];
        $scope = $filter->scope();
        if ($scope !== null) {
            foreach ($this->db->fetchAllAssociative(
                'SELECT extract(isodow FROM quarter_start AT TIME ZONE ?)::int AS weekday, extract(hour FROM quarter_start AT TIME ZONE ?)::int AS hour_of_day,
                        max(peak_concurrent) AS peak
                   FROM stats_quarter_hours WHERE station_id = ? AND scope = ? AND quarter_start >= ? AND quarter_start < ? GROUP BY 1, 2',
                [$zone->getName(), $zone->getName(), $filter->stationId, $scope, self::ts($filter->from), self::ts($filter->to)],
            ) as $row) {
                $peaks[$row['weekday'].'-'.$row['hour_of_day']] = (int) $row['peak'];
            }
        }
        $elapsed = $this->elapsedByWeekHour($filter);

        $rows = [];
        for ($weekday = 1; $weekday <= 7; ++$weekday) {
            for ($hour = 0; $hour < 24; ++$hour) {
                $key = $weekday.'-'.$hour;
                $sessions = (int) ($values[$key]['sessions'] ?? 0);
                $seconds = (int) ($values[$key]['seconds'] ?? 0);
                $time = $elapsed[$key] ?? 0;
                $rows[] = [
                    'weekday' => $weekday,
                    'hour' => $hour,
                    'sessions' => $time > 0 ? $sessions : null,
                    'listening_seconds' => $time > 0 ? $seconds : null,
                    'average_concurrent' => $time > 0 ? round($seconds / $time, 2) : null,
                    'peak_concurrent' => $scope === null || $time === 0 ? null : ($peaks[$key] ?? 0),
                ];
            }
        }

        return $rows;
    }

    /**
     * Erfasste Sekunden des Zeitraums je Wochentag (1 = Montag) und Stunde in Ortszeit.
     *
     * @return array<string, int> Schlüssel „Wochentag-Stunde“, etwa „1-17“
     */
    public function elapsedByWeekHour(StatsFilter $filter): array
    {
        $elapsed = [];
        $now = $this->clock->now();
        $since = $this->recordedFrom($filter);
        for ($cursor = $filter->from->setTimezone(new \DateTimeZone('UTC')); $cursor < $filter->to && $cursor < $now; $cursor = $cursor->modify('+1 hour')) {
            $local = $cursor->setTimezone(self::zone());
            $key = $local->format('N').'-'.(int) $local->format('G');
            $elapsed[$key] = ($elapsed[$key] ?? 0) + $this->elapsedSeconds($cursor->getTimestamp(), $cursor->getTimestamp() + 3600, $since);
        }

        return $elapsed;
    }

    /**
     * @param list<string> $columns
     *
     * @return list<array<string, string|int|float|null>>
     */
    private function hourlyBreakdown(StatsFilter $filter, array $columns): array
    {
        [$where, $params] = $this->hourlyWhere($filter);
        $list = implode(', ', $columns);
        $rows = $this->db->fetchAllAssociative(
            'SELECT '.$list.', sum(sessions) AS sessions, sum(listening_seconds) AS seconds, '.self::ACTIVE.' AS active FROM stats_hourly
              WHERE '.$where.' GROUP BY '.$list.' ORDER BY seconds DESC, '.$list,
            [self::ts($filter->from), ...$params],
        );
        if ($columns === ['stream_id']) {
            $labels = $this->streamLabels($filter->stationId);
            $rows = array_map(static fn (array $row): array => ['stream' => $labels[(string) $row['stream_id']] ?? ''] + $row, $rows);
        }

        return self::shares($rows, $columns);
    }

    /**
     * @param list<string> $columns
     *
     * @return list<array<string, string|int|float|null>>
     */
    private function sessionBreakdown(StatsFilter $filter, array $columns): array
    {
        $keys = implode(', ', array_map(static fn (string $c): string => "COALESCE($c, '') AS $c", $columns));
        $from = $filter->from->getTimestamp();
        $to = $filter->to->getTimestamp();
        [$where, $params] = self::sessionWhere($filter);
        $where .= ' AND ended_at > ?';
        $params[] = self::ts($filter->from);
        $rows = $this->db->fetchAllAssociative(
            'SELECT '.$keys.',
                    count(*) FILTER (WHERE started_at >= ?) AS sessions,
                    count(*) FILTER (WHERE s + duration_seconds > ?) AS active,
                    sum(GREATEST(0, LEAST(s + duration_seconds, ?) - GREATEST(s, ?))) AS seconds
               FROM (SELECT *, floor(extract(epoch FROM started_at))::bigint AS s FROM stats_sessions WHERE '.$where.') AS x
              GROUP BY 1'.(\count($columns) > 1 ? ', '.implode(', ', range(2, \count($columns))) : '').'
              ORDER BY seconds DESC, 1',
            [self::ts($filter->from), $from, $to, $from, ...$params],
        );

        return self::shares($rows, $columns);
    }

    /**
     * Bedingung für gezählte Sitzungen, die vor dem Ende des Zeitraums begannen, mit Stream und Weg des Filters.
     *
     * @return array{string, list<string>}
     */
    private static function sessionWhere(StatsFilter $filter): array
    {
        $where = 'station_id = ? AND counted AND started_at < ?';
        $params = [$filter->stationId, self::ts($filter->to)];
        if ($filter->streamId !== null) {
            $where .= ' AND streams->>0 = ?';
            $params[] = $filter->streamId;
        }
        if ($filter->channel !== null) {
            $where .= ' AND channel = ?';
            $params[] = $filter->channel;
        }

        return [$where, $params];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $columns
     *
     * @return list<array<string, string|int|float|null>>
     */
    private static function shares(array $rows, array $columns): array
    {
        $total = array_sum(array_map(static fn (array $r): int => (int) $r['seconds'], $rows));
        $result = [];
        foreach ($rows as $row) {
            $sessions = (int) $row['sessions'];
            $seconds = (int) $row['seconds'];
            $entry = [];
            foreach (array_diff(array_keys($row), ['sessions', 'seconds', 'active']) as $column) {
                $entry[(string) $column] = $row[$column] === null ? null : (string) $row[$column];
            }
            $result[] = $entry + [
                'sessions' => $sessions,
                'listening_seconds' => $seconds,
                'average_duration_seconds' => self::averageDuration($seconds, (int) $row['active']),
                'share_percent' => $total > 0 ? round(100 * $seconds / $total, 1) : null,
            ];
        }
        unset($columns);

        return $result;
    }

    /** @return array{average: array{day: ?int, week: ?int, month: ?int}, running: array{day: bool, week: bool, month: bool}} */
    private function listeners(StatsFilter $filter): array
    {
        // Bis hierhin muss ein Tag, eine Woche oder ein Monat zu Ende sein, um in das Mittel einzugehen.
        $limit = $filter->cut ? min($filter->to, $this->clock->now()) : $this->clock->now();
        $average = ['day' => null, 'week' => null, 'month' => null];
        $running = ['day' => false, 'week' => false, 'month' => false];
        $values = $filter->isFiltered() ? $this->liveListeners($filter, $limit) : $this->storedListeners($filter, $limit);
        foreach (array_keys($average) as $kind) {
            $average[$kind] = $values[$kind]['complete'] ?? $values[$kind]['running'] ?? null;
            $running[$kind] = !isset($values[$kind]['complete']) && isset($values[$kind]['running']);
        }

        return ['average' => $average, 'running' => $running];
    }

    /** @return array<string, array{complete?: int, running?: int}> */
    private function storedListeners(StatsFilter $filter, \DateTimeImmutable $limit): array
    {
        $values = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT period_kind, round(avg(listeners))::int AS listeners,
                    (period_start + CASE period_kind WHEN 'day' THEN interval '1 day' WHEN 'week' THEN interval '1 week' ELSE interval '1 month' END)
                        AT TIME ZONE ? > ?::timestamptz AS running
               FROM stats_uniques
              WHERE station_id = ? AND listeners > 0 AND period_start >= ? AND period_start <= ? GROUP BY 1, 3",
            [self::zone()->getName(), self::ts($limit), $filter->stationId, $filter->from->format('Y-m-d'), $filter->to->modify('-1 second')->format('Y-m-d')],
        ) as $row) {
            $values[(string) $row['period_kind']][$row['running'] === true ? 'running' : 'complete'] = (int) $row['listeners'];
        }

        return $values;
    }

    /** @return array<string, array{complete?: int, running?: int}> */
    private function liveListeners(StatsFilter $filter, \DateTimeImmutable $limit): array
    {
        $values = [];
        foreach (['day' => '1 day', 'week' => '1 week', 'month' => '1 month'] as $kind => $interval) {
            $starts = self::periodStarts($filter, $kind);
            if ($starts === []) {
                continue;
            }
            $where = 's.station_id = ? AND s.counted';
            $params = [$filter->stationId];
            if ($filter->streamId !== null) {
                $where .= ' AND s.streams->>0 = ?';
                $params[] = $filter->streamId;
            }
            if ($filter->channel !== null) {
                $where .= ' AND s.channel = ?';
                $params[] = $filter->channel;
            }
            $zone = self::zone()->getName();
            foreach ($this->db->fetchAllAssociative(
                "SELECT running, round(avg(n))::int AS listeners FROM (
                    SELECT p.start, (p.start + interval '$interval') AT TIME ZONE ? > ?::timestamptz AS running, count(DISTINCT s.listener_key) AS n
                      FROM unnest(?::timestamp[]) AS p(start)
                      JOIN stats_sessions s ON s.started_at < (p.start + interval '$interval') AT TIME ZONE ? AND s.ended_at > p.start AT TIME ZONE ?
                     WHERE $where GROUP BY p.start) AS x GROUP BY 1",
                [$zone, self::ts($limit), '{'.implode(',', array_map(static fn (string $s): string => '"'.$s.'"', $starts)).'}', $zone, $zone, ...$params],
            ) as $row) {
                $values[$kind][$row['running'] === true ? 'running' : 'complete'] = (int) $row['listeners'];
            }
        }

        return $values;
    }

    /**
     * Beginn der Tage, Wochen (Montag) und Monate, die im Zeitraum beginnen, als Ortszeit.
     *
     * @return list<string>
     */
    private static function periodStarts(StatsFilter $filter, string $kind): array
    {
        $cursor = match ($kind) {
            'day' => $filter->from,
            'week' => $filter->from->format('N') === '1' ? $filter->from : $filter->from->modify('next monday'),
            default => $filter->from->format('j') === '1' ? $filter->from : $filter->from->modify('first day of next month'),
        };
        $starts = [];
        while ($cursor < $filter->to) {
            $starts[] = $cursor->format('Y-m-d 00:00:00');
            $cursor = $cursor->modify(match ($kind) {
                'day' => '+1 day',
                'week' => '+1 week',
                default => '+1 month',
            });
        }

        return $starts;
    }

    /** @return array{string, list<string>} */
    private function hourlyWhere(StatsFilter $filter): array
    {
        $where = 'station_id = ? AND hour >= ? AND hour < ?';
        $params = [$filter->stationId, self::ts($filter->from), self::ts($filter->to)];
        if ($filter->streamId !== null) {
            $where .= ' AND stream_id = ?';
            $params[] = $filter->streamId;
        }
        if ($filter->channel !== null) {
            $where .= ' AND channel = ?';
            $params[] = $filter->channel;
        }

        return [$where, $params];
    }

    /** @return array<string, string> Stream-ID → Kürzel der Vorlage */
    public function streamLabels(string $stationId): array
    {
        $labels = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT ss.id, t.slug FROM station_streams ss JOIN stream_templates t ON t.id = ss.template_id WHERE ss.station_id = ?',
            [$stationId],
        ) as $row) {
            $labels[(string) $row['id']] = (string) $row['slug'];
        }

        return $labels;
    }

    private function bucketKey(string $bucket, string $unit): string
    {
        return $unit === 'hour' ? (string) (new \DateTimeImmutable($bucket))->getTimestamp() : substr($bucket, 0, 10);
    }

    private function recordedFrom(StatsFilter $filter): ?int
    {
        return $this->recordedSince($filter->stationId)?->getTimestamp();
    }

    /** Erfasste Sekunden von [from, to): ab Beginn der Erfassung bis jetzt; 0 ohne Erfassung. */
    private function elapsedSeconds(int $from, int $to, ?int $since): int
    {
        return $since === null ? 0 : max(0, min($to, $this->clock->now()->getTimestamp()) - max($from, $since));
    }

    private static function averageDuration(int $seconds, int $active): ?int
    {
        return $active > 0 ? intdiv($seconds, $active) : null;
    }

    private static function ts(\DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:sP');
    }

    private static function zone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }
}
