<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;

/**
 * Verdichtet gezählte Sitzungen zu Stundenwerten (stats_hourly), gleichzeitigen Hörern je Viertelstunde
 * (stats_quarter_hours) und einzelnen Hörern je Tag, Woche und Monat (stats_uniques, mit Filter nach Stream und Weg
 * stats_filtered_uniques).
 *
 * Gerechnet werden nur Stunden, die in stats_dirty_hours warten. Ein Lauf nimmt sie mit FOR UPDATE SKIP LOCKED, damit
 * zwei Worker nie dieselbe Stunde rechnen. Jede Stunde wird vollständig aus den Sitzungen neu gerechnet; ein zweiter
 * Lauf über dieselbe Stunde ergibt dieselben Werte.
 *
 * Regeln:
 * - Eine Sitzung zählt als Sitzung in der Stunde, in der sie beginnt, und mit ihren Sekunden in jeder Stunde, die sie
 *   berührt. Sekundengenau: Beginn auf die volle Sekunde abgerundet, Ende = Beginn + duration_seconds. So ergibt die
 *   Summe über alle Stunden genau die Hördauer der Sitzung.
 * - Wer schon vor der Stunde zuhörte, steht in carried_sessions. In einem Abschnitt liefen damit die Sitzungen, die in
 *   ihm begannen, und die carried_sessions seiner ersten Stunde.
 * - Stream ist der Stream, mit dem die Sitzung begann.
 * - Gleichzeitige Hörer: höchster Stand und Durchschnitt (Sekunden geteilt durch 900) je Viertelstunde, für den ganzen
 *   Sender (scope '') sowie je Stream ('stream:<id>') und je Verbreitungsweg ('channel:<name>').
 * - Einzelne Hörer: verschiedene Hörer-Schlüssel mit gezählter Sitzung im Zeitraum (Ortszeit). Der Schlüssel wechselt
 *   mit dem Monat; eine Woche über die Monatsgrenze zählt einen Hörer deshalb in beiden Monaten.
 */
