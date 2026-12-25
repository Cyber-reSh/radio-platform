<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Domain\ListeningSession;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Fasst Segmentabrufe über HLS zu Hörsitzungen zusammen: gleicher Sender, gleicher Sitzungsschlüssel aus dem Link,
 * Lücke höchstens „hls.session_gap_seconds“. Der Schlüssel entsteht mit der Hauptliste und reist in jedem Link mit;
 * er hält die Sitzung zusammen, wenn das Gerät das Netz wechselt, die Qualität wechselt oder die Abrufe über mehrere
 * Edge-Server kommen. Jeder Abruf zählt als ein Segment Hörzeit (seine Verbindung endet eine Segmentlänge nach dem
 * Abruf).
 *
 * Merkmale (Hörer-Schlüssel, Region, Weg, Player …) stammen vom frühesten Abruf. Als Stream der Sitzung gilt die
 * Qualität mit den meisten Segmenten; die Zahl je Qualität steht in hls_variants.
 *
 * Segmente mit Bild (Video) werden nach denselben Regeln Sitzungen der Zuschauer. Sie stehen in einer eigenen Tabelle
 * (stats_video_sessions) und gehen in keine Zahl des Hörfunks ein: keine Stunde zum Verdichten, kein Stream.
 *
 * Läuft wie SessionBuilder in der Transaktion der Verarbeitung, mit einer Sperre je Sender und Sitzungsschlüssel.
 */
