<?php

declare(strict_types=1);

namespace App\Stats\Application;

/**
 * Zeitraum und Filter einer Auswertung. from und to sind Mitternacht in Ortszeit, to ausschließlich. Für den Vergleich
 * mit einem laufenden Zeitraum endet er mitten am Tag (cut): Was bis dahin nicht zu Ende war, gilt als laufend.
 */
final readonly class StatsFilter
{
    public function __construct(
        public string $stationId,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public ?string $streamId = null,
        public ?string $channel = null,
        public bool $cut = false,
    ) {
        if ($to <= $from) {
            throw new \InvalidArgumentException('Das Ende des Zeitraums muss nach seinem Beginn liegen.');
        }
    }

    /** Der Teil des Zeitraums bis zu diesem Moment. */
    public function until(\DateTimeImmutable $moment): self
    {
        return new self($this->stationId, $this->from, $moment, $this->streamId, $this->channel, true);
    }

    /** Gleich langer Zeitraum unmittelbar davor; mit $until nur bis zum selben Tag und zur selben Uhrzeit. */
    public function previous(?\DateTimeImmutable $until = null): self
    {
        return $this->shifted(\sprintf('-%d days', (int) $this->from->diff($this->to)->days), $until);
    }

    /** Derselbe Zeitraum ein Jahr früher; mit $until nur bis zum selben Tag und zur selben Uhrzeit. */
    public function previousYear(?\DateTimeImmutable $until = null): self
    {
        return $this->shifted('-1 year', $until);
    }

    private function shifted(string $shift, ?\DateTimeImmutable $until): self
    {
        return new self($this->stationId, $this->from->modify($shift), ($until ?? $this->to)->modify($shift), $this->streamId, $this->channel, $until !== null);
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
