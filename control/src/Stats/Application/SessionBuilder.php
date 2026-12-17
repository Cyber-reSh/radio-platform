<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Domain\ListeningSession;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Fasst Verbindungen zu Hörsitzungen zusammen: gleicher Sender, gleicher Hörer-Schlüssel, Lücke höchstens
 * stats.session_merge_gap Sekunden. Verbindungen dürfen in beliebiger Reihenfolge kommen; eine Verbindung, die zwei
 * Sitzungen überbrückt, verschmilzt sie. Merkmale (Region, Weg, Player …) stammen vom frühesten Teil der Sitzung.
 *
 * Läuft in der Transaktion der Verarbeitung. Je Hörer und Sender gilt eine Sperre (pg_advisory_xact_lock), damit zwei
 * Worker nicht zwei Sitzungen für denselben Hörer anlegen; die Sperren werden sortiert genommen, damit sich zwei
 * Lieferungen nicht gegenseitig blockieren. Je Hörer gibt es eine Abfrage für die bestehenden Sitzungen; das
 * Zusammenfügen geschieht im Speicher.
 */
final readonly class SessionBuilder
{
    private const FEATURES = ['country', 'region', 'city', 'asn', 'user_agent', 'referer', 'channel', 'player', 'device', 'excluded_reason'];

    public function __construct(private Connection $db, private SettingsRegistry $settings)
    {
    }

    /** Name der Sperre je Sender und Hörer, für pg_advisory_xact_lock(hashtextextended(name, 0)). */
    public static function lockName(string $stationId, string $listenerKey): string
    {
        return 'stats-session:'.$stationId.':'.$listenerKey;
    }

    /** @param list<int> $connectionIds */
    public function mergeAll(array $connectionIds): void
    {
        if ($connectionIds === []) {
            return;
        }
        $this->mergeRows($this->db->fetchAllAssociative(
            'SELECT * FROM stats_connections WHERE id IN (?)',
            [$connectionIds],
            [ArrayParameterType::INTEGER],
        ));
    }

    /**
     * Eine einzelne Verbindung einordnen.
     *
     * @param array<string, mixed> $connection Zeile aus stats_connections
     */
    public function merge(array $connection): ListeningSession
    {
        return $this->mergeRows([$connection])[0];
    }

    /**
     * @param list<array<string, mixed>> $rows Zeilen aus stats_connections
     *
     * @return list<ListeningSession> die Sitzungen, die eine der Verbindungen enthalten
     */
    private function mergeRows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['station_id']."\n".(string) $row['listener_key']][] = $row;
        }
        ksort($groups, \SORT_STRING);
        $gap = $this->settings->int('stats.session_merge_gap');
        $minimum = $this->settings->int('stats.min_session_duration');
        $result = [];
        foreach ($groups as $group => $connections) {
            [$station, $key] = explode("\n", (string) $group, 2);
            $result = [...$result, ...$this->mergeGroup($station, $key, $connections, $gap, $minimum)];
        }
        $this->markDirtyHours($result);

        return $result;
    }

    /**
     * Trägt die Stunden der geänderten Sitzungen für die Verdichtung ein. Eine Sitzung wächst beim Zusammenfügen nur,
     * deshalb deckt ihr neuer Zeitraum auch die Stunden der aufgegangenen Sitzungen ab. Alle Stunden kommen sortiert in
     * einer Anweisung am Ende, damit zwei Worker beim Eintragen nicht übers Kreuz aufeinander warten.
     *
     * @param list<ListeningSession> $sessions
     */
    private function markDirtyHours(array $sessions): void
    {
        $hours = [];
        foreach ($sessions as $session) {
            $start = intdiv($session->startedAt->getTimestamp(), 3600) * 3600;
            for ($hour = $start; $hour <= $session->endedAt->getTimestamp(); $hour += 3600) {
                $hours[$session->stationId."\n".$hour] = true;
            }
        }
        if ($hours === []) {
            return;
        }
        $stations = [];
        $starts = [];
        foreach (array_keys($hours) as $entry) {
            [$station, $hour] = explode("\n", (string) $entry, 2);
            $stations[] = $station;
            $starts[] = gmdate('Y-m-d H:i:s+00', (int) $hour);
        }
        $this->db->executeStatement(
            'INSERT INTO stats_dirty_hours (station_id, hour)
             SELECT s, h FROM unnest(?::uuid[], ?::timestamptz[]) AS t(s, h) ORDER BY s, h
             ON CONFLICT DO NOTHING',
            ['{'.implode(',', $stations).'}', '{'.implode(',', array_map(static fn (string $h): string => '"'.$h.'"', $starts)).'}'],
        );
    }

    /**
     * @param non-empty-list<array<string, mixed>> $connections
     *
     * @return list<ListeningSession>
     */
    private function mergeGroup(string $station, string $key, array $connections, int $gap, int $minimum): array
    {
        $this->db->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockName($station, $key)]);

        $pieces = [];
        foreach ($connections as $row) {
            $pieces[] = self::piece(null, $row, $row['stream_id'] === null ? [] : [(string) $row['stream_id']]);
        }
        $from = min(array_column($pieces, 'start'))->modify(\sprintf('-%d seconds', $gap));
        $to = max(array_column($pieces, 'end'))->modify(\sprintf('+%d seconds', $gap));

        // Bestehende Sitzungen, die den Zeitraum der neuen Verbindungen samt Lücke berühren.
        $existing = $this->db->fetchAllAssociative(
            'SELECT id, started_at, ended_at, streams, '.implode(', ', self::FEATURES).' FROM stats_sessions
              WHERE station_id = ? AND listener_key = ? AND started_at <= ? AND ended_at >= ?',
            [$station, $key, $to->format('Y-m-d H:i:s.uP'), $from->format('Y-m-d H:i:s.uP')],
        );
        foreach ($existing as $row) {
            $streams = json_decode((string) $row['streams'], true, 4, \JSON_THROW_ON_ERROR);
            $pieces[] = self::piece((int) $row['id'], $row, \is_array($streams) ? array_values(array_map('strval', $streams)) : []);
        }

        // Frühere Teile zuerst; bei gleichem Beginn die bestehende Sitzung vor der neuen Verbindung.
        usort($pieces, static fn (array $a, array $b): int => [$a['start'], $a['id'] === null] <=> [$b['start'], $b['id'] === null]);
        $clusters = [];
        foreach ($pieces as $piece) {
            $last = array_key_last($clusters);
            if ($last !== null && $piece['start'] <= $clusters[$last]['end']->modify(\sprintf('+%d seconds', $gap))) {
                $clusters[$last]['pieces'][] = $piece;
                $clusters[$last]['end'] = max($clusters[$last]['end'], $piece['end']);
            } else {
                $clusters[] = ['pieces' => [$piece], 'end' => $piece['end']];
            }
        }

        $sessions = [];
        foreach ($clusters as $cluster) {
            $ids = array_values(array_filter(array_column($cluster['pieces'], 'id'), static fn (?int $id): bool => $id !== null));
            if (\count($ids) === \count($cluster['pieces'])) {
                continue; // keine neue Verbindung darin, die Sitzung bleibt, wie sie ist
            }
            $sessions[] = $this->store($station, $key, $cluster['pieces'], $cluster['end'], $ids, $minimum);
        }

        return $sessions;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $streams
     *
     * @return array{id: ?int, start: \DateTimeImmutable, end: \DateTimeImmutable, streams: list<string>, features: array<string, mixed>}
     */
    private static function piece(?int $id, array $row, array $streams): array
    {
        return [
            'id' => $id,
            'start' => new \DateTimeImmutable((string) $row['started_at']),
            'end' => new \DateTimeImmutable((string) $row['ended_at']),
            'streams' => $streams,
            'features' => array_intersect_key($row, array_flip(self::FEATURES)),
        ];
    }

    /**
     * @param non-empty-list<array{id: ?int, start: \DateTimeImmutable, end: \DateTimeImmutable, streams: list<string>, features: array<string, mixed>}> $pieces
     * @param list<int>                                                                                                                                       $ids
     */
    private function store(string $station, string $key, array $pieces, \DateTimeImmutable $end, array $ids, int $minimum): ListeningSession
    {
        $start = $pieces[0]['start'];
        $features = $pieces[0]['features'];
        $streams = array_values(array_unique(array_merge(...array_column($pieces, 'streams'))));
        $duration = max(0, (int) floor((float) $end->format('U.u') - (float) $start->format('U.u')));
        $counted = ($features['excluded_reason'] ?? null) === null && $duration >= $minimum;

        $values = [
            'station_id' => $station,
            'listener_key' => $key,
            'started_at' => $start->format('Y-m-d H:i:s.uP'),
            'ended_at' => $end->format('Y-m-d H:i:s.uP'),
            'duration_seconds' => $duration,
            'streams' => json_encode($streams, \JSON_THROW_ON_ERROR),
            'counted' => $counted ? 'true' : 'false',
        ] + $features;

        if ($ids === []) {
            $id = (int) $this->db->fetchOne(
                'INSERT INTO stats_sessions ('.implode(', ', array_keys($values)).') VALUES ('.implode(', ', array_fill(0, \count($values), '?')).') RETURNING id',
                array_values($values),
            );
        } else {
            $id = $ids[0];
            // Ein früherer Beginn kann die Sitzung in eine andere Monatspartition verschieben; PostgreSQL erledigt das.
            $this->db->executeStatement(
                'UPDATE stats_sessions SET '.implode(', ', array_map(static fn (string $c): string => $c.' = ?', array_keys($values))).' WHERE id = ?',
                [...array_values($values), $id],
            );
            if (\count($ids) > 1) {
                $this->db->executeStatement('DELETE FROM stats_sessions WHERE id IN (?)', [\array_slice($ids, 1)], [ArrayParameterType::INTEGER]);
            }
        }

        return new ListeningSession($station, $key, $start, $end, $streams, $counted, $id);
    }
}