final readonly class HlsSessionBuilder
{
    /** Sitzungen der Hörer über HLS und Sitzungen der Zuschauer von Video. */
    private const AUDIO_TABLE = 'stats_sessions';
    private const VIDEO_TABLE = 'stats_video_sessions';
    private const FEATURES = ['listener_key', 'country', 'region', 'city', 'asn', 'user_agent', 'site', 'channel', 'player', 'device', 'excluded_reason'];

    public function __construct(
        private Connection $db,
        private SettingsRegistry $settings,
        private DirtyHours $dirtyHours,
        private HlsVariants $variants,
    ) {
    }

    /** Name der Sperre je Sender und Sitzungsschlüssel, für pg_advisory_xact_lock(hashtextextended(name, 0)). */
    public static function lockName(string $stationId, string $session, bool $video = false): string
    {
        return ($video ? 'stats-video-session:' : 'stats-hls-session:').$stationId.':'.$session;
    }

    /**
     * @param list<int> $connectionIds IDs neuer Verbindungen; Verbindungen ohne HLS bleiben liegen
     *
     * @return list<ListeningSession> die Hörsitzungen, die einen der Abrufe enthalten; Sitzungen der Zuschauer werden
     *                                gespeichert und stehen hier nicht
     */
    public function mergeAll(array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM stats_connections WHERE id IN (?) AND hls_session IS NOT NULL',
            [$connectionIds],
            [ArrayParameterType::INTEGER],
        );
        if ($rows === []) {
            return [];
        }
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row['station_id']."\n".(string) $row['hls_session']."\n".($row['video'] === true ? '1' : '0')][] = $row;
        }
        ksort($groups, \SORT_STRING);
        $this->variants->remember(array_map('strval', array_column(array_filter($rows, static fn (array $row): bool => $row['video'] !== true), 'hls_variant')));
        $gap = $this->settings->int('hls.session_gap_seconds');
        $minimum = $this->settings->int('stats.min_session_duration');
        $result = [];
        foreach ($groups as $group => $connections) {
            [$station, $session, $video] = explode("\n", (string) $group, 3);
            $sessions = $this->mergeGroup($station, $session, $connections, $gap, $minimum, $video === '1');
            if ($video !== '1') {
                $result = [...$result, ...$sessions];
            }
        }
        $this->dirtyHours->mark($result);

        return $result;
    }

    /**
     * @param non-empty-list<array<string, mixed>> $connections
     *
     * @return list<ListeningSession>
     */
    private function mergeGroup(string $station, string $session, array $connections, int $gap, int $minimum, bool $video): array
    {
        $this->db->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockName($station, $session, $video)]);
        $table = $video ? self::VIDEO_TABLE : self::AUDIO_TABLE;

        $pieces = [];
        foreach ($connections as $row) {
            $pieces[] = self::piece(null, $row, [(string) $row['hls_variant'] => 1]);
        }
        $from = min(array_column($pieces, 'start'))->modify(\sprintf('-%d seconds', $gap));
        $to = max(array_column($pieces, 'end'))->modify(\sprintf('+%d seconds', $gap));

        $existing = $this->db->fetchAllAssociative(
            'SELECT id, started_at, ended_at, hls_variants, '.implode(', ', self::FEATURES).' FROM '.$table.'
              WHERE station_id = ? AND hls_session = ? AND started_at <= ? AND ended_at >= ?',
            [$station, $session, $to->format('Y-m-d H:i:s.uP'), $from->format('Y-m-d H:i:s.uP')],
        );
        foreach ($existing as $row) {
            $counts = json_decode((string) ($row['hls_variants'] ?? '{}'), true, 4, \JSON_THROW_ON_ERROR);
            $pieces[] = self::piece((int) $row['id'], $row, \is_array($counts) ? array_map('intval', $counts) : []);
        }

        // Frühere Teile zuerst; bei gleichem Beginn die bestehende Sitzung vor dem neuen Abruf.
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
                continue; // kein neuer Abruf darin, die Sitzung bleibt, wie sie ist
            }
            $sessions[] = $this->store($table, $station, $session, $cluster['pieces'], $cluster['end'], $ids, $minimum);
        }

        return $sessions;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int>   $variants Segmente je Qualität
     *
     * @return array{id: ?int, start: \DateTimeImmutable, end: \DateTimeImmutable, variants: array<string, int>, features: array<string, mixed>}
     */
    private static function piece(?int $id, array $row, array $variants): array
    {
        return [
            'id' => $id,
            'start' => new \DateTimeImmutable((string) $row['started_at']),
            'end' => new \DateTimeImmutable((string) $row['ended_at']),
            'variants' => $variants,
            'features' => array_intersect_key($row, array_flip(self::FEATURES)),
        ];
    }

    /**
     * @param non-empty-list<array{id: ?int, start: \DateTimeImmutable, end: \DateTimeImmutable, variants: array<string, int>, features: array<string, mixed>}> $pieces
     * @param list<int>                                                                                                                                              $ids
     */
    private function store(string $table, string $station, string $session, array $pieces, \DateTimeImmutable $end, array $ids, int $minimum): ListeningSession
    {
        $start = $pieces[0]['start'];
        $features = $pieces[0]['features'];
        $variants = [];
        foreach ($pieces as $piece) {
            foreach ($piece['variants'] as $variant => $segments) {
                $variants[$variant] = ($variants[$variant] ?? 0) + $segments;
            }
        }
        // Die meistgehörte Qualität zuerst; bei gleicher Zahl entscheidet der Name, damit das Ergebnis feststeht.
        ksort($variants, \SORT_STRING);
        arsort($variants, \SORT_NUMERIC);
        $streams = array_map(static fn (int|string $variant): string => HlsVariants::id((string) $variant), array_keys($variants));
        $duration = max(0, (int) floor((float) $end->format('U.u') - (float) $start->format('U.u')));
        $counted = ($features['excluded_reason'] ?? null) === null && $duration >= $minimum;

        $values = [
            'station_id' => $station,
            'started_at' => $start->format('Y-m-d H:i:s.uP'),
            'ended_at' => $end->format('Y-m-d H:i:s.uP'),
            'duration_seconds' => $duration,
            'counted' => $counted ? 'true' : 'false',
            'hls_session' => $session,
            'hls_variants' => json_encode($variants, \JSON_THROW_ON_ERROR),
        ] + $features;
        // Stream und Art kennt nur die Hörerstatistik.
        if ($table === self::AUDIO_TABLE) {
            $values += ['streams' => json_encode($streams, \JSON_THROW_ON_ERROR), 'protocol' => ListeningSession::PROTOCOL_HLS];
        }

        if ($ids === []) {
            $id = (int) $this->db->fetchOne(
                'INSERT INTO '.$table.' ('.implode(', ', array_keys($values)).') VALUES ('.implode(', ', array_fill(0, \count($values), '?')).') RETURNING id',
                array_values($values),
            );
        } else {
            $id = $ids[0];
            $this->db->executeStatement(
                'UPDATE '.$table.' SET '.implode(', ', array_map(static fn (string $c): string => $c.' = ?', array_keys($values))).' WHERE id = ?',
                [...array_values($values), $id],
            );
            if (\count($ids) > 1) {
                $this->db->executeStatement('DELETE FROM '.$table.' WHERE id IN (?)', [\array_slice($ids, 1)], [ArrayParameterType::INTEGER]);
            }
        }

        return new ListeningSession($station, (string) $features['listener_key'], $start, $end, $streams, $counted, $id);
    }
}
