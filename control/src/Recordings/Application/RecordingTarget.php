<?php

declare(strict_types=1);

namespace App\Recordings\Application;

/** Was der Mitschnitt für einen Sender tun soll: aufzeichnen (mit Stream) oder nur aufräumen (ohne). */
final readonly class RecordingTarget
{
    public function __construct(
        public string $stationId,
        public int $days,
        public ?string $stream = null,
        public ?string $mount = null,
        public ?string $codec = null,
    ) {
    }
}
