<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;

/**
 * Hörgewohnheiten: zu welcher Uhrzeit, wie lange und worüber gehört wird. Gezählt wird wie in KpiQuery.
 *
 * - Uhrzeit: Hörzeit je Stunde des Tages in Ortszeit, geteilt durch die erfasste Zeit dieser Stunde im Zeitraum.
 * - Typische Hördauer: Median der Sitzungen, die im Zeitraum begannen, mit ihrer ganzen Dauer. Die Hälfte hörte kürzer,
 *   die andere länger; wenige Dauerhörer verschieben den Wert kaum.
 * - Medium: Gerät, Player, Weg oder Stream. Die Hörzeit zählt mit dem Teil im Zeitraum; ein leerer Name heißt unbekannt.
 * - Tage: Werktage sind Montag bis Freitag. Die Hörzeit richtet sich nach dem Tag der Stunde, die Hördauer nach dem Tag
 *   des Beginns.
 */
final readonly class ListeningHabits
{
    public const DAYS = ['all' => [1, 2, 3, 4, 5, 6, 7], 'workdays' => [1, 2, 3, 4, 5], 'weekend' => [6, 7]];
    /** Ausdruck in stats_sessions je Aufteilung. */
    public const MEDIA = ['device' => "COALESCE(device, '')", 'player' => "COALESCE(player, '')", 'channel' => 'channel', 'stream' => "COALESCE(streams->>0, '')"];

    public function __construct(
        private Connection $db,
        private KpiQuery $kpis,
        private SettingsRegistry $settings,
    ) {
    }

    /**
     * @param key-of<self::DAYS>  $days
     * @param key-of<self::MEDIA> $by
     *
     * @return array{
     *     sessions: int,
     *     typical_duration_seconds: ?int,
     *     hours: list<array{hour: int, sessions: ?int, listening_seconds: ?int, average_concurrent: ?float, typical_duration_seconds: ?int}>,
     *     durations: list<array{duration: string, sessions: int, sessions_percent: ?float, listening_seconds: int}>,
     *     media: list<array{medium: ?string, others: int, sessions: int, listening_seconds: int, share_percent: ?float, typical_duration_seconds: ?int, strongest_hour: int, hours: list<int>}>
     * }
     */
    public function measure(StatsFilter $filter, string $days, string $by): array
    {
        $media = $this->mediaHours($filter, $days, $by);
        $shown = \array_slice(array_keys($media), 0, $this->settings->int('stats.habit_rows_max'));
        $bounds = $this->durationBounds();
        $begun = $this->begunSessions($filter, $days, $by, array_map(strval(...), $shown), $bounds);

        return [
            'sessions' => $begun['all'][0]['sessions'] ?? 0,
            'typical_duration_seconds' => $begun['all'][0]['typical'] ?? null,
            'hours' => $this->hours($filter, $days, $begun['hour']),
            'durations' => self::durations($bounds, $begun['class'], $begun['all'][0]['sessions'] ?? 0),
            'media' => $this->media($filter, $by, $media, \count($shown), $begun),
        ];
    }

    /**
     * @param array<int|string, array{sessions: int, typical: int, seconds: int}> $begun
     *
     * @return list<array{hour: int, sessions: ?int, listening_seconds: ?int, average_concurrent: ?float, typical_duration_seconds: ?int}>
     */
    private function hours(StatsFilter $filter, string $days, array $begun): array
    {
        $elapsed = $this->kpis->elapsedByWeekHour($filter);
        $sessions = $seconds = $time = array_fill(0, 24, 0);
        foreach ($this->kpis->rows($filter, 'weekday') as $cell) {
            if (\in_array((int) $cell['weekday'], self::DAYS[$days], true)) {
                $hour = (int) $cell['hour'];
                $sessions[$hour] += (int) $cell['sessions'];
                $seconds[$hour] += (int) $cell['listening_seconds'];
                $time[$hour] += $elapsed[$cell['weekday'].'-'.$hour] ?? 0;
            }
        }
        $rows = [];
        foreach (range(0, 23) as $hour) {
            $recorded = $time[$hour] > 0;
            $rows[] = [
                'hour' => $hour,
                'sessions' => $recorded ? $sessions[$hour] : null,
                'listening_seconds' => $recorded ? $seconds[$hour] : null,
                'average_concurrent' => $recorded ? round($seconds[$hour] / $time[$hour], 2) : null,
                'typical_duration_seconds' => $begun[$hour]['typical'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @param list<int>                                                           $bounds
     * @param array<int|string, array{sessions: int, typical: int, seconds: int}> $begun
     *
     * @return list<array{duration: string, sessions: int, sessions_percent: ?float, listening_seconds: int}>
     */
    private static function durations(array $bounds, array $begun, int $total): array
    {
        $rows = [];
        for ($class = 0; $class <= \count($bounds); ++$class) {
            $sessions = $begun[$class]['sessions'] ?? 0;
            $rows[] = [
                'duration' => self::durationLabel($bounds[$class - 1] ?? null, $bounds[$class] ?? null),
                'sessions' => $sessions,
                'sessions_percent' => $total > 0 ? round(100 * $sessions / $total, 1) : null,
                'listening_seconds' => $begun[$class]['seconds'] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * @param array<int|string, non-empty-list<int>>                                             $media
     * @param array<string, array<int|string, array{sessions: int, typical: int, seconds: int}>> $begun
     *
     * @return list<array{medium: ?string, others: int, sessions: int, listening_seconds: int, share_percent: ?float, typical_duration_seconds: ?int, strongest_hour: int, hours: list<int>}>
     */
    private function media(StatsFilter $filter, string $by, array $media, int $shown, array $begun): array
    {
        $labels = $by === 'stream' ? $this->kpis->streamLabels($filter->stationId) : null;
        $total = (int) array_sum(array_map(array_sum(...), $media));
        $rows = [];
        foreach (\array_slice($media, 0, $shown, true) as $medium => $hours) {
            $name = $labels === null ? (string) $medium : ($labels[(string) $medium] ?? '');
            $rows[] = self::medium($name, 0, $hours, $total, $begun['medium'][$medium] ?? null);
        }
        $rest = \array_slice($media, $shown, null, true);
        if ($rest !== []) {
            $hours = array_map(static fn (int $hour): int => (int) array_sum(array_column($rest, $hour)), range(0, 23));
            $rows[] = self::medium(null, \count($rest), $hours, $total, $begun['rest'][0] ?? null);
        }

        return $rows;
    }

    /**
     * @param non-empty-list<int>                                 $hours
     * @param array{sessions: int, typical: int, seconds: int}|null $begun
     *
     * @return array{medium: ?string, others: int, sessions: int, listening_seconds: int, share_percent: ?float, typical_duration_seconds: ?int, strongest_hour: int, hours: list<int>}
     */
    private static function medium(?string $medium, int $others, array $hours, int $total, ?array $begun): array
    {
        $seconds = (int) array_sum($hours);

        return [
            'medium' => $medium,
            'others' => $others,
            'sessions' => $begun['sessions'] ?? 0,
            'listening_seconds' => $seconds,
            'share_percent' => $total > 0 ? round(100 * $seconds / $total, 1) : null,
            'typical_duration_seconds' => $begun['typical'] ?? null,
            'strongest_hour' => (int) array_search(max($hours), $hours, true),
            'hours' => $hours,
        ];
    }

    /**
     * Hörsekunden im Zeitraum je Medium und Stunde des Tages, das Medium mit der meisten Hörzeit zuerst.
     *
     * @return array<int|string, non-empty-list<int>>
     */
    private function mediaHours(StatsFilter $filter, string $days, string $by): array
    {
        [$where, $params] = self::sessionWhere($filter, 'ended_at > ?');
        $from = $filter->from->getTimestamp();
        $to = $filter->to->getTimestamp();
        $zone = $filter->from->getTimezone()->getName();
        $seconds = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT medium, extract(hour FROM to_timestamp(h) AT TIME ZONE ?)::int AS hour, sum(seconds) AS seconds
               FROM (
                     SELECT medium, h, sum(LEAST(e, h + 3600, ?) - GREATEST(s, h, ?)) AS seconds
                       FROM (
                             SELECT '.self::MEDIA[$by].' AS medium, floor(extract(epoch FROM started_at))::bigint AS s,
                                    floor(extract(epoch FROM started_at))::bigint + duration_seconds AS e
                               FROM stats_sessions WHERE '.$where.' OFFSET 0 -- Beginn und Ende je Sitzung nur einmal rechnen
                            ) AS sessions
                      CROSS JOIN LATERAL generate_series(GREATEST(s, ?) / 3600 * 3600, LEAST(e, ?) - 1, 3600) AS h
                      GROUP BY 1, 2
                    ) AS hours
              WHERE extract(isodow FROM to_timestamp(h) AT TIME ZONE ?)::int = ANY(?::int[])
              GROUP BY 1, 2',
            [$zone, $to, $from, ...$params, $from, $to, $zone, self::array(self::DAYS[$days])],
        ) as $row) {
            $seconds[(string) $row['medium']][(int) $row['hour']] = (int) $row['seconds'];
        }
        $media = array_map(static fn (array $hours): array => array_map(static fn (int $hour): int => $hours[$hour] ?? 0, range(0, 23)), $seconds);
        uksort($media, static fn (int|string $a, int|string $b): int => [array_sum($media[$b]), (string) $a] <=> [array_sum($media[$a]), (string) $b]);

        return $media;
    }

    /**
     * Sitzungen, die im Zeitraum begannen, mit Median und Summe ihrer ganzen Dauer: zusammen (all), je Stunde des Beginns
     * (hour), je Klasse der Dauer (class), je gezeigtem Medium (medium) und für die übrigen Medien (rest).
     *
     * @param list<string> $shown
     * @param list<int>    $bounds
     *
     * @return array{all: array<int|string, array{sessions: int, typical: int, seconds: int}>, hour: array<int|string, array{sessions: int, typical: int, seconds: int}>, class: array<int|string, array{sessions: int, typical: int, seconds: int}>, medium: array<int|string, array{sessions: int, typical: int, seconds: int}>, rest: array<int|string, array{sessions: int, typical: int, seconds: int}>}
     */
    private function begunSessions(StatsFilter $filter, string $days, string $by, array $shown, array $bounds): array
    {
        [$where, $params] = self::sessionWhere($filter, 'started_at >= ?');
        $zone = $filter->from->getTimezone()->getName();
        $result = ['all' => [], 'hour' => [], 'class' => [], 'medium' => [], 'rest' => []];
        foreach ($this->db->fetchAllAssociative(
            'SELECT GROUPING(hour) AS no_hour, GROUPING(class) AS no_class, GROUPING(medium) AS no_medium, hour, class, medium,
                    count(*) AS sessions, round(percentile_cont(0.5) WITHIN GROUP (ORDER BY duration_seconds))::int AS typical, sum(duration_seconds) AS seconds
               FROM (
                     SELECT extract(hour FROM started_at AT TIME ZONE ?)::int AS hour, width_bucket(duration_seconds, ?::int[]) AS class,
                            CASE WHEN '.self::MEDIA[$by].' IN (SELECT jsonb_array_elements_text(?::jsonb)) THEN '.self::MEDIA[$by].' END AS medium,
                            duration_seconds
                       FROM stats_sessions WHERE '.$where.' AND extract(isodow FROM started_at AT TIME ZONE ?)::int = ANY(?::int[])
                    ) AS sessions
              GROUP BY GROUPING SETS ((), (hour), (class), (medium))',
            [$zone, self::array($bounds), json_encode($shown, \JSON_THROW_ON_ERROR), ...$params, $zone, self::array(self::DAYS[$days])],
        ) as $row) {
            $values = ['sessions' => (int) $row['sessions'], 'typical' => (int) $row['typical'], 'seconds' => (int) $row['seconds']];
            if ($values['sessions'] === 0) {
                continue;
            }
            match (true) {
                (int) $row['no_hour'] === 0 => $result['hour'][(int) $row['hour']] = $values,
                (int) $row['no_class'] === 0 => $result['class'][(int) $row['class']] = $values,
                (int) $row['no_medium'] === 0 && $row['medium'] === null => $result['rest'][0] = $values,
                (int) $row['no_medium'] === 0 => $result['medium'][(string) $row['medium']] = $values,
                default => $result['all'][0] = $values,
            };
        }

        return $result;
    }

    /** @return array{string, list<string>} */
    private static function sessionWhere(StatsFilter $filter, string $since): array
    {
        $where = 'station_id = ? AND counted AND started_at < ? AND '.$since;
        $params = [$filter->stationId, $filter->to->format('Y-m-d H:i:sP'), $filter->from->format('Y-m-d H:i:sP')];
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

    /** @return list<int> Grenzen der Dauerklassen in Sekunden, aufsteigend */
    private function durationBounds(): array
    {
        $minutes = array_map(intval(...), $this->settings->list('stats.duration_classes'));
        sort($minutes);

        return array_map(static fn (int $m): int => $m * 60, $minutes);
    }

    private static function durationLabel(?int $from, ?int $to): string
    {
        $hours = static fn (int $seconds): bool => $seconds % 3600 === 0;
        $text = static fn (int $seconds): string => $hours($seconds) ? intdiv($seconds, 3600).' Std.' : intdiv($seconds, 60).' Min.';

        return match (true) {
            $from === null && $to === null => 'alle',
            $from === null => 'unter '.$text((int) $to),
            $to === null => 'ab '.$text($from),
            $hours($from) === $hours($to) => intdiv($from, $hours($from) ? 3600 : 60).' bis '.$text($to),
            default => $text($from).' bis '.$text($to),
        };
    }

    /** @param list<int> $values */
    private static function array(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }
}
