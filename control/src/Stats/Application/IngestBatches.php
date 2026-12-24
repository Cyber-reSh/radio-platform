<?php

declare(strict_types=1);

namespace App\Stats\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stats\Infrastructure\ProcessIngestBatchMessage;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Lieferungen des Zugriffsprotokolls: Empfang je Knoten, endgültig gescheiterte, neuer Versuch und Löschfrist. */
final readonly class IngestBatches
{
    public function __construct(
        private Connection $db,
        private MessageBusInterface $bus,
        private SettingsRegistry $settings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function received(string $node, \DateTimeImmutable $at): void
    {
        $this->db->executeStatement(
            'INSERT INTO ingest_nodes (name, last_received_at) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET last_received_at = GREATEST(ingest_nodes.last_received_at, EXCLUDED.last_received_at)',
            [$node, $at->format('Y-m-d H:i:sP')],
        );
    }

    public function markFailed(string $batchId): void
    {
        $this->db->executeStatement('UPDATE ingest_batches SET failed_at = ? WHERE id = ?', [$this->now()->format('Y-m-d H:i:sP'), $batchId]);
    }

    /**
     * Stellt gescheiterte Lieferungen neu in die Warteschlange, dazu solche, die länger als `stats.ingest_waiting_minutes`
     * warten: Ihre Nachricht kann verloren sein. Doppelt eingestellt zählt eine Lieferung trotzdem einmal.
     *
     * @return int Zahl der Lieferungen
     */
    public function retry(): int
    {
        $waiting = $this->now()->modify(\sprintf('-%d minutes', $this->settings->int('stats.ingest_waiting_minutes')));
        $ids = $this->db->fetchFirstColumn(
            'UPDATE ingest_batches SET failed_at = NULL WHERE failed_at IS NOT NULL OR received_at < ? RETURNING id',
            [$waiting->format('Y-m-d H:i:sP')],
        );
        foreach ($ids as $id) {
            $this->bus->dispatch(new ProcessIngestBatchMessage((string) $id));
        }

        return \count($ids);
    }

    /** Löscht gescheiterte Lieferungen nach `stats.failed_batch_days`: Ihre Rohzeilen enthalten Adressen von Hörern. */
    public function deleteExpired(): int
    {
        $days = $this->settings->int('stats.failed_batch_days');
        $deleted = $this->db->fetchFirstColumn(
            'DELETE FROM ingest_batches WHERE failed_at < ? RETURNING line_count',
            [$this->now()->modify(\sprintf('-%d days', $days))->format('Y-m-d H:i:sP')],
        );
        if ($deleted !== []) {
            $this->logger->warning(\sprintf('Statistik: %d gescheiterte Lieferungen mit %d Zeilen nach %d Tagen gelöscht. Diese Abrufe fehlen in der Statistik.', \count($deleted), array_sum(array_map('intval', $deleted)), $days));
        }

        return \count($deleted);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
