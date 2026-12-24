<?php

declare(strict_types=1);

namespace App\Stats\Application;

/**
 * Zeitraum und Filter einer Auswertung. from und to sind Mitternacht in Ortszeit, to ausschließlich. Für den Vergleich
 * mit einem laufenden Zeitraum endet er mitten am Tag (cut): Was bis dahin nicht zu Ende war, gilt als laufend.
 *
 * endedBy: Nur Sitzungen, die bis dahin beendet waren. Wer gerade zuhört, fehlt in der Statistik, bis die Verbindung
 * endet. Ein früherer Zeitraum lässt deshalb für den Vergleich weg, wer zur selben Uhrzeit noch zuhörte.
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
        public ?\DateTimeImmutable $endedBy = null,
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

    /**
     * Gleich langer Zeitraum unmittelbar davor. Für einen laufenden Zeitraum nur bis zum selben Tag und zur selben
     * Uhrzeit wie $until, mit den Sitzungen, die zur Uhrzeit von $now schon beendet waren.
     */
    public function previous(?\DateTimeImmutable $until = null, ?\DateTimeImmutable $now = null): self
    {
        return $this->shifted(\sprintf('-%d days', (int) $this->from->diff($this->to)->days), $until, $now);
    }

    /** Derselbe Zeitraum ein Jahr früher; $until und $now wie bei previous(). */
    public function previousYear(?\DateTimeImmutable $until = null, ?\DateTimeImmutable $now = null): self
    {
        return $this->shifted('-1 year', $until, $now);
    }

    private function shifted(string $shift, ?\DateTimeImmutable $until, ?\DateTimeImmutable $now): self
    {
        return new self(
            $this->stationId, $this->from->modify($shift), ($until ?? $this->to)->modify($shift), $this->streamId, $this->channel,
            $until !== null, $until !== null ? $now?->modify($shift) : null,
        );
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

    /** Bereich für einzelne Hörer in stats_filtered_uniques; null ohne Filter (stats_uniques). */
    public function listenerScope(): ?string
    {
        $parts = [];
        if ($this->streamId !== null) {
            $parts[] = 'stream:'.$this->streamId;
        }
        if ($this->channel !== null) {
            $parts[] = 'channel:'.$this->channel;
        }

        return $parts === [] ? null : implode(' ', $parts);
    }
}
