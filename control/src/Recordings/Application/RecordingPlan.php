<?php

declare(strict_types=1);

namespace App\Recordings\Application;

use App\Settings\Application\SettingsRegistry;
use App\Stations\Domain\Station;
use App\Stations\Domain\StationStream;
use Doctrine\ORM\EntityManagerInterface;

/** Liest aus der Datenbank, welche Sender mitgeschnitten werden, mit welchem Stream und wie lange die Dateien bleiben. */
class RecordingPlan
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly SettingsRegistry $settings)
    {
    }

    /** @return array<string, RecordingTarget> je Sender-ID */
    public function load(): array
    {
        $targets = [];
        foreach ($this->em->getRepository(Station::class)->findBy([], ['slug' => 'ASC']) as $station) {
            $id = $station->id()->toRfc4122();
            $stream = $station->isEnabled() && $station->isRecordingEnabled() ? $this->stream($station) : null;
            $targets[$id] = new RecordingTarget($id, $this->days($station), $stream?->template()->slug(), $stream?->mount(), $stream?->template()->codec());
        }

        return $targets;
    }

    public function days(Station $station): int
    {
        return min($station->recordingDays() ?? $this->settings->int('recording.default_days'), $this->settings->int('recording.max_days'));
    }

    /** Der gewählte Stream, sonst der passendste. Null, wenn der Sender keinen eingeschalteten Stream hat. */
    public function stream(Station $station): ?StationStream
    {
        $candidates = $this->candidates($station);
        foreach ($candidates as $stream) {
            if ($stream->template()->slug() === $station->recordingStream()) {
                return $stream;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * Eingeschaltete Streams, der passendste zuerst: MP3 vor AAC, darunter nach dem Abstand zu `recording.preferred_kbps`.
     *
     * @return list<StationStream>
     */
    public function candidates(Station $station): array
    {
        $streams = array_values(array_filter($station->streams(), static fn (StationStream $s): bool => $s->isEnabled()));
        $preferred = $this->settings->int('recording.preferred_kbps');
        $rank = static fn (StationStream $s): array => [$s->template()->codec() === 'mp3' ? 0 : 1, abs($s->effectiveBitrate() - $preferred), $s->template()->sort(), $s->template()->slug()];
        usort($streams, static fn (StationStream $a, StationStream $b): int => $rank($a) <=> $rank($b));

        return $streams;
    }
}
