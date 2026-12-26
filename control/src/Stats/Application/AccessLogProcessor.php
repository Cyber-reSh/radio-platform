<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Macht aus einer Lieferung Verbindungen: lesen, Sender und Stream zuordnen, Region und Netzbetreiber, Weg, Player,
 * Gerät, Filter, Hörer-Schlüssel, Sitzungen. Danach wird die Lieferung gelöscht; mit ihr gehen die IP-Adressen. Alles in einer
 * Transaktion, damit eine Lieferung ganz oder gar nicht verarbeitet ist.
 */
final readonly class AccessLogProcessor
{
    private const INSERT_CHUNK = 500;
    private const COLUMNS = ['node', 'line_hash', 'station_id', 'stream_id', 'started_at', 'ended_at', 'listener_key', 'country', 'region', 'city', 'asn', 'user_agent', 'site', 'channel', 'player', 'device', 'excluded_reason', 'hls_session', 'hls_variant', 'video', 'created_at'];

    public function __construct(
        private Connection $db,
        private AccessLogParser $parser,
        private StreamResolver $streams,
        private GeoLookup $geo,
        private Classifier $classifier,
        private ListenerKeys $keys,
        private SessionBuilder $sessions,
        private HlsSessionBuilder $hlsSessions,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
    ) {
    }

    /** @return ProcessResult|null null, wenn die Lieferung fehlt oder ein anderer Worker sie gerade verarbeitet */
    public function process(string $batchId): ?ProcessResult
    {
        return $this->db->transactional(function (Connection $db) use ($batchId): ?ProcessResult {
            $batch = $db->fetchAssociative('SELECT node, lines FROM ingest_batches WHERE id = ? FOR UPDATE SKIP LOCKED', [$batchId]);
            if ($batch === false) {
                return null;
            }
            /** @var list<array{hash: string, line: string}> $lines */
            $lines = json_decode((string) $batch['lines'], true, 4, \JSON_THROW_ON_ERROR);
            $this->streams->reload();
            $this->keys->reset();
            $now = $this->clock->now()->format('Y-m-d H:i:sP');
            // Der Abruf eines Segments dauert Millisekunden; gehört wird das Segment eine Segmentlänge lang.
            $segment = \sprintf('+%d seconds', $this->settings->int('hls.segment_seconds'));
            $rows = [];
            $ignored = 0;
            $excluded = 0;
            foreach ($lines as $entry) {
                $access = $this->parser->parse($entry['line']);
                $target = $access === null ? null : $this->streams->resolve($access);
                if ($access === null || $target === null) {
                    ++$ignored;
                    continue;
                }
                $geo = $this->geo->lookup($access->ip);
                $class = $this->classifier->classify($access, $geo);
                if ($class->excludedReason !== null) {
                    ++$excluded;
                }
                $variant = $target['variant'] ?? null;
                $endedAt = $variant === null ? $access->endedAt : $access->startedAt->modify($segment);
                $rows[] = [
                    (string) $batch['node'], $entry['hash'], $target['station'], $target['stream'],
                    $access->startedAt->format('Y-m-d H:i:s.vP'), $endedAt->format('Y-m-d H:i:s.vP'),
                    $this->keys->keyFor($access->ip, $access->userAgent, $access->startedAt),
                    $geo->country, $geo->region, $geo->city, $geo->asn, $access->userAgent, $class->site,
                    $class->channel, $class->player, $class->device, $class->excludedReason,
                    // Der Schlüssel aus dem Link steht nur als Prüfsumme in der Statistik.
                    $variant === null ? null : hash('sha256', $access->query['session']), $variant, isset($target['video']) ? 'true' : 'false', $now,
                ];
            }
            $ids = [];
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                $ids = [...$ids, ...$this->insert($db, $chunk)];
            }
            $this->sessions->mergeAll($ids);
            $this->hlsSessions->mergeAll($ids);
            $db->executeStatement('DELETE FROM ingest_batches WHERE id = ?', [$batchId]);

            return new ProcessResult(\count($ids), \count($rows) - \count($ids), $ignored, $excluded, $ids);
        });
    }

    /**
     * @param list<list<string|int|null>> $chunk
     *
     * @return list<int> IDs der neuen Verbindungen; schon bekannte Zeilen (gleicher Knoten und Inhalt) fallen weg
     */
    private function insert(Connection $db, array $chunk): array
    {
        $placeholders = '('.implode(', ', array_fill(0, \count(self::COLUMNS), '?')).')';
        $sql = \sprintf(
            'INSERT INTO stats_connections (%s) VALUES %s ON CONFLICT (node, line_hash) DO NOTHING RETURNING id',
            implode(', ', self::COLUMNS),
            implode(', ', array_fill(0, \count($chunk), $placeholders)),
        );

        return array_map('intval', $db->fetchFirstColumn($sql, array_merge(...$chunk)));
    }
}
