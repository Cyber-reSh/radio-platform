<?php

declare(strict_types=1);

namespace App\UsageReports\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\UsageReports\Domain\TrackDetails;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Ausstrahlungen eines Zeitraums, jede genau einmal: Reißt die Zuspielung mitten im Titel kurz ab, bleibt es eine
 * Ausstrahlung. Sie gehört zu dem Zeitraum, in dem sie beginnt.
 */
final readonly class BroadcastLog
{
    public function __construct(private Connection $db, private SettingsRegistry $settings, private ClockInterface $clock)
    {
    }

    /**
     * Der Zeit nach sortiert. An erster Stelle steht, falls es ihn gibt, der Titel davor: Er kann in den Zeitraum hineinlaufen.
     *
     * @return list<Broadcast>
     */
    public function read(Station $station, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $stationId = $station->id()->toRfc4122();
        $added = $this->added($stationId);
        $sources = $this->sources();
        $merge = $this->settings->int('usage_reports.merge_seconds');
        $now = $this->clock->now()->getTimestamp();
        $titles = [];
        $list = [];
        $last = null;
        $rows = $this->db->iterateAssociative(
            'SELECT floor(extract(epoch FROM started_at))::bigint AS started, floor(extract(epoch FROM ended_at))::bigint AS ended, artist, title, raw_title, extra
               FROM track_plays
              WHERE station_id = :station AND started_at < :to
                AND started_at >= COALESCE((SELECT max(started_at) FROM track_plays WHERE station_id = :station AND started_at < :from), :from)
              ORDER BY started_at, id',
            ['station' => $stationId, 'from' => $from->format('Y-m-d H:i:sP'), 'to' => $to->format('Y-m-d H:i:sP')],
        );
        foreach ($rows as $row) {
            $raw = (string) $row['raw_title'];
            $key = TrackDetails::keyFor($raw);
            $extra = json_decode((string) $row['extra'], true);
            $delivered = array_filter(['artist' => $row['artist'], 'title' => $row['title']], static fn (mixed $v): bool => \is_string($v) && $v !== '')
                + RecordingFields::delivered(\is_array($extra) ? $extra : [], $sources);
            $title = $titles[$key] ??= new LoggedTitle($raw, $added[$key]['fields'] ?? [], $added[$key]['is_music'] ?? true);
            $title->delivered += $delivered;
            $start = (int) $row['started'];
            $running = $row['ended'] === null;
            $end = max($start, $running ? $now : (int) $row['ended']);
            if ($last !== null && $last->title === $title && !$last->running && $start - $last->end <= $merge) {
                $last->playedSeconds += $end - $start;
                $last->end = $end;
                $last->running = $running;
                $last->delivered += $delivered;
                continue;
            }
            $list[] = $last = new Broadcast($title, $start, $end, $end - $start, $running, $delivered);
        }

        return $list;
    }

    /** @return array<string, array{fields: array<string, string>, is_music: bool}> je Schlüssel des Titels */
    private function added(string $stationId): array
    {
        $result = [];
        foreach ($this->db->fetchAllAssociative('SELECT * FROM track_details WHERE station_id = ?', [$stationId]) as $row) {
            $fields = [];
            foreach (TrackDetails::FIELDS as $field) {
                if (\is_string($row[$field]) && $row[$field] !== '') {
                    $fields[$field] = $row[$field];
                }
            }
            $result[(string) $row['track_key']] = ['fields' => $fields, 'is_music' => $row['is_music'] === true];
        }

        return $result;
    }

    /** @return array<string, list<string>> */
    private function sources(): array
    {
        $result = [];
        foreach ($this->settings->list('usage_reports.source_fields') as $entry) {
            [$field, $name] = explode('=', $entry, 2);
            $result[$field][] = strtolower($name);
        }

        return $result;
    }
}
