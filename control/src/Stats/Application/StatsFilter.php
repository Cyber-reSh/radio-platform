<?php

declare(strict_types=1);

namespace App\Stats\Application;

/**
 * Zeitraum und Filter einer Auswertung. from und to sind Mitternacht in Ortszeit, to ausschließlich.
 */
final readonly class StatsFilter
{
    public function __construct(
        public string $stationId,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public ?string $streamId = null,
        public ?string $channel = null,
    ) {
        if ($to <= $from) {
            throw new \InvalidArgumentException('Das Ende des Zeitraums muss nach seinem Beginn liegen.');
        }
    }

    /** Gleich langer Zeitraum unmittelbar davor. */
    public function previous(): self
    {
        $days = (int) $this->from->diff($this->to)->days;

        return new self($this->stationId, $this->from->modify(\sprintf('-%d days', $days)), $this->from, $this->streamId, $this->channel);
    }

    /** Derselbe Zeitraum ein Jahr früher. */
    public function previousYear(): self
    {
        return new self($this->stationId, $this->from->modify('-1 year'), $this->to->modify('-1 year'), $this->streamId, $this->channel);
    }

    /** Bereich für gleichzeitige Hörer: '' für den Sender, sonst Stream oder Weg; null bei beiden Filtern zugleich. */
    public function scope(): ?string
    {
        return match (true) {
            $this->streamId !== null && $this->channel !== null => null,
            $this->streamId !== null => 'stream:'.$this->streamId,
            $this->channel !== null => 'channel:'.$this->channel,
            default => '',
        };
    }

    public function isFiltered(): bool
    {
        return $this->streamId !== null || $this->channel !== null;
    }
}
