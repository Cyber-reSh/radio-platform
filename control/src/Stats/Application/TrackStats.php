<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Hörer je Titel: einzelne Hörer mit einer gezählten Sitzung während des Titels und gleichzeitige Hörer im
 * Durchschnitt (Hörsekunden geteilt durch die Länge des Titels). Ein Titel ohne Ende läuft bis jetzt.
 * Neueste zuerst, höchstens stats.track_rows_max Titel.
 */
final readonly class TrackStats
{
    public function __construct(
        private Connection $db,
        private OverlapQuery $overlap,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @return list<array<string, string|int|float|null>> */
    public function rows(StatsFilter $filter): array
    {
        $now = $this->clock->now()->getTimestamp();
        $plays = $this->db->fetchAllAssociative(
            'SELECT floor(extract(epoch FROM started_at))::bigint AS started, floor(extract(epoch FROM ended_at))::bigint AS ended, artist, title, raw_title
               FROM track_plays WHERE station_id = ? AND started_at >= ? AND started_at < ?
              ORDER BY started_at DESC LIMIT ?',
            [$filter->stationId, $filter->from->format('Y-m-d H:i:sP'), $filter->to->format('Y-m-d H:i:sP'), $this->settings->int('stats.track_rows_max')],
        );
        $windows = [];
        foreach ($plays as $play) {
            $start = (int) $play['started'];
            $windows[] = [$start, max($start + 1, $play['ended'] === null ? $now : (int) $play['ended'])];
        }
        $measured = $this->overlap->measure($filter, $windows);
        $zone = new \DateTimeZone(date_default_timezone_get());
        $rows = [];
        foreach ($plays as $index => $play) {
            [$start, $end] = $windows[$index];
            $rows[] = [
                'played_at' => (new \DateTimeImmutable('@'.$start))->setTimezone($zone)->format(\DATE_ATOM),
                'ended_at' => $play['ended'] === null ? null : (new \DateTimeImmutable('@'.$end))->setTimezone($zone)->format(\DATE_ATOM),
                'artist' => $play['artist'] === null ? null : (string) $play['artist'],
                'title' => $play['title'] === null ? null : (string) $play['title'],
                'raw_title' => (string) $play['raw_title'],
                'listeners' => $measured[$index]['listeners'],
                'listening_seconds' => $measured[$index]['seconds'],
                'average_concurrent' => round($measured[$index]['seconds'] / ($end - $start), 2),
            ];
        }

        return $rows;
    }
}
