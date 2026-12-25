<?php

declare(strict_types=1);

namespace App\Stats\Domain;

/**
 * Eine Hörsitzung: Verbindungen desselben Hörers zum selben Sender mit Lücken bis stats.session_merge_gap.
 * Gespeichert in stats_sessions (je Monat eine Partition, über DBAL).
 */
final readonly class ListeningSession
{
    /** Art der Sitzung in stats_sessions.protocol: Verbindungen zu Icecast oder Segmentabrufe über HLS. */
    public const PROTOCOL_ICECAST = 'icecast';
    public const PROTOCOL_HLS = 'hls';

    /** @param list<string> $streams IDs der Streams in der Reihenfolge des ersten Abrufs */
    public function __construct(
        public string $stationId,
        public string $listenerKey,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $endedAt,
        public array $streams = [],
        public bool $counted = false,
        public ?int $id = null,
    ) {
        if ($endedAt < $startedAt) {
            throw new \InvalidArgumentException('Eine Sitzung kann nicht vor ihrem Beginn enden.');
        }
    }

    public function durationSeconds(): int
    {
        return $this->endedAt->getTimestamp() - $this->startedAt->getTimestamp();
    }

    /**
     * Sekunden der Sitzung, die in [from, to) fallen. Eine Sitzung über eine Grenze zählt in jedem Zeitraum mit ihrem
     * Anteil.
     */
    public function overlapSeconds(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $start = max($this->startedAt->getTimestamp(), $from->getTimestamp());
        $end = min($this->endedAt->getTimestamp(), $to->getTimestamp());

        return max(0, $end - $start);
    }
}
