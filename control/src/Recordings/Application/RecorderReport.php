<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Stand des Dienstes „recorder“. */
final readonly class RecorderReport
{
    /** @param array<string, StationRecordingReport> $stations je Sender-ID */
    public function __construct(
        public \DateTimeImmutable $at,
        /** Zu wenig freier Platz: Alle Mitschnitte pausieren. */
        public bool $paused,
        public ?int $freeBytes,
        public array $stations,
    ) {
    }

    public function station(string $stationId): ?StationRecordingReport
    {
        return $this->stations[$stationId] ?? null;
    }
}