final readonly class Aggregator
{
    /** Stream-Schlüssel für Sitzungen, deren Stream gelöscht wurde. */
    public const NO_STREAM = '00000000-0000-0000-0000-000000000000';
    private const QUARTER = 900;

    public function __construct(private Connection $db, private SettingsRegistry $settings)
    {
    }

    /** Rechnet wartende Stunden; gibt die Zahl der gerechneten Stunden zurück. */
    public function run(): int
    {
        return $this->db->transactional(function (): int {
            $claimed = $this->db->fetchAllAssociative(
                'SELECT station_id, hour FROM stats_dirty_hours ORDER BY station_id, hour LIMIT ? FOR UPDATE SKIP LOCKED',
                [$this->settings->int('stats.aggregate_batch_hours')],
            );
            $periods = [];
            $zone = new \DateTimeZone(date_default_timezone_get());
            foreach ($claimed as $row) {
                $station = (string) $row['station_id'];
                $hour = new \DateTimeImmutable((string) $row['hour']);
                $this->recomputeHour($station, $hour);
                foreach ([$hour, $hour->modify('+3599 seconds')] as $moment) {
                    $day = $moment->setTimezone($zone)->setTime(0, 0);
                    $periods[$station.'|day|'.$day->format('Y-m-d')] = true;
                    $periods[$station.'|week|'.$day->modify('monday this week')->format('Y-m-d')] = true;
                    $periods[$station.'|month|'.$day->modify('first day of this month')->format('Y-m-d')] = true;
                }
                $this->db->executeStatement('DELETE FROM stats_dirty_hours WHERE station_id = ? AND hour = ?', [$station, $row['hour']]);
            }
            foreach (array_keys($periods) as $period) {
                [$station, $kind, $start] = explode('|', (string) $period, 3);
                $this->recomputeUniques($station, $kind, $start, $zone);
            }

            return \count($claimed);
        });
    }

    /** Alle Stunden eines Senders im Zeitraum zum Neurechnen vormerken, etwa nach einer Änderung der Zählregeln. */
    public function markRange(string $stationId, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $this->db->executeStatement(
            "INSERT INTO stats_dirty_hours (station_id, hour)
             SELECT ?, h FROM generate_series(date_trunc('hour', ?::timestamptz AT TIME ZONE 'UTC') AT TIME ZONE 'UTC', ?::timestamptz, interval '1 hour') AS h
             ON CONFLICT DO NOTHING",
            [$stationId, $from->format('Y-m-d H:i:sP'), $to->format('Y-m-d H:i:sP')],
        );
    }

    private function recomputeHour(string $station, \DateTimeImmutable $hour): void
    {
        $from = $hour->getTimestamp();
        $to = $from + 3600;
        $sessions = $this->db->fetchAllAssociative(
            "SELECT floor(extract(epoch FROM started_at))::bigint AS start, duration_seconds,
                    COALESCE(streams->>0, ?) AS stream_id, channel, COALESCE(country, '') AS country, COALESCE(region, '') AS region
               FROM stats_sessions
              WHERE station_id = ? AND counted AND started_at < ? AND ended_at > ?",
            [self::NO_STREAM, $station, gmdate('Y-m-d H:i:s+00', $to), gmdate('Y-m-d H:i:s+00', $from - 1)],
        );

        $hourly = [];
        $intervals = [];
        foreach ($sessions as $row) {
            $start = (int) $row['start'];
            $end = $start + (int) $row['duration_seconds'];
            $seconds = min($end, $to) - max($start, $from);
            if ($seconds <= 0) {
                continue;
            }
            $key = implode("\n", [$row['stream_id'], $row['channel'], $row['country'], $row['region']]);
            $hourly[$key] ??= ['sessions' => 0, 'carried' => 0, 'seconds' => 0];
            ++$hourly[$key][$start >= $from ? 'sessions' : 'carried'];
            $hourly[$key]['seconds'] += $seconds;
            foreach (['', 'stream:'.$row['stream_id'], 'channel:'.$row['channel']] as $scope) {
                $intervals[$scope][] = [max($start, $from), min($end, $to)];
            }
        }

        $hourText = gmdate('Y-m-d H:i:s+00', $from);
        $this->db->executeStatement('DELETE FROM stats_hourly WHERE station_id = ? AND hour = ?', [$station, $hourText]);
        foreach ($hourly as $key => $values) {
            [$stream, $channel, $country, $region] = explode("\n", (string) $key, 4);
            $this->db->insert('stats_hourly', [
                'station_id' => $station, 'stream_id' => $stream, 'hour' => $hourText, 'channel' => $channel,
                'country' => $country, 'region' => $region, 'sessions' => $values['sessions'], 'carried_sessions' => $values['carried'],
                'listening_seconds' => $values['seconds'],
            ]);
        }

        $this->db->executeStatement(
            'DELETE FROM stats_quarter_hours WHERE station_id = ? AND quarter_start >= ? AND quarter_start < ?',
            [$station, $hourText, gmdate('Y-m-d H:i:s+00', $to)],
        );
        foreach ($intervals as $scope => $list) {
            for ($quarter = $from; $quarter < $to; $quarter += self::QUARTER) {
                [$peak, $seconds] = self::concurrency($list, $quarter, $quarter + self::QUARTER);
                if ($seconds === 0) {
                    continue;
                }
                $this->db->insert('stats_quarter_hours', [
                    'station_id' => $station, 'scope' => (string) $scope, 'quarter_start' => gmdate('Y-m-d H:i:s+00', $quarter),
                    'peak_concurrent' => $peak, 'avg_concurrent' => number_format($seconds / self::QUARTER, 2, '.', ''),
                ]);
            }
        }
    }

    /**
     * Höchster Stand gleichzeitiger Intervalle und Summe der Sekunden in [from, to). Intervalle sind halboffen: Wer
     * um 20:10:00 geht und wer um 20:10:00 kommt, hören nicht gleichzeitig.
     *
     * @param list<array{int, int}> $intervals
     *
     * @return array{int, int}
     */
    public static function concurrency(array $intervals, int $from, int $to): array
    {
        $events = [];
        $seconds = 0;
        foreach ($intervals as [$start, $end]) {
            $start = max($start, $from);
            $end = min($end, $to);
            if ($end <= $start) {
                continue;
            }
            $seconds += $end - $start;
            $events[] = [$start, 1];
            $events[] = [$end, -1];
        }
        usort($events, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $current = 0;
        $peak = 0;
        foreach ($events as [, $change]) {
            $current += $change;
            $peak = max($peak, $current);
        }

        return [$peak, $seconds];
    }

    private function recomputeUniques(string $station, string $kind, string $start, \DateTimeZone $zone): void
    {
        $from = new \DateTimeImmutable($start, $zone);
        $to = $from->modify(match ($kind) {
            'day' => '+1 day',
            'week' => '+1 week',
            default => '+1 month',
        });
        $listeners = (int) $this->db->fetchOne(
            'SELECT count(DISTINCT listener_key) FROM stats_sessions
              WHERE station_id = ? AND counted AND started_at < ? AND ended_at > ?',
            [$station, $to->format('Y-m-d H:i:sP'), $from->format('Y-m-d H:i:sP')],
        );
        $this->db->executeStatement(
            'INSERT INTO stats_uniques (station_id, period_kind, period_start, listeners) VALUES (?, ?, ?, ?)
             ON CONFLICT (station_id, period_kind, period_start) DO UPDATE SET listeners = EXCLUDED.listeners',
            [$station, $kind, $start, $listeners],
        );

        // concat_ws lässt aus, was in der Gruppe fehlt; so entstehen dieselben Bereiche wie in StatsFilter::listenerScope().
        $this->db->executeStatement('DELETE FROM stats_filtered_uniques WHERE station_id = ? AND period_kind = ? AND period_start = ?', [$station, $kind, $start]);
        $this->db->executeStatement(
            "INSERT INTO stats_filtered_uniques (station_id, scope, period_kind, period_start, listeners)
             SELECT ?, scope, ?, ?, count(*)
               FROM (SELECT concat_ws(' ', 'stream:' || stream_id, 'channel:' || channel) AS scope
                       FROM (SELECT DISTINCT COALESCE(streams->>0, ?) AS stream_id, channel, listener_key FROM stats_sessions
                              WHERE station_id = ? AND counted AND started_at < ? AND ended_at > ?) AS s
                      GROUP BY listener_key, GROUPING SETS ((stream_id), (channel), (stream_id, channel))) AS x
              GROUP BY scope",
            [$station, $kind, $start, self::NO_STREAM, $station, $to->format('Y-m-d H:i:sP'), $from->format('Y-m-d H:i:sP')],
        );
    }
}
